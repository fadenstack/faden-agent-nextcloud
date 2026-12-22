<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\NativeAppVersions;
use OCP\App\IAppManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One table decides for all apps. The agent works with the release lines that were tested,
 * from the lowest version tested. For reading only, Tables 2, Forms 5, Notes 6 and Collectives 4 also accept a later
 * minor version of their major line; a write keeps the tested lines.
 */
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
			'an app that is not in the table' => ['spreadsheet', '1.0.0', false],
			// The versions recorded on Nextcloud 32 to 35 on 22 December 2026.
			'Deck on Nextcloud 32' => ['deck', '1.16.9', true],
			'Deck on Nextcloud 33' => ['deck', '1.17.8', true],
			'Deck on Nextcloud 34' => ['deck', '1.18.7', true],
			'Deck on Nextcloud 35' => ['deck', '1.19.0', true],
			'Deck on Nextcloud 35, later patch' => ['deck', '1.19.3', true],
			'Deck, below the lowest tested' => ['deck', '1.17.7', false],
			'Deck, the next line' => ['deck', '1.20.0', false],
			'Deck, an earlier line' => ['deck', '1.15.12', false],
			'Notes 5 on Nextcloud 32' => ['notes', '5.0.2', true],
			'Notes 5, the next line is not read' => ['notes', '5.1.0', false],
			'Notes 6' => ['notes', '6.1.2', true],
			'Notes 6, a later minor version is read' => ['notes', '6.2.0', true],
			'Notes 6, an earlier minor version' => ['notes', '6.0.9', false],
			'Notes 7' => ['notes', '7.0.0', false],
			'Tables 1 on Nextcloud 32' => ['tables', '1.0.10', true],
			'Tables 1, below' => ['tables', '1.0.9', false],
			'Tables 1, the next line is not read' => ['tables', '1.1.0', false],
			'Tables 2' => ['tables', '2.4.0', true],
			'Tables 2, a later minor version is read' => ['tables', '2.5.0', true],
			'Tables 2, an earlier minor version' => ['tables', '2.3.4', false],
			'Forms 5' => ['forms', '5.3.11', true],
			'Forms 5, below' => ['forms', '5.3.10', false],
			'Forms 5, a later minor version is read' => ['forms', '5.5.1', true],
			'Forms 5, an earlier minor version' => ['forms', '5.2.14', false],
			'Forms 6' => ['forms', '6.0.0', false],
			'Bookmarks 16' => ['bookmarks', '16.2.8', true],
			'Bookmarks 17' => ['bookmarks', '17.0.3', true],
			'Bookmarks, the next line' => ['bookmarks', '17.1.0', false],
			'Bookmarks, an earlier line' => ['bookmarks', '15.2.1', false],
			'Collectives 4' => ['collectives', '4.7.1', true],
			'Collectives 4, a later minor version is read' => ['collectives', '4.9.0', true],
			'Collectives 4, below' => ['collectives', '4.7.0', false],
			'Collectives 3' => ['collectives', '3.6.2', false],
			'Collectives, a pre-release' => ['collectives', '4.10.0-beta.1', false],
		];
	}

	public static function writes(): array {
		return [
			'Tables 2, a later minor version' => ['tables', '2.5.0', false],
			'Tables 2, the tested line' => ['tables', '2.4.0', true],
			'Forms 5, a later minor version' => ['forms', '5.5.1', false],
			'Notes 6, a later minor version' => ['notes', '6.2.0', false],
			'Collectives 4, a later minor version' => ['collectives', '4.9.0', false],
			'Collectives 4, the tested line' => ['collectives', '4.7.3', true],
			'Talk, the tested line' => ['talk', '25.0.9', true],
		];
	}

	/** A tool that writes or marks never uses the wider rule for reading. */
	#[DataProvider('writes')]
	public function testAWriteKeepsTheTestedLines(string $provider, string $version, bool $supported): void {
		self::assertSame($supported, NativeAppVersions::supported($provider, $version, true));
		self::assertTrue(NativeAppVersions::supported($provider, $version));
	}

	public function testEveryAppHasOneApiNameWithoutAVersion(): void {
		self::assertSame(array_keys(NativeAppVersions::APPS), array_keys(NativeAppVersions::API));
		foreach (NativeAppVersions::API as $provider => $name) {
			self::assertMatchesRegularExpression('/^' . $provider . '-[a-z0-9.]+$/D', $name);
			self::assertDoesNotMatchRegularExpression('/[0-9]+\.[0-9]+\.[0-9]+/', $name, 'an installed app version is not part of the name');
		}
	}

	public function testTheSettingsNoticeNamesTheLinesAndSaysWhenLaterMinorVersionsAreRead(): void {
		self::assertSame(['5.3.11'], NativeAppVersions::unsupported($this->apps(['forms' => '5.2.14']))['forms']['supported']);
		self::assertTrue(NativeAppVersions::unsupported($this->apps(['forms' => '5.2.14']))['forms']['laterMinorRead']);
		self::assertFalse(NativeAppVersions::unsupported($this->apps(['deck' => '1.20.0']))['deck']['laterMinorRead']);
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
		self::assertTrue(NativeAppVersions::usable($this->apps(['deck' => '1.19.1']), 'deck', $user));
		self::assertFalse(NativeAppVersions::usable($this->apps(['tables' => '2.5.0']), 'tables', $user, true), 'a write keeps the tested lines');
	}

	public function testTheSettingsPageNamesOnlyInstalledAppsWithAnUnsupportedVersion(): void {
		self::assertSame([], NativeAppVersions::unsupported($this->apps(['mail' => '5.13.6', 'spreed' => '24.0.9'])));
		self::assertSame([], NativeAppVersions::unsupported($this->apps([])));
		self::assertSame([
			'mail' => ['version' => '5.14.0', 'supported' => ['5.13.1'], 'laterMinorRead' => false],
			'talk' => ['version' => '22.0.11', 'supported' => ['23.0.15', '24.0.9', '25.0.7'], 'laterMinorRead' => false],
		], NativeAppVersions::unsupported($this->apps(['mail' => '5.14.0', 'spreed' => '22.0.11'])));
	}
}
