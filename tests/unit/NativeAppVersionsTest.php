<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\NativeAppVersions;
use OCP\App\IAppManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The agent works only with the Mail and Talk release lines that were tested, from the lowest version tested. */
final class NativeAppVersionsTest extends TestCase {
	public static function versions(): array {
		return [
			'Mail, the lowest tested version' => ['mail', '5.13.1', true],
			'Mail, a later patch version' => ['mail', '5.13.6', true],
			'Mail, a patch version with two digits' => ['mail', '5.13.10', true],
			'Mail, below the lowest tested version' => ['mail', '5.13.0', false],
			'Mail, an earlier line' => ['mail', '5.6.22', false],
			'Mail, the next line' => ['mail', '5.14.0', false],
			'Mail, the next major version' => ['mail', '6.13.1', false],
			'Mail, a line that only starts alike' => ['mail', '5.130.1', false],
			'Talk on Nextcloud 33' => ['talk', '23.0.15', true],
			'Talk on Nextcloud 33, below' => ['talk', '23.0.14', false],
			'Talk on Nextcloud 34' => ['talk', '24.0.9', true],
			'Talk on Nextcloud 34, below' => ['talk', '24.0.8', false],
			'Talk on Nextcloud 35' => ['talk', '25.0.7', true],
			'Talk on Nextcloud 35, later' => ['talk', '25.0.9', true],
			'Talk on Nextcloud 35, below' => ['talk', '25.0.6', false],
			'Talk, an earlier line' => ['talk', '22.0.20', false],
			'Talk, the next line' => ['talk', '25.1.0', false],
			'Talk, the next major version' => ['talk', '26.0.9', false],
			'empty' => ['mail', '', false],
			'the answer for an app that is not there' => ['mail', '0', false],
			'a pre-release' => ['mail', '5.13.7-rc.1', false],
			'a beta of the next line' => ['talk', '26.0.0-beta.1', false],
			'build text' => ['mail', '5.13.6+local', false],
			'two parts' => ['mail', '5.13', false],
			'four parts' => ['mail', '5.13.6.1', false],
			'a line break at the end' => ['mail', "5.13.6\n", false],
			'another app' => ['deck', '5.13.6', false],
		];
	}

	#[DataProvider('versions')]
	public function testOnlyTestedReleaseLinesAreSupported(string $provider, string $version, bool $supported): void {
		self::assertSame($supported, NativeAppVersions::supported($provider, $version));
	}

	public function testEveryLineNamesItsOwnLowestVersion(): void {
		self::assertSame(array_keys(NativeAppVersions::APPS), array_keys(NativeAppVersions::LINES));
		foreach (NativeAppVersions::LINES as $provider => $lines) {
			foreach ($lines as $line => $lowest) {
				self::assertStringStartsWith($line . '.', $lowest);
				self::assertTrue(NativeAppVersions::supported($provider, $lowest));
			}
		}
	}

	private function apps(array $versions, bool $enabledForUser = true): IAppManager {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isInstalled')->willReturnCallback(static fn ($app) => isset($versions[$app]));
		$apps->method('isEnabledForUser')->willReturnCallback(static fn ($app) => $enabledForUser && isset($versions[$app]));
		$apps->method('getAppVersion')->willReturnCallback(static fn ($app) => $versions[$app] ?? '0');
		return $apps;
	}

	public function testUsableNeedsTheAppForThisPersonAndASupportedVersion(): void {
		$user = $this->createMock(IUser::class);
		self::assertTrue(NativeAppVersions::usable($this->apps(['spreed' => '25.0.9']), 'talk', $user));
		self::assertFalse(NativeAppVersions::usable($this->apps(['spreed' => '25.0.9'], false), 'talk', $user));
		self::assertFalse(NativeAppVersions::usable($this->apps(['spreed' => '26.0.0']), 'talk', $user));
		self::assertFalse(NativeAppVersions::usable($this->apps([]), 'mail', $user));
		self::assertFalse(NativeAppVersions::usable($this->apps(['deck' => '1.19.1']), 'deck', $user));
	}

	public function testTheSettingsPageNamesOnlyInstalledAppsWithAnUnsupportedVersion(): void {
		self::assertSame([], NativeAppVersions::unsupported($this->apps(['mail' => '5.13.6', 'spreed' => '24.0.9'])));
		self::assertSame([], NativeAppVersions::unsupported($this->apps([])));
		self::assertSame([
			'mail' => ['version' => '5.14.0', 'supported' => ['5.13.1']],
			'talk' => ['version' => '22.0.11', 'supported' => ['23.0.15', '24.0.9', '25.0.7']],
		], NativeAppVersions::unsupported($this->apps(['mail' => '5.14.0', 'spreed' => '22.0.11'])));
	}
}
