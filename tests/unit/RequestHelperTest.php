<?php
/**
 * Copyright (c) 2018 Viktar Dubiniuk <dubiniuk@owncloud.com>
 * This file is licensed under the Affero General Public License version 3 or
 * later.
 * See the COPYING-README file.
 */

namespace OCA\Files_Antivirus\Tests\unit;

use OC\Files\Storage\Storage;
use OCA\DAV\Upload\FutureFile;
use OCA\Files_Antivirus\AppInfo\Application;
use OCA\Files_Antivirus\Dav\AntivirusPlugin;
use OCA\Files_Antivirus\RequestHelper;
use OCP\Files\IHomeStorage;
use OCP\ILogger;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\DAV\IFile;
use Sabre\DAV\INode;
use Sabre\DAV\Server;
use Sabre\DAV\Tree;

class RequestHelperTest extends TestBase {
	/**
	 * @var IRequest | MockObject
	 */
	private $request;

	/**
	 * @var Storage | MockObject
	 */
	private $storage;

	private bool $isHome = true;

	public function setUp(): void {
		parent::setUp();
		$this->request = $this->getMockBuilder(IRequest::class)
			->disableOriginalConstructor()
			->getMock();

		$this->storage = $this->getMockBuilder(Storage::class)
			->disableOriginalConstructor()
			->getMock();
		$this->storage
			->method('instanceOfStorage')
			->willReturnCallback(fn ($class) => $this->isHome && $class === IHomeStorage::class);
	}

	public function tearDown(): void {
		(new RequestHelper($this->request))->setAssembledSize(null);
		unset($_SERVER['HTTP_OC_CHUNKED']);
		parent::tearDown();
	}

	public function testPublicUploadSize(): void {
		$size = '100';
		$this->request
			->method('getMethod')
			->willReturn('PUT');

		$this->request
			->method('getHeader')
			->with('CONTENT_LENGTH')
			->willReturn($size);

		$this->request
			->method('getScriptName')
			->willReturn('/somepath/public.php');

		$requestHelper = new RequestHelper($this->request);

		$uploadSize = $requestHelper->getUploadSize(
			$this->storage,
			'/dummy'
		);
		$this->assertEquals($size, $uploadSize);
	}

	public function testChunkSkipped(): void {
		$this->request
			->method('getMethod')
			->willReturn('PUT');

		$this->request
			->method('getScriptName')
			->willReturn('/somepath/remote.php');

		$requestHelper = new RequestHelper($this->request);

		$uploadSize = $requestHelper->getUploadSize(
			$this->storage,
			'uploads/dummy'
		);
		$this->assertNull($uploadSize);
	}

	public function dataChunkAreas(): array {
		return [
			'uploads' => ['uploads/bericht.txt', false],
			'uploads, alte Teile' => ['uploads/bericht.txt', true],
			'cache, alte Teile' => ['cache/bericht.txt', true],
		];
	}

	/**
	 * Im eigenen Speicher der Konten liegen dort die Teile, auf externen
	 * Speichern sind es gewöhnliche Ordner: Dort wird geprüft.
	 *
	 * @dataProvider dataChunkAreas
	 */
	public function testChunkAreaExistsOnlyInTheHomeStorage(string $path, bool $isLegacyChunk): void {
		if ($isLegacyChunk) {
			$_SERVER['HTTP_OC_CHUNKED'] = '1';
		}
		$requestHelper = new RequestHelper($this->createRequest('PUT', '/remote.php', '', '12'));

		$this->assertNull($requestHelper->getUploadSize($this->storage, $path));
		$this->isHome = false;
		$this->assertSame(12, $requestHelper->getUploadSize($this->storage, $path));
	}

