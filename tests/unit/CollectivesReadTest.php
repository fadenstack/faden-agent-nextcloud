<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\ContentAuthority;
use OCA\FadenstackAgent\Providers\ContentPlan;
use OCA\FadenstackAgent\Providers\ContentProvider;
use OCA\FadenstackAgent\Providers\NativeApiBridge;
use OCA\FadenstackAgent\Providers\NativeList;
use OCA\FadenstackAgent\Providers\ProviderPolicy;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\IStorage;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading Collectives: the person's collectives, a collective's page titles, and a page's text in parts through the file
 * with the same ID, with the class and the download check of Files. Only named fields leave the server: never user IDs,
 * paths, file names or share tokens. Input: the answers recorded from each tested Collectives version.
 */
final class CollectivesReadTest extends TestCase {
	private const HOME = '/alice/files';
	private const BASE = '/ocs/v2.php/apps/collectives/api/v1.0/collectives';

	/** @var list<string> the paths the app was asked for */
	private array $asked = [];
	/** @var array<int, File|Folder> the files by ID */
	private array $files = [];
	private array $classRules = [];
	/** @var list<int> the IDs looked up, in order */
	private array $lookedUp = [];
	private ?ContentAuthority $authority = null;
	private ?Configuration $configuration = null;

	public static function versions(): array {
		return ['4.7.1' => ['4.7.1'], '4.9.0' => ['4.9.0']];
	}

	private static function recorded(string $version, string $name): array {
		$path = __DIR__ . '/../fixtures/native-apps/collectives/' . $version . '/' . $name . '.json';
		return json_decode((string)file_get_contents($path), true, 64, JSON_THROW_ON_ERROR)['body'];
	}

	/** The recorded pages, or `$count` pages of the same shape, the newest with the highest ID. */
	private static function pages(string $version, ?int $count = null, ?callable $title = null): array {
		$body = self::recorded($version, 'pages');
		if ($count !== null) {
			$shape = $body['ocs']['data']['pages'][1];
			$body['ocs']['data']['pages'] = array_map(static fn (int $i): array => ['id' => 1000 + $i, 'title' => $title ? $title($i) : 'Page ' . $i,
				'timestamp' => 1797800000 + $i, 'parentId' => 0] + $shape, range(1, $count));
		}
		return $body;
	}

	private function file(int $id, string $text, string $folder = 'Handbook'): File {
		$storage = $this->createMock(IStorage::class);
		$storage->method('getId')->willReturn('home::alice');
		$storage->method('instanceOfStorage')->willReturn(false);
		$parent = $this->createMock(Folder::class);
		$parent->method('getPath')->willReturn(self::HOME);
		$parent->method('getStorage')->willReturn($storage);
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getPath')->willReturn(self::HOME . '/Collectives/' . $folder . '/Page ' . $id . '.md');
		$file->method('getStorage')->willReturn($storage);
		$file->method('getParent')->willReturn($parent);
		$file->method('isReadable')->willReturn(true);
		$file->method('getSize')->willReturn(strlen($text));
		$file->method('getContent')->willReturn($text);
		$file->method('getEtag')->willReturn('etag-' . $id);
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('alice');
		$file->method('getOwner')->willReturn($owner);
		return $file;
	}

