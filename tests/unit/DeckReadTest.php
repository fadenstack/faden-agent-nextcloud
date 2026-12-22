<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\NativeApiBridge;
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
 * Reading Deck: the person's boards are the ones Deck lists for them now; a board gives its lists and up to 50 cards
 * without their text; one card gives its text. Only named fields reach the AI. Input: the answers recorded from each
 * tested Deck version.
 */
final class DeckReadTest extends TestCase {
	private const API = '/apps/deck/api/v1.0';
	private const CARD = ['id', 'title', 'stackId', 'due', 'done', 'labels', 'assigned'];

	/** @var list<string> the paths the app was asked for */
	private array $asked = [];

	public static function versions(): array {
		return ['1.16.9' => ['1.16.9'], '1.17.8' => ['1.17.8'], '1.18.7' => ['1.18.7'], '1.19.0' => ['1.19.0'], '1.19.3' => ['1.19.3']];
	}

	private static function recorded(string $version, string $name): mixed {
		$path = __DIR__ . '/../fixtures/native-apps/deck/' . $version . '/' . $name . '.json';
		return json_decode((string)file_get_contents($path), true, 64, JSON_THROW_ON_ERROR)['body'];
	}

	/** The recorded answers of a version, by path; `$changes` replaces or adds answers. */
	private static function answers(string $version, array $changes = []): array {
		return [self::API . '/boards' => self::recorded($version, 'boards'), self::API . '/boards/2/stacks' => self::recorded($version, 'stacks'),
			self::API . '/boards/2/stacks/5/cards/6' => self::recorded($version, 'card'), ...$changes];
	}

	/** Board 2 with one list of `$count` cards of the recorded shape. */
	private static function manyCards(string $version, int $count): array {
		$stacks = self::recorded($version, 'stacks');
		$card = $stacks[0]['cards'][0];
		$stacks[0]['cards'] = $count === 0 ? [] : array_map(static fn (int $i): array => ['id' => 100 + $i, 'title' => 'Card ' . $i, 'order' => $i] + $card, range(1, $count));
		return [$stacks[0]];
	}

