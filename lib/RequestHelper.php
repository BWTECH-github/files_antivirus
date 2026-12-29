<?php
/**
 * ownCloud - files_antivirus
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 *
 * @author Viktar Dubiniuk <dubiniuk@owncloud.com>
 *
 * @copyright Viktar Dubiniuk 2017-2018
 * @license AGPL-3.0
 */

namespace OCA\Files_Antivirus;

use OC\Files\Storage\Storage;
use OCP\Files\IHomeStorage;
use \OCP\IRequest;

/**
 * Used to detect the size of the uploaded file
 *
 * @package OCA\Files_Antivirus
 */
class RequestHelper {
	/**
	 * @var  IRequest
	 */
	private $request;

	/**
	 * Größe der Datei, die diese Anfrage aus hochgeladenen Teilen zusammensetzt.
	 * Bewusst ohne Pfad: Im Speicher heißt sie oft anders als in der Anfrage –
	 * Umlaute eines Macs kommen zerlegt an, empfangene Freigaben haben einen
	 * eigenen Pfad, und mit part_file_in_storage => false trägt die Zwischendatei
	 * einen Zufallsnamen. Statisch, weil DAV-Plugin und Speicherhülle eigene
	 * Objekte dieser Klasse haben können.
	 *
	 * @var int|float|null
	 */
	private static $assembledSize;

	/**
	 * RequestHelper constructor.
	 *
	 * @param IRequest $request
	 */
	public function __construct(IRequest $request) {
		$this->request = $request;
	}

	/**
	 * @param int|float|null $size
	 */
	public function setAssembledSize($size): void {
		self::$assembledSize = $size;
	}

	/**
	 * Speichert gerade Collabora ein Dokument? Es schickt den Inhalt mit POST an
	 * die WOPI-Schnittstelle der App (richdocuments, oco_office), und die schreibt
	 * ihn ohne Zwischendatei in die vorhandene Datei.
	 */
	public function isDocumentSave(): bool {
		if ($this->request->getMethod() !== 'POST') {
			return false;
		}
		try {
			$path = \rawurldecode($this->request->getPathInfo() ?: '');
		} catch (\Exception $e) {
			return false;
		}
		return \preg_match('|^/apps/[^/]+/wopi/files/|', $path) === 1;
	}

	/**
	 * Get current upload size
	 * returns null for chunks and when there is no upload
	 *
	 * @param Storage $storage
	 * @param string $path
	 *
	 * @return int|null
	 */
	public function getUploadSize(Storage $storage, $path) {
		$requestMethod = $this->request->getMethod();

		// Handle MOVE first
		// the size is remembered by the app dav plugin in this case
		if ($requestMethod === 'MOVE') {
			return self::$assembledSize > 0 ? self::$assembledSize : null;
		}

		if ($this->isDocumentSave()) {
			return (int)$this->request->getHeader('CONTENT_LENGTH');
		}

		// Are we uploading anything?
		if ($requestMethod !== 'PUT') {
			return null;
		}
		$isRemoteScript = $this->isScriptName('remote.php');
		$isPublicScript = $this->isScriptName('public.php');
		if (!$isRemoteScript && !$isPublicScript) {
			return null;
		}

		// v1 && v2 Chunks are not scanned
		// gilt auch für public.php: Public-Link-Web-Uploads nutzen dasselbe
		// Legacy-Chunking, gescannt wird erst die assemblierte Datei.
		// Die Ablage für Teile gibt es nur im eigenen Speicher der Konten. Auf
		// externen Speichern sind „uploads“ und „cache“ gewöhnliche Ordner.
		$isHome = $storage->instanceOfStorage(IHomeStorage::class);
		if ($isHome && \strpos($path, 'uploads/') === 0) {
			return null;
		}

		if (\OC_FileChunking::isWebdavChunk()) {
			if ($isHome && \strpos($path, 'cache/') === 0) {
				return null;
			}
			// Assembly beim finalen Legacy-Chunk: das av_max_file_size-Limit muss
			// gegen die Gesamtgröße geprüft werden, nicht gegen den letzten Chunk.
			// WICHTIG: dafür NICHT den client-kontrollierten OC-Total-Length-Header
			// verwenden — ein gelogener großer Wert würde den Scan überspringen
			// (av_max_file_size-Bypass). Stattdessen die servergezählte Summe der
			// tatsächlich gespeicherten Chunks.
			$totalLength = $this->getServerSideChunkTotal();
			if ($totalLength > 0) {
				return $totalLength;
			}
		}
		$uploadSize = (int)$this->request->getHeader('CONTENT_LENGTH');

		return $uploadSize;
	}

	/**
	 * Servergezählte Gesamtgröße des laufenden Legacy-Chunk-Transfers
	 * (Summe der bereits gespeicherten Chunks, beim Assembly = Gesamtdatei).
	 *
	 * @return int 0, wenn der Transfer nicht bestimmbar ist
	 */
	private function getServerSideChunkTotal() {
		try {
			$requestPath = \rawurldecode($this->request->getPathInfo() ?: '');
		} catch (\Exception $e) {
			$requestPath = '';
		}
		if ($requestPath === '') {
			return 0;
		}
		$info = \OC_FileChunking::decodeName(\basename($requestPath));
		if (empty($info['transferid']) || empty($info['chunkcount'])) {
			return 0;
		}
		$chunkHandler = new \OC_FileChunking($info);
		return (int)$chunkHandler->getCurrentSize();
	}

	/**
	 *
	 * @param string $string
	 *
	 * @return bool
	 */
	public function isScriptName($string) {
		$pattern = \sprintf('|/%s|', \preg_quote($string));
		return \preg_match($pattern, $this->request->getScriptName()) === 1;
	}
}
