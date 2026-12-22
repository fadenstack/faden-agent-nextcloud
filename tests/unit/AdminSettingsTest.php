<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Settings\Admin;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IInitialState;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/** What the settings page gets, under Nextcloud's own rule for initial state. */
final class AdminSettingsTest extends TestCase {
	/** @return array<string, string> the state as JSON, by key, with one app installed at `$version` */
	private function states(string $version, string $installed = 'mail'): array {
		$states = [];
		$state = $this->createMock(IInitialState::class);
		$state->method('provideInitialState')->willReturnCallback(static function (string $key, mixed $data) use (&$states): void {
			// InitialStateService::provideInitialState drops everything else and only writes a warning to the log.
			if (is_scalar($data) || is_array($data) || $data instanceof \JsonSerializable) {
				$states[$key] = json_encode($data, JSON_THROW_ON_ERROR);
			}
		});
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn (string $app, string $key, string $default = ''): string => $default);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isInstalled')->willReturnCallback(static fn (string $app): bool => $app === $installed);
		$apps->method('getAppVersion')->willReturn($version);
		(new Admin(new Configuration($config), $state, $apps))->provideState();
		return $states;
	}

	public function testThePageGetsEveryState(): void {
		self::assertSame(['admin-config', 'admin-providers', 'admin-unsupported-versions'], array_keys($this->states('5.13.6')));
	}

	public function testThePageLearnsWhichInstalledVersionIsNotSupported(): void {
		self::assertSame('{"mail":{"version":"5.14.0","supported":["5.13.1"],"laterMinorRead":false}}', $this->states('5.14.0')['admin-unsupported-versions']);
		self::assertSame('[]', $this->states('5.13.6')['admin-unsupported-versions']);
	}

	public function testThePageLearnsANotesVersionItDoesNotSupport(): void {
		self::assertSame('{"notes":{"version":"4.11.0","supported":["5.0.2","6.1.0"],"laterMinorRead":true}}', $this->states('4.11.0', 'notes')['admin-unsupported-versions']);
		self::assertSame('[]', $this->states('6.1.2', 'notes')['admin-unsupported-versions']);
	}

	public function testThePageLearnsATablesVersionItDoesNotSupport(): void {
		self::assertSame('{"tables":{"version":"0.9.0","supported":["1.0.10","2.4.0"],"laterMinorRead":true}}', $this->states('0.9.0', 'tables')['admin-unsupported-versions']);
		self::assertSame('[]', $this->states('1.0.10', 'tables')['admin-unsupported-versions']);
		self::assertSame('[]', $this->states('2.5.0', 'tables')['admin-unsupported-versions']);
	}

	public function testThePageLearnsACollectivesVersionItDoesNotSupport(): void {
		self::assertSame('{"collectives":{"version":"4.6.0","supported":["4.7.1"],"laterMinorRead":true}}', $this->states('4.6.0', 'collectives')['admin-unsupported-versions']);
		self::assertSame('[]', $this->states('4.7.1', 'collectives')['admin-unsupported-versions']);
		self::assertSame('[]', $this->states('4.9.0', 'collectives')['admin-unsupported-versions']);
	}

	public function testThePageLearnsAFormsVersionItDoesNotSupport(): void {
		self::assertSame('{"forms":{"version":"4.3.0","supported":["5.3.11"],"laterMinorRead":true}}', $this->states('4.3.0', 'forms')['admin-unsupported-versions']);
		self::assertSame('[]', $this->states('5.5.1', 'forms')['admin-unsupported-versions']);
	}

	public function testThePageLearnsABookmarksVersionItDoesNotSupport(): void {
		self::assertSame('{"bookmarks":{"version":"15.4.0","supported":["16.2.8","17.0.0"],"laterMinorRead":false}}', $this->states('15.4.0', 'bookmarks')['admin-unsupported-versions']);
		self::assertSame('[]', $this->states('17.0.3', 'bookmarks')['admin-unsupported-versions']);
	}

	public function testThePageLearnsADeckVersionItDoesNotSupport(): void {
		self::assertSame('{"deck":{"version":"1.15.2","supported":["1.16.9","1.17.8","1.18.7","1.19.0"],"laterMinorRead":false}}', $this->states('1.15.2', 'deck')['admin-unsupported-versions']);
		self::assertSame('[]', $this->states('1.19.3', 'deck')['admin-unsupported-versions']);
	}
}
