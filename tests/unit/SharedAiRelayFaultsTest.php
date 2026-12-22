<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

require_once __DIR__ . '/SharedAiFakes.php';

use OCA\FadenstackAgent\Controller\RelayController;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\FileService;
use OCA\FadenstackAgent\SharedAi\Address;
use OCA\FadenstackAgent\SharedAi\Lease;
use OCA\FadenstackAgent\SharedAi\Leases;
use OCA\FadenstackAgent\SharedAi\RelayProblem;
use OCA\FadenstackAgent\SharedAi\RequestBody;
use OCA\FadenstackAgent\SharedAi\Resolver;
use OCA\FadenstackAgent\SharedAi\Settings;
use OCA\FadenstackAgent\SharedAi\StreamResponse;
use OCA\FadenstackAgent\SharedAi\Upstream;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\ICertificateManager;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\IRemoteHostValidator;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** What Nextcloud's Output would send, kept for the test. */
final class SharedAiFaultOutput implements IOutput {
	public string $body = '';
	/** @var list<string> */
	public array $headers = [];
	public ?int $status = null;
	/** Bytes passed in all; with $tail set, `body` keeps only the last bytes (a 32 MiB answer must not fill the memory). */
	public int $length = 0;
	public bool $tail = false;

	public function setOutput($out) {
		$this->length += strlen($out);
		$this->body = $this->tail ? substr($this->body . $out, -4096) : $this->body . $out;
	}

	public function setReadfile($path) {
		return false;
	}

	public function setHeader($header) {
		$this->headers[] = $header;
		if (preg_match('#^HTTP/\S+ (\d{3})#', $header, $match) === 1) {
			$this->status = (int)$match[1];
		}
	}

	public function getHttpResponseCode() {
		return $this->status ?? 200;
	}

	public function setHttpResponseCode($code) {
		throw new \LogicException('Nextcloud has sent its status line already: http_response_code() has no effect.');
	}

	public function setCookie($name, $value, $expire, $path, $domain, $secure, $httpOnly, $sameSite = 'Lax') {
	}
}

/**
 * Release-gate fault tests for the relay to the administrator's own AI service, against the stand-in service on 127.0.0.1
 * (tests/fixtures/shared-ai/upstream.php, cases fault-*): the service drops the connection mid-answer, ends an answer
 * without [DONE], sends more than the 32 MiB cap or a broken model list; the request caps; the time limits.
 * Each ends in the relay's own code and text, with the lease released once and no key or service detail in the output.
 * ASVS 5.0 V13 (outbound connections), V16.5 (errors without detail), V2.4 (limits).
 */
final class SharedAiRelayFaultsTest extends TestCase {
	private const KEY = 'sk-fault-SECRETSECRETSECRET-4711';
	private const BIG_MARKER = 'shared-ai-faults-big.txt';
	/** @var resource|null */
	private static $server = null;
	private static int $port = 0;
	/** @var list<string> every log line and its context, as JSON */
	private array $logged = [];
	private SharedAiFakes $store;