	/** `$tools`: the tools of the administrator's scope; null: the tools of the apps turned on. */
	private function provider(string $version, array $answers, array $collections = ['personal'], ?array $tools = null): StructuredProvider {
		$settings = ['integration_enabled' => '1', 'development' => '1', 'provider_reads_enabled' => '1', 'server_url' => 'https://cloud.test', 'agent' => 'test',
			'provider_policy' => json_encode(['version' => 1, 'deck' => ['enabled' => true, 'writesEnabled' => false, 'collections' => $collections, 'sourceClass' => 'standard']])];
		if ($tools !== null) {
			$settings['scope_policy'] = json_encode(['revision' => 'no-read-tool', 'sources' => [['kind' => 'user-files']], 'destinations' => [], 'tools' => $tools,
				'sourceClasses' => ['standard'], 'downstreamPolicy' => 'unverified', 'destinationAudiences' => [], 'movements' => [], 'classificationDefault' => 'standard', 'classificationRules' => []]);
		}
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default = '') => $settings[$key] ?? $default);
		$config->method('getSystemValueString')->willReturn('https://cloud.test');
		$users = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$users->method('getUser')->willReturn($user);
		$session = $this->createMock(ISession::class);
		$session->method('getId')->willReturn('native-session');
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn ($name) => $name === 'Cookie' ? 'session=synthetic-only' : 'synthetic-csrf');
		$clients = $this->createMock(IClientService::class);
		$client = $this->createMock(IClient::class);
		$clients->method('newClient')->willReturn($client);
		$client->method('request')->willReturnCallback(function ($method, $url) use ($answers): IResponse {
			// An app's route comes through index.php (NativeApiBridge::entry).
			$path = preg_replace('~^/index\.php(?=/apps/)~', '', substr($url, strlen('https://cloud.test')));
			$this->asked[] = $path;
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn(isset($answers[$path]) ? 200 : 403);
			$response->method('getBody')->willReturn(json_encode($answers[$path] ?? ['status' => 403, 'message' => 'Permission denied']));
			$response->method('getHeader')->willReturnCallback(static fn ($name) => $name === 'Content-Type' ? 'application/json' : '');
			return $response;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$apps->method('getAppVersion')->willReturnCallback(static fn ($app) => $app === 'deck' ? $version : '');
		$configuration = new Configuration($config);
		$policy = new ProviderPolicy($config, $configuration, new ScopePolicy($config, $this->createMock(IRootFolder::class), $users, $this->createMock(IManager::class)), $users);
		$class = new \ReflectionClass(StructuredProvider::class);
		$provider = $class->newInstanceWithoutConstructor();
		$class->getProperty('native')->setValue($provider, new StructuredAuthority(new NativeApiBridge($config, $clients, $request, $session, $users), $policy, $apps, $users));
		$class->getProperty('configuration')->setValue($provider, $configuration);
		return $provider;
	}

	private function refused(callable $read, int $status, string $message): void {
		try {
			$read();
			self::fail('The read was not refused.');
		} catch (Problem $problem) {
			self::assertSame([$status, $message], [$problem->status, $problem->getMessage()]);
		}
	}

	private static function assertNoPrivateField(array $answer): void {
		$json = json_encode($answer, JSON_THROW_ON_ERROR);
		foreach (['"alice"', '"bob"', 'primaryKey', 'uid', 'acl', 'shareToken', 'ETag', 'owner', 'permissions', 'overdue', 'commentsUnread', 'description', 'Room 12'] as $never) {
			self::assertStringNotContainsString($never, $json, $never);
		}
	}

	/** Without a value: the boards Deck lists for the person now, by ID and title. */
	#[DataProvider('versions')]
	public function testTheBoardsAreTheOnesDeckListsForThePerson(string $version): void {
		$answer = $this->provider($version, self::answers($version))->read('deck', 0, [])['snapshot'];
		self::assertSame([self::API . '/boards'], $this->asked);
		self::assertSame([['id' => 1, 'title' => 'Welcome to Nextcloud Deck!'], ['id' => 2, 'title' => 'Launch'], ['id' => 3, 'title' => 'Private plan']], $answer['boards']);
		self::assertSame([true, 0, null], [$answer['complete'], $answer['withheld'], $answer['note']]);
		self::assertNoPrivateField($answer);
	}

	/** A board Deck does not list for the person is refused, and Deck is not asked for it. */
	#[DataProvider('versions')]
	public function testABoardOfSomeoneElseIsRefused(string $version): void {
		$provider = $this->provider($version, self::answers($version, [self::API . '/boards' => self::recorded($version, 'boards-bob')]));
		self::assertSame([5, 2], array_column($provider->read('deck', 0, [])['snapshot']['boards'], 'id'));
		// Someone else's board and one that does not exist give the same answer.
		$this->refused(fn () => $provider->read('deck', 0, ['boardId' => 3]), 404, 'This board is not among your boards. Call the tool without boardId to get the list with the IDs.');
		$this->refused(fn () => $provider->read('deck', 0, ['boardId' => 999]), 404, 'This board is not among your boards. Call the tool without boardId to get the list with the IDs.');
		$this->refused(fn () => $provider->read('deck', 0, ['boardId' => 3, 'cardId' => 6]), 404, 'This board is not among your boards. Call the tool without boardId to get the list with the IDs.');
		self::assertSame([], array_values(array_filter($this->asked, static fn (string $path) => str_contains($path, '/boards/3'))));
	}

	/** A board in the trash is left out and refused. */
	public function testABoardInTheTrashIsLeftOut(): void {
		$boards = self::recorded('1.19.3', 'boards');
		$boards[1]['deletedAt'] = 1797899999;
		$provider = $this->provider('1.19.3', self::answers('1.19.3', [self::API . '/boards' => $boards]));
		self::assertSame([1, 3], array_column($provider->read('deck', 0, [])['snapshot']['boards'], 'id'));
		$this->refused(fn () => $provider->read('deck', 0, ['boardId' => 2]), 404, 'This board is not among your boards. Call the tool without boardId to get the list with the IDs.');
	}

	/** An administrator can still narrow it to listed boards; the others are withheld and refused. */
	public function testAnAdministratorCanNarrowItToListedBoards(): void {
		$provider = $this->provider('1.19.3', self::answers('1.19.3'), ['2']);
		$answer = $provider->read('deck', 0, [])['snapshot'];
		self::assertSame([['id' => 2, 'title' => 'Launch']], $answer['boards']);
		self::assertSame(2, $answer['withheld']);
		self::assertSame('2 entries are not shown, because the configured policy does not let the assistant read them.', $answer['note']);
		$this->refused(fn () => $provider->read('deck', 0, ['boardId' => 3]), 403, 'This board is outside the configured scope.');
		self::assertSame('Launch', $provider->read('deck', 0, ['boardId' => 2])['snapshot']['board']['title']);
	}

	/** A board: its lists and cards with the named fields, without the cards' text. */
	#[DataProvider('versions')]
	public function testABoardHasItsListsAndCardsWithoutTheirText(string $version): void {
		$answer = $this->provider($version, self::answers($version))->read('deck', 0, ['boardId' => 2])['snapshot'];
		self::assertSame([self::API . '/boards', self::API . '/boards/2/stacks'], $this->asked);
		self::assertSame(['id' => 2, 'title' => 'Launch'], $answer['board']);
		self::assertSame([['id' => 5, 'title' => 'To do'], ['id' => 6, 'title' => 'Done']], $answer['stacks']);
		self::assertSame(['id' => 6, 'title' => 'Book the room', 'stackId' => 5, 'due' => '2027-01-11T09:00:00Z', 'done' => null, 'labels' => [], 'assigned' => ['Bob']], $answer['cards'][0]);
		foreach ($answer['cards'] as $card) {
			self::assertSame(self::CARD, array_keys($card));
		}
		self::assertSame([true, 0, null], [$answer['complete'], $answer['withheld'], $answer['note']]);
		self::assertNoPrivateField($answer);
	}

	/** stackId narrows the board to one of its lists; a list of another board is refused. */
	public function testAListNarrowsTheBoard(): void {
		$provider = $this->provider('1.19.3', self::answers('1.19.3'));
		$answer = $provider->read('deck', 0, ['boardId' => 2, 'stackId' => 6])['snapshot'];
		self::assertSame([['id' => 6, 'title' => 'Done']], $answer['stacks']);
		self::assertSame([6], array_unique(array_column($answer['cards'], 'stackId')));
		$this->refused(fn () => $provider->read('deck', 0, ['boardId' => 2, 'stackId' => 99]), 404, 'This list is not on the board. Call the tool with boardId only to get the list with the IDs.');
		$this->refused(fn () => $provider->read('deck', 0, ['stackId' => 6]), 400, 'Ask for a list together with its boardId.');
	}

	public static function counts(): array {
		return ['none' => [0, 0, true], 'the limit' => [50, 50, true], 'one more' => [51, 50, false], 'many' => [300, 50, false]];
	}

	/** A board with many cards is answered in part, with a note on how to narrow it. */
	#[DataProvider('counts')]
	public function testManyCardsAreAnsweredInPart(int $count, int $shown, bool $complete): void {
		$answer = $this->provider('1.19.3', self::answers('1.19.3', [self::API . '/boards/2/stacks' => self::manyCards('1.19.3', $count)]))->read('deck', 0, ['boardId' => 2])['snapshot'];
		self::assertCount($shown, $answer['cards']);
		self::assertSame($complete, $answer['complete']);
		self::assertSame($complete ? null : 'The board has more cards than the 50 shown. Ask for one list with stackId, or for a card by its ID.', $answer['note']);
	}

	/** One card: the named fields and its text. */
	#[DataProvider('versions')]
	public function testACardHasItsText(string $version): void {
		$answer = $this->provider($version, self::answers($version))->read('deck', 0, ['boardId' => 2, 'cardId' => 6])['snapshot'];
		self::assertSame([self::API . '/boards', self::API . '/boards/2/stacks', self::API . '/boards/2/stacks/5/cards/6'], $this->asked);
		self::assertSame(['id' => 2, 'title' => 'Launch'], $answer['board']);
		self::assertSame(['id' => 6, 'title' => 'Book the room', 'stackId' => 5, 'due' => '2027-01-11T09:00:00Z', 'done' => null, 'labels' => [], 'assigned' => ['Bob'],
			'text' => 'Room 12, from 9 to 11.'], $answer['card']);
		self::assertSame([true, 0, null], [$answer['complete'], $answer['withheld'], $answer['note']]);
	}

	public function testACardNeedsItsBoardAndMustBeOnIt(): void {
		$provider = $this->provider('1.19.3', self::answers('1.19.3'));
		$this->refused(fn () => $provider->read('deck', 0, ['cardId' => 6]), 400, 'Ask for a card together with its boardId.');
		$this->refused(fn () => $provider->read('deck', 0, ['boardId' => 2, 'cardId' => 99]), 404, 'This card is not on the board. Call the tool with boardId only to get the list with the IDs.');
		$this->refused(fn () => $provider->read('deck', 0, ['boardId' => 'two']), 400, 'Use the ID from the list, as a number. Call the tool without boardId to get the list.');
		$this->refused(fn () => $provider->read('deck', 0, ['boardId' => 2, 'cardId' => 0]), 400, 'Use the ID from the list, as a number. Call the tool without cardId to get the list.');
		$this->refused(fn () => $provider->read('deck', 0, ['board' => 2]), 400, 'Use only boardId, stackId and cardId.');
	}

	/** Labels by title and assigned people by display name only: no user IDs, colours or label IDs. */
	public function testLabelsAndAssignedPeopleAreNamedOnly(): void {
		$stacks = self::recorded('1.19.3', 'stacks');
		$label = self::recorded('1.19.3', 'boards')[1]['labels'][0] ?? ['id' => 6, 'title' => 'Finished', 'color' => '31CC7C', 'boardId' => 2, 'cardId' => null, 'lastModified' => 0, 'ETag' => 'x'];
		$stacks[0]['cards'][0]['labels'] = [['title' => 'Finished', 'cardId' => 6] + $label];
		$stacks[0]['cards'][0]['assignedUsers'][] = ['id' => 2, 'participant' => ['primaryKey' => 'staff', 'uid' => 'staff', 'displayname' => 'Staff', 'type' => 1], 'cardId' => 6, 'type' => 1];
		$card = $this->provider('1.19.3', self::answers('1.19.3', [self::API . '/boards/2/stacks' => $stacks]))->read('deck', 0, ['boardId' => 2])['snapshot']['cards'][0];
		self::assertSame(['Finished'], $card['labels']);
		self::assertSame(['Bob', 'Staff'], $card['assigned']);
		self::assertStringNotContainsString('31CC7C', json_encode($card, JSON_THROW_ON_ERROR));
	}

	/**
	 * An assigned person without a display name is left out, and a date out of range is null: one odd entry does not stop
	 * the board's answer.
	 */
	public function testAnAssignedPersonWithoutANameIsLeftOutAndAnOddDateIsNull(): void {
		$stacks = self::recorded('1.19.3', 'stacks');
		$stacks[0]['cards'][0]['assignedUsers'][] = ['id' => 3, 'participant' => ['primaryKey' => 'ghost', 'uid' => 'ghost', 'type' => 0], 'cardId' => 6, 'type' => 0];
		$stacks[0]['cards'][0]['assignedUsers'][] = ['id' => 4, 'participant' => ['uid' => 'blank', 'displayname' => 7], 'cardId' => 6, 'type' => 0];
		$stacks[0]['cards'][0]['assignedUsers'][] = 'not a person';
		$stacks[0]['cards'][0]['duedate'] = '0000-01-01T00:00:00+00:00';
		$card = $this->provider('1.19.3', self::answers('1.19.3', [self::API . '/boards/2/stacks' => $stacks]))->read('deck', 0, ['boardId' => 2])['snapshot']['cards'][0];
		self::assertSame(['Bob'], $card['assigned']);
		self::assertNull($card['due']);
		self::assertStringNotContainsString('ghost', json_encode($card, JSON_THROW_ON_ERROR));
	}

	/** The read needs the read tool in the administrator's scope, as the other apps do; it is refused before Deck is asked. */
	public function testTheReadNeedsTheReadToolInTheScope(): void {
		$provider = $this->provider('1.19.3', self::answers('1.19.3'), tools: ScopePolicy::FILE_TOOLS);
		foreach ([[0, []], [0, ['boardId' => 2]], [2, []]] as [$collection, $args]) {
			$this->refused(fn () => $provider->read('deck', $collection, $args), 403, 'This native structured read is outside the administrator tool scope.');
		}
		self::assertSame([], $this->asked);
	}

	/** A whole board without the tool's arguments is not read: it carries more than the tool's named fields. */
	public function testAWholeBoardIsNotReadWithoutTheToolsArguments(): void {
		$this->refused(fn () => $this->provider('1.19.3', self::answers('1.19.3'))->read('deck', 2), 400, 'Ask with the read tool\'s arguments.');
		self::assertSame([], $this->asked);
		$this->refused(fn () => $this->provider('1.19.3', self::answers('1.19.3'))->read('calendar', 0, ['boardId' => 2]), 400, 'Unsupported structured provider.');
	}

	/** Only the named fields count as a change; Deck changes "overdue" and "commentsUnread" on its own. */
	public function testOnlyTheNamedFieldsChangeTheRevision(): void {
		$revision = fn (array $stacks): string => $this->provider('1.19.3', self::answers('1.19.3', [self::API . '/boards/2/stacks' => $stacks]))->read('deck', 0, ['boardId' => 2])['resource']['revision'];
		$stacks = self::recorded('1.19.3', 'stacks');
		$noise = $stacks;
		$noise[0]['cards'][0] = ['overdue' => 3, 'commentsUnread' => 7, 'lastModified' => 1797999999, 'ETag' => 'other', 'description' => 'Other text'] + $noise[0]['cards'][0];
		$title = $stacks;
		$title[0]['cards'][0]['title'] = 'Book the big room';
		self::assertSame($revision($stacks), $revision($noise));
		self::assertNotSame($revision($stacks), $revision($title));
	}

	/** The source of a read names the board and what was asked, so it can be read again the same way. */
	public function testTheSourceCanBeReadAgain(): void {
		$resource = $this->provider('1.19.3', self::answers('1.19.3'))->read('deck', 0, ['boardId' => 2, 'cardId' => 6])['resource'];
		self::assertSame(['deck', '2', '{"boardId":2,"cardId":6}', 'standard', 'unknown'], [$resource['provider'], $resource['collectionId'], $resource['filename'], $resource['sourceClass'], $resource['audience']]);
		$boards = $this->provider('1.19.3', self::answers('1.19.3'))->read('deck', 0, [])['resource'];
		self::assertSame(['personal', '{}'], [$boards['collectionId'], $boards['filename']]);
		self::assertNotSame($resource['resourceId'], $boards['resourceId']);
	}

	/** A named field of another type is refused, in every version. */
	public function testAnUnexpectedShapeIsRefused(): void {
		$stacks = self::recorded('1.19.3', 'stacks');
		$stacks[0]['cards'][0]['title'] = 12;
		$provider = $this->provider('1.19.3', self::answers('1.19.3', [self::API . '/boards/2/stacks' => $stacks]));
		$this->refused(fn () => $provider->read('deck', 0, ['boardId' => 2]), 503, 'The app answered in an unexpected shape.');
	}

	/** With "personal", the read tool is offered and no write tool. */
	public function testPersonalOffersTheReadTool(): void {
		$capabilities = $this->provider('1.19.3', self::answers('1.19.3'))->capabilities();
		self::assertSame([['deck', ['nc_deck_read'], false]], array_map(static fn (array $c) => [$c['provider'], $c['tools'], $c['canWrite']], $capabilities));
	}
}
