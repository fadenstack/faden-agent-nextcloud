<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCP\App\IAppManager;
use OCP\IUser;

/**
 * The Mail and Talk versions the agent works with. The app calls their native routes, so it works only with release
 * lines whose routes were read and tested: each line (major.minor) with the lowest version tested. Later patch versions
 * of a listed line are accepted, because they bring Mail's and Talk's own security fixes. A line that is not listed, an
 * earlier patch version, a pre-release and an unknown version are refused. After every draft, outbox message and Talk
 * message the app reads back what was stored, so a patch version that drops an AI mark or changes a text fails instead
 * of passing unnoticed (CommunicationProvider::findResult and verifyOutbox).
 */
final class NativeAppVersions {
	public const APPS = ['mail' => 'mail', 'talk' => 'spreed'];
	public const LINES = [
		'mail' => ['5.13' => '5.13.1'],
		'talk' => ['23.0' => '23.0.15', '24.0' => '24.0.9', '25.0' => '25.0.7'],
	];

	/** The one check every place uses: the app is enabled for the person, and its installed version is supported. */
	public static function usable(IAppManager $apps, string $provider, ?IUser $user): bool {
		$app = self::APPS[$provider] ?? null;
		return $app !== null && $apps->isEnabledForUser($app, $user) && self::supported($provider, $apps->getAppVersion($app));
	}

	public static function supported(string $provider, string $version): bool {
		if (!preg_match('/^([0-9]{1,4}\.[0-9]{1,4})\.[0-9]{1,4}$/D', $version, $match)) {
			return false;
		}
		$lowest = self::LINES[$provider][$match[1]] ?? null;
		return $lowest !== null && version_compare($version, $lowest, '>=');
	}

	/**
	 * For the settings page: the installed apps whose version the agent does not work with. An app that is not enabled
	 * is left out; its card says nothing about versions.
	 *
	 * @return array<string, array{version: string, supported: list<string>}>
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
				$result[$provider] = ['version' => $version, 'supported' => array_values(self::LINES[$provider])];
			}
		}
		return $result;
	}
}
