<?php
/**
 * ownCloud - Files_antivirus
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 *
 * @author Viktar Dubiniuk <dubiniuk@owncloud.com>
 *
 * @copyright Viktar Dubiniuk 2014-2018
 * @license AGPL-3.0
 */

namespace OCA\Files_Antivirus;

use OC\Files\Storage\Wrapper\Wrapper;
use OC\Files\Stream\Close;
use OCA\Files_Antivirus\Scanner\InitException;
use OCA\Files_Antivirus\Scanner\IScanner;
use OCP\Files\FileContentNotAllowedException;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\ILogger;
use OCP\ITempManager;
use OCP\Files\ForbiddenException;
use Icewind\Streams\CallbackWrapper;

class AvirWrapper extends Wrapper {
	/**
	 * Modes that are used for writing
	 *
	 * @var array
	 */
	private $writingModes = ['r+', 'w', 'w+', 'a', 'a+', 'x', 'x+', 'c', 'c+'];

	/**
	 * @var AppConfig
	 */
	protected $appConfig;

	/**
	 * @var \OCA\Files_Antivirus\ScannerFactory
	 */
	protected $scannerFactory;

	/**
	 * @var IL10N
	 */
	protected $l10n;

	/**
	 * @var ILogger;
	 */
	protected $logger;

	/**
	 * @var  RequestHelper
	 */
	protected $requestHelper;

	private ITempManager $tempManager;

	/**
	 * @param array $parameters
	 */
	public function __construct($parameters) {
		parent::__construct($parameters);
		$this->appConfig = $parameters['appConfig'];
		$this->scannerFactory = $parameters['scannerFactory'];
		$this->l10n = $parameters['l10n'];
		$this->logger = $parameters['logger'];
		$this->requestHelper = $parameters['requestHelper'];
		$this->tempManager = $parameters['tempManager'];
	}

	/**
	 * @param string $path
	 * @param string $data
	 *
	 * @return bool
	 *
	 * @throws ForbiddenException
	 */
	public function file_put_contents($path, $data) {
		try {
			$scanner = $this->scannerFactory->getScanner();
			$scanner->initScanner(basename($path));
			$content = new Content(basename($path), $data, $this->appConfig->getAvChunkSize());
			while (($chunk = $content->fread()) !== false) {
				$scanner->onAsyncData($chunk);
			}
			$this->onScanComplete($scanner, $path, false);

			return parent::file_put_contents($path, $data);
		} catch (InitException $e) {
			$this->logger->logException($e, ['app' => 'files_antivirus']);
			throw new ForbiddenException(L10n::getEnduserNotification($this->l10n), true, $e);
		} catch (FileContentNotAllowedException $e) {
			throw new ForbiddenException($e->getMessage(), $e->getRetry(), $e);
		} catch (\Exception $e) {
			$message = 	\implode(' ', [ __CLASS__, __METHOD__, $e->getMessage()]);
			$this->logger->warning($message, ['app' => 'files_antivirus']);
		}

		return false;
	}

	/**
	 * Asynchronously scan data that are written to the file
	 *
	 * @param string $path
	 * @param string $mode
	 *
	 * @return resource | bool
	 */
	public function fopen($path, $mode) { // @phpstan-ignore-line
		if (!$this->isWritingMode($mode) || !$this->isScannableSize($path)) {
			return $this->storage->fopen($path, $mode);
		}

		// Erst der Scanner, dann die Datei: Das Öffnen leert sie. Speicher ohne
		// Zwischendatei (S3, Freigaben anderer Server) ersetzten sonst die
		// vorhandene Datei durch eine leere, sobald der Scanner nicht antwortete.
		try {
			$scanner = $this->scannerFactory->getScanner();
			$scanner->initScanner(basename($path));
		} catch (InitException $e) {
			$this->logger->logException($e, ['app' => 'files_antivirus']);
			throw $this->refusal(new ForbiddenException(L10n::getEnduserNotification($this->l10n), true, $e));
		} catch (\Exception $e) {
			// Sicherheit vor Verfügbarkeit: Vorher wurde hier nur gewarnt und
			// der UNGEPRÜFTE Datenstrom zurückgegeben - jeder Fehler beim
			// Aufsetzen des Scans ließ die Datei ohne Prüfung durch.
			$message = 	\implode(' ', [ __CLASS__, __METHOD__, $e->getMessage()]);
			$this->logger->error($message, ['app' => 'files_antivirus']);
			throw $this->refusal(new ForbiddenException(L10n::getEnduserNotification($this->l10n), true, $e));
		}

		if (\rtrim($mode, 'bt') === 'w' && $this->requestHelper->isDocumentSave() && !$this->canDiscardContent()) {
			return $this->holdBackUntilScanned($scanner, $path);
		}

		$stream = false;
		try {
			$stream = $this->storage->fopen($path, $mode);
		} finally {
			if (!\is_resource($stream)) {
				$scanner->shutdownScanner();
			}
		}
		if (!\is_resource($stream)) {
			return $stream;
		}

		$onWrite = function ($data) use ($scanner) {
			$scanner->onAsyncData($data);
		};
		if ($this->canDiscardContent()) {
			return CallbackWrapper::wrap($stream, null, $onWrite, null, null, function ($stream) use ($scanner, $path) {
				$this->completeScanBeforeClosing($scanner, $path, $stream);
			});
		}
		return CallbackWrapper::wrap($stream, null, $onWrite, function () use ($scanner, $path) {
			if ($this->isDiscarding()) {
				// abgebrochener Upload: Der Kern löscht die Zwischendatei, ein Urteil braucht niemand
				$scanner->shutdownScanner();
				return;
			}
			$this->onScanComplete($scanner, $path, true);
		});
	}

