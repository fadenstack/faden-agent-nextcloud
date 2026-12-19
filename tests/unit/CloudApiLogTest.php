<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

use OCA\FadenstackAgent\Identity\CloudApi;
use OCA\FadenstackAgent\Identity\CloudIdentityVerifier;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A failed call to the Fadenstack server leaves one warning that says which route failed and how (the exception's
 * class), and nothing else: no token, address, body or exception message (ASVS 5.0 V16.3; no content or key in
 * Nextcloud's log).
 */
final class CloudApiLogTest extends TestCase {
	private const TOKEN = 'synthetic-agent-device-token';
	private const SERVER = 'https://cloud.example.test';

	/** @var list<string> each warning's message and context, as JSON */
	private array $warnings = [];

	private function clients(): IClientService {
		$client = $this->createMock(IClient::class);
		$failure = new \RuntimeException('cURL error 28 at ' . self::SERVER . '/v1/agents/agent/profile with Bearer ' . self::TOKEN);
		$client->method('get')->willThrowException($failure);
		$client->method('post')->willThrowException($failure);
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		return $clients;
	}

	private function configuration(): Configuration {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default) => ['integration_enabled' => '1', 'server_url' => self::SERVER, 'agent' => 'agent'][$key] ?? $default);
		return new Configuration($config);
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

	public function testAFailedCallLogsOnlyTheRouteAndTheExceptionClass(): void {
		$api = new CloudApi($this->configuration(), $this->clients(), $this->logger());
		foreach ([['profile', null], ['provenance/records', ['record' => 'content-free']]] as [$route, $payload]) {
			try {
				$api->request(self::TOKEN, $route, $payload);
				self::fail('A failed call answered.');
			} catch (Problem $problem) {
				self::assertSame([503, 'The configured Fadenstack service is unavailable.'], [$problem->status, $problem->getMessage()]);
			}
		}
		self::assertSame([
			'["Fadenstack server call failed ({route}, {class}).",{"app":"fadenstack_agent","route":"profile","class":"RuntimeException"}]',
			'["Fadenstack server call failed ({route}, {class}).",{"app":"fadenstack_agent","route":"provenance/records","class":"RuntimeException"}]',
		], $this->warnings);
		foreach ([self::TOKEN, 'Bearer', 'cloud.example.test', 'cURL error', 'content-free'] as $secret) {
			self::assertStringNotContainsString($secret, implode("\n", $this->warnings));
		}
	}

	public function testTheSignInCheckLogsTheSameWay(): void {
		try {
			(new CloudIdentityVerifier($this->configuration(), $this->clients(), $this->logger()))->verify(self::TOKEN);
			self::fail('A failed call answered.');
		} catch (Problem $problem) {
			self::assertSame(503, $problem->status);
		}
		self::assertCount(1, $this->warnings);
		self::assertStringContainsString('"route":"profile"', $this->warnings[0]);
		self::assertStringNotContainsString(self::TOKEN, $this->warnings[0]);
	}
}
