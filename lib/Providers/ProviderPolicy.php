<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\AppInfo\Application;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCP\IConfig;
use OCP\IUserSession;

/** Separate provider scopes preserve the existing Files policy and its legacy defaults. */
final class ProviderPolicy {
	/**
	 * Apps whose tools would write without an AI mark. The development option opens their reads only; their writes
	 * stay refused whatever the administrator sets (owner, 7 Dec 2026).
	 */
	public const READ_ONLY = ['tables', 'deck', 'collectives', 'forms', 'notes', 'bookmarks', 'whiteboard', 'flow'];

	public function __construct(
		private IConfig $config,
		private Configuration $configuration,
		private ScopePolicy $filesPolicy,
		private IUserSession $users,
	) {
	}

	private function parsePolicy(string $section, bool $audit = false): array {
		if (!$audit) {
			// Either mode; with shared AI the write switches below are off (Configuration::providerWritesEnabled).
			$this->configuration->requireActive();
		}
		// A released app needs only the administrator's switches; any other app also needs the development option.
		if (!$audit && !$this->configuration->providerReadsEnabled($section)) {
			throw new Problem('The native provider read slice is unavailable.', 403);
		}
		$uid = $this->users->getUser()?->getUID();
		if ($uid === null) {
			throw new Problem('Sign in to Nextcloud.', 401);
		}
		$raw = $this->config->getAppValue(Application::APP_ID, 'provider_policy', '');
		if ($raw === '') {
			throw new Problem(ucfirst($section) . ' tools have not been enabled by the administrator.', 403);
		}
		try {
			$value = ProviderPolicyDocument::decode($raw);
			if (!array_key_exists($section, $value)) {
				throw new \OutOfBoundsException();
			}
			$config = ProviderPolicyDocument::section($value[$section]);
			$collections = $config['collections'];
			$sourceClass = $config['sourceClass'];
			$writesAllowed = $config['writesEnabled'] && $this->configuration->providerWritesEnabled($section)
				&& !in_array($section, self::READ_ONLY, true);
			// The administrator's "Allow sending" (Mail and Talk); the person's own "Send for me" is checked apart (SendForMe).
			$sendAllowed = $writesAllowed && $config['sendEnabled'] && in_array($section, ProviderPolicyDocument::SENDING, true);
		} catch (\OutOfBoundsException) {
			throw new Problem(ucfirst($section) . ' tools have not been configured.', 403);
		} catch (\Throwable) {
			throw new Problem('The administrator provider policy is invalid.', 503);
		}
		if (!$audit && !$config['enabled']) {
			throw new Problem(ucfirst($section) . ' tools have been disabled by the administrator.', 403);
		}
		$base = $this->filesPolicy->getPolicy($uid, $this->configuration->sharedMode() ? $this->configuration->activeDestination() : $this->configuration->get()['serverUrl']);
		$policyVersion = hash('sha256', json_encode([$uid, $base['version'], $value, $writesAllowed], JSON_THROW_ON_ERROR));
		return ['actor' => $uid, 'collections' => $collections, 'sourceClass' => $sourceClass,
			'policyVersion' => $policyVersion, 'processing' => $base, 'writesEnabled' => $writesAllowed, 'sendEnabled' => $sendAllowed];
	}

	public function calendar(): array {
		return $this->parsePolicy('calendar');
	}
	public function agentfile(): array {
		$policy = $this->parsePolicy('agentfile');
		foreach ($policy['collections'] as $id) {
			if (!preg_match('/^[1-9][0-9]{0,14}$/D', $id)) {
				throw new Problem('Use numeric native definition file IDs.', 503);
			}
		}
		return $policy;
	}

	public function tasks(): array {
		return $this->parsePolicy('tasks');
	}

	public function contacts(): array {
		return $this->parsePolicy('contacts');
	}

