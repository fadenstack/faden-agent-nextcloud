<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IManager;
use PHPUnit\Framework\TestCase;

/**
 * A file the person deleted is gone for everyone while it lies in their trash. The panel then leaves its earlier text out
 * and the chat goes on. Any other missing file is refused as before: the server cannot tell a deleted file from lost
 * access there, and it does not say whether a file of someone else exists.
 *
 * OWASP ASVS 5.0 V8.2.2 (data-specific access): only the person's own trash is looked at.
 */
final class DeletedSourceTest extends TestCase {
	/** @param array<int, list<File>> $home @param array<int, list<File>>|null $trash null: there is no trash folder */
	private function scope(array $home, ?array $trash, ?string &$asked = null): ScopePolicy {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default) => ['integration_enabled' => '1', 'server_url' => 'https://cloud.example.test', 'scope_policy' => ''][$key] ?? $default);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('bob');
		$users = $this->createMock(IUserSession::class);
		$users->method('getUser')->willReturn($user);
		$folder = $this->createMock(Folder::class);
		$folder->method('getPath')->willReturn('/bob/files');
		$folder->method('getById')->willReturnCallback(static fn (int $id) => $home[$id] ?? []);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($folder);
		$root->method('get')->willReturnCallback(function (string $path) use ($trash, &$asked) {
			$asked = $path;
			if ($trash === null) {
				throw new NotFoundException();
			}
			$bin = $this->createMock(Folder::class);
			$bin->method('getById')->willReturnCallback(static fn (int $id) => $trash[$id] ?? []);
			return $bin;
		});
		return new ScopePolicy($config, $root, $users, $this->createMock(IManager::class));
	}

	private function refusal(ScopePolicy $scope, string $purpose = 'metadata'): array {
		try {
			$scope->resolve('nextcloud:files:42', $purpose);
		} catch (Problem $e) {
			return [$e->status, $e->getMessage()];
		}
		self::fail('A missing file must not resolve.');
	}

	public function testAFileInThePersonsOwnTrashIsReportedAsDeleted(): void {
		foreach (['metadata', 'read', 'shares'] as $purpose) {
			$scope = $this->scope([], [42 => [$this->createMock(File::class)]], $asked);
			self::assertSame([410, 'The file was deleted.'], $this->refusal($scope, $purpose));
			self::assertSame('/bob/files_trashbin/files', $asked, 'Only the person\'s own trash is looked at.');
		}
	}

	public function testAMissingFileThatIsNotInTheTrashIsRefusedAsBefore(): void {
		self::assertSame([404, 'The source is unavailable in the configured agent scope.'], $this->refusal($this->scope([], [7 => [$this->createMock(File::class)]])));
	}

	public function testWithoutATrashAMissingFileIsRefusedAsBefore(): void {
		self::assertSame([404, 'The source is unavailable in the configured agent scope.'], $this->refusal($this->scope([], null)));
	}
}
