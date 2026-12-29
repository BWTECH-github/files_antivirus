<?php
/**
 * Copyright (c) 2021 Viktar Dubiniuk <dubiniuk@owncloud.com>
 * This file is licensed under the Affero General Public License version 3 or
 * later.
 * See the COPYING-README file.
 */

namespace OCA\Files_Antivirus\Tests\unit;

use OC\Files\Storage\Storage;
use OC\Files\Storage\Temporary;
use OC\Files\Storage\Wrapper\Wrapper;
use OC\Files\Stream\Close;
use OC\User\LoginException;
use OCA\Files_Antivirus\AvirWrapper;
use OCA\Files_Antivirus\RequestHelper;
use OCA\Files_Antivirus\Scanner\InitException;
use OCA\Files_Antivirus\Tests\util\DummyClam;
use OCP\AppFramework\QueryException;
use OCP\Files\FileContentNotAllowedException;
use OCP\Files\ForbiddenException;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\ITempManager;
use org\bovigo\vfs\vfsStream;
use Test\Util\User\Dummy;

class AvirWrapperTest extends TestBase {
	public const UID = 'testo';
	public const PWD = 'test';

	/**
	 * @var Mock\ScannerFactory
	 */
	protected $scannerFactory;

	/**
	 * @var RequestHelper
	 */
	protected $requestHelper;

	/**
	 * @var string
	 */
	protected $skeletonDirectory;

