<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

use OCA\FadenstackAgent\Service\FileService;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\SearchAccessService;
use OCP\App\IAppManager;
use OCP\Files\StorageNotAvailableException;
use OCP\FullTextSearch\IFullTextSearchManager;
use OCP\FullTextSearch\Model\IIndexDocument;
use OCP\FullTextSearch\Model\ISearchResult;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;

class SearchValidationTest extends TestCase {
	private function session(?string $uid): IUserSession {
		$user = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return $session;
	}
	private function indexed(IFullTextSearchManager $manager): IAppManager {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$manager->method('isAvailable')->willReturn(true);
		$manager->method('isProviderIndexed')->with('files')->willReturn(true);
		return $apps;
	}
	private function hit(string $id): IIndexDocument {
		$document = $this->createMock(IIndexDocument::class);
		$document->method('getId')->willReturn($id);
		return $document;
	}
	/** Content search over an index that returns these hits; file 3 is one the agent may not read now. */
	private function indexSearch(array $hits, int $limit, ?FileService $files = null): array {
		$manager = $this->createMock(IFullTextSearchManager::class);
		$apps = $this->indexed($manager);
		$group = $this->createMock(ISearchResult::class);
		$group->method('getDocuments')->willReturn($hits);
		$manager->method('search')->willReturn($hits ? [$group] : []);
		if ($files === null) {
			$files = $this->createMock(FileService::class);
			$files->method('resource')->willReturnCallback(static fn (string $id) => $id === 'nextcloud:files:3'
				? throw new Problem('Revoked', 404)
				: ['id' => (int)substr($id, 16), 'path' => '/file-' . substr($id, 16) . '.md', 'folder' => false]);
		}
		$files->method('indexedContentAllowed')->willReturn(true);
		return (new SearchAccessService($files, $apps, $manager, $this->session('alice')))->content('warranty', $limit);
	}
	public function testScopeRootCannotConsumeTheNativeOverflowSlot(): void {
		$files = $this->createMock(FileService::class);
		$files->method('searchScope')->willReturn(['href' => '/files/alice/Engineering', 'id' => 42]);
		$plan = (new SearchAccessService($files, $this->createMock(IAppManager::class), $this->createMock(IFullTextSearchManager::class), $this->session('alice')))->plan(['limit' => 1]);
		self::assertCount(1, $plan['queries']);
		$xml = new \DOMDocument();
		self::assertTrue($xml->loadXML($plan['queries'][0]));
		$xpath = new \DOMXPath($xml);
		$xpath->registerNamespace('d', 'DAV:');
		$xpath->registerNamespace('oc', 'http://owncloud.org/ns');
		self::assertSame('42', $xpath->evaluate('string(//d:where/d:and/d:not/d:eq[d:prop/oc:fileid]/d:literal)'));
		self::assertSame(0, $xpath->query('//d:lt[d:prop/oc:fileid] | //d:gt[d:prop/oc:fileid]')->length);
		self::assertSame('2', $xpath->evaluate('string(//d:limit/d:nresults)'));
		self::assertSame(1, $xpath->query('//d:not')->length);
	}
	public function testQueryEncodingAndRelevanceTiers(): void {
		$files = $this->createMock(FileService::class);
		$files->method('searchScope')->willReturn(['href' => '/files/alice/Engineering', 'id' => 42]);
		$plan = (new SearchAccessService($files, $this->createMock(IAppManager::class), $this->createMock(IFullTextSearchManager::class), $this->session('alice')))->plan(['query' => 'Überblick & <Plan>']);
		self::assertCount(3, $plan['queries']);
		self::assertStringContainsString('Überblick &amp; &lt;Plan&gt;', $plan['queries'][0]);
		self::assertStringContainsString('<d:nresults>21</d:nresults>', $plan['queries'][0]);
		self::assertStringNotContainsString('<d:not><d:eq><d:prop><d:displayname', implode('', $plan['queries']));
		self::assertStringContainsString('<d:not><d:eq><d:prop><oc:fileid', $plan['queries'][0]);
		self::assertStringContainsString('<d:descending/>', $plan['queries'][0]);
	}
	// A file name search gives the AI names only of files the agent may list (FileService::listed). OWASP ASVS 5.0 V8.2.2.
	public function testAListedSearchLeavesOutAHitTheAgentMayNotList(): void {
		$files = $this->createMock(FileService::class);
		$files->expects(self::never())->method('resource');
		$files->method('listed')->willReturnCallback(static fn (string $id) => $id === 'nextcloud:files:3'
			? throw new Problem('This source is not allowed for the configured agent processing policy.', 403)
			: ['id' => 2, 'name' => 'plan.md', 'path' => '/plan.md', 'folder' => false]);
		$result = (new SearchAccessService($files, $this->createMock(IAppManager::class), $this->createMock(IFullTextSearchManager::class), $this->session('alice')))
			->resolve(['nextcloud:files:2', 'nextcloud:files:3'], 'all', false, true);
		self::assertSame(['plan.md'], array_column($result, 'name'));
	}
	public function testWithoutListingAFileIsResolvedAsBefore(): void {
		$files = $this->createMock(FileService::class);
		$files->expects(self::never())->method('listed');
		$files->method('resource')->willReturn(['id' => 3, 'name' => 'other.md', 'path' => '/other.md', 'folder' => false]);
		$result = (new SearchAccessService($files, $this->createMock(IAppManager::class), $this->createMock(IFullTextSearchManager::class), $this->session('alice')))
			->resolve(['nextcloud:files:3']);
		self::assertSame(['other.md'], array_column($result, 'name'));
	}
	public function testInvalidScope(): void {
		$this->expectException(Problem::class);
		SearchAccessService::filters(['scope' => '/files/admin']);
	}
	public function testBounds(): void {
		$this->expectException(Problem::class);
		SearchAccessService::filters(['limit' => 51]);
	}
	public function testInvalidDate(): void {
		$this->expectException(Problem::class);
		SearchAccessService::filters(['modified_after' => '2026-02-30T00:00:00Z']);
	}
	public function testUnknownParameters(): void {
		$this->expectException(Problem::class);
		SearchAccessService::filters(['external_url' => 'https://evil.invalid']);
	}
	public function testMissingIndexDoesNotFallBackToFilenames(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(false);
		$manager = $this->createMock(IFullTextSearchManager::class);
		$manager->expects(self::never())->method('search');
		$result = (new SearchAccessService($this->createMock(FileService::class), $apps, $manager, $this->session('alice')))->content('GDPR');
		self::assertFalse($result['available']);
		self::assertSame([], $result['results']);
	}
	public function testIndexHitsAreGatedByCurrentAccess(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$manager = $this->createMock(IFullTextSearchManager::class);
		$manager->method('isAvailable')->willReturn(true);
		$manager->method('isProviderIndexed')->with('files')->willReturn(true);
		$files = $this->createMock(FileService::class);
		$files->method('indexedContentAllowed')->willReturn(true);
		$files->method('resource')->willReturnCallback(function ($id) {
			if ($id === 'nextcloud:files:3') {
				throw new Problem('Revoked', 404);
			}
			return ['id' => 2, 'path' => '/contract.md', 'folder' => false];
		});
		$files->expects(self::once())->method('assertContentAccess')->with('nextcloud:files:2');
		$allowed = $this->createMock(IIndexDocument::class);
		$allowed->method('getId')->willReturn('2');
		$revoked = $this->createMock(IIndexDocument::class);
		$revoked->method('getId')->willReturn('3');
		$group = $this->createMock(ISearchResult::class);
		$group->method('getDocuments')->willReturn([$allowed, $revoked]);
		$manager->expects(self::once())->method('search')->with(['providers' => ['files'], 'search' => 'warranty', 'size' => 20, 'page' => 1])->willReturn([$group]);
		$result = (new SearchAccessService($files, $apps, $manager, $this->session('alice')))->content('warranty');
		self::assertCount(1, $result['results']);
		self::assertSame('/contract.md', $result['results'][0]['file']['path']);
	}
	public function testRestrictedPolicyNeverQueriesTheBroadContentIndex(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$manager = $this->createMock(IFullTextSearchManager::class);
		$manager->method('isAvailable')->willReturn(true);
		$manager->method('isProviderIndexed')->willReturn(true);
		$manager->expects(self::never())->method('search');
		$files = $this->createMock(FileService::class);
		$files->method('indexedContentAllowed')->willReturn(false);
		$result = (new SearchAccessService($files, $apps, $manager, $this->session('alice')))->content('secret');
		self::assertFalse($result['available']);
		self::assertSame([], $result['results']);
	}
	// The full-text provider searches the index as the person named by the second argument.
	public function testTheIndexIsSearchedAsTheSignedInPerson(): void {
		$manager = $this->createMock(IFullTextSearchManager::class);
		$apps = $this->indexed($manager);
		$files = $this->createMock(FileService::class);
		$files->method('indexedContentAllowed')->willReturn(true);
		$manager->expects(self::once())->method('search')->with(['providers' => ['files'], 'search' => 'warranty', 'size' => 20, 'page' => 1], 'alice')->willReturn([]);
		$result = (new SearchAccessService($files, $apps, $manager, $this->session('alice')))->content('warranty');
		self::assertTrue($result['available']);
		self::assertSame([], $result['results']);
	}
	// Without a signed-in person, or with an empty user id, the index is not searched at all. OWASP ASVS 5.0 V8.2.1.
	public function testWithoutASignedInPersonTheIndexIsNotSearched(): void {
		foreach ([null, ''] as $uid) {
			$manager = $this->createMock(IFullTextSearchManager::class);
			$apps = $this->indexed($manager);
			$manager->expects(self::never())->method('search');
			$files = $this->createMock(FileService::class);
			$files->method('indexedContentAllowed')->willReturn(true);
			try {
				(new SearchAccessService($files, $apps, $manager, $this->session($uid)))->content('warranty');
				self::fail('content() searched without a signed-in person.');
			} catch (Problem $e) {
				self::assertSame(401, $e->status);
			}
		}
	}
	// The index can hold text the file no longer has: a hit gives the file, never text from the index.
	public function testAnIndexHitCarriesNoTextFromTheIndex(): void {
		$hit = $this->hit('2');
		$hit->method('getExcerpts')->willReturn([['excerpt' => '<b>Warranty</b>: 24 months.']]);
		$result = $this->indexSearch([$hit], 20);
		self::assertCount(1, $result['results']);
		self::assertNull($result['results'][0]['excerpt']);
		self::assertStringNotContainsString('Warranty', json_encode($result, JSON_THROW_ON_ERROR));
	}
	public function testTheIndexExplanationSaysItGivesFilesNotPassages(): void {
		$manager = $this->createMock(IFullTextSearchManager::class);
		$apps = $this->indexed($manager);
		$files = $this->createMock(FileService::class);
		$files->method('indexedContentAllowed')->willReturn(true);
		$status = (new SearchAccessService($files, $apps, $manager, $this->session('alice')))->capabilities();
		self::assertSame('Searches the native file index and returns files, not passages: read a file to see its text. The index can be older than the files, and metadata or comments may also match. Fewer files than the limit does not mean there are no more: a further page can hold some.', $status['explanation']);
	}
	// A hit that cannot be checked right now is left out; the other hits stay.
	public function testALockedHitOrAnUnavailableStorageLeavesTheOtherHits(): void {
		$files = $this->createMock(FileService::class);
		$files->method('resource')->willReturnCallback(static fn (string $id) => match ($id) {
			'nextcloud:files:4' => throw new LockedException('/alice/files/locked.md'),
			'nextcloud:files:5' => throw (new \ReflectionClass(StorageNotAvailableException::class))->newInstanceWithoutConstructor(),
			default => ['id' => (int)substr($id, 16), 'path' => '/file-' . substr($id, 16) . '.md', 'folder' => false],
		});
		$result = $this->indexSearch([$this->hit('4'), $this->hit('5'), $this->hit('2'), $this->hit('6')], 20, $files);
		self::assertSame(['/file-2.md', '/file-6.md'], array_map(static fn (array $r) => $r['file']['path'], $result['results']));
	}
	// A sign-in problem on a hit ends the search: it is not left out like a hit that cannot be checked right now.
	public function testASignInProblemOnAHitEndsTheSearch(): void {
		$files = $this->createMock(FileService::class);
		$files->method('resource')->willReturnCallback(static fn (string $id) => $id === 'nextcloud:files:7'
			? throw new Problem('Sign in to Nextcloud.', 401)
			: ['id' => (int)substr($id, 16), 'path' => '/file-' . substr($id, 16) . '.md', 'folder' => false]);
		try {
			$this->indexSearch([$this->hit('7'), $this->hit('2')], 20, $files);
			self::fail('content() went on after a sign-in problem.');
		} catch (Problem $e) {
			self::assertSame(401, $e->status);
		}
	}
	// A hidden hit does not show as a partial answer with an empty list.
	public function testLimitOneWithOneHiddenHitAnswersAsNoHit(): void {
		$none = $this->indexSearch([], 1);
		self::assertFalse($none['partial']);
		self::assertNull($none['next_page']);
		self::assertSame($none, $this->indexSearch([$this->hit('3')], 1));
	}
	public function testLimitOneWithOneVisibleHitIsPartialWithANextPage(): void {
		$result = $this->indexSearch([$this->hit('2')], 1);
		self::assertCount(1, $result['results']);
		self::assertTrue($result['partial']);
		self::assertSame(2, $result['next_page']);
	}
}