	public static function setUpBeforeClass(): void {
		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$name = (string)stream_socket_get_name($socket, false);
		fclose($socket);
		self::$port = (int)substr((string)strrchr($name, ':'), 1);
		$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
		self::$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/../fixtures/shared-ai/upstream.php'],
			[0 => ['pipe', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
		for ($i = 0; $i < 100; $i++) {
			$probe = @fsockopen('127.0.0.1', self::$port, $errno, $error, 0.1);
			if ($probe !== false) {
				fclose($probe);
				return;
			}
			usleep(50000);
		}
		self::fail('The stand-in AI service did not start.');
	}

	public static function tearDownAfterClass(): void {
		if (is_resource(self::$server)) {
			proc_terminate(self::$server);
			proc_close(self::$server);
		}
		@unlink(sys_get_temp_dir() . '/' . self::BIG_MARKER);
	}

	/** @return array{0: SharedAiFakes, 1: Settings, 2: Upstream, 3: Address} */
	private function service(string $case): array {
		$store = new SharedAiFakes();
		$settings = new Settings($store->appConfig($this), SharedAiFakes::crypto($this));
		$url = 'http://127.0.0.1:' . self::$port . '/s/' . $case . '/v1';
		$settings->save(['mode' => 'shared', 'url' => $url, 'model' => 'qwen3:4b', 'plainHttp' => true, 'local' => true, 'key' => self::KEY]);
		$store->values['integration_enabled'] = '1';
		$hosts = $this->createMock(IRemoteHostValidator::class);
		$hosts->method('isValid')->willReturn(false);
		$certificates = $this->createMock(ICertificateManager::class);
		$certificates->method('getAbsoluteBundlePath')->willReturn(__FILE__);
		return [$store, $settings, new Upstream($settings, $hosts, $certificates, $store->config($this), new Resolver()), Address::parse($url)];
	}

	private function logger(): LoggerInterface {
		$logger = $this->createMock(LoggerInterface::class);
		foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'] as $level) {
			$logger->method($level)->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
				$this->logged[] = json_encode([(string)$message, $context]);
			});
		}
		return $logger;
	}

	/**
	 * One chat answer through StreamResponse; the lease must be released exactly once, whatever happens.
	 *
	 * @param array<int, mixed> $curl options that win over the relay's own (the relay adds its time limit behind them)
	 */
	private function relay(string $case, bool $sse = true, float $beat = StreamResponse::BEAT, array $curl = [], bool $tail = false): SharedAiFaultOutput {
		[, $settings, $upstream, $address] = $this->service($case);
		$request = RequestBody::chat(json_encode(['model' => 'browser', 'messages' => [['role' => 'user', 'content' => 'Hi']], 'stream' => $sse]), $settings->model(), $settings->kind());
		$prepared = $upstream->prepare($address, $address->route('chat/completions'), $request['body'], $sse);
		$leases = $this->createMock(Leases::class);
		$leases->expects(self::once())->method('release');
		$response = new StreamResponse($curl + $prepared['curl'], $sse, $leases, new Lease(0, 'lease', time()), $prepared['key'], $this->logger(), $beat,
			$request['unmarked']);
		$output = new SharedAiFaultOutput();
		$output->tail = $tail;
		$level = ob_get_level();
		$response->callback($output);
		while (ob_get_level() < $level) {
			ob_start(); // The relay ends every output buffer, as it must in Nextcloud; PHPUnit gets its own back.
		}
		$this->assertClean($output->body . "\n" . implode("\n", $output->headers));
		return $output;
	}

	/** No key, no part of it, and nothing of the service's own address or headers. */
	private function assertClean(string $text): void {
		self::assertStringNotContainsString(self::KEY, $text);
		self::assertStringNotContainsString(substr(self::KEY, 0, 8), $text);
		self::assertStringNotContainsString('127.0.0.1', $text);
		self::assertStringNotContainsString((string)self::$port, $text);
		self::assertStringNotContainsString('internal-gpu-node', $text);
		self::assertStringNotContainsString('X-Upstream-Detail', $text);
	}

	protected function tearDown(): void {
		$this->assertClean(implode("\n", $this->logged));
	}

	/** @return array<string, mixed> the last SSE data event's JSON */
	private static function lastEvent(string $body): array {
		preg_match_all('/^data: (\{.*\})$/m', $body, $events);
		return json_decode((string)end($events[1]), true, 16, JSON_THROW_ON_ERROR);
	}

	private static function headers(Response $response): array {
		return (new \ReflectionProperty(Response::class, 'headers'))->getValue($response);
	}

	// N2a: the service drops the connection in the middle of a streamed answer.

	public function testAServiceThatDropsTheConnectionMidAnswerEndsTheStreamWithTheRelaysUnreachableEvent(): void {
		$output = $this->relay('fault-drop');
		self::assertNull($output->status, 'The 200 was sent with the first bytes.');
		self::assertStringContainsString('"content":"Hello"', $output->body);
		$error = self::lastEvent($output->body)['error'];
		self::assertSame(RelayProblem::UNREACHABLE, $error['code']);
		self::assertSame('The AI service could not be reached.', $error['message']);
		self::assertStringEndsWith("\n\n", $output->body);
		self::assertStringNotContainsString('[DONE]', $output->body, 'The relay does not make up an end.');
	}

	public function testATransferWithoutACurlResultCountsAsBrokenAndNotAsAGoodEnd(): void {
		self::assertSame(CURLE_RECV_ERROR, StreamResponse::result(false));
		self::assertSame(CURLE_RECV_ERROR, StreamResponse::result([]));
		self::assertSame(CURLE_RECV_ERROR, StreamResponse::result(['msg' => CURLMSG_DONE, 'result' => '0']));
		self::assertSame(CURLE_OK, StreamResponse::result(['msg' => CURLMSG_DONE, 'result' => CURLE_OK]));
		self::assertSame(CURLE_OPERATION_TIMEDOUT, StreamResponse::result(['msg' => CURLMSG_DONE, 'result' => CURLE_OPERATION_TIMEDOUT]));
		// After the first bytes, that comes as the relay's error event, as a dropped connection does.
		self::assertSame(RelayProblem::UNREACHABLE, Upstream::transport(StreamResponse::result(false))->reason);
	}

	public function testAServiceThatDropsAnAnswerWithoutStreamingLeavesTheLeaseReleasedAndNoDetail(): void {
		// Not a stream: the body is passed as it comes, and the relay has no place to add an event. Nothing leaks and the lease goes.
		$output = $this->relay('fault-drop', false);
		self::assertNull($output->status);
		self::assertStringNotContainsString('"error"', $output->body);
	}

	// N2b: a streamed answer ends without [DONE].

	public function testAnAnswerThatEndsWithoutDoneIsPassedAsItIsAndTheRelayAddsNoEndAndNoError(): void {
		$output = $this->relay('fault-no-done');
		self::assertNull($output->status);
		self::assertStringContainsString('"content":"Hello"', $output->body);
		self::assertStringContainsString('"content":" half"', $output->body);
		// The relay does not read the events: the missing [DONE] is for the SDK to see. It must not invent one either.
		self::assertStringNotContainsString('[DONE]', $output->body);
		self::assertStringNotContainsString('shared_ai_', $output->body);
	}

	// N2c: a streamed answer goes past the 32 MiB cap.

	public function testAStreamPastTheCapIsStoppedWithTheTooLargeEventAndTheServiceStopsSending(): void {
		$marker = sys_get_temp_dir() . '/' . self::BIG_MARKER;
		@unlink($marker);
		$output = $this->relay('fault-big', true, StreamResponse::BEAT, [], true);
		self::assertNull($output->status);
		self::assertStringContainsString('"code":"' . RelayProblem::TOO_LARGE . '"', $output->body);
		self::assertStringContainsString('"message":"The AI service\'s answer is too large."', $output->body);
		self::assertSame(1, substr_count($output->body, 'shared_ai_'));
		$passed = $output->length;
		self::assertGreaterThan(StreamResponse::MAX_BYTES - 70000, $passed);
		self::assertLessThan(StreamResponse::MAX_BYTES + 2000, $passed, 'Nothing past the cap is passed.');
		// The relay closed the connection: the service sees it and stops before it has sent its 768 pieces.
		$sent = null;
		for ($i = 0; $i < 20 && $sent === null; $i++) {
			$sent = is_file($marker) ? (int)file_get_contents($marker) : null;
			$sent === null && usleep(100000);
		}
		self::assertNotNull($sent, 'The service did not finish.');
		self::assertLessThan(768, $sent);
	}

	/** The error event is a line of its own, also when the answer was cut in the middle of an event (the SDK reads line by line). */
	public function testTheErrorEventAfterAStreamPastTheCapStartsOnALineOfItsOwn(): void {
		$output = $this->relay('fault-big', true, StreamResponse::BEAT, [], true);
		self::assertMatchesRegularExpression('/\n\ndata: \{"error":\{"message":"The AI service\'s answer is too large\./', $output->body,
			'The error event was glued to the end of a cut event line.');
	}

	public function testTheErrorEventAfterAConnectionDroppedInsideAnEventStartsOnALineOfItsOwn(): void {
		$output = $this->relay('fault-drop-mid-event');
		self::assertStringContainsString('"code":"' . RelayProblem::UNREACHABLE . '"', $output->body);
		self::assertMatchesRegularExpression('/\n\ndata: \{"error":\{"message":"The AI service could not be reached\./', $output->body,
			'The error event was glued to the end of a cut event line.');
	}

	// N2d: the service sends a broken model list.

	private function controller(string $case, bool $admin = true, string $length = ''): RelayController {
		[$store, $settings, $upstream] = $this->service($case);
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => match ($name) {
			'X-Fadenstack-Session' => 'binding',
			'Content-Length' => $length,
			default => '',
		});
		$files = $this->createMock(FileService::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$users = $this->createMock(IUserSession::class);
		$users->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn($admin);
		$leases = $this->createMock(Leases::class);
		$leases->expects(self::never())->method('claim');
		$leases->expects(self::never())->method('release');
		$this->store = $store;
		return new RelayController('fadenstack_agent', $request, new Configuration($store->config($this)), $settings, $files, $upstream,
			$leases, $users, $groups, $this->logger());
	}

	/** @return array{0: int, 1: array<string, mixed>} */
	private function answer(JSONResponse $response): array {
		$json = json_encode($response->getData(), JSON_THROW_ON_ERROR);
		$this->assertClean($json);
		self::assertSame('no-store', self::headers($response)['Cache-Control']);
		return [$response->getStatus(), json_decode($json, true)];
	}

	/** @return array<string, array{0: string}> */
	public static function brokenLists(): array {
		return ['not JSON' => ['fault-list-not-json'], 'a bare string' => ['fault-list-scalar'], 'a list instead of an object' => ['fault-list-wrong-shape']];
	}

	/** @dataProvider brokenLists */
	public function testABrokenModelListGetsTheRelaysInvalidAnswerCodeAndNoDetail(string $case): void {
		foreach ([true, false] as $admin) {
			[$status, $body] = $this->answer($this->controller($case, $admin)->models());
			self::assertSame([502, RelayProblem::INVALID_ANSWER], [$status, $body['error']['code']], $case);
			self::assertSame('The AI service gave an invalid answer.', $body['error']['message']);
		}
	}

	public function testAModelListWithBadEntriesPassesOnlyTheEntriesWithAStringId(): void {
		[$status, $list] = $this->answer($this->controller('fault-list-bad-entries', true)->models());
		self::assertSame(200, $status);
		self::assertSame([['id' => 'qwen3:4b', 'object' => 'model']], $list['data']);
		[, $list] = $this->answer($this->controller('fault-list-bad-entries', false)->models());
		self::assertSame(['qwen3:4b'], array_column($list['data'], 'id'));
	}

	// N2e: the 8 MiB request cap. The relay's own check is RequestBody::decode (SharedAiRequestBodyTest, 'too large' in
	// refused(), run by testAnythingElseIsRefusedWithAStableCode); the cases here add the exact edge and the controller's
	// Content-Length check (RelayController::body, lines 195-202).

	public function testARequestOfExactlyTheCapPassesAndOneByteMoreIsRefused(): void {
		$head = '{"messages":[{"role":"user","content":"Hi"}]}';
		$exact = $head . str_repeat(' ', RequestBody::MAX_BYTES - strlen($head));
		self::assertSame(RequestBody::MAX_BYTES, strlen($exact));
		self::assertSame('Hi', json_decode(RequestBody::chat($exact, 'qwen3:4b', 'vllm')['body'], true)['messages'][0]['content']);
		try {
			RequestBody::chat($exact . ' ', 'qwen3:4b', 'vllm');
			self::fail('The request passed.');
		} catch (RelayProblem $problem) {
			self::assertSame([RelayProblem::TOO_LARGE, 413, 'The request is larger than 8 MiB.'], [$problem->reason, $problem->status, $problem->getMessage()]);
		}
	}

	/** @return array<string, array{0: string}> */
	public static function oversizedLengths(): array {
		return ['one byte over' => [(string)(RequestBody::MAX_BYTES + 1)], 'far over' => ['99999999999999999999'], 'a minus sign' => ['-1'],
			'not a number' => ['12abc'], 'with a space' => [' 5']];
	}

	/** @dataProvider oversizedLengths */
	public function testAContentLengthOverTheCapOrNotANumberIsRefusedBeforeTheBodyIsRead(string $length): void {
		[$status, $body] = $this->answer($this->controller('probe', false, $length)->chat());
		self::assertSame([413, RelayProblem::TOO_LARGE], [$status, $body['error']['code']], $length);
		self::assertSame('The request is larger than 8 MiB.', $body['error']['message']);
	}

	public function testAContentLengthOfExactlyTheCapGoesOnToTheBodyCheck(): void {
		// In the CLI php://input is empty, so the next check answers: the length check itself let it pass.
		[$status, $body] = $this->answer($this->controller('probe', false, (string)RequestBody::MAX_BYTES)->chat());
		self::assertSame([400, RelayProblem::INVALID_REQUEST], [$status, $body['error']['code']]);
	}

	// N2f: the time limits. Nothing waits for 600 s or 10 s here.

	public function testTheAnswerLimitIs600SecondsAndOnlyTheRelaySetsIt(): void {
		self::assertSame(600, StreamResponse::TIMEOUT);
		[, , $upstream, $address] = $this->service('probe');
		$curl = $upstream->prepare($address, $address->route('chat/completions'), '{}', true)['curl'];
		self::assertArrayNotHasKey(CURLOPT_TIMEOUT, $curl, 'The relay adds CURLOPT_TIMEOUT itself, behind the caller\'s options.');
		self::assertSame(5, $curl[CURLOPT_CONNECTTIMEOUT]);
		self::assertFalse($curl[CURLOPT_FOLLOWLOCATION]);
		$source = (string)file_get_contents(__DIR__ . '/../../lib/SharedAi/StreamResponse.php');
		self::assertStringContainsString('CURLOPT_TIMEOUT => self::TIMEOUT,', $source);
	}

	public function testTheProbeLimitIs10SecondsAndTheControllerKeepsTheDefault(): void {
		$default = (new \ReflectionMethod(Upstream::class, 'send'))->getParameters()[4];
		self::assertSame('timeout', $default->getName());
		self::assertSame(10, $default->getDefaultValue());
		$source = (string)file_get_contents(__DIR__ . '/../../lib/Controller/RelayController.php');
		self::assertSame(0, preg_match('/->send\([^;]*, \d+, \d+\)/', $source), 'No route of the controller passes its own timeout.');
	}

	public function testAProbeThatTakesLongerThanItsLimitEndsWithTheTimeoutCode(): void {
		[, , $upstream, $address] = $this->service('silent');
		try {
			$upstream->send($address, $address->route('models'), null, 1024, 1);
			self::fail('The probe did not time out.');
		} catch (RelayProblem $problem) {
			self::assertSame([RelayProblem::TIMEOUT, 504, 'The AI service did not answer in time.'], [$problem->reason, $problem->status, $problem->getMessage()]);
		}
	}

	public function testAnAnswerThatTakesLongerThanTheLimitEndsWithTheTimeoutCodeAndTheLeaseGoes(): void {
		// A one-second limit instead of 600 (the caller's option wins over the relay's); the service is silent for 2 s.
		$output = $this->relay('silent', true, 30.0, [CURLOPT_TIMEOUT => 1]);
		self::assertSame(504, $output->status);
		self::assertSame(RelayProblem::TIMEOUT, json_decode($output->body, true)['error']['code']);
		self::assertSame('The AI service did not answer in time.', json_decode($output->body, true)['error']['message']);
	}
}