	private ?ITempManager $tempManager = null;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		\OC_User::clearBackends();
		\OC_User::useBackend(new Dummy());
	}

	/**
	 * @throws LoginException
	 * @throws InitException
	 * @throws QueryException
	 * @throws \Exception
	 */
	public function setUp(): void {
		parent::setUp();
		$this->skeletonDirectory = \OC::$server->getConfig()->getSystemValue(
			'skeletondirectory',
			null
		);
		\OC::$server->getConfig()->setSystemValue(
			'skeletondirectory',
			''
		);
		if (!\OC::$server->getUserManager()->get(self::UID)) {
			\OC::$server->getUserManager()->createUser(self::UID, self::PWD);
		}

		$this->scannerFactory = new Mock\ScannerFactory(
			new Mock\Config(
				$this->container->query('CoreConfig'),
				$this->container->query('ServerContainer')->getLicenseManager(),
				$this->container->query('ServerContainer')->getLogger()
			),
			$this->container->query('Logger'),
			$this->container->query(IL10N::class)
		);

		$this->requestHelper = $this->getMockBuilder(RequestHelper::class)
			->disableOriginalConstructor()
			->getMock();

		$this->requestHelper
			->method('getUploadSize')
			->willReturn(1);

		\OC::$server->getUserSession()->login(self::UID, self::PWD);
		\OC::$server->getSession()->set('user_id', self::UID);
		\OC::$server->getUserFolder(self::UID);
	}

	/**
	 * @throws ForbiddenException
	 * @throws QueryException
	 */
	public function testInfectedWrite(): void {
		$this->expectException(FileContentNotAllowedException::class);

		$wrapper = $this->getWrapper();
		$fd = $wrapper->fopen('killing bee', 'w+');
		@\fwrite($fd, 'it ' . DummyClam::TEST_SIGNATURE);
		@\fclose($fd);
	}

	/**
	 * @throws ForbiddenException
	 * @throws QueryException
	 */
	public function testBigInfectedWrite(): void {
		$this->expectException(FileContentNotAllowedException::class);

		$wrapper = $this->getWrapper();
		$fd = $wrapper->fopen('killing whale', 'w+');
		@\fwrite($fd, \str_repeat('0', DummyClam::TEST_STREAM_SIZE-2) . DummyClam::TEST_SIGNATURE);
		@\fwrite($fd, DummyClam::TEST_SIGNATURE);
		@\fclose($fd);
	}

	/**
	 * @throws QueryException
	 */
	public function testInfectedFilePutContents(): void {
		$this->expectException(ForbiddenException::class);

		$wrapper = $this->getWrapper();
		$wrapper->file_put_contents('test_put_infected', 'it ' . DummyClam::TEST_SIGNATURE);
	}

	/**
	 * @throws ForbiddenException
	 * @throws QueryException
	 */
	public function testHealthFilePutContents(): void {
		$wrapper = $this->getWrapper();
		$result = $wrapper->file_put_contents('test_put_healthly', 'it works!');
		self::assertNotFalse($result);
	}

	/**
	 * Scanner fällt mittendrin aus (Status bleibt ungeprüft): Upload abweisen,
	 * nicht ungeprüft durchlassen.
	 */
	public function testUncheckedWriteIsRefused(): void {
		$this->expectException(FileContentNotAllowedException::class);

		$wrapper = $this->getWrapperWithScanner($this->uncheckedScanner());
		$fd = $wrapper->fopen('unchecked stream', 'w+');
		@\fwrite($fd, 'harmless data');
		@\fclose($fd);
	}

	public function testUncheckedFilePutContentsIsRefused(): void {
		$this->expectException(ForbiddenException::class);

		$wrapper = $this->getWrapperWithScanner($this->uncheckedScanner());
		$wrapper->file_put_contents('unchecked put', 'harmless data');
	}

	/**
	 * Unerwarteter Fehler beim Aufsetzen des Scans: früher kam der ungeprüfte
	 * Datenstrom zurück, jetzt eine Ablehnung.
	 */
	public function testScannerSetupFailureIsRefused(): void {
		$this->expectException(ForbiddenException::class);

		$scanner = $this->createMock(\OCA\Files_Antivirus\Scanner\IScanner::class);
		$scanner->method('initScanner')->willThrowException(new \RuntimeException('boom'));
		$wrapper = $this->getWrapperWithScanner($scanner);
		$wrapper->fopen('setup failure', 'w+');
	}

	/**
	 * Verkleinertes Abbild eines sehr großen Uploads (etwa 44 GB) bei
	 * av_max_file_size = -1: viele Abschnitte, jeder sauber - die Datei muss
	 * angenommen werden. fail-closed darf große Dateien nicht pauschal abweisen.
	 */
	public function testBigCleanWriteOverManySegmentsIsAccepted(): void {
		$size = 5 * DummyClam::TEST_STREAM_SIZE;
		$wrapper = $this->getWrapper();
		$fd = $wrapper->fopen('big clean', 'w+');
		$block = \str_repeat('0', 8192);
		for ($written = 0; $written < $size; $written += \strlen($block)) {
			\fwrite($fd, $block);
		}
		\fclose($fd);

		self::assertSame($size, $wrapper->filesize('big clean'));
	}

	/**
	 * av_stream_max_length größer als das Stromlimit des Dienstes (bei clamd
	 * StreamMaxLength): der Dienst bricht jeden Abschnitt ab, Teile der Datei
	 * bekommen nie ein Urteil. Bis 1.3.5 wurde die Datei trotzdem angenommen.
	 */
	public function testStreamLongerThanDaemonLimitIsRefused(): void {
		$this->expectException(FileContentNotAllowedException::class);

		$config = new class(
			$this->container->query('CoreConfig'),
			$this->container->query('ServerContainer')->getLicenseManager(),
			$this->container->query('ServerContainer')->getLogger()
		) extends Mock\Config {
			public function getAppValue($key) {
				if ($key === 'av_stream_max_length') {
					return 4 * DummyClam::TEST_STREAM_SIZE;
				}
				return parent::getAppValue($key);
			}
		};
		$scanner = new \OCA\Files_Antivirus\Scanner\Daemon(
			$config,
			$this->container->query('Logger'),
			$this->l10n
		);
		$wrapper = $this->getWrapperWithScanner($scanner);
		$fd = $wrapper->fopen('longer than daemon limit', 'w+');
		$block = \str_repeat('0', 8192);
		for ($written = 0; $written < 2 * DummyClam::TEST_STREAM_SIZE; $written += \strlen($block)) {
			@\fwrite($fd, $block);
		}
		@\fclose($fd);
	}

	/**
	 * S3, Google Drive und Freigaben anderer Server ersetzen die Datei erst beim
	 * Schließen. Ein abgelehnter Upload darf die vorhandene Datei nicht löschen.
	 */
	public function dataVerdicts(): array {
		return [
			'infected' => [\OCA\Files_Antivirus\Status::SCANRESULT_INFECTED],
			'not checked' => [\OCA\Files_Antivirus\Status::SCANRESULT_UNCHECKED],
		];
	}

	/**
	 * @dataProvider dataVerdicts
	 */
	public function testRefusedUploadKeepsTheExistingFileWithoutPartFile(int $verdict): void {
		$storage = $this->storageWithoutPartFiles();
		$storage->content['bericht.txt'] = 'bisherige Fassung';
		$wrapper = $this->getWrapperWithScanner($this->scannerWithVerdict($verdict), $storage);

		$fd = $wrapper->fopen('bericht.txt', 'w');
		\fwrite($fd, 'neue Fassung');
		try {
			\fclose($fd);
			self::fail('Upload wurde angenommen');
		} catch (FileContentNotAllowedException $e) {
			self::assertSame($verdict === \OCA\Files_Antivirus\Status::SCANRESULT_UNCHECKED, $e->getRetry());
		}

		self::assertSame(['bericht.txt' => 'bisherige Fassung'], $storage->content);
	}

	public function testCleanUploadReplacesTheFileWithoutPartFile(): void {
		$storage = $this->storageWithoutPartFiles();
		$storage->content['bericht.txt'] = 'bisherige Fassung';
		$scanner = $this->scannerWithVerdict(\OCA\Files_Antivirus\Status::SCANRESULT_CLEAN);
		$scanner->expects(self::once())->method('onAsyncData')->with('neue Fassung');

		$fd = $this->getWrapperWithScanner($scanner, $storage)->fopen('bericht.txt', 'w');
		\fwrite($fd, 'neue Fassung');
		\fclose($fd);

		self::assertSame(['bericht.txt' => 'neue Fassung'], $storage->content);
	}

	public function dataScannerErrors(): array {
		return [
			'not reachable' => [new InitException('clamd antwortet nicht')],
			'any other error' => [new \RuntimeException('boom')],
		];
	}

	/**
	 * @dataProvider dataScannerErrors
	 */
	public function testScannerThatCannotStartKeepsTheExistingFile(\Exception $error): void {
		$storage = $this->storageWithoutPartFiles();
		$storage->content['bericht.txt'] = 'bisherige Fassung';
		$scanner = $this->createMock(\OCA\Files_Antivirus\Scanner\IScanner::class);
		$scanner->method('initScanner')->willThrowException($error);

		try {
			$this->getWrapperWithScanner($scanner, $storage)->fopen('bericht.txt', 'w');
			self::fail('Upload wurde angenommen');
		} catch (ForbiddenException $e) {
			self::assertTrue($e->getRetry());
		}

		self::assertSame(['bericht.txt' => 'bisherige Fassung'], $storage->content);
	}

	public function dataPartFiles(): array {
		return [
			'without part file' => [false],
			'with part file' => [true],
		];
	}

	/**
	 * Bricht der Upload ab, verwirft der Kern den Strom. Dann soll auch niemand
	 * mehr auf den Scanner warten oder einen Teil der Datei als Fund melden.
	 *
	 * @dataProvider dataPartFiles
	 */
	public function testAbortedUploadIsNotScannedToTheEnd(bool $partFiles): void {
		$storage = $partFiles ? new Temporary([]) : $this->storageWithoutPartFiles();
		$scanner = $this->createMock(\OCA\Files_Antivirus\Scanner\IScanner::class);
		$scanner->expects(self::never())->method('completeAsyncScan');
		$scanner->expects(self::once())->method('shutdownScanner');

		$fd = $this->getWrapperWithScanner($scanner, $storage)->fopen('bericht.txt', 'w');
		\fwrite($fd, 'nur der Anf');
		Close::discard($fd);

		self::assertFalse(\is_resource($fd));
		self::assertSame([], $partFiles ? [] : $storage->content);
	}

	public function testScannerIsShutDownIfTheFileCannotBeOpened(): void {
		$scanner = $this->createMock(\OCA\Files_Antivirus\Scanner\IScanner::class);
		$scanner->expects(self::exactly(2))->method('shutdownScanner');
		$storage = $this->createMock(Storage::class);
		$storage->method('fopen')->willReturnOnConsecutiveCalls(
			false,
			self::throwException(new \OCP\Files\StorageNotAvailableException())
		);
		$wrapper = $this->getWrapperWithScanner($scanner, $storage);

		self::assertFalse($wrapper->fopen('bericht.txt', 'w'));
		$this->expectException(\OCP\Files\StorageNotAvailableException::class);
		$wrapper->fopen('bericht.txt', 'w');
	}

	/**
	 * Collabora speichert mit POST und schreibt ohne Zwischendatei in das
	 * vorhandene Dokument. Nach einem Fund muss es noch da sein.
	 *
	 * @dataProvider dataVerdicts
	 */
	public function testRefusedDocumentSaveKeepsTheDocument(int $verdict): void {
		$this->requestHelper->method('isDocumentSave')->willReturn(true);
		$storage = new Temporary([]);
		$storage->file_put_contents('bericht.odt', 'bisherige Fassung');
		$scanner = $this->scannerWithVerdict($verdict);
		$scanner->expects(self::once())->method('onAsyncData')->with('neue Fassung');

		$fd = $this->getWrapperWithScanner($scanner, $storage)->fopen('bericht.odt', 'w');
		\fwrite($fd, 'neue Fassung');
		try {
			\fclose($fd);
			self::fail('Dokument wurde angenommen');
		} catch (NotPermittedException $e) {
			self::assertSame('bisherige Fassung', $storage->file_get_contents('bericht.odt'));
		}
	}

	/**
	 * Mit ForbiddenException antwortet der Kern 403, und Collabora beendet die Sitzung.
	 *
	 * @dataProvider dataScannerErrors
	 */
	public function testDocumentStaysOpenIfTheScannerCannotStart(\Exception $error): void {
		$this->requestHelper->method('isDocumentSave')->willReturn(true);
		$storage = new Temporary([]);
		$storage->file_put_contents('bericht.odt', 'bisherige Fassung');
		$scanner = $this->createMock(\OCA\Files_Antivirus\Scanner\IScanner::class);
		$scanner->method('initScanner')->willThrowException($error);

		try {
			$this->getWrapperWithScanner($scanner, $storage)->fopen('bericht.odt', 'w');
			self::fail('Dokument wurde angenommen');
		} catch (NotPermittedException $e) {
			self::assertSame('bisherige Fassung', $storage->file_get_contents('bericht.odt'));
		}
	}

	/**
	 * @dataProvider dataPartFiles
	 */
	public function testCleanDocumentIsSaved(bool $partFiles): void {
		$this->requestHelper->method('isDocumentSave')->willReturn(true);
		$storage = $partFiles ? new Temporary([]) : $this->storageWithoutPartFiles();
		$content = \str_repeat('0123456789', 2000);

		$fd = $this->getWrapperWithScanner($this->scannerWithVerdict(\OCA\Files_Antivirus\Status::SCANRESULT_CLEAN), $storage)
			->fopen('bericht.odt', 'wb');
		foreach (\str_split($content, 8192) as $chunk) {
			self::assertSame(\strlen($chunk), \fwrite($fd, $chunk));
		}
		\fclose($fd);

		self::assertSame($content, $partFiles ? $storage->file_get_contents('bericht.odt') : $storage->content['bericht.odt']);
	}

	public function testDiscardedDocumentSaveKeepsTheDocument(): void {
		$this->requestHelper->method('isDocumentSave')->willReturn(true);
		$storage = new Temporary([]);
		$storage->file_put_contents('bericht.odt', 'bisherige Fassung');
		$scanner = $this->createMock(\OCA\Files_Antivirus\Scanner\IScanner::class);
		$scanner->expects(self::never())->method('completeAsyncScan');
		$scanner->expects(self::once())->method('shutdownScanner');

		$fd = $this->getWrapperWithScanner($scanner, $storage)->fopen('bericht.odt', 'w');
		\fwrite($fd, 'nur der Anf');
		Close::discard($fd);

		self::assertSame('bisherige Fassung', $storage->file_get_contents('bericht.odt'));
	}

	/**
	 * Zwischenspeicher voll: Der halbe Inhalt wäre sauber, ersetzt aber kein Dokument.
	 */
	public function testDocumentStaysIfThereIsNoSpaceToCheckTheNewContent(): void {
		$this->requestHelper->method('isDocumentSave')->willReturn(true);
		vfsStream::setup('tmp');
		vfsStream::setQuota(5);
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->tempManager->method('getTemporaryFile')->willReturn(vfsStream::url('tmp/buffer'));
		$storage = new Temporary([]);
		$storage->file_put_contents('bericht.odt', 'bisherige Fassung');

		$fd = $this->getWrapperWithScanner($this->scannerWithVerdict(\OCA\Files_Antivirus\Status::SCANRESULT_CLEAN), $storage)
			->fopen('bericht.odt', 'w');
		@\fwrite($fd, 'neue Fassung');
		try {
			\fclose($fd);
			self::fail('Speichern wurde bestätigt');
		} catch (NotPermittedException $e) {
			self::assertSame('bisherige Fassung', $storage->file_get_contents('bericht.odt'));
		} finally {
			vfsStream::setQuota(-1);
		}
	}

	/**
	 * Voller oder unerreichbarer Speicher: Wer schreibt, muss es erfahren.
	 */
	public function dataFailingTargets(): array {
		return [
			'voll' => ['/dev/full'],
			'nicht zu öffnen' => [null],
		];
	}

	/**
	 * @dataProvider dataFailingTargets
	 */
	public function testDocumentThatCannotBeStoredIsNotConfirmed(?string $target): void {
		$this->requestHelper->method('isDocumentSave')->willReturn(true);
		$storage = $this->createMock(Storage::class);
		$storage->method('usePartFile')->willReturn(true);
		$storage->expects(self::once())->method('fopen')->with('bericht.odt', 'w')
			->willReturn($target === null ? false : \fopen($target, 'w'));

		$fd = $this->getWrapperWithScanner($this->scannerWithVerdict(\OCA\Files_Antivirus\Status::SCANRESULT_CLEAN), $storage)
			->fopen('bericht.odt', 'w');
		\fwrite($fd, 'neue Fassung');

		$this->expectException(NotPermittedException::class);
		@\fclose($fd);
	}

	/**
	 * Nur vollständiges Ersetzen lässt sich zurückhalten.
	 */
	public function testOtherModesReachTheStorageDirectly(): void {
		$this->requestHelper->method('isDocumentSave')->willReturn(true);
		$storage = new Temporary([]);
		$storage->file_put_contents('bericht.odt', 'bisher');

		$fd = $this->getWrapperWithScanner($this->scannerWithVerdict(\OCA\Files_Antivirus\Status::SCANRESULT_CLEAN), $storage)
			->fopen('bericht.odt', 'a');
		\fwrite($fd, ' und mehr');
		\fclose($fd);

		self::assertSame('bisher und mehr', $storage->file_get_contents('bericht.odt'));
	}

	private function storageWithoutPartFiles(): Temporary {
		return new class([]) extends Temporary {
			/** @var array<string, string> */
			public array $content = [];

			public function usePartFile() {
				return false;
			}

			public function fopen($path, $mode) {
				$tmpFile = \OC::$server->getTempManager()->getTemporaryFile();
				Close::registerCallback($tmpFile, function ($tmpFile) use ($path) {
					$this->content[$path] = \file_get_contents($tmpFile);
				});
				return \fopen('close://' . $tmpFile, $mode);
			}

			public function unlink($path) {
				unset($this->content[$path]);
				return true;
			}
		};
	}

	private function scannerWithVerdict(int $verdict): \OCA\Files_Antivirus\Scanner\IScanner {
		$status = \OCA\Files_Antivirus\Status::create($verdict, 'Test');
		$scanner = $this->createMock(\OCA\Files_Antivirus\Scanner\IScanner::class);
		$scanner->method('completeAsyncScan')->willReturn($status);
		return $scanner;
	}

	private function uncheckedScanner(): \OCA\Files_Antivirus\Scanner\IScanner {
		// Status ist final; ein frischer Status steht auf SCANRESULT_UNCHECKED -
		// genau das, was ein abgebrochener Scan zurückgibt.
		$status = new \OCA\Files_Antivirus\Status();
		self::assertSame(\OCA\Files_Antivirus\Status::SCANRESULT_UNCHECKED, $status->getNumericStatus());
		$scanner = $this->createMock(\OCA\Files_Antivirus\Scanner\IScanner::class);
		$scanner->method('completeAsyncScan')->willReturn($status);
		return $scanner;
	}

	private function getWrapperWithScanner($scanner, ?Storage $storage = null): AvirWrapper {
		$factory = $this->getMockBuilder(\OCA\Files_Antivirus\ScannerFactory::class)
			->disableOriginalConstructor()
			->getMock();
		$factory->method('getScanner')->willReturn($scanner);
		return new AvirWrapper([
			'storage' => $storage ?? new Temporary([]),
			'appConfig' => $this->config,
			'scannerFactory' => $factory,
			'l10n' => $this->l10n,
			'logger' => $this->container->query('Logger'),
			'requestHelper' => $this->requestHelper,
			'tempManager' => $this->tempManager ?? \OC::$server->getTempManager(),
		]);
	}

	/**
	 * @throws QueryException
	 */
	private function getWrapper(): AvirWrapper {
		$storage = new Temporary([]);
		return new AvirWrapper([
			'storage' => $storage,
			'appConfig' => $this->config,
			'scannerFactory' => $this->scannerFactory,
			'l10n' => $this->l10n,
			'logger' => $this->container->query('Logger'),
			'requestHelper' => $this->requestHelper,
			'tempManager' => $this->tempManager ?? \OC::$server->getTempManager(),
		]);
	}

	public static function tearDownAfterClass(): void {
		parent::tearDownAfterClass();
		\OC::$server->getUserManager()->get(self::UID)->delete();
		\OC_User::clearBackends();
	}

	public function testUnlink(): void {
		$storage = $this->createMock(Storage::class);
		$storage->expects(self::once())
			->method('unlink')
			->willReturn(true);
		$wrapper = $this->createMock(Wrapper::class);
		$wrapper->method('unlink')->willReturn(false);
		$wrapper->method('getWrapperStorage')->willReturn($storage);
		$avirWrapper = $this->getMockBuilder(AvirWrapper::class)
			->disableOriginalConstructor()
			->setMethods(['getWrapperStorage'])
		->getMock();
		$avirWrapper->method('getWrapperStorage')
			->willReturn($wrapper);

		$result = $avirWrapper->unlink('/some/infected/path');
		self::assertTrue($result);
	}

	protected function tearDown(): void {
		parent::tearDown();
		if ($this->skeletonDirectory !== null) {
			\OC::$server->getConfig()->setSystemValue(
				'skeletondirectory',
				$this->skeletonDirectory
			);
		}
	}
}
