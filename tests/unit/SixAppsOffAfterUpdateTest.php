<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Migration\Version000300Date20261222120000;
use OCA\FadenstackAgent\Providers\ProviderPolicyDocument;
use OCP\IConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * The update to this version switches off Notes, Deck, Bookmarks, Forms, Tables and Collectives in the saved settings,
 * once, whatever was set with occ under the development option before. The other apps and all other settings stay.
 */
final class SixAppsOffAfterUpdateTest extends TestCase {
	private const SIX = ['notes', 'deck', 'bookmarks', 'forms', 'tables', 'collectives'];

	/** @var array<string, string> */
	private array $values = [];
	private int $writes = 0;

	private function update(array $values): void {
		$this->values = $values;
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(fn ($app, $key, $default = '') => $app === 'fadenstack_agent' ? ($this->values[$key] ?? $default) : $default);
		$config->method('setAppValue')->willReturnCallback(function ($app, $key, $value): void {
			self::assertSame('fadenstack_agent', $app);
			$this->values[$key] = $value;
			$this->writes++;
		});
		$step = new Version000300Date20261222120000($config);
		$step->postSchemaChange($this->createMock(IOutput::class), static fn () => null, []);
	}

	/** The settings of 0.2.0 as occ could set them under the development option: the six apps on, some with changes. */
	private static function before(): array {
		$section = static fn (array $collections, bool $writes = false): array => ['enabled' => true, 'collections' => $collections, 'sourceClass' => 'standard', 'writesEnabled' => $writes];
		$policy = ['version' => 1, 'calendar' => $section(['personal'], true), 'mail' => $section(['1']) + ['sendEnabled' => false],
			'notes' => $section(['personal'], true), 'deck' => $section(['personal', '4'], true), 'bookmarks' => $section(['personal']),
			'forms' => $section(['personal']), 'tables' => $section(['7'], true), 'collectives' => $section(['handbook'], true)];
		return ['development' => '1', 'provider_reads_enabled' => '1', 'provider_writes_enabled' => '1', 'server_url' => 'https://ai.example',
			'ai_mode' => 'shared', 'provider_policy' => json_encode($policy, JSON_THROW_ON_ERROR)];
	}

	public function testTheSixAppsAreOffAndTheOthersStay(): void {
		$before = self::before();
		$this->update($before);
		$after = ProviderPolicyDocument::decode($this->values['provider_policy']);
		$old = json_decode($before['provider_policy'], true);
		foreach (self::SIX as $app) {
			self::assertFalse($after[$app]['enabled'], $app);
			self::assertFalse($after[$app]['writesEnabled'], $app);
			// What the administrator entered stays, for when they turn the app on in the settings page.
			self::assertSame($old[$app]['collections'], $after[$app]['collections'], $app);
			ProviderPolicyDocument::section($after[$app]);
		}
		self::assertSame($old['calendar'], $after['calendar']);
		self::assertSame($old['mail'], $after['mail']);
		self::assertSame(array_diff_key($before, ['provider_policy' => true]), array_diff_key($this->values, ['provider_policy' => true]));
	}

	public function testItRunsOnceWithTheSameResult(): void {
		$this->update(self::before());
		$once = $this->values;
		$this->update($once);
		self::assertSame($once, $this->values);
	}

	/** No saved settings, settings without the six apps, or settings it cannot read: nothing is written. */
	public function testOtherSettingsAreLeftAsTheyAre(): void {
		foreach ([[], ['provider_policy' => json_encode(['version' => 1, 'calendar' => ['enabled' => true, 'collections' => ['personal'], 'sourceClass' => 'standard', 'writesEnabled' => false]])],
			['provider_policy' => '{not json'], ['provider_policy' => json_encode(['version' => 2, 'notes' => ['enabled' => true]])]] as $values) {
			$this->writes = 0;
			$this->update($values);
			self::assertSame($values, $this->values);
			self::assertSame(0, $this->writes);
		}
	}
}
