<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Settings;

use OCA\FadenstackAgent\AppInfo\Application;
use OCA\FadenstackAgent\Providers\NativeAppVersions;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\SharedAi\Settings;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Settings\ISettings;
use OCP\Util;

class Admin implements ISettings {
	public function __construct(
		private Configuration $config,
		private IInitialState $state,
		private IAppManager $apps,
		private ?Settings $sharedAi = null,
	) {
	}
	public function getForm(): TemplateResponse {
		$this->provideState();
		Util::addScript(Application::APP_ID, Application::APP_ID . '-admin');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-admin');
		return new TemplateResponse(Application::APP_ID, 'admin');
	}
	/** What the page reads with loadState. */
	public function provideState(): void {
		$this->state->provideInitialState('admin-config', $this->config->get());
		$this->state->provideInitialState('admin-providers', $this->config->providers());
		// Nextcloud drops any state that is not a plain value, an array or JsonSerializable, with a line in its log only.
		$this->state->provideInitialState('admin-unsupported-versions', NativeAppVersions::unsupported($this->apps));
		// Shared AI: never the key, only whether one is saved.
		if ($this->sharedAi !== null) {
			$this->state->provideInitialState('admin-shared-ai', [...$this->sharedAi->adminView(), 'enabled' => $this->config->get()['enabled']]);
		}
	}
	public function getSection(): string {
		return 'additional';
	}
	public function getPriority(): int {
		return 50;
	}
}
