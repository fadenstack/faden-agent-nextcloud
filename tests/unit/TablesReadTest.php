<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\NativeApiBridge;
use OCA\FadenstackAgent\Providers\NativeList;
use OCA\FadenstackAgent\Providers\ProviderPolicy;
use OCA\FadenstackAgent\Providers\StructuredAuthority;
use OCA\FadenstackAgent\Providers\StructuredProvider;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading Tables: the person's tables, and a table's columns and up to 100 rows, from offset on. Only the named fields
 * leave the server: never user IDs, the people a table is shared with, or the cells of a people column. One answer stays
 * below a size, with fewer rows if needed. Input: the answers recorded from each tested Tables version.
 */
final class TablesReadTest extends TestCase {
	private const API = '/apps/tables/api/1';

	/** @var list<string> the paths the app was asked for */
	private array $asked = [];

	public static function versions(): array {
		return ['1.0.10' => ['1.0.10'], '2.4.0' => ['2.4.0'], '2.5.0' => ['2.5.0']];
	}

	private static function recorded(string $version, string $name): mixed {
		$path = __DIR__ . '/../fixtures/native-apps/tables/' . $version . '/' . $name . '.json';
		return json_decode((string)file_get_contents($path), true, 64, JSON_THROW_ON_ERROR)['body'];
	}

	/** `$count` rows of table 1 of the recorded shape, from ID `$from` on; `$text` gives each row's Name. */
	private static function rows(string $version, int $count, int $from = 1, ?callable $text = null): array {
		$row = self::recorded($version, 'rows-first-101')[0];
		return $count === 0 ? [] : array_map(static fn (int $i): array => ['id' => $i, 'data' => [['columnId' => 1, 'value' => $text ? $text($i) : sprintf('Supplier %03d', $i - 1)],
			['columnId' => 2, 'value' => $i - 1]]] + $row, range($from, $from + $count - 1));
	}

