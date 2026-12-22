<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\ContentAuthority;
use OCA\FadenstackAgent\Providers\ContentPlan;
use OCA\FadenstackAgent\Providers\NativeApiBridge;
use OCA\FadenstackAgent\Providers\NativeList;
use OCA\FadenstackAgent\Providers\NativeRequest;
use OCA\FadenstackAgent\Providers\ProviderPolicy;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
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
 * Reading Bookmarks: the person's bookmarks as the app lists them, newest first, 50 at a time. A search goes to the app's
 * own search; page continues. Only the named fields leave the server, and an address keeps no user name or password.
 * Input: the answers recorded from each tested Bookmarks version.
 */
final class BookmarksReadTest extends TestCase {
	private const FIELDS = ['id', 'title', 'address', 'tags', 'added'];
	private const ROOT = '/apps/bookmarks/folder?root=-1&layers=0';

	/** @var list<string> the paths the app was asked for */
	private array $asked = [];

	public static function versions(): array {
		return ['16.2.8' => ['16.2.8'], '17.0.0' => ['17.0.0'], '17.0.3' => ['17.0.3']];
	}

	private static function recorded(string $version, string $name): mixed {
		$path = __DIR__ . '/../fixtures/native-apps/bookmarks/' . $version . '/' . $name . '.json';
		return json_decode((string)file_get_contents($path), true, 64, JSON_THROW_ON_ERROR)['body'];
	}

	/** `$count` bookmarks of the recorded shape, newest first. */
	private static function bookmarks(string $version, int $count): array {
		$shape = self::recorded($version, 'page-0')['data'][0];
		return $count === 0 ? [] : array_map(static fn (int $i): array => ['id' => 1000 + $i, 'title' => 'Page ' . $i, 'url' => 'https://example.org/page-' . $i,
			'target' => 'https://example.org/page-' . $i, 'added' => 1797900000 - $i] + $shape, range(1, $count));
	}

