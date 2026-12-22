<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\ContentAuthority;
use OCA\FadenstackAgent\Providers\ContentPlan;
use OCA\FadenstackAgent\Providers\NativeApiBridge;
use OCA\FadenstackAgent\Providers\NativeList;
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
 * Reading Forms: the forms a person owns and those shared with them, and one form's questions and options. Only the
 * named fields leave the server: never the answers or their number, the people a form is shared with, user IDs or the
 * form's link. Input: the answers recorded from each tested Forms version.
 */
final class FormsReadTest extends TestCase {
	private const BASE = '/ocs/v2.php/apps/forms/api/v3/forms';
	private const FIELDS = ['id', 'title', 'state', 'expires'];

	/** @var list<string> the paths the app was asked for */
	private array $asked = [];

	public static function versions(): array {
		return ['5.3.11' => ['5.3.11'], '5.5.1' => ['5.5.1']];
	}

	private static function recorded(string $version, string $name): array {
		$path = __DIR__ . '/../fixtures/native-apps/forms/' . $version . '/' . $name . '.json';
		return json_decode((string)file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
	}

	/** The list entries of a recorded list. */
	private static function entries(string $version, string $name): array {
		return self::recorded($version, $name)['body']['ocs']['data'];
	}

	private static function ocs(mixed $data): array {
		return ['ocs' => ['meta' => ['status' => 'ok', 'statuscode' => 200, 'message' => 'OK'], 'data' => $data]];
	}

	/**
	 * The app as recorded, for `$actor`: their own forms, the forms shared with them, and each form by its ID
	 * (`$forms`: ID => [status, body]). Any other path is not found.
	 */
	private function plan(string $version, string $actor, array $owned, array $shared, array $forms = []): ContentPlan {
		$scope = ['revision' => 'forms-read', 'sources' => [['kind' => 'user-files']], 'destinations' => [],
			'tools' => ScopePolicy::CONTENT_TOOLS, 'sourceClasses' => ['standard'], 'downstreamPolicy' => 'unverified',
			'destinationAudiences' => [], 'movements' => [], 'classificationDefault' => 'standard'];
		$policy = ['version' => 1, 'forms' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['personal'], 'sourceClass' => 'standard']];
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
		$answers = [self::BASE . '?type=owned' => [200, self::ocs($owned)], self::BASE . '?type=shared' => [200, self::ocs($shared)]];
		foreach ($forms as $id => $answer) {
			$answers[self::BASE . '/' . $id] = $answer;
		}
		$client->method('request')->willReturnCallback(function ($method, $url) use ($answers) {
			$path = substr($url, strlen('https://cloud.test'));
			$this->asked[] = $path;
			[$status, $body] = $answers[$path] ?? [404, self::ocs([])];
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn($status);
			$response->method('getBody')->willReturn(json_encode($body));
			$response->method('getHeader')->willReturn('');
			return $response;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$apps->method('getAppVersion')->willReturnCallback(static fn ($app) => $app === 'forms' ? $version : '');
		$configuration = new Configuration($config);
		$files = new ScopePolicy($config, $this->createMock(IRootFolder::class), $users, $this->createMock(IManager::class));
		$policies = new ProviderPolicy($config, $configuration, $files, $users);
		return new ContentPlan(new ContentAuthority(new NativeApiBridge($config, $clients, $request, $session, $users), $policies, $apps, $users, $config,
			$this->createMock(IAppConfig::class), $this->createMock(IGroupManager::class), $this->createMock(IRootFolder::class), $files), $configuration);
	}

	/** Alice's forms as recorded: two of her own, none shared with her; her form 1 by its ID. */
	private function alice(string $version): ContentPlan {
		$form = self::recorded($version, 'form');
		return $this->plan($version, 'alice', self::entries($version, 'owned'), [], [1 => [$form['status'], $form['body']]]);
	}

	/** Bob's forms as recorded: none of his own, Alice's form 1 shared with him; her form 2 refused (403). */
	private function bob(string $version): ContentPlan {
		$form = self::recorded($version, 'form');
		$private = self::recorded($version, 'form-bob-private');
		return $this->plan($version, 'bob', [], self::entries($version, 'shared-bob'),
			[1 => [$form['status'], $form['body']], 2 => [$private['status'], $private['body']]]);
	}

	private function refused(callable $read): int {
		try {
			$read();
		} catch (Problem $problem) {
			return $problem->status;
		}
		self::fail('The read was not refused.');
	}

	/** Without the answers, their number, the link, user IDs and lock data; the app is asked for the two lists only. */
	private static function assertNothingElse(array $answer): void {
		$json = json_encode(array_diff_key($answer, ['resource' => true]), JSON_THROW_ON_ERROR);
		foreach (['fixture-form-link', 'submission', 'lockedBy', 'lockedUntil', 'ownerId', 'alice', 'bob', 'Bob', 'permissions', 'shares', 'hash', 'access'] as $never) {
			self::assertStringNotContainsString($never, $json, $never);
		}
	}

	#[DataProvider('versions')]
	public function testTheListNamesHerOwnFormsByTheNamedFieldsOnly(string $version): void {
		$answer = $this->alice($version)->read('forms', []);
		self::assertSame([self::BASE . '?type=owned', self::BASE . '?type=shared'], array_values(array_unique($this->asked)));
		self::assertSame([['id' => 1, 'title' => 'Lunch order', 'state' => 'active', 'expires' => null], ['id' => 2, 'title' => '', 'state' => 'active', 'expires' => null]],
			$answer['forms']);
		self::assertTrue($answer['complete']);
		self::assertSame(0, $answer['withheld']);
		self::assertNull($answer['note']);
		self::assertNothingElse($answer);
	}

	#[DataProvider('versions')]
	public function testBobsListHasTheFormSharedWithHim(string $version): void {
		$answer = $this->bob($version)->read('forms', []);
		self::assertSame([['id' => 1, 'title' => 'Lunch order', 'state' => 'active', 'expires' => null]], $answer['forms']);
		self::assertNothingElse($answer);
	}

	#[DataProvider('versions')]
	public function testAFormGivesItsQuestionsAndOptions(string $version): void {
		$answer = $this->alice($version)->read('forms', ['formId' => 1]);
		self::assertSame(['id' => 1, 'title' => 'Lunch order', 'state' => 'active', 'expires' => null, 'questions' => [
			['question' => 'Which menu?', 'type' => 'multiple_unique', 'required' => false, 'options' => ['Soup', 'Salad']],
			['question' => 'Allergies?', 'type' => 'short', 'required' => false, 'options' => []],
		]], $answer['form']);
		self::assertNothingElse($answer);
		self::assertStringNotContainsString('For the workshop', json_encode($answer['form'], JSON_THROW_ON_ERROR));
	}

	/** Bob reads the form shared with him; Alice's private form is refused before the app is asked for it. */
	#[DataProvider('versions')]
	public function testBobReadsTheSharedFormAndNotAlicesPrivateOne(string $version): void {
		self::assertSame('Lunch order', $this->bob($version)->read('forms', ['formId' => 1])['form']['title']);
		$this->asked = [];
		self::assertSame(403, $this->refused(fn () => $this->bob($version)->read('forms', ['formId' => 2])));
		self::assertNotContains(self::BASE . '/2', $this->asked);
	}

	/** Alice's form 1 as recorded, with these questions. */
	private function long(array $questions): ContentPlan {
		$form = self::recorded('5.5.1', 'form');
		$form['body']['ocs']['data']['questions'] = $questions;
		return $this->plan('5.5.1', 'alice', self::entries('5.5.1', 'owned'), [], [1 => [200, $form['body']]]);
	}

	private static function question(int $i, string $text, array $options = []): array {
		return ['id' => $i, 'formId' => 1, 'order' => $i, 'type' => 'multiple', 'isRequired' => false, 'text' => $text, 'name' => '', 'description' => '', 'extraSettings' => [],
			'options' => array_map(static fn (int $j, string $text): array => ['id' => $i * 10000 + $j, 'questionId' => $i, 'order' => $j, 'text' => $text], array_keys($options), $options)];
	}

	/** A form with more questions than fit in one answer gives the first ones that fit, in order, and the note says so. */
	public function testAFormTooLongForOneAnswerGivesItsFirstQuestions(): void {
		// One answer is as large as one part of a note, so the chat keeps it with the next question.
		self::assertSame(50000, NativeList::BYTES);
		$questions = array_map(static fn (int $i): array => self::question($i, $i . ' ' . str_repeat('q', 2040)), range(1, 200));
		$answer = $this->long($questions)->read('forms', ['formId' => 1]);
		$shown = count($answer['form']['questions']);
		self::assertGreaterThan(10, $shown);
		self::assertLessThan(200, $shown);
		self::assertSame(range(1, $shown), array_map(static fn (array $q): int => (int)$q['question'], $answer['form']['questions']));
		self::assertLessThanOrEqual(NativeList::BYTES, strlen(json_encode(array_diff_key($answer, ['resource' => true]), JSON_THROW_ON_ERROR)));
		self::assertFalse($answer['complete']);
		self::assertSame('This form has 200 questions. The first ' . $shown . ' are shown, as more do not fit in one answer.', $answer['note']);
	}

	/** One question with more options than fit: its first options are shown, and the note says so. */
	public function testAQuestionWithTooManyOptionsGivesItsFirstOptions(): void {
		$answer = $this->long([self::question(1, 'Which day?', array_map(static fn (int $j): string => $j . ' ' . str_repeat('o', 1018), range(1, 1000))),
			self::question(2, 'Anything else?')])->read('forms', ['formId' => 1]);
		self::assertCount(1, $answer['form']['questions']);
		$options = $answer['form']['questions'][0]['options'];
		self::assertGreaterThan(10, count($options));
		self::assertLessThan(1000, count($options));
		self::assertLessThanOrEqual(NativeList::BYTES, strlen(json_encode(array_diff_key($answer, ['resource' => true]), JSON_THROW_ON_ERROR)));
		self::assertFalse($answer['complete']);
		self::assertSame('This form has 2 questions. The first 1 are shown, as more do not fit in one answer. Question 1 has 1000 options. The first '
			. count($options) . ' are shown.', $answer['note']);
	}

	public function testAFormThatFitsIsComplete(): void {
		$answer = $this->alice('5.5.1')->read('forms', ['formId' => 1]);
		self::assertTrue($answer['complete']);
		self::assertNull($answer['note']);
	}

	/** The forms changed last come first; more than 50 are answered in part. */
	public function testManyFormsAreAnsweredInPart(): void {
		$shape = self::entries('5.5.1', 'owned')[0];
		$owned = array_map(static fn (int $i): array => ['id' => 100 + $i, 'title' => 'Form ' . $i, 'lastUpdated' => 1797900000 + $i] + $shape, range(1, 60));
		$answer = $this->plan('5.5.1', 'alice', $owned, [])->read('forms', []);
		self::assertCount(50, $answer['forms']);
		self::assertSame('Form 60', $answer['forms'][0]['title']);
		self::assertFalse($answer['complete']);
		self::assertSame('There are more forms than the 50 shown, which are the ones changed last. Ask for a form by its formId.', $answer['note']);
	}

	/** A form shared with the person and their own form of the same ID are one entry. */
	public function testAFormInBothListsIsListedOnce(): void {
		$owned = self::entries('5.5.1', 'owned');
		self::assertSame([1, 2], array_column($this->plan('5.5.1', 'alice', $owned, [$owned[0]])->read('forms', [])['forms'], 'id'));
	}

	/** A state number the app adds later is "unknown": the list is still answered. */
	public function testTheStateAndTheExpiryAreNamed(): void {
		$shape = self::entries('5.5.1', 'owned')[0];
		$owned = [['id' => 7, 'state' => 1, 'expires' => 1797900000] + $shape, ['id' => 8, 'state' => 2] + $shape, ['id' => 9, 'state' => 7] + $shape];
		$forms = $this->plan('5.5.1', 'alice', $owned, [])->read('forms', [])['forms'];
		self::assertSame([['closed', '2026-12-22T00:40:00Z'], ['archived', null], ['unknown', null]], array_map(static fn ($f) => [$f['state'], $f['expires']], $forms));
	}

	/** A form ID not in the two lists names the next step; a form ID that is not a number too. */
	public function testAnIdNotInTheListNamesTheNextStep(): void {
		$owned = self::entries('5.5.1', 'owned');
		self::assertSame([403, 'This form is not among your forms. Call the tool without formId to get the list with the IDs.'],
			self::problem(fn () => $this->plan('5.5.1', 'alice', $owned, [])->read('forms', ['formId' => 999])));
		self::assertSame([400, 'Use the ID from the list, as a number. Call the tool without formId to get the list.'],
			self::problem(fn () => $this->plan('5.5.1', 'alice', $owned, [])->read('forms', ['formId' => '7'])));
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

	/** A form whose expiry is below 0 or out of range is listed without one. */
	public function testAFormWithAnOddExpiryIsListed(): void {
		$shape = self::entries('5.5.1', 'owned')[0];
		$owned = [['id' => 7, 'expires' => -1] + $shape, ['id' => 8, 'expires' => PHP_INT_MAX] + $shape];
		$forms = $this->plan('5.5.1', 'alice', $owned, [])->read('forms', [])['forms'];
		self::assertSame([[7, null], [8, null]], array_map(static fn ($f) => [$f['id'], $f['expires']], $forms));
	}

	public static function unexpected(): array {
		return ['a state that is not a number' => [['state' => 'open']], 'a title that is not text' => [['title' => 5]], 'no ID' => [['id' => null]]];
	}

	/** An entry of another shape is refused, in every version. */
	#[DataProvider('unexpected')]
	public function testAnUnexpectedShapeIsRefused(array $change): void {
		$owned = [array_merge(self::entries('5.5.1', 'owned')[0], $change)];
		self::assertSame(503, $this->refused(fn () => $this->plan('5.5.1', 'alice', $owned, [])->read('forms', [])));
	}

	public function testUnknownArgumentsAreRefused(): void {
		self::assertSame(400, $this->refused(fn () => $this->alice('5.5.1')->read('forms', ['formId' => 1, 'answers' => true])));
		self::assertSame(400, $this->refused(fn () => $this->alice('5.5.1')->read('forms', ['formId' => 'one'])));
	}
}