	public function dataStoragePaths(): array {
		return [
			'wie in der Anfrage' => ['files/Ordner/Übersicht.pdf'],
			'Zwischendatei' => ['files/Ordner/Übersicht.pdf.ocTransferId444531916.part'],
			'Zwischendatei mit part_file_in_storage => false' => ['files/0cc175b9c0f1b6a831c399e269772661.ocTransferId444531916.part'],
			'empfangene Freigabe' => ['files/Projekte/2026/Übersicht.pdf'],
			'externer Speicher' => ['Ordner/Übersicht.pdf'],
		];
	}

	/**
	 * Ein Mac schickt „Ü“ als „U“ mit Punkten, im Speicher steht es
	 * zusammengesetzt. Welchen Namen die Datei dort trägt, spielt keine Rolle.
	 *
	 * @dataProvider dataStoragePaths
	 */
	public function testAssembledUploadIsScannedUnderAnyName(string $storagePath): void {
		$node = $this->createMock(FutureFile::class);
		$node->method('getSize')->willReturn(1500);
		$this->createPlugin($node)->beforeMove('uploads/anon/1/.file', "files/anon/Ordner/U\u{308}bersicht.pdf");

		$requestHelper = new RequestHelper($this->createRequest('MOVE'));

		$this->assertSame(1500, $requestHelper->getUploadSize($this->storage, $storagePath));
	}

	public function testOrdinaryMoveIsNotAnUpload(): void {
		$this->createPlugin($this->createMock(IFile::class))->beforeMove('files/anon/a.txt', 'files/anon/b.txt');

		$requestHelper = new RequestHelper($this->createRequest('MOVE'));

		$this->assertNull($requestHelper->getUploadSize($this->storage, 'files/b.txt'));
	}

	public function dataRequests(): array {
		return [
			'Collabora speichert' => ['POST', '/apps/richdocuments/wopi/files/12_abc/contents', true],
			'Collabora speichert unter' => ['POST', '/apps/richdocuments/wopi/files/12_abc', true],
			'andere Collabora-App' => ['POST', '/apps/oco_office/wopi/files/12/contents', true],
			'kodierter Pfad' => ['POST', '/apps/richdocuments/%77opi/files/12_abc/contents', true],
			'Collabora liest' => ['GET', '/apps/richdocuments/wopi/files/12_abc/contents', false],
			'andere Anfrage der App' => ['POST', '/apps/richdocuments/ajax/documents/create', false],
			'Ordner mit diesem Namen' => ['POST', '/apps/files/ajax/apps/x/wopi/files/', false],
		];
	}

	/**
	 * @dataProvider dataRequests
	 */
	public function testDocumentSaveIsRecognised(string $method, string $pathInfo, bool $expected): void {
		$requestHelper = new RequestHelper($this->createRequest($method, '/index.php', $pathInfo, '7'));

		$this->assertSame($expected, $requestHelper->isDocumentSave());
		$this->assertSame($expected ? 7 : null, $requestHelper->getUploadSize($this->storage, 'files/bericht.odt'));
	}

	public function testUnreadablePathInfoIsNoDocumentSave(): void {
		$this->request->method('getMethod')->willReturn('POST');
		$this->request->method('getPathInfo')->willThrowException(new \Exception());

		$this->assertFalse((new RequestHelper($this->request))->isDocumentSave());
	}

	private function createRequest(string $method, string $script = '/remote.php', string $pathInfo = '', string $length = '0'): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getMethod')->willReturn($method);
		$request->method('getScriptName')->willReturn($script);
		$request->method('getPathInfo')->willReturn($pathInfo);
		$request->method('getHeader')->with('CONTENT_LENGTH')->willReturn($length);
		return $request;
	}

	private function createPlugin(INode $source): AntivirusPlugin {
		$tree = $this->createMock(Tree::class);
		$tree->method('getNodeForPath')->willReturn($source);
		$server = $this->createMock(Server::class);
		$server->tree = $tree;

		$plugin = new AntivirusPlugin(new Application(), $this->createMock(IUserSession::class), $this->createMock(ILogger::class));
		$plugin->initialize($server);
		return $plugin;
	}
}