	/**
	 * The app as recorded: it answers its list by limit and page (offset = limit x page), newest first, and its search.
	 * `$searched` answers a search; any other path is not found.
	 */
	private function plan(string $version, array $all, array $searched = []): ContentPlan {
		$scope = ['revision' => 'bookmarks-read', 'sources' => [['kind' => 'user-files']], 'destinations' => [],
			'tools' => ScopePolicy::CONTENT_TOOLS, 'sourceClasses' => ['standard'], 'downstreamPolicy' => 'unverified',
			'destinationAudiences' => [], 'movements' => [], 'classificationDefault' => 'standard'];
		$policy = ['version' => 1, 'bookmarks' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['personal'], 'sourceClass' => 'standard']];
		$settings = ['integration_enabled' => '1', 'development' => '1', 'provider_reads_enabled' => '1', 'server_url' => 'https://cloud.test', 'agent' => 'test',
			'provider_policy' => json_encode($policy), 'scope_policy' => json_encode($scope)];
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default = '') => $settings[$key] ?? $default);
		$config->method('getSystemValueString')->willReturnCallback(static fn ($key, $default = '') => $key === 'overwrite.cli.url' ? 'https://cloud.test' : $default);
		$config->method('getSystemValueBool')->willReturnCallback(static fn ($key, $default = false) => $default);
		$config->method('getSystemValue')->willReturnCallback(static fn ($key, $default = '') => $default);
		$users = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$users->method('getUser')->willReturn($user);
		$session = $this->createMock(ISession::class);
		$session->method('getId')->willReturn('current-native-session');
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn ($key) => $key === 'Cookie' ? 'session=synthetic-only' : 'synthetic-csrf');
		$clients = $this->createMock(IClientService::class);
		$client = $this->createMock(IClient::class);
		$clients->method('newClient')->willReturn($client);
		$root = self::recorded($version, 'root');
		$client->method('request')->willReturnCallback(function ($method, $url) use ($all, $searched, $root) {
			// An app's route comes through index.php (NativeApiBridge::entry).
			$path = preg_replace('~^/index\.php(?=/apps/)~', '', substr($url, strlen('https://cloud.test')));
			$this->asked[] = $path;
			$body = null;
			if ($path === self::ROOT) {
				$body = $root;
			} elseif (isset($searched[$path])) {
				$body = $searched[$path];
			} elseif (preg_match('~^/apps/bookmarks/bookmark\?limit=(\d+)&page=(\d+)&sortby=added(?:&search\[\]=(.+))?$~D', $path, $m)) {
				$found = array_values(array_filter($all, static fn (array $b): bool => !isset($m[3]) || mb_stripos($b['title'], rawurldecode($m[3])) !== false));
				$body = ['data' => array_slice($found, (int)$m[1] * (int)$m[2], (int)$m[1]), 'status' => 'success'];
			}
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn($body === null ? 404 : 200);
			$response->method('getBody')->willReturn(json_encode($body ?? ['status' => 'error', 'data' => ['Not found']]));
			$response->method('getHeader')->willReturn('');
			return $response;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$apps->method('getAppVersion')->willReturnCallback(static fn ($app) => $app === 'bookmarks' ? $version : '');
		$shares = $this->createMock(IManager::class);
		$configuration = new Configuration($config);
		$files = new ScopePolicy($config, $this->createMock(IRootFolder::class), $users, $shares);
		$policies = new ProviderPolicy($config, $configuration, $files, $users);
		return new ContentPlan(new ContentAuthority(new NativeApiBridge($config, $clients, $request, $session, $users), $policies, $apps, $users, $config,
			$this->createMock(IAppConfig::class), $this->createMock(IGroupManager::class), $this->createMock(IRootFolder::class), $files), $configuration);
	}

	private function refused(callable $read, int $status, ?string $message = null): void {
		try {
			$read();
			self::fail('The read was not refused.');
		} catch (Problem $problem) {
			self::assertSame($status, $problem->status);
			if ($message !== null) {
				self::assertSame($message, $problem->getMessage());
			}
		}
	}

	/** The list holds the named fields only; it asks the app for its newest 50 and nothing else. */
	#[DataProvider('versions')]
	public function testTheListNamesTheBookmarksByTheNamedFieldsOnly(string $version): void {
		$recorded = self::recorded($version, 'page-0')['data'];
		$answer = $this->plan($version, $recorded)->read('bookmarks', []);
		self::assertSame([self::ROOT, '/apps/bookmarks/bookmark?limit=50&page=0&sortby=added'], $this->asked);
		self::assertCount(count($recorded), $answer['bookmarks']);
		foreach ($answer['bookmarks'] as $bookmark) {
			self::assertSame(self::FIELDS, array_keys($bookmark));
		}
		self::assertSame(['id' => $recorded[0]['id'], 'title' => $recorded[0]['title'], 'address' => $recorded[0]['url'], 'tags' => $recorded[0]['tags'],
			'added' => gmdate('Y-m-d\TH:i:s\Z', $recorded[0]['added'])], $answer['bookmarks'][0]);
		self::assertTrue($answer['complete']);
		self::assertSame(0, $answer['withheld']);
		self::assertNull($answer['note']);
		$json = json_encode(array_diff_key($answer, ['resource' => true]), JSON_THROW_ON_ERROR);
		foreach (['userId', 'bob', 'target', 'description', 'textContent', 'htmlContent', 'clickcount', 'lastmodified', 'folders', 'archivedFile', 'lastPreview'] as $never) {
			self::assertStringNotContainsString($never, $json);
		}
	}

	public static function counts(): array {
		return ['none' => [0, 0, true, false], 'fewer' => [49, 49, true, false], 'the limit' => [50, 50, true, true], 'one more' => [51, 50, false, true], 'many' => [300, 50, false, true]];
	}

	/** A long list is answered in part: the newest 50, and a note on how to go on. The app is asked once more only at 50. */
	#[DataProvider('counts')]
	public function testTheNewestBookmarksAreAnsweredInPart(int $count, int $shown, bool $complete, bool $probed): void {
		$answer = $this->plan('17.0.3', self::bookmarks('17.0.3', $count))->read('bookmarks', []);
		self::assertCount($shown, $answer['bookmarks']);
		self::assertSame($complete, $answer['complete']);
		if ($count > 0) {
			self::assertSame('Page 1', $answer['bookmarks'][0]['title']);
		}
		self::assertSame($complete ? null : 'There are more bookmarks than the 50 shown. Ask for page 2, or search with query.', $answer['note']);
		self::assertSame($probed, in_array('/apps/bookmarks/bookmark?limit=1&page=50&sortby=added', $this->asked, true));
	}

	/** page continues where the last answer stopped, 50 at a time, as the app pages. */
	public function testPageContinuesTheList(): void {
		$all = self::bookmarks('17.0.3', 120);
		$second = $this->plan('17.0.3', $all)->read('bookmarks', ['page' => 2]);
		self::assertContains('/apps/bookmarks/bookmark?limit=50&page=1&sortby=added', $this->asked);
		self::assertSame(array_column(array_slice($all, 50, 50), 'id'), array_column($second['bookmarks'], 'id'));
		self::assertFalse($second['complete']);
		self::assertSame('There are more bookmarks than the 50 shown. Ask for page 3, or search with query.', $second['note']);
		$this->asked = [];
		$third = $this->plan('17.0.3', $all)->read('bookmarks', ['page' => 3]);
		self::assertSame(array_column(array_slice($all, 100), 'id'), array_column($third['bookmarks'], 'id'));
		self::assertTrue($third['complete']);
		self::assertSame([], $this->plan('17.0.3', $all)->read('bookmarks', ['page' => 4])['bookmarks']);
	}

	/** query goes to the app's own search, as it is, and the answer is the app's. */
	#[DataProvider('versions')]
	public function testQueryUsesTheAppsOwnSearch(string $version): void {
		$path = '/apps/bookmarks/bookmark?limit=50&page=0&sortby=added&search[]=Page%2003';
		$answer = $this->plan($version, self::bookmarks($version, 80), [$path => self::recorded($version, 'search')])->read('bookmarks', ['query' => 'Page 03']);
		self::assertContains($path, $this->asked);
		self::assertSame(['Page 03'], array_column($answer['bookmarks'], 'title'));
		self::assertTrue($answer['complete']);
		$this->asked = [];
		$this->plan($version, [], ['/apps/bookmarks/bookmark?limit=50&page=0&sortby=added&search[]=a%26b%23c%20d' => ['data' => [], 'status' => 'success']])
			->read('bookmarks', ['query' => 'a&b#c d']);
		self::assertContains('/apps/bookmarks/bookmark?limit=50&page=0&sortby=added&search[]=a%26b%23c%20d', $this->asked);
	}

	public static function addresses(): array {
		return [
			'user and password' => ['https://user:secret@example.org/x', 'https://example.org/x'],
			'user only' => ['https://user@example.org', 'https://example.org'],
			'an @ in the password' => ['https://a:se@cret@example.org/p?q=1', 'https://example.org/p?q=1'],
			'capitals' => ['HTTPS://U:SECRET@EXAMPLE.ORG/', 'HTTPS://EXAMPLE.ORG/'],
			'with a fragment' => ['https://u:secret@example.org#part', 'https://example.org#part'],
			'another scheme' => ['ftp://u:secret@files.example.org/', 'ftp://files.example.org/'],
			'an @ in the path' => ['https://example.org/path@x', 'https://example.org/path@x'],
			'an address in the query loses them too' => ['https://example.org/?next=https://u:p@other.example', 'https://example.org/?next=https://other.example'],
		];
	}

	/** An address keeps no user name or password. */
	#[DataProvider('addresses')]
	public function testAnAddressKeepsNoUserNameOrPassword(string $url, string $address): void {
		$bookmark = ['url' => $url, 'target' => $url] + self::bookmarks('17.0.3', 1)[0];
		$answer = $this->plan('17.0.3', [$bookmark])->read('bookmarks', []);
		self::assertSame($address, $answer['bookmarks'][0]['address']);
		self::assertStringNotContainsString('secret', json_encode($answer, JSON_THROW_ON_ERROR));
	}

	/** A long address is cut at 800 characters and ends with "…": 50 of them still give a whole page in one answer, and the note says so. */
	public function testLongAddressesAreCutAndThePageIsAnswered(): void {
		$long = 'https://example.org/' . str_repeat('a', 30000);
		$all = array_map(static fn (array $b): array => ['url' => $long, 'target' => $long] + $b, self::bookmarks('17.0.3', 50));
		$answer = $this->plan('17.0.3', $all)->read('bookmarks', []);
		self::assertCount(50, $answer['bookmarks']);
		foreach ($answer['bookmarks'] as $bookmark) {
			self::assertSame(mb_substr($long, 0, 800) . '…', $bookmark['address']);
		}
		self::assertLessThan(NativeList::BYTES, strlen(json_encode(array_diff_key($answer, ['resource' => true]), JSON_THROW_ON_ERROR)));
		self::assertSame('Addresses longer than 800 characters are cut, and end with "…".', $answer['note']);
	}

	/**
	 * A long title is cut at 200 characters and ends with "…". The app keeps titles up to 1,024 bytes, so 50 long ones
	 * would fill the answer: the page still gives all 50, and the note says what was cut.
	 */
	public function testLongTitlesAreCutAndThePageIsAnswered(): void {
		$long = str_repeat('Ü', 300) . str_repeat('t', 424);
		$all = array_map(static fn (array $b): array => ['title' => $long] + $b, self::bookmarks('17.0.3', 50));
		$answer = $this->plan('17.0.3', $all)->read('bookmarks', []);
		self::assertCount(50, $answer['bookmarks']);
		foreach ($answer['bookmarks'] as $bookmark) {
			self::assertSame(str_repeat('Ü', 200) . '…', $bookmark['title']);
		}
		// The characters the model gets: the chat's history counts characters, not escaped bytes.
		self::assertLessThan(NativeList::BYTES, mb_strlen(json_encode(array_diff_key($answer, ['resource' => true]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
		self::assertSame('Titles longer than 200 characters are cut, and end with "…".', $answer['note']);
	}

	/** A title of 200 characters stays whole; with long titles and long addresses, the note names both. */
	public function testTheNoteNamesEachCut(): void {
		$title = str_repeat('t', 200);
		$address = 'https://example.org/' . str_repeat('a', 2000);
		$all = [['title' => $title] + self::bookmarks('17.0.3', 1)[0], ['title' => $title . 'x', 'url' => $address, 'target' => $address] + self::bookmarks('17.0.3', 2)[1]];
		$answer = $this->plan('17.0.3', $all)->read('bookmarks', []);
		self::assertSame([$title, $title . '…'], array_column($answer['bookmarks'], 'title'));
		self::assertSame('Titles longer than 200 characters are cut, and end with "…". Addresses longer than 800 characters are cut, and end with "…".', $answer['note']);
		self::assertNull($this->plan('17.0.3', [['title' => $title] + self::bookmarks('17.0.3', 1)[0]])->read('bookmarks', [])['note']);
	}

	/** The user name and password go first: a long one does not move the address's host past the cut. */
	public function testACutAddressKeepsNoUserNameOrPassword(): void {
		$url = 'https://reader:' . str_repeat('s', 30000) . '@example.org/x';
		$short = 'https://example.org/' . str_repeat('b', 780);
		$all = [['url' => $url, 'target' => $url] + self::bookmarks('17.0.3', 1)[0], ['url' => $short, 'target' => $short] + self::bookmarks('17.0.3', 2)[1]];
		$answer = $this->plan('17.0.3', $all)->read('bookmarks', []);
		self::assertSame(['https://example.org/x', $short], array_column($answer['bookmarks'], 'address'));
		self::assertNull($answer['note']);
	}

	/**
	 * Bookmarks takes the address as the title when the page gives none: a title loses the user name and password of every
	 * address in it, before it is cut, so a cut does not leave part of a password.
	 */
	public function testATitleKeepsNoUserNameOrPassword(): void {
		$url = 'https://reader:secret@example.org/t';
		$long = str_repeat('t', 185) . ' https://reader:secret@example.org/long';
		$all = [['title' => $url] + self::bookmarks('17.0.3', 1)[0], ['title' => $long] + self::bookmarks('17.0.3', 2)[1],
			['title' => 'Login https:\\\\reader:secret@example.org'] + self::bookmarks('17.0.3', 3)[2]];
		$answer = $this->plan('17.0.3', $all)->read('bookmarks', []);
		self::assertSame(['https://example.org/t', str_repeat('t', 185) . ' https://exampl…', 'Login https:\\\\example.org'], array_column($answer['bookmarks'], 'title'));
		self::assertStringNotContainsString('reader', json_encode($answer, JSON_THROW_ON_ERROR));
		self::assertStringNotContainsString('secret', json_encode($answer, JSON_THROW_ON_ERROR));
	}

	/** In a bookmark's address, everything up to the last @ before the path goes, spaces included. */
	public function testAnAddressLosesAPasswordWithSpaces(): void {
		$url = 'https://reader:my secret@example.org/s';
		$answer = $this->plan('17.0.3', [['url' => $url, 'target' => $url] + self::bookmarks('17.0.3', 1)[0]])->read('bookmarks', []);
		self::assertSame('https://example.org/s', $answer['bookmarks'][0]['address']);
		self::assertStringNotContainsString('secret', json_encode($answer, JSON_THROW_ON_ERROR));
	}

	/** A bookmark with an odd date is listed without one; the page is answered. */
	public function testABookmarkWithAnOddDateIsListedWithoutADate(): void {
		$all = self::bookmarks('17.0.3', 3);
		$all[0]['added'] = 0;
		$all[1]['added'] = -3;
		$answer = $this->plan('17.0.3', $all)->read('bookmarks', []);
		self::assertSame([null, null], array_slice(array_column($answer['bookmarks'], 'added'), 0, 2));
		self::assertCount(3, $answer['bookmarks']);
	}

	public static function arguments(): array {
		return [
			'an unknown value' => [['bookmarkId' => 4], 'Unexpected native content read fields.'],
			'page 0' => [['page' => 0], 'Use a page from 1 to 200.'],
			'page as text' => [['page' => '2'], 'Use a page from 1 to 200.'],
			'page 201' => [['page' => 201], 'Use a page from 1 to 200.'],
			'page as true' => [['page' => true], 'Use a page from 1 to 200.'],
			'a long query' => [['query' => str_repeat('a', 201)], 'Use bounded native content text.'],
		];
	}

	#[DataProvider('arguments')]
	public function testOtherValuesAreRefusedBeforeTheAppIsAsked(array $args, string $message): void {
		$this->refused(fn () => $this->plan('17.0.3', self::bookmarks('17.0.3', 3))->read('bookmarks', $args), 400, $message);
		self::assertSame([], array_filter($this->asked, static fn (string $path): bool => str_starts_with($path, '/apps/bookmarks/bookmark')));
	}

	/** Only the named fields count: what the app changes on its own does not make the read new. */
	public function testOnlyTheNamedFieldsCountAsAChange(): void {
		$all = self::bookmarks('17.0.3', 3);
		$revision = fn (array $bookmarks): string => $this->plan('17.0.3', $bookmarks)->read('bookmarks', [])['resource']['revision'];
		$before = $revision($all);
		$touched = $all;
		$touched[0] = ['lastmodified' => 1, 'clickcount' => 9, 'description' => 'new', 'textContent' => 'x', 'htmlContent' => '<p>x</p>', 'lastPreview' => 5,
			'available' => false, 'folders' => [7]] + $touched[0];
		self::assertSame($before, $revision($touched));
		$renamed = $all;
		$renamed[0]['title'] = 'Renamed';
		self::assertNotSame($before, $revision($renamed));
		$tagged = $all;
		$tagged[0]['tags'] = ['work'];
		self::assertNotSame($before, $revision($tagged));
	}

	public function testTheSourceNamesWhatWasAsked(): void {
		$resource = $this->plan('17.0.3', self::bookmarks('17.0.3', 3))->read('bookmarks', ['query' => 'Page', 'page' => 2])['resource'];
		self::assertSame('bookmarks', $resource['provider']);
		self::assertSame('personal', $resource['collectionId']);
		self::assertSame('{"query":"Page","page":2}', $resource['filename']);
	}

	public static function shapes(): array {
		return ['a title as a number' => ['title', 12], 'tags as text' => ['tags', 'work'], 'an address as a number' => ['url', 7], 'no date' => ['added', null]];
	}

	#[DataProvider('shapes')]
	public function testAnUnexpectedShapeIsRefused(string $field, mixed $value): void {
		$bookmark = self::bookmarks('17.0.3', 1)[0];
		$bookmark[$field] = $value;
		$this->refused(fn () => $this->plan('17.0.3', [$bookmark])->read('bookmarks', []), 503, 'The app answered in an unexpected shape.');
	}

	public function testTheListIsAskedForWithoutACookieAuthorizationOrAStoredCredential(): void {
		$request = NativeRequest::bookmarks('alice', 50, 0, '');
		self::assertSame('GET', $request->method);
		self::assertSame('/apps/bookmarks/bookmark?limit=50&page=0&sortby=added', $request->path);
		self::assertArrayNotHasKey('Authorization', $request->headers);
		self::assertSame('/apps/bookmarks/bookmark?limit=1&page=50&sortby=added&search[]=x%20y', NativeRequest::bookmarks('alice', 1, 50, 'x y')->path);
	}
}