	/**
	 * Collabora speichert ohne Zwischendatei. Schon das Öffnen leerte das
	 * vorhandene Dokument, und nach einem Fund bliebe nur, es zu löschen. Der neue
	 * Inhalt wartet deshalb neben dem Speicher auf das Urteil.
	 *
	 * @return resource
	 */
	private function holdBackUntilScanned(IScanner $scanner, string $path) {
		$buffer = $this->tempManager->getTemporaryFile();
		$received = 0;
		$onWrite = function ($data) use ($scanner, &$received) {
			$received += \strlen($data);
			$scanner->onAsyncData($data);
		};
		return CallbackWrapper::wrap(\fopen($buffer, 'wb'), null, $onWrite, function () use ($scanner, $path, $buffer, &$received) {
			if ($this->isDiscarding()) {
				$scanner->shutdownScanner();
				return;
			}
			$this->onScanComplete($scanner, $path, false);
			$this->storeScannedContent($buffer, $received, $path);
		});
	}

	/**
	 * @throws NotPermittedException Wer schreibt, erfährt beim Schließen nur über
	 *                               eine Ausnahme, dass nichts gespeichert wurde
	 */
	private function storeScannedContent(string $buffer, int $size, string $path): void {
		\clearstatcache(true, $buffer);
		$source = \filesize($buffer) === $size ? \fopen($buffer, 'rb') : false;
		if (!$source) {
			// Zwischenspeicher voll: Mit dem halben Inhalt nicht das Dokument ersetzen
			throw new NotPermittedException('Not enough space to check the document for viruses');
		}
		$target = $this->storage->fopen($path, 'w');
		list(, $stored) = \OC_Helper::streamCopy($source, $target);
		\fclose($source);
		if (\is_resource($target)) {
			\fclose($target);
		}
		if (!$stored) {
			throw new NotPermittedException('Could not write the document');
		}
	}

	/**
	 * Speicher ohne Zwischendatei übernehmen den Inhalt erst beim Schließen. Bis
	 * dahin steht dort noch die vorhandene Datei, und der neue Inhalt lässt sich
	 * verwerfen (Close::discard() gibt es ab owncloud.online 11.1.5).
	 */
	private function canDiscardContent(): bool {
		return !$this->storage->usePartFile() && \method_exists(Close::class, 'discard');
	}

	private function isDiscarding(): bool {
		return \method_exists(Close::class, 'isDiscarding') && Close::isDiscarding();
	}

	/**
	 * Prüft den Inhalt, bevor der Speicher ihn übernimmt. Danach bliebe nur, die
	 * Datei zu löschen - und damit auch die bisherige, saubere Fassung.
	 *
	 * @param IScanner $scanner
	 * @param string $path
	 * @param resource $stream
	 *
	 * @throws FileContentNotAllowedException
	 */
	private function completeScanBeforeClosing(IScanner $scanner, string $path, $stream): void {
		if ($this->isDiscarding()) {
			// abgebrochener Upload: Der Inhalt wird verworfen, ein Urteil braucht niemand
			$scanner->shutdownScanner();
			return;
		}
		try {
			$this->onScanComplete($scanner, $path, false);
		} catch (\Exception $e) {
			Close::discard($stream);
			throw $e;
		}
	}

	/**
	 * Aus ForbiddenException wird die Antwort 403. Collabora hält sie für eine
	 * abgelaufene Anmeldung und beendet das Bearbeiten, auch wenn nur der Scanner
	 * gerade nicht antwortet. Mit 500 bleibt das Dokument offen, und Speichern
	 * geht später noch.
	 */
	private function refusal(ForbiddenException $e): \Exception {
		return $this->requestHelper->isDocumentSave() ? new NotPermittedException($e->getMessage(), 0, $e) : $e;
	}