	/**
	 * The app as recorded for `$actor`: their tables, table 1's columns, and its rows (`$rows`, all of them), answered by
	 * limit and offset as the app pages.
	 */
	private function provider(string $version, string $actor = 'alice', ?array $rows = null, array $collections = ['personal'], ?array $columns = null): StructuredProvider {
		$rows ??= self::rows($version, 120);
		$answers = [self::API . '/tables' => self::recorded($version, $actor === 'alice' ? 'tables' : 'tables-bob'),
			self::API . '/tables/1/columns' => $columns ?? self::recorded($version, 'columns')];
		$settings = ['integration_enabled' => '1', 'development' => '1', 'provider_reads_enabled' => '1', 'server_url' => 'https://cloud.test', 'agent' => 'test',
			'provider_policy' => json_encode(['version' => 1, 'tables' => ['enabled' => true, 'writesEnabled' => false, 'collections' => $collections, 'sourceClass' => 'standard']])];
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default = '') => $settings[$key] ?? $default);
		$config->method('getSystemValueString')->willReturn('https://cloud.test');
		$users = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($actor);
		$users->method('getUser')->willReturn($user);
		$session = $this->createMock(ISession::class);
		$session->method('getId')->willReturn('native-session');
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn ($name) => $name === 'Cookie' ? 'session=synthetic-only' : 'synthetic-csrf');
		$clients = $this->createMock(IClientService::class);
		$client = $this->createMock(IClient::class);
		$clients->method('newClient')->willReturn($client);
		$client->method('request')->willReturnCallback(function ($method, $url) use ($answers, $rows): IResponse {
			// An app's route comes through index.php (NativeApiBridge::entry).
			$path = preg_replace('~^/index\.php(?=/apps/)~', '', substr($url, strlen('https://cloud.test')));
			$this->asked[] = $path;
			$body = $answers[$path] ?? null;
			if (preg_match('~^' . self::API . '/tables/1/rows\?limit=(\d+)&offset=(\d+)$~D', $path, $m)) {
				$body = array_slice($rows, (int)$m[2], (int)$m[1]);
			}
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn($body === null ? 404 : 200);
			$response->method('getBody')->willReturn(json_encode($body ?? ['message' => 'Not found']));
			$response->method('getHeader')->willReturnCallback(static fn ($name) => $name === 'Content-Type' ? 'application/json' : '');
			return $response;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$apps->method('getAppVersion')->willReturnCallback(static fn ($app) => $app === 'tables' ? $version : '');
		$configuration = new Configuration($config);
		$policy = new ProviderPolicy($config, $configuration, new ScopePolicy($config, $this->createMock(IRootFolder::class), $users, $this->createMock(IManager::class)), $users);
		$class = new \ReflectionClass(StructuredProvider::class);
		$provider = $class->newInstanceWithoutConstructor();
		$class->getProperty('native')->setValue($provider, new StructuredAuthority(new NativeApiBridge($config, $clients, $request, $session, $users), $policy, $apps, $users));
		$class->getProperty('configuration')->setValue($provider, $configuration);
		return $provider;
	}

	private function read(StructuredProvider $provider, array $args): array {
		return $provider->read('tables', 0, $args)['snapshot'];
	}

	private function refused(callable $read): int {
		try {
			$read();
		} catch (Problem $problem) {
			return $problem->status;
		}
		self::fail('The read was not refused.');
	}

	/** Without user IDs, owners, share rights, dates or the alias data of newer versions. */
	private static function assertNothingElse(array $answer): void {
		$json = json_encode($answer, JSON_THROW_ON_ERROR);
		foreach (['alice', 'bob', 'ownership', 'ownerDisplayName', 'createdBy', 'lastEditBy', 'onSharePermissions', 'dataByAlias', 'createdAt', 'uuid', 'emoji'] as $never) {
			self::assertStringNotContainsString($never, $json, $never);
		}
	}

	#[DataProvider('versions')]
	public function testTheListNamesHerTablesByIdAndTitle(string $version): void {
		$answer = $this->read($this->provider($version), []);
		self::assertSame([self::API . '/tables'], $this->asked);
		self::assertSame([['id' => 1, 'title' => 'Suppliers'], ['id' => 2, 'title' => 'Private numbers']], $answer['tables']);
		self::assertTrue($answer['complete']);
		self::assertSame(0, $answer['withheld']);
		self::assertNothingElse($answer);
	}

	/** A table gives its columns and its first 100 rows; the app is asked for 101, to tell whether there are more. */
	#[DataProvider('versions')]
	public function testATableGivesItsColumnsAndRows(string $version): void {
		$answer = $this->read($this->provider($version), ['tableId' => 1]);
		self::assertSame([self::API . '/tables', self::API . '/tables/1/columns', self::API . '/tables/1/rows?limit=101&offset=0'], $this->asked);
		self::assertSame(['id' => 1, 'title' => 'Suppliers'], $answer['table']);
		self::assertSame([['id' => 1, 'title' => 'Name', 'type' => 'text-line'], ['id' => 2, 'title' => 'Amount', 'type' => 'number']], $answer['columns']);
		self::assertCount(100, $answer['rows']);
		self::assertSame(['id' => 1, 'cells' => [['column' => 1, 'value' => 'Supplier 000'], ['column' => 2, 'value' => 0]]], $answer['rows'][0]);
		self::assertFalse($answer['complete']);
		self::assertSame('The table has more rows than the 100 shown. Ask again with offset 100 to go on.', $answer['note']);
		self::assertNothingElse($answer);
	}

	/** offset goes on from the last row given. */
	public function testOffsetContinuesTheRows(): void {
		$answer = $this->read($this->provider('2.5.0'), ['tableId' => 1, 'offset' => 100]);
		self::assertContains(self::API . '/tables/1/rows?limit=101&offset=100', $this->asked);
		self::assertSame(range(101, 120), array_column($answer['rows'], 'id'));
		self::assertTrue($answer['complete']);
		self::assertNull($answer['note']);
	}

	/** Bob's list has his own table and the one Alice shares with him; her private table is refused before its rows. */
	#[DataProvider('versions')]
	public function testBobReadsTheSharedTableAndNotAlicesPrivateOne(string $version): void {
		self::assertSame([3, 1], array_column($this->read($this->provider($version, 'bob'), [])['tables'], 'id'));
		self::assertSame('Suppliers', $this->read($this->provider($version, 'bob'), ['tableId' => 1])['table']['title']);
		$this->asked = [];
		self::assertSame(404, $this->refused(fn () => $this->read($this->provider($version, 'bob'), ['tableId' => 2])));
		self::assertSame([self::API . '/tables'], $this->asked);
	}

	/** Long rows: fewer rows are given so the answer stays below the size, and offset goes on from the last one. */
	public function testLongRowsGiveFewerRows(): void {
		$rows = self::rows('2.5.0', 120, 1, static fn (int $i): string => $i . ' ' . str_repeat('x', 5000));
		$answer = $this->read($this->provider('2.5.0', rows: $rows), ['tableId' => 1]);
		$shown = count($answer['rows']);
		self::assertGreaterThan(5, $shown);
		self::assertLessThan(100, $shown);
		self::assertSame(range(1, $shown), array_column($answer['rows'], 'id'));
		self::assertLessThanOrEqual(NativeList::BYTES + 10000, strlen(json_encode($answer, JSON_THROW_ON_ERROR)));
		self::assertFalse($answer['complete']);
		self::assertSame('The table has more rows than the ' . $shown . ' shown, as more do not fit in one answer. Ask again with offset ' . $shown . ' to go on.', $answer['note']);
		$next = $this->read($this->provider('2.5.0', rows: $rows), ['tableId' => 1, 'offset' => $shown]);
		self::assertSame($shown + 1, $next['rows'][0]['id']);
	}

	/** One cell larger than one answer is cut, ends with "…", and the note says so; the page is never refused. */
	public function testACellLargerThanTheAnswerIsCut(): void {
		$rows = self::rows('2.5.0', 3, 1, static fn (int $i): string => $i === 1 ? str_repeat('y', 300000) : 'Short ' . $i);
		$answer = $this->read($this->provider('2.5.0', rows: $rows), ['tableId' => 1]);
		self::assertSame([1], array_column($answer['rows'], 'id'));
		$cell = $answer['rows'][0]['cells'][0]['value'];
		self::assertStringEndsWith('…', $cell);
		self::assertLessThan(300000, mb_strlen($cell));
		self::assertLessThanOrEqual(NativeList::BYTES + 10000, strlen(json_encode($answer, JSON_THROW_ON_ERROR)));
		self::assertSame('The table has more rows than the 1 shown, as more do not fit in one answer. Ask again with offset 1 to go on. '
			. 'Long cells in row 1 are cut, and end with "…".', $answer['note']);
	}

	/** A people column is named, but its cells are not shown: they hold user IDs. A selection shows its labels. */
	public function testPeopleCellsAreLeftOutAndSelectionsAreNamed(): void {
		$columns = self::recorded('2.5.0', 'columns');
		$columns[] = ['id' => 3, 'tableId' => 1, 'title' => 'Owner', 'type' => 'usergroup', 'subtype' => ''] + $columns[0];
		$columns[] = ['id' => 4, 'tableId' => 1, 'title' => 'Stage', 'type' => 'selection', 'subtype' => 'multi',
			'selectionOptions' => [['id' => 1, 'label' => 'Offer'], ['id' => 2, 'label' => 'Order']]] + $columns[0];
		$rows = array_map(static fn (array $row): array => ['data' => [...$row['data'], ['columnId' => 3, 'value' => [['id' => 'bob', 'type' => 0, 'displayName' => 'Bob']]],
			['columnId' => 4, 'value' => [2, 1]]]] + $row, self::rows('2.5.0', 2));
		$answer = $this->read($this->provider('2.5.0', rows: $rows, columns: $columns), ['tableId' => 1]);
		self::assertSame(['id' => 3, 'title' => 'Owner', 'type' => 'usergroup'], $answer['columns'][2]);
		self::assertSame([['column' => 1, 'value' => 'Supplier 000'], ['column' => 2, 'value' => 0], ['column' => 4, 'value' => ['Order', 'Offer']]], $answer['rows'][0]['cells']);
		self::assertSame('The cells of people columns are not shown.', $answer['note']);
		self::assertNothingElse($answer);
	}

	/**
	 * Tables keeps a single choice as its option ID in a string, and a check as "true" or "false". A cell of a kind this
	 * read does not know (a list in a text column) is left out with a note; the page is still answered.
	 */
	public function testASingleChoiceIsNamedAndAnUnknownCellIsLeftOut(): void {
		$columns = self::recorded('2.5.0', 'columns');
		$columns[] = ['id' => 3, 'tableId' => 1, 'title' => 'Stage', 'type' => 'selection', 'subtype' => '',
			'selectionOptions' => [['id' => 1, 'label' => 'Offer'], ['id' => 2, 'label' => 'Order']]] + $columns[0];
		$columns[] = ['id' => 4, 'tableId' => 1, 'title' => 'Paid', 'type' => 'selection', 'subtype' => 'check', 'selectionOptions' => []] + $columns[0];
		$rows = self::rows('2.5.0', 2);
		$rows[0]['data'] = [['columnId' => 1, 'value' => ['nested' => 'x']], ['columnId' => 3, 'value' => '2'], ['columnId' => 4, 'value' => 'true']];
		$rows[1]['data'] = [['columnId' => 3, 'value' => '7']];
		$answer = $this->read($this->provider('2.5.0', rows: $rows, columns: $columns), ['tableId' => 1]);
		self::assertSame([['column' => 3, 'value' => 'Order'], ['column' => 4, 'value' => 'true']], $answer['rows'][0]['cells']);
		self::assertSame([['column' => 3, 'value' => '7']], $answer['rows'][1]['cells']);
		self::assertSame('Some cells hold a kind of value this tool does not read, and are not shown.', $answer['note']);
		self::assertNothingElse($answer);
	}

	/** With "personal", the read tool is offered and no write tool, in every version. */
	#[DataProvider('versions')]
	public function testPersonalOffersTheReadTool(string $version): void {
		$capabilities = $this->provider($version)->capabilities();
		self::assertSame([['tables', ['nc_tables_read'], false]], array_map(static fn (array $c) => [$c['provider'], $c['tools'], $c['canWrite']], $capabilities));
	}

	/** A table outside the configured IDs is refused, and left out of the list as withheld. */
	public function testATableOutsideTheConfiguredIdsIsRefused(): void {
		$list = $this->read($this->provider('2.5.0', collections: ['1']), []);
		self::assertSame([1], array_column($list['tables'], 'id'));
		self::assertSame(1, $list['withheld']);
		self::assertSame(403, $this->refused(fn () => $this->read($this->provider('2.5.0', collections: ['1']), ['tableId' => 2])));
	}

	public static function arguments(): array {
		return ['an unknown value' => [['tableId' => 1, 'viewId' => 2]], 'offset without a table' => [['offset' => 100]], 'a negative offset' => [['tableId' => 1, 'offset' => -1]],
			'offset as text' => [['tableId' => 1, 'offset' => '100']], 'tableId as text' => [['tableId' => '1']]];
	}

	#[DataProvider('arguments')]
	public function testOtherValuesAreRefusedBeforeTheAppIsAsked(array $args): void {
		self::assertSame(400, $this->refused(fn () => $this->read($this->provider('2.5.0'), $args)));
		self::assertSame([], $this->asked);
	}
}
