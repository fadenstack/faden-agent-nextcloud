<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

require_once __DIR__ . '/SharedAiFakes.php';

use OCA\FadenstackAgent\SharedAi\Address;
use OCA\FadenstackAgent\SharedAi\RelayProblem;
use OCA\FadenstackAgent\SharedAi\Resolver;
use OCA\FadenstackAgent\SharedAi\Settings;
use OCA\FadenstackAgent\SharedAi\Upstream;
use OCP\ICertificateManager;
use OCP\Security\IRemoteHostValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fault class: DNS rebinding against the relay's outbound connection. ASVS 5.0 V13 (outbound connections, SSRF).
 * SharedAiUpstreamTest already covers one private answer and the pin for two public ones. These cover the other
 * ranges, a mixed answer list, and one lookup per request, with a validator that refuses non-public ranges as Nextcloud's does.
 */
final class SharedAiRebindingTest extends TestCase {
	private SharedAiFakes $store;
	private Settings $settings;
	private int $lookups = 0;

	protected function setUp(): void {
		$this->store = new SharedAiFakes();
		$this->settings = new Settings($this->store->appConfig($this), SharedAiFakes::crypto($this));
		$this->settings->save(['mode' => 'shared', 'url' => 'https://ai.example.com/v1', 'model' => 'm']);
	}

	/** @param list<list<string>> $answers one list of addresses per lookup; the last repeats */
	private function upstream(array $answers): Upstream {
		$hosts = $this->createMock(IRemoteHostValidator::class);
		$hosts->method('isValid')->willReturnCallback(static fn (string $host): bool => filter_var($host, FILTER_VALIDATE_IP) === false
			? true
			: filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false);
		$certificates = $this->createMock(ICertificateManager::class);
		$certificates->method('getAbsoluteBundlePath')->willReturn('/var/www/html/data/ca-bundle.crt');
		$resolver = $this->createMock(Resolver::class);
		$resolver->method('resolve')->willReturnCallback(function () use ($answers): array {
			return $answers[min($this->lookups++, count($answers) - 1)];
		});
		return new Upstream($this->settings, $hosts, $certificates, $this->store->config($this), $resolver);
	}

	public static function nonPublicAnswers(): array {
		return [
			'loopback v4' => ['127.0.0.1'], 'loopback v6' => ['::1'], 'private 10' => ['10.1.2.3'], 'private 172' => ['172.16.0.9'],
			'private 192' => ['192.168.1.20'], 'link-local v4 (cloud metadata)' => ['169.254.169.254'], 'link-local v6' => ['fe80::1'],
			'unique-local v6' => ['fd00::1'], 'unspecified' => ['0.0.0.0'],
		];
	}

	#[DataProvider('nonPublicAnswers')]
	public function testAHostNameThatResolvesToANonPublicAddressIsRefusedWithoutTheTick(string $ip): void {
		try {
			$this->upstream([[$ip]])->prepare(Address::parse('https://ai.example.com/v1'), 'https://ai.example.com/v1/models', null, false);
			self::fail('Prepared a request to ' . $ip);
		} catch (RelayProblem $problem) {
			self::assertSame(RelayProblem::LOCAL_REFUSED, $problem->reason);
		}
	}

	public function testOneNonPublicAddressAmongPublicOnesRefusesTheWholeAnswer(): void {
		foreach ([['203.0.113.7', '169.254.169.254'], ['169.254.169.254', '203.0.113.7'], ['203.0.113.7', '2001:db8::7', 'fe80::1']] as $answer) {
			$this->lookups = 0;
			try {
				$this->upstream([$answer])->target(Address::parse('https://ai.example.com/v1'));
				self::fail('Accepted ' . implode(',', $answer));
			} catch (RelayProblem $problem) {
				self::assertSame(RelayProblem::LOCAL_REFUSED, $problem->reason);
			}
		}
	}

	public function testTheTickAllowsALocalAnswerForAHostName(): void {
		$this->settings->save(['local' => true]);
		self::assertSame(['169.254.169.254'], $this->upstream([['169.254.169.254']])->target(Address::parse('https://ai.example.com/v1')));
	}

	public function testOneRequestLooksTheNameUpOnceAndConnectsToExactlyThoseAddresses(): void {
		// The first answer is public. A second lookup would give a private address: it must never be asked for.
		$upstream = $this->upstream([['203.0.113.7'], ['169.254.169.254']]);
		$curl = $upstream->prepare(Address::parse('https://ai.example.com/v1'), 'https://ai.example.com/v1/models', null, false)['curl'];

		self::assertSame(1, $this->lookups);
		self::assertSame(['ai.example.com:443:203.0.113.7'], $curl[CURLOPT_RESOLVE]);
		self::assertStringNotContainsString('169.254', json_encode($curl[CURLOPT_RESOLVE], JSON_THROW_ON_ERROR));
		self::assertSame('https://ai.example.com/v1/models', $curl[CURLOPT_URL], 'The name stays in the URL for TLS; only the address is pinned.');
	}

	public function testEachRequestChecksItsOwnLookupBeforeItIsPinned(): void {
		// Rebinding between two requests: the second request meets the private answer and is refused.
		$upstream = $this->upstream([['203.0.113.7'], ['169.254.169.254']]);
		$address = Address::parse('https://ai.example.com/v1');
		$upstream->prepare($address, 'https://ai.example.com/v1/models', null, false);
		try {
			$upstream->prepare($address, 'https://ai.example.com/v1/models', null, false);
			self::fail('The rebound answer was accepted.');
		} catch (RelayProblem $problem) {
			self::assertSame(RelayProblem::LOCAL_REFUSED, $problem->reason);
		}
		self::assertSame(2, $this->lookups);
	}

	public function testAnEmptyAnswerIsRefusedAndNeverPinned(): void {
		try {
			$this->upstream([[]])->prepare(Address::parse('https://ai.example.com/v1'), 'https://ai.example.com/v1/models', null, false);
			self::fail('An empty answer was accepted.');
		} catch (RelayProblem $problem) {
			self::assertSame(RelayProblem::UNREACHABLE, $problem->reason);
		}
	}

	public function testAnAddressWrittenAsAnIpIsCheckedAndNotLookedUp(): void {
		try {
			$this->upstream([['203.0.113.7']])->prepare(Address::parse('https://169.254.169.254/v1'), 'https://169.254.169.254/v1/models', null, false);
			self::fail('A link-local address was accepted.');
		} catch (RelayProblem $problem) {
			self::assertSame(RelayProblem::LOCAL_REFUSED, $problem->reason);
		}
		self::assertSame(0, $this->lookups, 'Refused by the name check before any lookup.');
	}

	public function testTheResolverKeepsAnIpLiteralAsItIsAndDoesNotLookItUp(): void {
		self::assertSame(['203.0.113.7'], (new Resolver())->resolve('203.0.113.7'));
		self::assertSame(['2001:db8::7'], (new Resolver())->resolve('2001:db8::7'));
	}
}