	/**
	 * @throws FileContentNotAllowedException
	 * @throws NotPermittedException beim Speichern aus Collabora
	 */
	private function onScanComplete(IScanner $scanner, string $path, bool $shouldDelete): void {
		$status = $scanner->completeAsyncScan();
		if ($status->getNumericStatus() === Status::SCANRESULT_INFECTED) {
			$owner = $this->getOwner($path);

			$this->logger->warning(
				'Infected file deleted. ' . $status->getDetails()
				. ' Account: ' . $owner . ' Path: ' . $path,
				['app' => 'files_antivirus']
			);

			/** @phan-suppress-next-line PhanDeprecatedFunction */
			\OC::$server->getActivityManager()->publishActivity(
				'files_antivirus',
				Activity::SUBJECT_VIRUS_DETECTED,
				[$path, $status->getDetails()],
				Activity::MESSAGE_FILE_DELETED,
				[],
				$path,
				'',
				$owner,
				Activity::TYPE_VIRUS_DETECTED,
				Activity::PRIORITY_HIGH
			);

			if ($shouldDelete) {
				$this->unlink($path);
			}

			throw $this->refusal(new FileContentNotAllowedException(
				$this->l10n->t(
					'Virus %s is detected in the file. Upload cannot be completed.',
					[$status->getDetails()]
				),
				false
			));
		}

		// Nicht infiziert heißt noch nicht sauber: SCANRESULT_UNCHECKED entsteht,
		// wenn der Scanner mittendrin ausfällt (clamd abgeschossen, clamscan vom
		// OOM-Killer beendet - Exit -1 -, Stream abgebrochen, keine passende
		// Regel). Bisher ging die Datei dann ungeprüft durch; am Redesign-Server
		// passierte genau das unter Speicherdruck (23.09.2026). Jetzt wird der
		// Upload abgewiesen: lieber ein wiederholbarer Upload als eine
		// ungeprüfte Datei im Bestand.
		if ($status->getNumericStatus() !== Status::SCANRESULT_CLEAN) {
			$this->logger->error(
				'File could not be checked, upload refused. ' . $status->getDetails()
				. ' Account: ' . $this->getOwner($path) . ' Path: ' . $path,
				['app' => 'files_antivirus']
			);
			if ($shouldDelete) {
				$this->unlink($path);
			}
			throw $this->refusal(new FileContentNotAllowedException(
				$this->l10n->t('The file could not be checked for viruses. Upload cannot be completed, please try again.'),
				true
			));
		}
	}

	/**
	 * Checks whether passed mode is suitable for writing
	 *
	 * @param string $mode
	 *
	 * @return bool
	 */
	private function isWritingMode($mode) {
		// Strip unessential binary/text flags
		$cleanMode = \str_replace(
			['t', 'b'],
			['', ''],
			$mode
		);
		return \in_array($cleanMode, $this->writingModes);
	}

	/**
	 * Checks upload size against the av_max_file_size config option
	 *
	 * @param string $path
	 *
	 * @return bool
	 */
	private function isScannableSize($path) {
		$scanSizeLimit = \intval($this->appConfig->getAvMaxFileSize());
		$size = $this->requestHelper->getUploadSize($this->storage, $path);

		// No upload in progress. Skip this file.
		if ($size === null) {
			$this->logger->debug(
				'No upload in progress or chunk is being uploaded. Scanning is skipped.',
				['app' => 'files_antivirus']
			);
			return false;
		}

		$matchesLimit = $scanSizeLimit === -1 || $scanSizeLimit >= $size;
		$action = $matchesLimit ? 'Scanning is scheduled.' : 'Scanning is skipped.';
		$this->logger->debug(
			'File size is {filesize}. av_max_file_size is {av_max_file_size}. {action}',
			[
				'app' => 'files_antivirus',
				'av_max_file_size' => $scanSizeLimit,
				'filesize' => $size,
				'action' => $action
			]
		);
		return $matchesLimit;
	}

	/**
	 * Objectstore implementations do not use part files, so PermissionsMask wrapper
	 * cannot delete the infected file. To bypass this, antivirus will ignore
	 * all wrappers and delete directly on the physical storage.
	 *
	 * @param string $path
	 * @return bool
	 */
	public function unlink($path) {
		$storage = $this->getWrapperStorage();
		$ret = $storage->unlink($path);
		if (!$ret) {
			while ($storage instanceof Wrapper) {
				$storage = $storage->getWrapperStorage();
			}
			$ret = $storage->unlink($path);
		}

		return $ret;
	}
}
