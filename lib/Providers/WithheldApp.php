<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\Problem;

/**
 * One broken app does not take the others along. When an app's native API fails while its
 * tools are listed, that app alone is withheld: it offers no tool, and its entry keeps the status for the settings page.
 * Discovery never grants authority, so withholding is the safe side.
 */
final class WithheldApp {
	/**
	 * Whether `$error` withholds the one app. 403 and 404 mean the person cannot open it: the app is left out without an
	 * entry, as before. 401 is the person's Nextcloud session, which every app shares: it still ends the whole list.
	 */
	public static function applies(Problem $error): bool {
		return !in_array($error->status, [401, 403, 404], true);
	}

	public static function entry(string $provider, string $apiVersion, Problem $error): array {
		return ['provider' => $provider, 'apiVersion' => $apiVersion, 'policyVersion' => 'unavailable', 'enabled' => false, 'tools' => [],
			'conflict' => 'read-only', 'history' => 'audit-only', 'refresh' => 'manual', 'canRead' => false, 'canWrite' => false, 'nativeStatus' => $error->status];
	}
}