	public function structured(string $provider, bool $audit = false): array {
		if (!in_array($provider, ['tables', 'deck'], true)) {
			throw new Problem('Unsupported structured provider.', 400);
		}
		$policy = $this->parsePolicy($provider, $audit);
		foreach ($policy['collections'] as $id) {
			// Personal: the boards Deck and the tables Tables list for the signed-in person now (DeckRead, TablesRead).
			if ($id !== 'personal' && !preg_match('/^[1-9][0-9]{0,14}$/D', $id)) {
				throw new Problem('Use numeric native collection identifiers.', 503);
			}
		}
		return $policy;
	}

	public function communication(string $provider, bool $audit = false): array {
		if (!in_array($provider, ['mail', 'talk'], true)) {
			throw new Problem('Unsupported communications provider.', 400);
		}
		$policy = $this->parsePolicy($provider, $audit);
		foreach ($policy['collections'] as $id) {
			// Personal: the signed-in person's own Mail accounts or own Talk conversations, resolved from the native
			// session, never from an agent file or tool argument (as for the content providers below).
			if ($id !== 'personal' && !preg_match($provider === 'mail' ? '/^[1-9][0-9]{0,14}$/D' : '/^[a-z0-9]{4,30}$/D', $id)) {
				throw new Problem('Use canonical native account or room identifiers.', 503);
			}
		}
		return $policy;
	}

	public function content(string $provider, bool $audit = false): array {
		if (!in_array($provider, ['collectives', 'forms', 'notes', 'bookmarks'], true)) {
			throw new Problem('Unsupported content provider.', 400);
		}
		$policy = $this->parsePolicy($provider, $audit);
		foreach ($policy['collections'] as $id) {
			// Personal denotes only the signed-in user's native collection. It is
			// never a principal supplied by an agent file or tool argument.
			$personal = $id === 'personal' && in_array($provider, ['collectives', 'forms', 'notes', 'bookmarks'], true);
			$numeric = in_array($provider, ['collectives', 'forms'], true) && preg_match('/^[1-9][0-9]{0,14}$/D', $id);
			if (!$personal && !$numeric) {
				throw new Problem('Use a supported native content collection.', 503);
			}
		}
		return $policy;
	}

	public function workflow(string $provider, bool $audit = false): array {
		if (!in_array($provider, ['whiteboard', 'flow'], true)) {
			throw new Problem('Unsupported native workflow provider.', 400);
		}
		$policy = $this->parsePolicy($provider, $audit);
		if ($policy['collections'] !== ['personal']) {
			throw new Problem('Only the current native personal workflow collection is supported.', 503);
		}
		return $policy;
	}
	public function engine(string $provider, bool $audit = false): array {
		if (!in_array($provider, ['windmill', 'n8n'], true)) {
			throw new Problem('Unsupported workflow engine.', 400);
		}
		$policy = $this->parsePolicy($provider, $audit);
		foreach ($policy['collections'] as $id) {
			try {
				EngineEndpoint::id($id);
			} catch (Problem) {
				throw new Problem('Use canonical administrator-configured engine connection identifiers.', 503);
			}
		}
		return $policy;
	}

	/** Disabling dispatch retains authorized native audit/inspection; revoked scope still denies. */
	public function audit(string $provider): array {
		if (!in_array($provider, ['calendar', 'tasks', 'contacts', 'tables', 'deck', 'mail', 'talk', 'collectives', 'forms', 'notes', 'bookmarks', 'whiteboard', 'flow'], true)) {
			throw new Problem('Unsupported provider audit.', 400);
		}
		return $this->parsePolicy($provider, true);
	}

	public function assertDisclosure(array $policy, ?string $sourceClass = null): void {
		$sourceClass ??= $policy['sourceClass'];
		if ($sourceClass === 'unknown' || !in_array($sourceClass, $policy['processing']['sourceClasses'], true)
			|| ($sourceClass === 'protected' && $policy['processing']['downstreamPolicy'] !== 'configured')) {
			throw new Problem('This provider source cannot be processed under the configured policy.', 403);
		}
	}
}
