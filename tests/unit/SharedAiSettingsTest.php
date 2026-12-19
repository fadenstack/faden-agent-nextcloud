<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

require_once __DIR__ . '/SharedAiFakes.php';

use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\SharedAi\Settings;
use PHPUnit\Framework\TestCase;

/** Shared AI's settings: the sealed key, what the page sees, and the plain-http rule (ASVS 5.0 V13.3, V12.3). */
final class SharedAiSettingsTest extends TestCase {
	private const KEY = 'sk-test-0123456789abcdefghijklmnop';
	private SharedAiFakes $store;
	private Settings $settings;

	protected function setUp(): void {
		$this->store = new SharedAiFakes();
		$this->settings = new Settings($this->store->appConfig($this), SharedAiFakes::crypto($this));
	}

	private function shared(array $more = []): array {
		return $this->settings->save(['mode' => 'shared', 'url' => 'https://ai.example.com/v1', 'model' => 'qwen3:4b', 'kind' => 'vllm', ...$more]);
	}

	public function testTheKeyIsSealedSensitiveBoundToTheAddressAndNeverShown(): void {
		$view = $this->shared(['key' => self::KEY]);
		$stored = $this->store->values[Settings::SECRET_KEY];
		self::assertStringNotContainsString(self::KEY, $stored);
		self::assertArrayHasKey(Settings::SECRET_KEY, $this->store->sensitive);
		self::assertSame(self::KEY, $this->settings->key());
		self::assertTrue($view['keySaved']);
		foreach ([$view, $this->settings->adminView(), $this->settings->panelView()] as $shown) {
			self::assertStringNotContainsString(self::KEY, json_encode($shown, JSON_THROW_ON_ERROR));
			self::assertStringNotContainsString(substr(self::KEY, 0, 8), json_encode($shown, JSON_THROW_ON_ERROR));
		}
	}

	public function testANewAddressDeletesTheKeyUnlessTheSameSaveBringsOne(): void {
		$this->shared(['key' => self::KEY]);
		$this->settings->save(['model' => 'qwen3:8b']);
		self::assertSame(self::KEY, $this->settings->key(), 'Another model keeps the key.');
		$this->settings->save(['url' => 'https://other.example.com/v1']);
		self::assertNull($this->settings->key());
		self::assertFalse($this->settings->keySaved());
		$this->settings->save(['url' => 'https://ai.example.com/v1', 'key' => 'second-key-1234567890']);
		self::assertSame('second-key-1234567890', $this->settings->key());
		$this->settings->save(['removeKey' => true]);
		self::assertNull($this->settings->key());
	}

	public function testAKeyMovedToAnotherAddressWithoutTheSettingsPageIsNeverSent(): void {
		$this->shared(['key' => self::KEY]);
		// occ config:app:set changes the address but cannot re-seal the key.
		$this->store->values[Settings::URL_KEY] = 'https://evil.example.com/v1';
		try {
			$this->settings->key();
			self::fail('The key was given out for another address.');
		} catch (Problem $problem) {
			self::assertSame(503, $problem->status);
			self::assertStringNotContainsString(self::KEY, $problem->getMessage());
		}
		$this->store->values[Settings::SECRET_KEY] = 'not sealed';
		$this->expectException(Problem::class);
		$this->settings->key();
	}

	public function testPlainHttpNeedsItsTickAndThisComputerOrTheLocalTick(): void {
		foreach ([
			[['url' => 'http://ai.example.com/v1'], 'plain http'],
			[['url' => 'http://ai.example.com/v1', 'plainHttp' => true], 'this computer'],
			[['url' => 'http://192.168.1.20:11434/v1', 'plainHttp' => true], 'this computer'],
			[['url' => 'http://localhost:11434/v1'], 'plain http'],
		] as [$input, $why]) {
			try {
				$this->shared($input);
				self::fail('Accepted: ' . $input['url'] . ' (' . $why . ')');
			} catch (Problem $problem) {
				self::assertSame(400, $problem->status);
			}
		}
		self::assertSame('http://localhost:11434/v1', $this->shared(['url' => 'http://localhost:11434/v1', 'plainHttp' => true])['url']);
		self::assertSame('http://192.168.1.20:11434/v1', $this->shared(['url' => 'http://192.168.1.20:11434/v1', 'plainHttp' => true, 'local' => true])['url']);
	}

	public function testEveryFieldIsCheckedAndAFieldLeftOutStays(): void {
		$this->shared(['parallel' => 4]);
		foreach ([['mode' => 'cloud'], ['kind' => 'anthropic'], ['model' => 'two words'], ['model' => str_repeat('m', 201)], ['parallel' => 0],
			['parallel' => 51], ['parallel' => '3'], ['local' => 'yes'], ['key' => "line\nbreak"], ['key' => 'with space'], ['url' => 'https://x@ai.example.com/v1'],
			['mode' => 'shared', 'url' => '']] as $input) {
			try {
				$this->settings->save($input);
				self::fail('Accepted: ' . json_encode($input));
			} catch (Problem $problem) {
				self::assertSame(400, $problem->status, json_encode($input));
			}
		}
		$view = $this->settings->adminView();
		self::assertSame(['shared', 'https://ai.example.com/v1', 'qwen3:4b', 'vllm', 4], [$view['mode'], $view['url'], $view['model'], $view['kind'], $view['parallel']]);
		self::assertSame(Settings::KINDS, $view['kinds']);
	}

