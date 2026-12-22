<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCP\App\IAppManager;
use OCP\IUser;

/**
 * One table decides which app versions the agent works with. The app calls the apps' native
 * routes, so it works only with release lines whose routes were read and tested: each line (major.minor) with the
 * lowest version tested. Later patch versions of a listed line are accepted, because they bring the apps' own security
 * fixes. A line that is not listed, an earlier patch version, a pre-release and an unknown version are refused.
 *
 * For reading only, Tables 2, Forms 5, Notes 6 and Collectives 4 also accept a later minor version of their major line
 * (decided on 22 December 2026). Each answer is checked field by field (NativeFields), so a new field never reaches the AI. A
 * tool that writes or marks keeps the tested lines. Deck and Bookmarks need a listed line: each of their lines belongs
 * to certain Nextcloud versions.
 *
 * After every draft, outbox message and Talk message the app reads back what was stored, so a patch version that drops
 * an AI mark or changes a text fails instead of passing unnoticed (CommunicationProvider::findResult and verifyOutbox).
 */
final class NativeAppVersions {
	public const APPS = ['mail' => 'mail', 'talk' => 'spreed', 'deck' => 'deck', 'notes' => 'notes', 'tables' => 'tables', 'forms' => 'forms',
		'bookmarks' => 'bookmarks', 'collectives' => 'collectives'];
	public const LINES = [
		'mail' => ['5.13' => '5.13.1'],
		'talk' => ['23.0' => '23.0.15', '24.0' => '24.0.9', '25.0' => '25.0.7'],
		// Recorded on Nextcloud 32 to 35 on 22 December 2026.
		'deck' => ['1.16' => '1.16.9', '1.17' => '1.17.8', '1.18' => '1.18.7', '1.19' => '1.19.0'],
		'notes' => ['5.0' => '5.0.2', '6.1' => '6.1.0'],
		'tables' => ['1.0' => '1.0.10', '2.4' => '2.4.0'],
		'forms' => ['5.3' => '5.3.11'],
		'bookmarks' => ['16.2' => '16.2.8', '17.0' => '17.0.0'],
		'collectives' => ['4.7' => '4.7.1'],
	];
	/** The major lines in which a later minor version is read. */
	public const LATER_MINOR_READ = ['tables' => '2', 'forms' => '5', 'notes' => '6', 'collectives' => '4'];
	/**
	 * One name per native API, the same in the panel (readRuntime.ts): the route contract the browser knows, never the
	 * installed version, so a later version needs no new name.
	 */
	public const API = ['mail' => 'mail-api', 'talk' => 'talk-v4', 'deck' => 'deck-v1.0', 'notes' => 'notes-v1', 'tables' => 'tables-v1', 'forms' => 'forms-v3',
		'bookmarks' => 'bookmarks-api', 'collectives' => 'collectives-v1.0'];

	/** The one check every place uses: the app is enabled for the person, and its installed version is supported. */
	public static function usable(IAppManager $apps, string $provider, ?IUser $user, bool $write = false): bool {
		$app = self::APPS[$provider] ?? null;
		return $app !== null && $apps->isEnabledForUser($app, $user) && self::supported($provider, $apps->getAppVersion($app), $write);
	}

	/** `$write`: for a tool that writes or marks, which keeps the tested lines. */
	public static function supported(string $provider, string $version, bool $write = false): bool {
		if (!preg_match('/^(([0-9]{1,4})\.[0-9]{1,4})\.[0-9]{1,4}$/D', $version, $match) || !isset(self::LINES[$provider])) {
			return false;
		}
		$lowest = self::LINES[$provider][$match[1]] ?? null;
		if ($lowest !== null) {
			return version_compare($version, $lowest, '>=');
		}
		if ($write || (self::LATER_MINOR_READ[$provider] ?? null) !== $match[2]) {
			return false;
		}
		// A later minor version: after the newest listed line of the same major version.
		$newest = null;
		foreach (self::LINES[$provider] as $line => $from) {
			if (str_starts_with($line, $match[2] . '.') && ($newest === null || version_compare($from, $newest, '>'))) {
				$newest = $from;
			}
		}
		return $newest !== null && version_compare($version, $newest, '>');
	}

	/**
	 * For the settings page: the installed apps whose version the agent does not work with, the lowest version of each
	 * tested line, and whether later minor versions are read. An app that is not enabled is left out; its card says
	 * nothing about versions.
	 *
	 * @return array<string, array{version: string, supported: list<string>, laterMinorRead: bool}>
	 */
	public static function unsupported(IAppManager $apps): array {
		$result = [];
		foreach (self::APPS as $provider => $app) {
			// isInstalled() is deprecated from Nextcloud 32, but its replacement is missing in Nextcloud 31.
			if (!$apps->isInstalled($app)) {
				continue;
			}
			$version = $apps->getAppVersion($app);
			if (!self::supported($provider, $version)) {
				$result[$provider] = ['version' => $version, 'supported' => array_values(self::LINES[$provider]), 'laterMinorRead' => isset(self::LATER_MINOR_READ[$provider])];
			}
		}
		return $result;
	}
}
