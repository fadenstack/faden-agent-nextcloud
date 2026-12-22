<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Migration;

use OCA\FadenstackAgent\AppInfo\Application;
use OCA\FadenstackAgent\Providers\ProviderPolicyDocument;
use OCP\IConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Notes, Deck, Bookmarks, Forms, Tables and Collectives are off after the update, whatever occ set under the development
 * option before: the administrator turns each on in the settings page. What they entered for an app (its collections and
 * class) stays; the other apps and all other settings stay as they are. Nextcloud runs this step once.
 */
class Version000300Date20261222120000 extends SimpleMigrationStep {
	private const OFF = ['notes', 'deck', 'bookmarks', 'forms', 'tables', 'collectives'];

	public function __construct(
		private IConfig $config,
	) {
	}

	public function postSchemaChange(IOutput $output, \Closure $schemaClosure, array $options): void {
		$raw = $this->config->getAppValue(Application::APP_ID, 'provider_policy', '');
		try {
			$document = ProviderPolicyDocument::decode($raw);
		} catch (\Throwable) {
			// No saved settings, or settings no app reads (each read refuses them): nothing to switch off.
			return;
		}
		$changed = false;
		foreach (self::OFF as $section) {
			if (!is_array($document[$section] ?? null) || (($document[$section]['enabled'] ?? false) === false && ($document[$section]['writesEnabled'] ?? false) === false)) {
				continue;
			}
			$document[$section] = ['enabled' => false, 'writesEnabled' => false] + $document[$section];
			$changed = true;
		}
		if ($changed) {
			$this->config->setAppValue(Application::APP_ID, 'provider_policy', ProviderPolicyDocument::encode($document));
		}
	}
}
