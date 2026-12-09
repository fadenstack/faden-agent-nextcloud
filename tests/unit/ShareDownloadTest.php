<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCA\FadenstackAgent\Service\ShareDownload;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IAttributes;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;

/**
 * A file from a share with download turned off is metadata only: its contents never reach the agent.
 *
 * OWASP ASVS 5.0 V8.2.2 (data-specific access) and V8.3.3 (the agent acts with the permissions of the person it acts
 * for, here the share's download permission, not with what Nextcloud's PHP file API would open).
 */
final class ShareDownloadTest extends TestCase {
	private const HOME = '/bob/files';

	private function home(): IStorage {
		$storage = $this->createMock(IStorage::class);
		$storage->method('getId')->willReturn('home::bob');
		$storage->method('instanceOfStorage')->willReturn(false);
		return $storage;
	}

	/** @param bool|null|\Throwable $download the share's download attribute; null: no attributes at all */
	private function shared(string $id, bool|null|\Throwable $download, ?int &$reads = null): IStorage {
		$reads = 0;
		$storage = $this->createMock(ISharedStorage::class);
		$storage->method('getId')->willReturn($id);
		$storage->method('instanceOfStorage')->willReturnCallback(static fn (string $class) => $class === ISharedStorage::class);
		$share = $this->createMock(IShare::class);
		if ($download instanceof \Throwable) {
			$storage->method('getShare')->willThrowException($download);
		} else {
			$attributes = null;
			if ($download !== null) {
				$attributes = $this->createMock(IAttributes::class);
				$attributes->method('getAttribute')->willReturnCallback(static fn (string $scope, string $key) => $scope === 'permissions' && $key === 'download' ? $download : null);
			}
			$share->method('getAttributes')->willReturn($attributes);
			$storage->method('getShare')->willReturnCallback(function () use ($share, &$reads) {
				$reads++;
				return $share;
			});
		}
		return $storage;
	}

	/** A chain of nodes below the home folder: [path => storage], the last one is the node itself (a file). */
	private function chain(array $levels): File {
		$parent = $this->createMock(Folder::class);
		$parent->method('getPath')->willReturn(self::HOME);
		$parent->method('getStorage')->willReturn($this->home());
		$paths = array_keys($levels);
		foreach ($paths as $i => $path) {
			$node = $this->createMock($i === count($paths) - 1 ? File::class : Folder::class);
			$node->method('getPath')->willReturn($path);
			$node->method('getStorage')->willReturn($levels[$path]);
			$node->method('getParent')->willReturn($parent);
			$parent = $node;
		}
		return $parent;
	}

	public function testOwnFileAllowsContents(): void {
		self::assertTrue(ShareDownload::allowed($this->chain(['/bob/files/own' => $this->home(), '/bob/files/own/notes.md' => $this->home()]), self::HOME));
	}

	public function testUserOrGroupShareWithDownloadOffIsMetadataOnly(): void {
		self::assertFalse(ShareDownload::allowed($this->chain(['/bob/files/user-share.md' => $this->shared('shared::/user-share.md', false)]), self::HOME));
	}

	public function testShareWithDownloadOnOrWithoutAttributesAllowsContents(): void {
		self::assertTrue(ShareDownload::allowed($this->chain(['/bob/files/control.md' => $this->shared('shared::/control.md', true)]), self::HOME));
		self::assertTrue(ShareDownload::allowed($this->chain(['/bob/files/legacy.md' => $this->shared('shared::/legacy.md', null)]), self::HOME));
	}

	public function testFileDeepInsideAFolderShareWithDownloadOffIsMetadataOnly(): void {
		$mount = $this->shared('shared::/f', false, $reads);
		$file = $this->chain(['/bob/files/f' => $mount, '/bob/files/f/sub' => $mount, '/bob/files/f/sub/deep.md' => $mount]);
		self::assertFalse(ShareDownload::allowed($file, self::HOME));
		self::assertSame(1, $reads, 'One mount is asked once.');
	}

	public function testAFolderAboveThatCannotBeFoundCountsAsOff(): void {
		$file = $this->createMock(File::class);
		$file->method('getPath')->willReturn('/bob/files/gone/notes.md');
		$file->method('getStorage')->willReturn($this->home());
		$file->method('getParent')->willThrowException(new NotFoundException());
		self::assertFalse(ShareDownload::allowed($file, self::HOME));
	}

	public function testEveryShareAboveTheNodeCounts(): void {
		// A node on a storage of its own (another mount) below a folder share with download off.
		$file = $this->chain(['/bob/files/f' => $this->shared('shared::/f', false), '/bob/files/f/mounted.md' => $this->shared('shared::/f/mounted.md', true)]);
		self::assertFalse(ShareDownload::allowed($file, self::HOME));
	}

	public function testAShareThatCannotBeReadCountsAsDownloadOff(): void {
		self::assertFalse(ShareDownload::allowed($this->chain(['/bob/files/broken.md' => $this->shared('shared::/broken.md', new \RuntimeException('gone'))]), self::HOME));
	}

	private function scope(IStorage $storage, ?bool &$opened): array {
		$opened = false;
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default) => ['integration_enabled' => '1', 'server_url' => 'https://cloud.example.test', 'scope_policy' => ''][$key] ?? $default);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('bob');
		$users = $this->createMock(IUserSession::class);
		$users->method('getUser')->willReturn($user);
		$home = $this->createMock(Folder::class);
		$home->method('getPath')->willReturn(self::HOME);
		$home->method('getStorage')->willReturn($this->home());
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($home);
		$shares = $this->createMock(IManager::class);
		$shares->method('getAccessList')->willReturn(['users' => ['alice', 'bob']]);
		$file = $this->createMock(File::class);
		$file->method('getPath')->willReturn('/bob/files/user-share.md');
		$file->method('getStorage')->willReturn($storage);
		$file->method('getParent')->willReturn($home);
		$file->method('isReadable')->willReturn(true);
		$file->method('getId')->willReturn(42);
		$file->method('getEtag')->willReturn('etag');
		$file->method('fopen')->willReturnCallback(function () use (&$opened) {
			$opened = true;
			return fopen('php://memory', 'rb');
		});
		return [new ScopePolicy($config, $root, $users, $shares), $file];
	}

	public function testContentPurposesRefuseADownloadOffShareBeforeOpeningIt(): void {
		foreach (['read', 'history'] as $purpose) {
			[$scope, $file] = $this->scope($this->shared('shared::/user-share.md', false), $opened);
			try {
				$scope->describeNode($file, $purpose);
				self::fail("$purpose must refuse a file whose share has download turned off.");
			} catch (Problem $e) {
				self::assertSame(403, $e->status);
				self::assertSame(ShareDownload::MESSAGE, $e->getMessage());
			}
			self::assertFalse($opened, 'The contents are never opened.');
		}
	}

	public function testMetadataAndListingStayAvailable(): void {
		[$scope, $file] = $this->scope($this->shared('shared::/user-share.md', false), $opened);
		self::assertSame('nextcloud:files:42', $scope->describeNode($file, 'metadata')['resourceId']);
		self::assertSame('nextcloud:files:42', $scope->describeNode($file, 'read', false)['resourceId']);
		self::assertFalse($opened);
	}

	public function testDownloadAllowedSharesStillReadAndProbe(): void {
		[$scope, $file] = $this->scope($this->shared('shared::/control.md', true), $opened);
		self::assertSame('shared', $scope->describeNode($file, 'read')['audience']);
		self::assertTrue($opened, 'The native read probe still runs.');
	}
}
