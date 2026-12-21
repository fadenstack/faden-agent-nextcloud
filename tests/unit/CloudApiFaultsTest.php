<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

use OCA\FadenstackAgent\Identity\CloudApi;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Fault class: the Fadenstack server is slow, answers with a conflict or an unexpected status, or the call throws.
 * ASVS 5.0 V13 (outbound connections: bounded timeouts, fixed routes) and V16.5 (errors give the caller a generic
 * failure; the log holds only the route and the exception's class).
 */
final class CloudApiFaultsTest extends TestCase {
	private const TOKEN = 'synthetic-agent-device-token';
	private const SERVER = 'https://cloud.example.test';

	/** @var list<string> each warning's message and context, as JSON */
	private array $warnings = [];

	/** @return array<string, array{string, ?array}> */
	public static function routes(): array {
		return [
			'profile' => ['profile', null],
			'tools/check' => ['tools/check', ['tool' => 'nc_files_read']],
			'provenance/records' => ['provenance/records', ['record' => 'content-free']],
			'provenance/anchors' => ['provenance/anchors', null],
			'provenance/policy' => ['provenance/policy', null],
			'provenance/placements' => ['provenance/placements', ['placement' => 'content-free']],
		];
	}

	private function configuration(): Configuration {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default) => ['integration_enabled' => '1', 'server_url' => self::SERVER, 'agent' => 'agent'][$key] ?? $default);
		return new Configuration($config);
	}

	private function response(string $body, int $status, string $type = 'application/json'): IResponse {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn($body);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getHeader')->willReturnCallback(static fn ($name) => $name === 'Content-Type' ? $type : '');
		return $response;
	}

	private function logger(): LoggerInterface {
		$logger = $this->createMock(LoggerInterface::class);
		foreach (['emergency', 'alert', 'critical', 'error', 'notice', 'info', 'debug'] as $level) {
			$logger->expects(self::never())->method($level);
		}
		$logger->method('warning')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
			$this->warnings[] = json_encode([(string)$message, $context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		});
		return $logger;
	}

	private function api(IClient $client): CloudApi {
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		return new CloudApi($this->configuration(), $clients, $this->logger());
	}

	/** A client whose get() and post() hand `$answer` back and keep the options of the call. */
	private function answering(IResponse $answer, ?array &$options): IClient {
		$client = $this->createMock(IClient::class);
		$keep = static function (string $url, array $given) use ($answer, &$options): IResponse {
			$options = $given;
			return $answer;
		};
		$client->method('get')->willReturnCallback($keep);
		$client->method('post')->willReturnCallback($keep);
		return $client;
	}

	#[DataProvider('routes')]
	public function testEveryRouteSendsTheFiveSecondTimeoutAndTheThreeSecondConnectTimeout(string $route, ?array $payload): void {
		$options = null;
		$answer = $this->response('{"ok":true}', $route === 'provenance/placements' ? 202 : 200);
		$result = $this->api($this->answering($answer, $options))->request(self::TOKEN, $route, $payload);
		self::assertSame(['ok' => true], $result['value']);
		self::assertSame(5, $options['timeout']);
		self::assertSame(3, $options['connect_timeout']);
		self::assertSame(5, $options['read_timeout']);
		self::assertFalse($options['allow_redirects'], 'A redirect is never followed to another host.');
		self::assertFalse($options['http_errors']);
	}

	public function testEveryRouteUsesGetWithoutAPayloadAndPostWithOne(): void {
		foreach (self::routes() as [$route, $payload]) {
			$client = $this->createMock(IClient::class);
			$answer = $this->response('{}', $route === 'provenance/placements' ? 202 : 200);
			$client->expects($payload === null ? self::once() : self::never())->method('get')->willReturn($answer);
			$client->expects($payload === null ? self::never() : self::once())->method('post')->willReturn($answer);
			$this->api($client)->request(self::TOKEN, $route, $payload);
		}
	}

	#[DataProvider('routes')]
	public function testAConflictAnswerIsTheReviewAgainProblemOnEveryRoute(string $route, ?array $payload): void {
		$options = null;
		$api = $this->api($this->answering($this->response('{"error":{"code":"conflict","detail":"secret-detail"}}', 409), $options));
		try {
			$api->request(self::TOKEN, $route, $payload);
			self::fail('A 409 answered as success.');
		} catch (Problem $problem) {
			self::assertSame([409, 'The Fadenstack command or policy changed. Review it again.'], [$problem->status, $problem->getMessage()]);
			self::assertStringNotContainsString('secret-detail', $problem->getMessage());
		}
		self::assertSame([], $this->warnings, 'A 409 is an answer, not a failed call: nothing is logged.');
	}

	public function testAcceptedIsTheOnlySuccessForPlacementsAndAnInvalidResponseForEveryOtherRoute(): void {
		$options = null;
		foreach (self::routes() as [$route, $payload]) {
			$accepted = $this->api($this->answering($this->response('{"ok":true}', 202), $options));
			$ok = $this->api($this->answering($this->response('{"ok":true}', 200), $options));
			$expectsAccepted = $route === 'provenance/placements';
			foreach ([[$accepted, $expectsAccepted], [$ok, !$expectsAccepted]] as [$api, $succeeds]) {
				try {
					$api->request(self::TOKEN, $route, $payload);
					self::assertTrue($succeeds, $route . ' took a status it does not accept.');
				} catch (Problem $problem) {
					self::assertFalse($succeeds, $route . ' refused its own status.');
					self::assertSame([503, 'The configured Fadenstack service returned an invalid response.'], [$problem->status, $problem->getMessage()]);
				}
			}
		}
	}

	#[DataProvider('routes')]
	public function testAClientExceptionGivesTheGenericFailureAndTheLogHoldsOnlyTheRouteAndTheClass(string $route, ?array $payload): void {
		$failure = new \RuntimeException('cURL error 28 at ' . self::SERVER . '/v1/agents/agent/' . $route . ' with Bearer ' . self::TOKEN);
		$client = $this->createMock(IClient::class);
		$client->method('get')->willThrowException($failure);
		$client->method('post')->willThrowException($failure);
		try {
			$this->api($client)->request(self::TOKEN, $route, $payload);
			self::fail('A failed call answered.');
		} catch (Problem $problem) {
			self::assertSame([503, 'The configured Fadenstack service is unavailable.'], [$problem->status, $problem->getMessage()]);
			self::assertNull($problem->getPrevious(), 'The transport exception is not chained to the caller.');
		}
		self::assertSame(['["Fadenstack server call failed ({route}, {class}).",{"app":"fadenstack_agent","route":"' . $route . '","class":"RuntimeException"}]'], $this->warnings);
		foreach ([self::TOKEN, 'Bearer', 'cloud.example.test', 'cURL error', 'content-free'] as $secret) {
			self::assertStringNotContainsString($secret, implode("\n", $this->warnings));
		}
	}

	public function testAnErrorThatIsNotAnExceptionIsAlsoContainedAndLoggedByClass(): void {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willThrowException(new \TypeError('Bearer ' . self::TOKEN));
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willThrowException(new \LogicException('no client at ' . self::SERVER));
		try {
			(new CloudApi($this->configuration(), $clients, $this->logger()))->request(self::TOKEN, 'profile');
			self::fail('A failed call answered.');
		} catch (Problem $problem) {
			self::assertSame([503, 'The configured Fadenstack service is unavailable.'], [$problem->status, $problem->getMessage()]);
		}
		self::assertSame(['["Fadenstack server call failed ({route}, {class}).",{"app":"fadenstack_agent","route":"profile","class":"LogicException"}]'], $this->warnings);
		try {
			$this->api($client)->request(self::TOKEN, 'profile');
			self::fail('A failed call answered.');
		} catch (Problem $problem) {
			self::assertSame(503, $problem->status);
		}
		self::assertStringContainsString('"class":"TypeError"', $this->warnings[1]);
		self::assertStringNotContainsString(self::TOKEN, implode("\n", $this->warnings));
	}

	public function testARouteOutsideTheFixedListNeverReachesTheClient(): void {
		$clients = $this->createMock(IClientService::class);
		$clients->expects(self::never())->method('newClient');
		try {
			(new CloudApi($this->configuration(), $clients, $this->logger()))->request(self::TOKEN, 'profile/../admin');
			self::fail('An unknown route was sent.');
		} catch (Problem $problem) {
			self::assertSame(503, $problem->status);
		}
	}
}
