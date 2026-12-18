<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Listener;

use OCA\FadenstackAgent\AppInfo\Application;
use OCA\FadenstackAgent\Service\Configuration;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Security\IContentSecurityPolicyManager;
use OCP\Util;

/** @implements IEventListener<BeforeTemplateRenderedEvent> */
class ShellListener implements IEventListener {
	public function __construct(
		private Configuration $config,
		private IInitialState $state,
		private IContentSecurityPolicyManager $csp,
	) {
	}
	public function handle(Event $event): void {
		if (!$event instanceof BeforeTemplateRenderedEvent || !$event->isLoggedIn() || $event->getResponse()->getRenderAs() !== 'user') {
			return;
		}
		$config = $this->config->get();
		$this->state->provideInitialState('config', $config);
		$policy = self::policy($config, $this->config->sharedMode());
		if ($policy !== null) {
			$this->csp->addDefaultPolicy($policy);
		}
		Util::addInitScript(Application::APP_ID, Application::APP_ID . '-assistant');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-assistant');
	}

	/**
	 * What the panel adds to the page's policy, or null. With a Fadenstack server the panel connects to the server's
	 * origin. With shared AI it talks only to this Nextcloud's relay. A server address saved before then stays out of
	 * connect-src. worker-src 'self' is for the panel's own PDF worker (pdf.ts) and is added as before.
	 *
	 * @param array{enabled: bool, serverUrl: string, development: bool} $config
	 */
	public static function policy(array $config, bool $shared): ?ContentSecurityPolicy {
		if (!$config['enabled'] || !$config['serverUrl']) {
			return null;
		}
		$policy = new ContentSecurityPolicy();
		if (!$shared) {
			$policy->addAllowedConnectDomain(Configuration::origin($config['serverUrl'], $config['development']));
		}
		$policy->addAllowedWorkerSrcDomain("'self'");
		return $policy;
	}
}
