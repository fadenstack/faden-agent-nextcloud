<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

require_once __DIR__ . '/SharedAiFakes.php';

use OCA\FadenstackAgent\Controller\RelayController;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\FileService;
use OCA\FadenstackAgent\Service\Problem;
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
final class SharedAiOutput implements IOutput {
	public string $body = '';
	/** @var list<string> */
	public array $headers = [];
	public ?int $status = null;

	public function setOutput($out) {
		$this->body .= $out;
	}

	public function setReadfile($path) {
		return false;
	}

	public function setHeader($header) {
		$this->headers[] = $header;
		// As PHP does: a status line header sets the status.
		if (preg_match('#^HTTP/\S+ (\d{3})#', $header, $match) === 1) {
			$this->status = (int)$match[1];
		}
	}

	public function getHttpResponseCode() {
		return $this->status ?? 200;
	}

	public function setHttpResponseCode($code) {
		throw new \LogicException('Nextcloud has sent its status line already: http_response_code() has no effect (PHP 8.5 warns).');
	}

	public function setCookie($name, $value, $expire, $path, $domain, $secure, $httpOnly, $sameSite = 'Lax') {
	}
}

/**
 * The relay against a stand-in AI service on 127.0.0.1 (tests/fixtures/shared-ai/upstream.php): streaming, wait lines,
 * the service's errors, the probes' filters, and the key, which appears in no answer, header or log line.
 */