	/** Collectives as `$actor` sees it; `$pages`: the answer for collective 1's pages. */
	private function plan(string $version, array $collections = ['personal'], string $actor = 'alice', ?array $pages = null): ContentPlan {
		$scope = ['revision' => 'collectives-read', 'sources' => [['kind' => 'user-files']], 'destinations' => [],
			'tools' => ScopePolicy::CONTENT_TOOLS, 'sourceClasses' => ['standard'], 'downstreamPolicy' => 'unverified',
			'destinationAudiences' => [], 'movements' => [], 'classificationDefault' => 'standard', 'classificationRules' => $this->classRules];
		$policy = ['version' => 1, 'collectives' => ['enabled' => true, 'writesEnabled' => false, 'collections' => $collections, 'sourceClass' => 'standard']];
		$settings = ['integration_enabled' => '1', 'development' => '1', 'provider_reads_enabled' => '1', 'server_url' => 'https://cloud.test', 'agent' => 'test',
			'provider_policy' => json_encode($policy), 'scope_policy' => json_encode($scope)];
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default = '') => $settings[$key] ?? $default);
		$config->method('getSystemValueString')->willReturnCallback(static fn ($key, $default = '') => $key === 'overwrite.cli.url' ? 'https://cloud.test' : $default);
		$config->method('getSystemValueBool')->willReturnCallback(static fn ($key, $default = false) => $default);
		$config->method('getSystemValue')->willReturnCallback(static fn ($key, $default = '') => $default);
		$users = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($actor);
		$users->method('getUser')->willReturn($user);
		$session = $this->createMock(ISession::class);
		$session->method('getId')->willReturn('current-native-session');
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn ($key) => $key === 'Cookie' ? 'session=synthetic-only' : 'synthetic-csrf');
		$clients = $this->createMock(IClientService::class);
		$client = $this->createMock(IClient::class);
		$clients->method('newClient')->willReturn($client);
		$answers = [self::BASE => self::recorded($version, $actor === 'alice' ? 'list' : 'list-bob'), self::BASE . '/1/pages' => $pages ?? self::pages($version)];
		$client->method('request')->willReturnCallback(function ($method, $url) use ($answers) {
			$path = substr($url, strlen('https://cloud.test'));
			$this->asked[] = $path;
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn(isset($answers[$path]) ? 200 : 404);
			$response->method('getBody')->willReturn(json_encode($answers[$path] ?? ['ocs' => ['meta' => ['status' => 'failure', 'statuscode' => 404, 'message' => 'Not found'], 'data' => []]]));
			$response->method('getHeader')->willReturn('');
			return $response;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$apps->method('getAppVersion')->willReturnCallback(static fn ($app) => $app === 'collectives' ? $version : '');
		$home = $this->createMock(Folder::class);
		$home->method('getPath')->willReturn(self::HOME);
		$home->method('isReadable')->willReturn(true);
		$home->method('getById')->willReturnCallback(function (int $id) {
			$this->lookedUp[] = $id;
			return isset($this->files[$id]) ? (is_array($this->files[$id]) ? $this->files[$id] : [$this->files[$id]]) : [];
		});
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($home);
		$shares = $this->createMock(IManager::class);
		$shares->method('getAccessList')->willReturn(['users' => ['alice'], 'mail' => [], 'public' => false, 'remote' => false]);
		$configuration = new Configuration($config);
		$files = new ScopePolicy($config, $root, $users, $shares);
		$policies = new ProviderPolicy($config, $configuration, $files, $users);
		$this->configuration = $configuration;
		$this->authority = new ContentAuthority(new NativeApiBridge($config, $clients, $request, $session, $users), $policies, $apps, $users, $config,
			$this->createMock(IAppConfig::class), $this->createMock(IGroupManager::class), $root, $files);
		return new ContentPlan($this->authority, $configuration);
	}

	private static function utc(int $time): string {
		return gmdate('Y-m-d\TH:i:s\Z', $time);
	}

	/** Nothing of what the app adds besides the named fields: no user ID, path, file name, circle or share token. */
	private static function assertNothingElse(array $answer): void {
		$json = json_encode(array_diff_key($answer, ['resource' => true]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		foreach (['alice', 'Alice', '.Collectives', 'Readme.md', '.md', 'circle', 'shareToken', 'slug', 'level', 'lastUser', 'fileName'] as $never) {
			self::assertStringNotContainsString($never, $json);
		}
	}

	#[DataProvider('versions')]
	public function testTheListNamesHerCollectivesByIdAndTitle(string $version): void {
		$answer = $this->plan($version)->read('collectives', []);
		self::assertSame([['id' => 1, 'title' => 'Handbook'], ['id' => 2, 'title' => 'Private notes']], $answer['collectives']);
		self::assertTrue($answer['complete']);
		self::assertSame(0, $answer['withheld']);
		self::assertNull($answer['note']);
		self::assertSame([self::BASE], array_values(array_unique($this->asked)));
		self::assertNothingElse($answer);
	}

	/** A collective gives its pages: ID, title, parent and when it changed, the ones changed last first. */
	#[DataProvider('versions')]
	public function testACollectiveGivesItsPageTitles(string $version): void {
		$recorded = self::pages($version)['ocs']['data']['pages'];
		$answer = $this->plan($version)->read('collectives', ['collectiveId' => 1]);
		self::assertSame(['id' => 1, 'title' => 'Handbook'], $answer['collective']);
		self::assertSame([
			['id' => $recorded[1]['id'], 'title' => 'Travel rules', 'parent' => $recorded[0]['id'], 'changed' => self::utc($recorded[1]['timestamp'])],
			['id' => $recorded[0]['id'], 'title' => 'Landing page', 'parent' => null, 'changed' => self::utc($recorded[0]['timestamp'])],
		], $answer['pages']);
		self::assertTrue($answer['complete']);
		self::assertNull($answer['note']);
		self::assertSame([self::BASE, self::BASE . '/1/pages'], array_values(array_unique($this->asked)));
		self::assertNothingElse($answer);
	}

	/** A page's text comes through the file with the same ID; the app's page route is not asked. */
	#[DataProvider('versions')]
	public function testAPageGivesItsTextThroughItsFile(string $version): void {
		$recorded = self::pages($version)['ocs']['data']['pages'][1];
		$this->files[$recorded['id']] = $this->file($recorded['id'], "# Travel rules\n\nTake the train when it is under six hours.");
		$answer = $this->plan($version)->read('collectives', ['collectiveId' => 1, 'pageId' => $recorded['id']]);
		self::assertSame(['id' => $recorded['id'], 'title' => 'Travel rules', 'parent' => $recorded['parentId'], 'changed' => self::utc($recorded['timestamp']),
			'text' => "# Travel rules\n\nTake the train when it is under six hours.", 'part' => 1, 'parts' => 1], $answer['page']);
		self::assertTrue($answer['complete']);
		self::assertNull($answer['note']);
		self::assertSame([self::BASE, self::BASE . '/1/pages'], array_values(array_unique($this->asked)));
		self::assertNothingElse($answer);
	}

	/** With personal, the read tool is offered and no write tool, in both versions. */
	#[DataProvider('versions')]
	public function testPersonalOffersTheReadTool(string $version): void {
		$this->plan($version);
		$reflection = new \ReflectionClass(ContentProvider::class);
		$provider = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty('native')->setValue($provider, $this->authority);
		$reflection->getProperty('configuration')->setValue($provider, $this->configuration);
		$caps = array_column($provider->capabilities(), null, 'provider');
		self::assertTrue($caps['collectives']['enabled']);
		self::assertSame(['nc_collectives_read'], $caps['collectives']['tools']);
		self::assertFalse($caps['collectives']['canWrite']);
	}

	/** A page that is not in the collective's list is refused before any file is looked up. */
	public function testAPageOutsideTheCollectiveIsRefusedBeforeItsFile(): void {
		$this->files[999] = $this->file(999, 'Other text');
		self::assertSame(404, $this->refused(fn () => $this->plan('4.9.0')->read('collectives', ['collectiveId' => 1, 'pageId' => 999])));
		self::assertSame([], $this->lookedUp);
	}

	/** Bob is a member of Handbook only: he reads it, and Alice's private collective is refused before its pages. */
	public function testBobReadsTheSharedCollectiveAndNotAlicesPrivateOne(): void {
		$list = $this->plan('4.9.0', actor: 'bob')->read('collectives', []);
		self::assertSame([['id' => 1, 'title' => 'Handbook']], $list['collectives']);
		self::assertCount(2, $this->plan('4.9.0', actor: 'bob')->read('collectives', ['collectiveId' => 1])['pages']);
		$this->asked = [];
		self::assertSame(404, $this->refused(fn () => $this->plan('4.9.0', actor: 'bob')->read('collectives', ['collectiveId' => 2])));
		self::assertSame([self::BASE], array_values(array_unique($this->asked)));
	}

	/** Listed collective IDs narrow the list: the others are withheld, and refused by their ID. */
	public function testACollectiveOutsideTheConfiguredIdsIsRefused(): void {
		$list = $this->plan('4.9.0', ['1'])->read('collectives', []);
		self::assertSame([['id' => 1, 'title' => 'Handbook']], $list['collectives']);
		self::assertSame(1, $list['withheld']);
		self::assertSame(403, $this->refused(fn () => $this->plan('4.9.0', ['1'])->read('collectives', ['collectiveId' => 2])));
	}

	/**
	 * A protected folder in the collective: Secret (77) holds page 1100. The policy does not let the agent read protected
	 * files, so that page is left out of the list and counted, and refused by its ID. ASVS 5.0 V8.2.2.
	 */
	public function testAPageInAPlaceTheAgentMayNotReadIsLeftOutAndCounted(): void {
		$secret = $this->createMock(Folder::class);
		$secret->method('getPath')->willReturn(self::HOME . '/Collectives/Handbook/Secret');
		$secret->method('isReadable')->willReturn(true);
		$this->files[77] = $secret;
		$this->classRules = [['scope' => ['kind' => 'folder', 'resourceId' => 'nextcloud:files:77'], 'class' => 'protected']];
		$pages = self::pages('4.9.0', 3);
		$this->files[1001] = $this->file(1001, 'Open text');
		$this->files[1002] = $this->file(1002, 'Budget text', 'Handbook/Secret');
		$this->files[1003] = $this->file(1003, 'Other text');
		$answer = $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1]);
		self::assertSame([77], array_values(array_filter($this->lookedUp, static fn (int $id): bool => $id === 77)), 'The rule folder is resolved once.');
		self::assertSame([1003, 1001], array_column($answer['pages'], 'id'));
		self::assertSame(1, $answer['withheld']);
		self::assertSame('1 entry is not shown, because the configured policy does not let the assistant read it.', $answer['note']);
		self::assertStringNotContainsString('Page 2', json_encode($answer, JSON_THROW_ON_ERROR));
		self::assertSame(403, $this->refused(fn () => $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'pageId' => 1002])));
		self::assertSame('Open text', $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'pageId' => 1001])['page']['text']);
	}

	/** Up to 100 page titles, the ones changed last; under class rules the check stops at 100 the agent may read. */
	public function testALargeCollectiveGivesTheHundredPagesChangedLast(): void {
		$answer = $this->plan('4.9.0', pages: self::pages('4.9.0', 300))->read('collectives', ['collectiveId' => 1]);
		self::assertSame(range(1300, 1201), array_column($answer['pages'], 'id'));
		self::assertFalse($answer['complete']);
		self::assertSame('The collective has more pages than the 100 shown, which are the ones changed last. Search the titles with query.', $answer['note']);
		self::assertSame([], $this->lookedUp, 'Without class rules no file is looked up.');
	}

	/**
	 * query searches the titles before the class check and the limit, so an old page of a large collective is found. Upper
	 * and lower case do not matter, umlauts included. Without a match the 20 pages changed last come instead.
	 */
	public function testQuerySearchesTheTitles(): void {
		$titles = [1 => 'Travel policy', 2 => 'Über die Reisekasse'];
		$pages = self::pages('4.9.0', 300, static fn (int $i): string => $titles[$i] ?? 'Page ' . $i);
		$answer = $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'query' => 'travel POLICY']);
		self::assertSame([['id' => 1001, 'title' => 'Travel policy', 'parent' => null, 'changed' => self::utc(1797800001)]], $answer['pages']);
		self::assertTrue($answer['complete']);
		self::assertNull($answer['note']);
		self::assertSame([1002], array_column($this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'query' => 'über'])['pages'], 'id'));
		self::assertSame([1002], array_column($this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'query' => 'ÜBER DIE'])['pages'], 'id'));
		// Without a match the 20 pages changed last come instead, with a note, and the list is not complete.
		$none = $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'query' => 'Budget']);
		self::assertSame([range(1300, 1281), false, 'No page title fits these words. These are the pages changed last; choose one by its title.'], [array_column($none['pages'], 'id'), $none['complete'], $none['note']]);
		$many = $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'query' => 'page']);
		self::assertCount(100, $many['pages']);
		self::assertSame('The collective has more pages than the 100 shown, which fit the search best. Search the titles with query.', $many['note']);
		// Half the words are enough; with the same fit, the newer page comes first.
		self::assertSame([1001], array_column($this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'query' => 'policy for travel'])['pages'], 'id'));
		self::assertSame([1002, 1001], array_column($this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'query' => 'travel policy reisekasse über'])['pages'], 'id'));
	}

	/** A page that matches query in a place the agent may not read is left out and counted. ASVS 5.0 V8.2.2. */
	public function testAProtectedPageThatMatchesIsLeftOutAndCounted(): void {
		$secret = $this->createMock(Folder::class);
		$secret->method('getPath')->willReturn(self::HOME . '/Collectives/Handbook/Secret');
		$secret->method('isReadable')->willReturn(true);
		$this->files[77] = $secret;
		$this->classRules = [['scope' => ['kind' => 'folder', 'resourceId' => 'nextcloud:files:77'], 'class' => 'protected']];
		$pages = self::pages('4.9.0', 3, static fn (int $i): string => [1 => 'Budget 2025', 2 => 'Budget 2026', 3 => 'Holidays'][$i]);
		$this->files[1001] = $this->file(1001, 'Open budget');
		$this->files[1002] = $this->file(1002, 'Secret budget', 'Handbook/Secret');
		$this->files[1003] = $this->file(1003, 'Holidays');
		$answer = $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'query' => 'budget']);
		self::assertSame([1001], array_column($answer['pages'], 'id'));
		// A search gives no count under class rules, and always the same note, with or without a hit.
		self::assertSame(0, $answer['withheld']);
		self::assertSame('Entries the agent may not read are not shown.', $answer['note']);
		self::assertNotContains(1003, $this->lookedUp, 'A page that does not match is not looked up.');
		foreach (['Budget 2026', 'Holidays'] as $query) {
			$answer = $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'query' => $query]);
			self::assertSame([0, 'Entries the agent may not read are not shown.'], [$answer['withheld'], $answer['note']], $query);
		}
		// "2026" fits only the protected page: exactly the answer of a search that fits nothing, the pages changed last.
		$hidden = $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'query' => '2026']);
		$none = $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'query' => 'nothing']);
		unset($hidden['resource'], $none['resource']);
		self::assertSame($none, $hidden);
		self::assertSame([[1003, 1001], false, 0, 'No page title fits these words. These are the pages changed last; choose one by its title. Entries the agent may not read are not shown.'], [array_column($none['pages'], 'id'), $none['complete'], $none['withheld'], $none['note']]);
		self::assertStringNotContainsString('Budget 2026', json_encode($hidden, JSON_THROW_ON_ERROR));
	}

	/**
	 * Under class rules, `complete` says nothing of a match the agent may not read: two searches that differ only in a
	 * hidden title get the same answer, with 100 pages shown.
	 */
	public function testUnderClassRulesASearchSaysNothingOfAHiddenMatchInComplete(): void {
		$secret = $this->createMock(Folder::class);
		$secret->method('getPath')->willReturn(self::HOME . '/Collectives/Handbook/Secret');
		$secret->method('isReadable')->willReturn(true);
		$this->files[77] = $secret;
		$this->classRules = [['scope' => ['kind' => 'folder', 'resourceId' => 'nextcloud:files:77'], 'class' => 'protected']];
		$pages = self::pages('4.9.0', 101, static fn (int $i): string => $i === 1 ? 'Budget secret' : 'Budget ' . $i);
		$this->files[1001] = $this->file(1001, 'Secret budget', 'Handbook/Secret');
		foreach (range(2, 101) as $i) {
			$this->files[1000 + $i] = $this->file(1000 + $i, 'Text ' . $i);
		}
		$with = $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'query' => 'budget secret']);
		$without = $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'query' => 'budget nothing']);
		unset($with['resource'], $without['resource']);
		self::assertSame($without, $with);
		self::assertCount(100, $with['pages']);
		self::assertFalse($with['complete']);
		self::assertStringNotContainsString('Budget secret', json_encode($with, JSON_THROW_ON_ERROR));
	}

	/** Under class rules a page asked for by its ID without its file is refused: its class cannot be checked. */
	public function testUnderClassRulesAPageWithoutItsFileIsRefused(): void {
		$secret = $this->createMock(Folder::class);
		$secret->method('getPath')->willReturn(self::HOME . '/Collectives/Handbook/Secret');
		$secret->method('isReadable')->willReturn(true);
		$this->files[77] = $secret;
		$this->classRules = [['scope' => ['kind' => 'folder', 'resourceId' => 'nextcloud:files:77'], 'class' => 'protected']];
		$pages = self::pages('4.9.0', 2);
		$this->files[1001] = [$this->file(1001, 'Open text'), $this->file(1001, 'Open text', 'Handbook/Secret')];
		self::assertSame(403, $this->refused(fn () => $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'pageId' => 1002])));
		// One file in two places, one of them protected: the strictest class counts.
		self::assertSame(403, $this->refused(fn () => $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1, 'pageId' => 1001])));
		self::assertSame(2, $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1])['withheld']);
	}

	/** Under class rules one answer checks at most 500 pages, then says "at least". */
	public function testUnderClassRulesAnAnswerChecksAtMostFiveHundredPages(): void {
		$secret = $this->createMock(Folder::class);
		$secret->method('getPath')->willReturn(self::HOME . '/Collectives/Handbook/Secret');
		$secret->method('isReadable')->willReturn(true);
		$this->files[77] = $secret;
		$this->classRules = [['scope' => ['kind' => 'folder', 'resourceId' => 'nextcloud:files:77'], 'class' => 'protected']];
		$answer = $this->plan('4.9.0', pages: self::pages('4.9.0', 600))->read('collectives', ['collectiveId' => 1]);
		self::assertSame([], $answer['pages']);
		self::assertSame(500, $answer['withheld']);
		self::assertFalse($answer['complete']);
		self::assertStringContainsString('At least 500 entries are not shown', $answer['note']);
		self::assertCount(500, array_filter($this->lookedUp, static fn (int $id): bool => $id >= 1000));
	}

	/** An ID not in the list names the next step: the same text for someone else's collective and one that does not exist. */
	public function testAnIdNotInTheListNamesTheNextStep(): void {
		$collective = 'This collective is not among your collectives. Call the tool without collectiveId to get the list with the IDs.';
		self::assertSame([404, $collective], self::problem(fn () => $this->plan('4.9.0')->read('collectives', ['collectiveId' => 999])));
		self::assertSame([404, $collective], self::problem(fn () => $this->plan('4.9.0', actor: 'bob')->read('collectives', ['collectiveId' => 2])));
		self::assertSame([404, 'This page is not among the pages of this collective. Call the tool with collectiveId only to get the list with the IDs.'],
			self::problem(fn () => $this->plan('4.9.0')->read('collectives', ['collectiveId' => 1, 'pageId' => 999])));
		self::assertSame([400, 'Use the ID from the list, as a number. Call the tool without collectiveId to get the list.'],
			self::problem(fn () => $this->plan('4.9.0')->read('collectives', ['collectiveId' => '1'])));
		self::assertSame([400, 'Use the ID from the list, as a number. Call the tool without pageId to get the list.'],
			self::problem(fn () => $this->plan('4.9.0')->read('collectives', ['collectiveId' => 1, 'pageId' => 0])));
	}

	/** @return array{0: int, 1: string} the status and the text of a refusal */
	private static function problem(callable $read): array {
		try {
			$read();
		} catch (Problem $problem) {
			return [$problem->status, $problem->getMessage()];
		}
		self::fail('The read was not refused.');
	}

	/** A page with an odd date is listed without one, after the pages with a date. */
	public function testAPageWithAnOddDateIsListedWithoutADate(): void {
		$pages = self::pages('4.9.0', 3);
		$pages['ocs']['data']['pages'][0]['timestamp'] = 0;
		$pages['ocs']['data']['pages'][1]['timestamp'] = -9;
		$answer = $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1]);
		self::assertSame([[1003, '2026-12-20T20:53:23Z'], [1002, null], [1001, null]], array_map(static fn (array $p): array => [$p['id'], $p['changed']], $answer['pages']));
	}

	/** Long titles: fewer pages are given, so the answer stays below the size of one answer, and the note says so. */
	public function testLongTitlesGiveFewerPages(): void {
		$pages = self::pages('4.9.0', 100, static fn (int $i): string => $i . ' ' . str_repeat('ü', 600));
		$answer = $this->plan('4.9.0', pages: $pages)->read('collectives', ['collectiveId' => 1]);
		$shown = count($answer['pages']);
		self::assertGreaterThan(10, $shown);
		self::assertLessThan(100, $shown);
		self::assertLessThanOrEqual(NativeList::BYTES, strlen(json_encode(array_diff_key($answer, ['resource' => true]), JSON_THROW_ON_ERROR)));
		self::assertFalse($answer['complete']);
		self::assertSame('The collective has more pages than the ' . $shown . ' shown, as more do not fit in one answer. Search the titles with query.', $answer['note']);
	}

	/** A long page comes in parts of 50,000 characters, as a note does; together they give the whole text. */
	public function testALongPageComesInParts(): void {
		$recorded = self::pages('4.9.0')['ocs']['data']['pages'][1];
		$text = str_repeat('Lange Regel für Reisen. ', 9000);
		$this->files[$recorded['id']] = $this->file($recorded['id'], $text);
		$read = fn (int $part): array => $this->plan('4.9.0')->read('collectives', ['collectiveId' => 1, 'pageId' => $recorded['id'], 'part' => $part]);
		$first = $this->plan('4.9.0')->read('collectives', ['collectiveId' => 1, 'pageId' => $recorded['id']]);
		self::assertSame(ContentPlan::NOTE_PART_CHARS, mb_strlen($first['page']['text']));
		self::assertSame([1, 5], [$first['page']['part'], $first['page']['parts']]);
		self::assertFalse($first['complete']);
		self::assertSame('This is part 1 of 5 of the page\'s text. Ask with part 2 for the next.', $first['note']);
		$last = $read(5);
		self::assertSame('This is part 5 of 5 of the page\'s text.', $last['note']);
		self::assertSame($text, implode('', [$first['page']['text'], ...array_map(static fn (int $part): string => $read($part)['page']['text'], [2, 3, 4]), $last['page']['text']]));
		self::assertSame(400, $this->refused(fn () => $read(6)));
	}

	/** A page whose file cannot be read gives its title and details, and says why there is no text. */
	public function testAPageWithoutItsFileSaysWhy(): void {
		$recorded = self::pages('4.9.0')['ocs']['data']['pages'][1];
		$answer = $this->plan('4.9.0')->read('collectives', ['collectiveId' => 1, 'pageId' => $recorded['id']]);
		self::assertSame('Travel rules', $answer['page']['title']);
		self::assertNull($answer['page']['text']);
		self::assertFalse($answer['complete']);
		self::assertSame('The text of this page could not be read, so only its name and details are shown.', $answer['note']);
	}

	public static function arguments(): array {
		return [
			'an unknown value' => [['noteId' => 4]],
			'a page without its collective' => [['pageId' => 243]],
			'a collective as text' => [['collectiveId' => '1']],
			'collective 0' => [['collectiveId' => 0]],
			'a page as text' => [['collectiveId' => 1, 'pageId' => '243']],
			'a part without its page' => [['collectiveId' => 1, 'part' => 2]],
			'part 0' => [['collectiveId' => 1, 'pageId' => 243, 'part' => 0]],
			'a query without its collective' => [['query' => 'Travel']],
			'a query with a page' => [['collectiveId' => 1, 'pageId' => 243, 'query' => 'Travel']],
			'a query as a number' => [['collectiveId' => 1, 'query' => 7]],
			'a query of 201 characters' => [['collectiveId' => 1, 'query' => str_repeat('a', 201)]],
		];
	}

	/** Other values are refused before the app is asked. */
	#[DataProvider('arguments')]
	public function testOtherValuesAreRefusedBeforeTheAppIsAsked(array $args): void {
		self::assertSame(400, $this->refused(fn () => $this->plan('4.9.0')->read('collectives', $args)));
		self::assertSame([], $this->asked);
	}

	private function refused(callable $read): int {
		try {
			$read();
		} catch (Problem $problem) {
			return $problem->status;
		}
		self::fail('The read was not refused.');
	}
}
