<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Service\FileService;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * A file name search hit is checked as the folder list checks a file: a class the rules do not allow is refused, so its
 * name does not reach the AI, and the file is not opened, so a file shared without download permission is listed.
 * OWASP ASVS 5.0 V8.2.2 (data-specific access).
 */
final class FileListedTest extends TestCase {
	/** FileService needs only these to describe a file; the rest of its services are not used here. */
	private function service(ScopePolicy $scope): FileService {
		$file = $this->createMock(File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getId')->willReturn(42);
		$file->method('getName')->willReturn('plan.md');
		$file->method('getPath')->willReturn('/bob/files/plan.md');
		$file->method('getEtag')->willReturn('etag-1');
		$file->method('fopen')->willReturnCallback(static fn () => self::fail('A listed file is not opened.'));
		$home = $this->createMock(Folder::class);
		$home->method('getById')->willReturnCallback(static fn (int $id) => $id === 42 ? [$file] : []);
		$home->method('getRelativePath')->willReturn('/plan.md');
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($home);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('bob');
		$users = $this->createMock(IUserSession::class);
		$users->method('getUser')->willReturn($user);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.test/f/42');
		$service = (new \ReflectionClass(FileService::class))->newInstanceWithoutConstructor();
		foreach (['root' => $root, 'users' => $users, 'urls' => $urls, 'scope' => $scope] as $name => $value) {
			(new \ReflectionProperty(FileService::class, $name))->setValue($service, $value);
		}
		return $service;
	}

	/** @param list<array{string, bool}> $calls each check of the file: its purpose and whether it may open the file */
	private function scope(?array &$calls, bool $allowed = true): ScopePolicy {
		$calls = [];
		$scope = $this->createMock(ScopePolicy::class);
		$scope->method('describeNode')->willReturnCallback(function (Node $node, string $purpose = 'metadata', bool $probe = true) use (&$calls, $allowed) {
			$calls[] = [$purpose, $probe];
			if (!$allowed && $purpose === 'read') {
				throw new Problem('This source is not allowed for the configured agent processing policy.', 403);
			}
			return ['resourceId' => 'nextcloud:files:42', 'revision' => 'etag-1', 'sourceClass' => 'standard', 'audience' => 'private', 'scope' => ['kind' => 'user-files']];
		});
		return $scope;
	}

	public function testAHitIsCheckedAsAListedFileWithoutOpeningIt(): void {
		$hit = $this->service($this->scope($calls))->listed('nextcloud:files:42');
		self::assertSame('plan.md', $hit['name']);
		self::assertSame(['read', false], $calls[0]);
		self::assertNotContains(['read', true], $calls);
	}

	public function testAHitWhoseClassIsNotAllowedIsRefused(): void {
		try {
			$this->service($this->scope($calls, false))->listed('nextcloud:files:42');
			self::fail('A file whose class is not allowed is not listed.');
		} catch (Problem $e) {
			self::assertSame(403, $e->status);
		}
		self::assertSame([['read', false]], $calls);
	}

	public function testOnlyAFileReferenceIsAccepted(): void {
		$this->expectException(Problem::class);
		$this->service($this->scope($calls))->listed('/files/bob/plan.md');
	}
}