final class SharedAiRelayTest extends TestCase {
	private const KEY = 'sk-relay-SECRETSECRETSECRET-4711';
	/** @var resource|null */
	private static $server = null;
	private static int $port = 0;
	/** @var list<string> every log line and its context, as JSON */
	private array $logged = [];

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
	}

	/** @return array{0: SharedAiFakes, 1: Settings, 2: Upstream, 3: Address} */
	private function service(string $case, array $more = []): array {
		$store = new SharedAiFakes();
		$settings = new Settings($store->appConfig($this), SharedAiFakes::crypto($this));
		$url = 'http://127.0.0.1:' . self::$port . '/s/' . $case . '/v1';
		$settings->save(['mode' => 'shared', 'url' => $url, 'model' => 'qwen3:4b', 'plainHttp' => true, 'local' => true, 'key' => self::KEY, ...$more]);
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

	private function stream(string $case, bool $sse = true, float $beat = StreamResponse::BEAT, array $more = []): SharedAiOutput {
		[, $settings, $upstream, $address] = $this->service($case, $more);
		$request = RequestBody::chat(json_encode(['model' => 'browser', 'messages' => [['role' => 'user', 'content' => 'Hi']], 'stream' => $sse]), $settings->model(), $settings->kind());
		$prepared = $upstream->prepare($address, $address->route('chat/completions'), $request['body'], $sse);
		$leases = $this->createMock(Leases::class);
		$leases->expects(self::once())->method('release');
		$response = new StreamResponse($prepared['curl'], $sse, $leases, new Lease(0, 'lease', time()), $prepared['key'], $this->logger(), $beat,
			$request['unmarked']);
		$output = new SharedAiOutput();
		foreach (self::headers($response) as $name => $value) {
			$output->headers[] = $name . ': ' . $value;
		}
		$level = ob_get_level();
		$response->callback($output);
		while (ob_get_level() < $level) {
			ob_start(); // The relay ends every output buffer, as it must in Nextcloud; PHPUnit gets its own back.
		}
		$this->assertNoKey($output->body . implode("\n", $output->headers));
		return $output;
	}

	private function assertNoKey(string $text): void {
		self::assertStringNotContainsString(self::KEY, $text);
		self::assertStringNotContainsString(substr(self::KEY, 0, 8), $text);
	}

	protected function tearDown(): void {
		$this->assertNoKey(implode("\n", $this->logged));
	}

	/** The response's own headers; Response::getHeaders() also asks Nextcloud's server for its request and user. */
	private static function headers(Response $response): array {
		return (new \ReflectionProperty(Response::class, 'headers'))->getValue($response);
	}

	/** @return array<string, mixed> the last SSE data event's JSON */
	private static function lastEvent(string $body): array {
		preg_match_all('/^data: (\{.*\})$/m', $body, $events);
		return json_decode((string)end($events[1]), true, 16, JSON_THROW_ON_ERROR);
	}

	public function testAStreamPassesAsItComesWithTheWatermarkHeaderAndTheRelaysOwnType(): void {
		$output = $this->stream('stream');
		self::assertNull($output->status);
		self::assertContains('Content-Type: text/event-stream', $output->headers);
		self::assertContains('X-Watermark: true', $output->headers);
		self::assertContains('X-Accel-Buffering: no', $output->headers);
		self::assertContains('Cache-Control: no-store', $output->headers);
		self::assertStringContainsString('"content":"Hello"', $output->body);
		self::assertStringContainsString('"content":" the service"', $output->body);
		self::assertStringEndsWith("data: [DONE]\n\n", $output->body);
		self::assertStringNotContainsString(': wait', $output->body);
	}

	public function testASilentServiceGetsWaitLinesSoProxiesAndTheStopButtonKeepWorking(): void {
		$output = $this->stream('silent', true, 0.3);
		self::assertGreaterThanOrEqual(3, substr_count($output->body, ": wait\n\n"));
		self::assertStringStartsWith(": wait\n\n", $output->body);
		self::assertStringContainsString('after a long think', $output->body);
	}

	public function testARefusedKeyGetsTheRelaysTextAndStatus(): void {
		$output = $this->stream('refused');
		self::assertSame(401, $output->status);
		self::assertContains('HTTP/1.1 401 AI service error', $output->headers);
		self::assertSame(RelayProblem::KEY_REFUSED, json_decode($output->body, true)['error']['code']);
	}

	public function testARefusalAfterWaitLinesComesAsAnEventWithTheSameCode(): void {
		$output = $this->stream('late-refused', true, 0.3);
		self::assertNull($output->status, 'The 200 was already sent.');
		self::assertStringStartsWith(": wait\n\n", $output->body);
		self::assertSame(RelayProblem::KEY_REFUSED, self::lastEvent($output->body)['error']['code']);
	}

	public function testTheServicesLimitKeepsItsRetryAfter(): void {
		$output = $this->stream('limited');
		self::assertSame(429, $output->status);
		self::assertContains('Retry-After: 12', $output->headers);
		self::assertSame(RelayProblem::RATE_LIMITED, json_decode($output->body, true)['error']['code']);
	}

	public function testOtherErrorsPassUnlessTheyRepeatTheKeyOrAreTooLarge(): void {
		$output = $this->stream('bad-request');
		self::assertSame(400, $output->status);
		self::assertStringContainsString('maximum context length is 4096', $output->body);
		$output = $this->stream('leak');
		self::assertSame(400, $output->status);
		self::assertSame(RelayProblem::ERROR, json_decode($output->body, true)['error']['code']);
		$output = $this->stream('huge-error');
		self::assertSame(500, $output->status);
		self::assertSame(RelayProblem::ERROR, json_decode($output->body, true)['error']['code']);
	}

	/** @return list<string> the relay's watermark headers on this answer */
	private static function watermarkHeaders(SharedAiOutput $output): array {
		return array_values(array_filter($output->headers, static fn (string $h): bool => stripos($h, 'watermark') !== false));
	}

	public function testSglangIsAskedForItsMarkOnEveryRequestAndTheServicesConfirmationPasses(): void {
		foreach ([true, false] as $sse) {
			$output = $this->stream('sglang-marked', $sse, StreamResponse::BEAT, ['kind' => 'sglang']);
			self::assertNull($output->status);
			self::assertStringContainsString('asked for the mark', $output->body);
			self::assertSame(['X-Watermark: true'], self::watermarkHeaders($output));
		}
	}

	/** SGLang 0.5.23's two refusals: without --enable-watermark, and with it but without a key in --watermark-config. */
	public static function sglangRefusals(): array {
		return ['no --enable-watermark' => ['sglang-flag', 'flag'], 'no key in --watermark-config' => ['sglang-key', 'key']];
	}

	/** @dataProvider sglangRefusals */
	public function testAfterSglangRefusesTheMarkTheSameRequestGoesOnceWithoutItAndTheAnswerSaysSo(string $case, string $missing): void {
		foreach ([true, false] as $sse) {
			$output = $this->stream($case, $sse, StreamResponse::BEAT, ['kind' => 'sglang']);
			self::assertNull($output->status, 'The answer passes with 200.');
			self::assertStringContainsString('sent without the request', $output->body);
			self::assertStringNotContainsString('--enable-watermark', $output->body);
			// The service's own claim does not pass: this answer carries no mark, and the settings page learns the step.
			self::assertSame(['X-Watermark: none', StreamResponse::MISSING_HEADER . ': ' . $missing], self::watermarkHeaders($output));
		}
		// The next request asks again: the mark comes back once SGLang's operator turns it on (sglang-marked above).
		$output = $this->stream('sglang-marked', true, StreamResponse::BEAT, ['kind' => 'sglang']);
		self::assertStringContainsString('asked for the mark', $output->body);
	}

	public function testAnAnswerWithoutTheMarkSaysSoAlsoWhenWaitLinesComeFirst(): void {
		// A long prefill on the second request: the first wait line sends the headers, and they must already say it.
		$output = $this->stream('sglang-slow', true, 0.3, ['kind' => 'sglang']);
		self::assertNull($output->status);
		self::assertStringStartsWith(": wait\n\n", $output->body);
		self::assertStringContainsString('sent without the request', $output->body);
		self::assertSame(['X-Watermark: none', StreamResponse::MISSING_HEADER . ': flag'], self::watermarkHeaders($output));
	}

	public function testOnlySglangsTwoRefusalsLeadToTheRequestWithoutTheMark(): void {
		// Another watermark error passes as it is, with nothing sent again.
		$output = $this->stream('sglang-other', true, StreamResponse::BEAT, ['kind' => 'sglang']);
		self::assertSame(400, $output->status);
		self::assertStringContainsString('watermark key must be 1 to 16 hex digits', $output->body);
		self::assertSame([], self::watermarkHeaders($output));
		// One request without the mark at most: its own error passes.
		$output = $this->stream('sglang-again', true, StreamResponse::BEAT, ['kind' => 'sglang']);
		self::assertSame(400, $output->status);
		self::assertStringContainsString('the second request was refused too', $output->body);
		// Only SGLang: vLLM keeps its request for the mark even where the same refusal comes back.
		$output = $this->stream('sglang-flag', true, StreamResponse::BEAT, ['kind' => 'vllm']);
		self::assertSame(400, $output->status);
		self::assertStringContainsString('requires the server to enable --enable-watermark', $output->body);
		self::assertSame([], self::watermarkHeaders($output));
	}

	public function testARedirectIsNotFollowed(): void {
		$output = $this->stream('redirect');
		self::assertSame(502, $output->status);
		self::assertSame(RelayProblem::REDIRECT, json_decode($output->body, true)['error']['code']);
	}

	public function testTheServiceCannotServeAPageOnNextcloudsOrigin(): void {
		$output = $this->stream('html', false);
		self::assertContains('Content-Type: application/json', $output->headers);
		self::assertEmpty(array_filter($output->headers, static fn (string $h): bool => stripos($h, 'text/html') !== false));
	}

	public function testTheServiceGetsTheKeyTheAdministratorsModelAndTheFixedRoute(): void {
		$answer = json_decode($this->stream('echo', false)->body, true);
		self::assertSame(['present', 'Fadenstack-Agent-Nextcloud', 'qwen3:4b', '/v1/chat/completions', 'POST'],
			[$answer['key'], $answer['agent'], $answer['body']['model'], $answer['route'], $answer['method']]);
	}

	private function controller(string $case, bool $admin = false, string $binding = 'binding', array $more = []): RelayController {
		[$store, $settings, $upstream] = $this->service($case, $more);
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => $name === 'X-Fadenstack-Session' ? $binding : '');
		$files = $this->createMock(FileService::class);
		$files->method('checkSession')->willReturnCallback(static function (string $given): void {
			if ($given !== 'binding') {
				throw new Problem('The Nextcloud session changed. Reload and sign in again.', 401);
			}
		});
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$users = $this->createMock(IUserSession::class);
		$users->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn($admin);
		$this->store = $store;
		return new RelayController('fadenstack_agent', $request, new Configuration($store->config($this)), $settings, $files, $upstream,
			$this->createMock(Leases::class), $users, $groups, $this->logger());
	}

	private SharedAiFakes $store;

	/** @return array{0: int, 1: array<string, mixed>} */
	private function answer(JSONResponse $response): array {
		$this->assertNoKey(json_encode($response->getData(), JSON_THROW_ON_ERROR));
		self::assertSame('no-store', self::headers($response)['Cache-Control']);
		return [$response->getStatus(), json_decode(json_encode($response->getData(), JSON_THROW_ON_ERROR), true)];
	}

	public function testPeopleSeeOnlyTheSavedModelAndAdministratorsTheWholeListWithoutExtraFields(): void {
		[$status, $list] = $this->answer($this->controller('probe')->models());
		self::assertSame(200, $status);
		self::assertSame([['id' => 'qwen3:4b', 'object' => 'model', 'owned_by' => 'library', 'created' => 1, 'max_model_len' => 32768]], $list['data']);
		self::assertSame(['object', 'data'], array_keys($list));
		[, $list] = $this->answer($this->controller('probe', true)->models());
		self::assertSame(['qwen3:4b', 'other-model'], array_column($list['data'], 'id'));
		self::assertSame(['text', 'image'], $list['data'][1]['architecture']['input_modalities']);
	}

	/** A public provider's list near 1 MiB still loads; the relay reads at most 4 MiB of it and passes only the fields the SDK reads. */
	public function testALongModelListLoadsAndAnOverlongOneIsRefused(): void {
		[$status, $list] = $this->answer($this->controller('long-list', true)->models());
		self::assertSame(200, $status);
		self::assertCount(600, $list['data']);
		self::assertSame(['id' => 'vendor/model-1', 'object' => 'model', 'created' => 1, 'architecture' => ['input_modalities' => ['text']]], $list['data'][0]);
		[$status, $body] = $this->answer($this->controller('too-long-list', true)->models());
		self::assertSame([502, RelayProblem::TOO_LARGE], [$status, $body['error']['code']]);
	}

	public function testTheProbesReturnOnlyWhatTheSdkReads(): void {
		self::assertSame([200, ['version' => '0.11.0']], $this->answer($this->controller('probe')->version()));
		[$status, $show] = $this->answer($this->controller('probe')->show());
		self::assertSame(200, $status);
		self::assertSame(['model_info' => ['qwen3.context_length' => 40960], 'parameters' => 'num_ctx                        8192'], $show);
		self::assertSame([200, ['models' => [['name' => 'qwen3:4b', 'model' => 'qwen3:4b', 'context_length' => 8192]]]], $this->answer($this->controller('probe')->ps()));
	}

	public function testTheRelayOpensOnlyForSharedAiTheRightSessionAndAnActiveSetup(): void {
		[$status, $body] = $this->answer($this->controller('probe', false, 'stale')->models());
		self::assertSame([401, 'shared_ai_session'], [$status, $body['error']['code']]);

		$controller = $this->controller('probe');
		$this->store->values['integration_enabled'] = '0';
		[$status, $body] = $this->answer($controller->models());
		self::assertSame([403, RelayProblem::NOT_CONFIGURED], [$status, $body['error']['code']]);
		// The administrator's settings page lists models and runs the check before the main switch is on.
		$controller = $this->controller('probe', true);
		$this->store->values['integration_enabled'] = '0';
		self::assertSame(200, $this->answer($controller->models())[0]);

		$controller = $this->controller('probe', true);
		$this->store->values[Configuration::MODE_KEY] = Configuration::MODE_SERVER;
		foreach ([$controller->models(), $controller->version(), $controller->show(), $controller->ps(), $controller->chat()] as $response) {
			[$status, $body] = $this->answer($response);
			self::assertSame([403, RelayProblem::NOT_CONFIGURED], [$status, $body['error']['code']]);
		}
	}

	public function testAServiceThatRefusesTheKeyGetsTheSameCodeOnEveryRoute(): void {
		foreach (['models', 'version', 'show', 'ps'] as $route) {
			[$status, $body] = $this->answer($this->controller('refused')->{$route}());
			self::assertSame([401, RelayProblem::KEY_REFUSED], [$status, $body['error']['code']], $route);
		}
	}
}