	public function testTheCheckResultEndsWhenModeAddressModelOrKindChange(): void {
		$this->shared();
		$this->settings->storeCheck(['contextLength' => 32768, 'models' => ['a', 'b'], 'baseUrl' => 'https://ai.example.com/v1', 'tools' => true]);
		self::assertSame(['contextLength' => 32768, 'tools' => true], $this->settings->check());
		$this->settings->save(['parallel' => 5]);
		self::assertNotNull($this->settings->check(), 'The number of answers does not change what the check found.');
		foreach ([['kind' => 'sglang'], ['model' => 'qwen3:8b'], ['url' => 'https://ai2.example.com/v1'], ['mode' => 'server']] as $change) {
			$this->shared();
			$this->settings->storeCheck(['contextLength' => 1]);
			$this->settings->save($change);
			self::assertNull($this->settings->check(), json_encode($change));
		}
	}

	public function testTheCheckKeepsTheStepSglangsOperatorLeftOutUntilTheNextCheckOrChange(): void {
		$this->shared();
		self::assertNull($this->settings->adminView()['watermarkMissing']);
		foreach (['flag', 'key'] as $missing) {
			$this->settings->storeCheck(['contextLength' => 1], $missing);
			self::assertSame($missing, $this->settings->adminView()['watermarkMissing']);
			self::assertSame(['contextLength' => 1], $this->settings->check());
		}
		// The next check without the relay's word, after the operator turned the mark on.
		$this->settings->storeCheck(['contextLength' => 1]);
		self::assertNull($this->settings->watermarkMissing());
		$this->settings->storeCheck(['contextLength' => 1], 'key');
		$this->settings->save(['model' => 'qwen3:8b']);
		self::assertNull($this->settings->watermarkMissing());
		foreach (['both', true, ['flag']] as $invalid) {
			try {
				$this->settings->storeCheck(['contextLength' => 1], $invalid);
				self::fail('Stored an invalid step: ' . json_encode($invalid));
			} catch (Problem $problem) {
				self::assertSame(400, $problem->status);
			}
		}
	}

	public function testTheCheckResultIsBoundedAndOnlyForACompleteSharedSetup(): void {
		try {
			$this->settings->storeCheck(['contextLength' => 1]);
			self::fail('Stored without shared AI.');
		} catch (Problem $problem) {
			self::assertSame(409, $problem->status);
		}
		$this->shared();
		foreach ([['a', 'b'], 'text', ['big' => str_repeat('x', 17000)]] as $report) {
			try {
				$this->settings->storeCheck($report);
				self::fail('Stored an invalid report.');
			} catch (Problem $problem) {
				self::assertSame(400, $problem->status);
			}
		}
	}

	public function testServerModeStaysTheDefaultAndReadsOnlyChangeInSharedMode(): void {
		$configuration = new Configuration($this->store->config($this));
		self::assertSame(Configuration::MODE_SERVER, $configuration->mode());
		$this->store->values += ['integration_enabled' => '1', 'history_enabled' => '1', 'provider_writes_enabled' => '1', 'development' => '1',
			'files_mutations_enabled' => '1', 'folder_create_enabled' => '1', 'provider_reads_enabled' => '1'];
		self::assertTrue($configuration->historyEnabled());
		self::assertTrue($configuration->filesMutationsEnabled());
		$this->shared();
		self::assertTrue($configuration->sharedMode());
		self::assertFalse($configuration->historyEnabled());
		self::assertFalse($configuration->providerWritesEnabled('calendar'));
		self::assertFalse($configuration->filesMutationsEnabled());
		self::assertFalse($configuration->folderCreateEnabled());
		$configuration->requireActive();
		self::assertSame('https://ai.example.com', $configuration->activeDestination());
		try {
			$configuration->requireEnabled();
			self::fail('A server-only path ran with shared AI.');
		} catch (Problem $problem) {
			self::assertSame(403, $problem->status);
		}
		$this->store->values['integration_enabled'] = '0';
		self::assertSame('', $configuration->activeDestination());
		$this->expectException(Problem::class);
		$configuration->requireActive();
	}

	/** The bounded content scan is an experimental read: development mode with a server only, as its neighbours (deny by default, ASVS 5.0 V8.2.1). */
	public function testTheBoundedContentScanStaysOffWithSharedAi(): void {
		$configuration = new Configuration($this->store->config($this));
		$this->store->values += ['integration_enabled' => '1', 'files_bounded_content_enabled' => '1'];
		self::assertFalse($configuration->boundedContentEnabled());
		$this->store->values['development'] = '1';
		self::assertTrue($configuration->boundedContentEnabled());
		$this->shared();
		self::assertTrue($configuration->sharedMode());
		self::assertFalse($configuration->boundedContentEnabled());
	}
}
