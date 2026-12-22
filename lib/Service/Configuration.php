<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Service;

use OCA\FadenstackAgent\AppInfo\Application;
use OCA\FadenstackAgent\Providers\ProviderPolicy;
use OCA\FadenstackAgent\Providers\ProviderPolicyDocument;
use OCA\FadenstackAgent\SharedAi\Address;
use OCA\FadenstackAgent\SharedAi\Settings;
use OCP\IConfig;

class Configuration {
	public const MODE_KEY = 'ai_mode';
	public const MODE_SERVER = 'server';
	public const MODE_SHARED = 'shared';
	public function __construct(
		private IConfig $config,
	) {
	}

	public static function origin(string $url, bool $development): string {
		$p = parse_url($url);
		if (!$p || !isset($p['scheme'], $p['host']) || isset($p['user']) || isset($p['pass'])
			|| isset($p['query']) || isset($p['fragment']) || !in_array($p['path'] ?? '', ['', '/'], true)) {
			throw new Problem('Use a server origin without credentials, path, query or fragment.');
		}
		$host = strtolower($p['host']);
		$local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
		if ($p['scheme'] !== 'https' && !($p['scheme'] === 'http' && $local && $development)) {
			throw new Problem('HTTPS is required; localhost HTTP needs the development option.');
		}
		if (!preg_match('/^(\[[0-9a-f:]+\]|[a-z0-9.-]+)$/D', $host)) {
			throw new Problem('Invalid server hostname.');
		}
		return $p['scheme'] . '://' . $host . (isset($p['port']) ? ':' . $p['port'] : '');
	}

	public function get(): array {
		return [
			'enabled' => $this->config->getAppValue(Application::APP_ID, 'integration_enabled', '0') === '1',
			'serverUrl' => $this->config->getAppValue(Application::APP_ID, 'server_url', ''),
			'agent' => $this->config->getAppValue(Application::APP_ID, 'agent', ''),
			'development' => $this->config->getAppValue(Application::APP_ID, 'development', '0') === '1',
		];
	}

	/** Opt-in until compatible SDK/gateway and deployment acceptance are complete. A server feature (NC-D2): off with shared AI. */
	public function historyEnabled(): bool {
		return !$this->sharedMode() && $this->config->getAppValue(Application::APP_ID, 'history_enabled', '0') === '1';
	}

	/**
	 * Which AI the app uses: a Fadenstack server (`server`) or the administrator's own OpenAI-compatible service, which the
	 * app's PHP relays (`shared`). A missing or unknown value is the server, so existing installations change nothing.
	 */
	public function mode(): string {
		return $this->config->getAppValue(Application::APP_ID, self::MODE_KEY, self::MODE_SERVER) === self::MODE_SHARED ? self::MODE_SHARED : self::MODE_SERVER;
	}

	public function sharedMode(): bool {
		return $this->mode() === self::MODE_SHARED;
	}

	/**
	 * Where the panel's data goes, as the scope policy names it: the server origin, or the shared AI service's origin. ''
	 * when the chosen mode is off or incomplete. Server mode: the same condition FileService::identity() used before.
	 */
	public function activeDestination(): string {
		if (!$this->sharedMode()) {
			$c = $this->get();
			return $c['enabled'] && $c['agent'] && $c['serverUrl'] ? $c['serverUrl'] : '';
		}
		try {
			$this->requireActive();
			return Address::parse($this->config->getAppValue(Application::APP_ID, Settings::URL_KEY, ''))->origin();
		} catch (Problem) {
			return '';
		}
	}

	/**
	 * The AI marks on files are always on. The development option no longer reads `file_provenance_enabled`
	 * (owner, 7 Dec 2026): every file the agent writes is marked as the marking policy requires.
	 */
	public function fileProvenanceEnabled(): bool {
		return true;
	}

	/** Distinct server-controlled opt-in for verified read-only Files tools (nc_files_organize_read, nc_files_shares_read). Default false. */
	public function filesReadsEnabled(): bool {
		return $this->config->getAppValue(Application::APP_ID, 'files_reads_enabled', '0') === '1';
	}

	/**
	 * Nextcloud apps whose tools this release offers without the development option (owner, 1 Dec 2026). Each one still
	 * needs the administrator's switches (provider_policy, provider_reads_enabled, provider_writes_enabled), off by
	 * default. An app leaves this list, and stays development-only, when its code, marks or checks are not ready.
	 */
	public const RELEASED_PROVIDERS = ['calendar', 'tasks', 'contacts', 'mail', 'talk', 'notes', 'deck', 'bookmarks', 'forms', 'tables', 'collectives'];

	/**
	 * The person's time zone as set in their Nextcloud (personal settings, Language and locale), or '' when unset. The
	 * panel tells the model the zone and the local time with each request (rule of 2 Dec 2026, finding 5).
	 */
	public function userTimeZone(string $uid): string {
		$zone = $this->config->getUserValue($uid, 'core', 'timezone', '');
		return is_string($zone) && preg_match('#^[A-Za-z_]+(?:/[A-Za-z0-9_+\-]+){0,2}$|^UTC$#D', $zone) ? $zone : '';
	}

	/** Whether an app's tools may run at all: released, or any app while the development option is on. */
	public function providerAvailable(string $section): bool {
		return in_array($section, self::RELEASED_PROVIDERS, true) || $this->get()['development'];
	}

	/** The administrator's read switch for one app: on, and the app available (released, or the development option). */
	public function providerReadsEnabled(string $section): bool {
		return $this->config->getAppValue(Application::APP_ID, 'provider_reads_enabled', '0') === '1' && $this->providerAvailable($section);
	}

	/** The administrator's write switch for one app; each change still waits for the person's approval. Off with shared AI. */
	public function providerWritesEnabled(string $section): bool {
		return !$this->sharedMode() && $this->config->getAppValue(Application::APP_ID, 'provider_writes_enabled', '0') === '1' && $this->providerAvailable($section);
	}

	/** Whether the agent may use any other app at all: the browser's flag; each app is still checked on its own. */
	public function anyProviderReadsEnabled(): bool {
		return $this->providerSections() !== [];
	}

	/** The apps whose tools the agent offers: on in provider_policy, available, and the read switch on. */
	public function providerSections(): array {
		if ($this->config->getAppValue(Application::APP_ID, 'provider_reads_enabled', '0') !== '1') {
			return [];
		}
		try {
			$document = ProviderPolicyDocument::decode($this->config->getAppValue(Application::APP_ID, 'provider_policy', ''));
		} catch (\Throwable) {
			return [];
		}
		$active = [];
		foreach (ProviderPolicyDocument::SECTIONS as $section) {
			if (!array_key_exists($section, $document) || !$this->providerAvailable($section)) {
				continue;
			}
			try {
				if (ProviderPolicyDocument::section($document[$section])['enabled']) {
					$active[] = $section;
				}
			} catch (\Throwable) {
				continue;
			}
		}
		return $active;
	}

	/** The settings page's view of the released apps; an unset app shows as off. `readOnly`: the apps the agent only reads. */
	public function providers(): array {
		$raw = $this->config->getAppValue(Application::APP_ID, 'provider_policy', '');
		$valid = true;
		try {
			$document = $raw === '' ? ['version' => 1] : ProviderPolicyDocument::decode($raw);
		} catch (\Throwable) {
			$document = ['version' => 1];
			$valid = false;
		}
		$apps = [];
		foreach (self::RELEASED_PROVIDERS as $section) {
			$sending = in_array($section, ProviderPolicyDocument::SENDING, true);
			$apps[$section] = ['enabled' => false, 'writesEnabled' => false, 'collections' => [], 'sourceClass' => 'standard', ...($sending ? ['sendEnabled' => false] : [])];
			if (array_key_exists($section, $document)) {
				try {
					$apps[$section] = ProviderPolicyDocument::section($document[$section]);
				} catch (\Throwable) {
					$valid = false;
				}
			}
			// "Allow sending" is a switch of Mail and Talk only.
			if (!$sending) {
				unset($apps[$section]['sendEnabled']);
			}
		}
		return ['apps' => $apps, 'policyValid' => $valid, 'organisationDomains' => $this->organisationDomains(), 'readOnly' => ProviderPolicy::READ_ONLY];
	}

	/**
	 * The administrator's "Allow sending" for Mail or Talk: the app is active (on, released or the development option,
	 * the read switch), "propose changes" is on, and sending is on. The person's own "Send for me" is checked apart.
	 */
	public function sendingAllowed(string $section): bool {
		if (!in_array($section, ProviderPolicyDocument::SENDING, true) || !in_array($section, $this->providerSections(), true) || !$this->providerWritesEnabled($section)) {
			return false;
		}
		try {
			$config = ProviderPolicyDocument::section(ProviderPolicyDocument::decode($this->config->getAppValue(Application::APP_ID, 'provider_policy', ''))[$section] ?? null);
		} catch (\Throwable) {
			return false;
		}
		return $config['writesEnabled'] && $config['sendEnabled'];
	}

	/**
	 * Saves the settings page's per-app switches. Apps the page does not show (development-only ones, set with occ)
	 * are kept as they are. The read and write switches follow the sections: on when any app is on. "Allow sending"
	 * (Mail and Talk only) is kept only while the app and "propose changes" are on.
	 */
	public function saveProviders(array $apps, array $organisationDomains): array {
		if (array_diff(array_keys($apps), self::RELEASED_PROVIDERS)) {
			throw new Problem('Only the apps listed on this page can be set here.', 400);
		}
		$raw = $this->config->getAppValue(Application::APP_ID, 'provider_policy', '');
		try {
			$document = $raw === '' ? ['version' => 1] : ProviderPolicyDocument::decode($raw);
		} catch (\Throwable) {
			throw new Problem('The saved app settings cannot be read. Correct provider_policy with occ first.', 409);
		}
		foreach ($apps as $section => $input) {
			if (!is_array($input) || !is_bool($input['enabled'] ?? null) || !is_bool($input['writesEnabled'] ?? null) || !is_bool($input['sendEnabled'] ?? false)
				|| !is_array($input['collections'] ?? null) || !in_array($input['sourceClass'] ?? null, ['standard', 'protected'], true)) {
				throw new Problem('Check the settings of ' . $section . '.', 400);
			}
			$collections = [];
			foreach ($input['collections'] as $collection) {
				if (!is_string($collection)) {
					throw new Problem('Check the settings of ' . $section . '.', 400);
				}
				$collection = trim($collection);
				if ($collection !== '' && !in_array($collection, $collections, true)) {
					$collections[] = $collection;
				}
			}
			// An app the agent only reads keeps its changes off, whatever the page sends.
			$entry = ['enabled' => $input['enabled'], 'collections' => $collections, 'sourceClass' => $input['sourceClass'],
				'writesEnabled' => $input['enabled'] && $input['writesEnabled'] && !in_array($section, ProviderPolicy::READ_ONLY, true)];
			if (in_array($section, ProviderPolicyDocument::SENDING, true)) {
				$entry['sendEnabled'] = $entry['writesEnabled'] && ($input['sendEnabled'] ?? false);
			}
			try {
				ProviderPolicyDocument::section($entry);
				$this->assertCollections($section, $collections);
			} catch (Problem $e) {
				throw new Problem('Check the settings of ' . $section . ': ' . $e->getMessage(), 400);
			} catch (\Throwable) {
				throw new Problem($input['enabled'] && !$collections
					? 'Name at least one collection for ' . $section . ', or turn it off.'
					: 'Check the settings of ' . $section . ': at most ' . ProviderPolicyDocument::MAX_COLLECTIONS . ' collections, each a single name.', 400);
			}
			$document[$section] = $entry;
		}
		$domains = self::normaliseDomains($organisationDomains);
		$reads = $writes = false;
		foreach (ProviderPolicyDocument::SECTIONS as $section) {
			if (!array_key_exists($section, $document)) {
				continue;
			}
			try {
				$config = ProviderPolicyDocument::section($document[$section]);
			} catch (\Throwable) {
				continue;
			}
			$reads = $reads || $config['enabled'];
			$writes = $writes || ($config['enabled'] && $config['writesEnabled']);
		}
		$this->config->setAppValue(Application::APP_ID, 'provider_policy', ProviderPolicyDocument::encode($document));
		$this->config->setAppValue(Application::APP_ID, 'provider_reads_enabled', $reads ? '1' : '0');
		$this->config->setAppValue(Application::APP_ID, 'provider_writes_enabled', $writes ? '1' : '0');
		$this->config->setAppValue(Application::APP_ID, 'organisation_domains', json_encode($domains, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
		return $this->providers();
	}

	/** The same per-app collection rules as the runtime policy (ProviderPolicy), checked before anything is saved. */
	private function assertCollections(string $section, array $collections): void {
		foreach ($collections as $id) {
			$ok = match ($section) {
				'calendar', 'tasks', 'contacts' => true,
				'mail' => $id === 'personal' || preg_match('/^[1-9][0-9]{0,14}$/D', $id) === 1,
				'talk' => $id === 'personal' || preg_match('/^[a-z0-9]{4,30}$/D', $id) === 1,
				'notes', 'bookmarks', 'forms' => $id === 'personal',
				'deck', 'tables', 'collectives' => $id === 'personal' || preg_match('/^[1-9][0-9]{0,14}$/D', $id) === 1,
				default => false,
			};
			if (!$ok) {
				throw new Problem('"' . $id . '" is not a valid collection for ' . $section . '.', 400);
			}
		}
	}

	/** The organisation's own mail domains (Mail's "written with AI" line goes only to people outside them). */
	public function organisationDomains(): array {
		try {
			$value = json_decode($this->config->getAppValue(Application::APP_ID, 'organisation_domains', '[]'), true, 4, JSON_THROW_ON_ERROR);
			return is_array($value) ? self::normaliseDomains($value) : [];
		} catch (\Throwable) {
			return [];
		}
	}

	/** Trimmed, a leading "@" or "." removed, lower case; only names that look like domains, at most 50. */
	public static function normaliseDomains(array $values): array {
		$domains = [];
		foreach ($values as $value) {
			if (!is_string($value)) {
				throw new Problem('List each domain as text, for example example.com.', 400);
			}
			$domain = strtolower(ltrim(trim($value), '@.'));
			if ($domain === '') {
				continue;
			}
			if (strlen($domain) > 253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/D', $domain)) {
				throw new Problem('"' . $value . '" is not a domain such as example.com.', 400);
			}
			if (!in_array($domain, $domains, true)) {
				$domains[] = $domain;
			}
		}
		if (count($domains) > 50) {
			throw new Problem('List at most 50 domains.', 400);
		}
		return $domains;
	}

	/** Typed Files organization pilot; separate from the legacy adapter switch. */
	public function filesMutationsEnabled(): bool {
		return !$this->sharedMode() && $this->get()['development'] && $this->config->getAppValue(Application::APP_ID, 'files_mutations_enabled', '0') === '1';
	}

	/** Explicit alternative when a native index is absent; never a filename fallback. */
	public function boundedContentEnabled(): bool {
		return !$this->sharedMode() && $this->get()['development'] && $this->config->getAppValue(Application::APP_ID, 'files_bounded_content_enabled', '0') === '1';
	}

	/** Distinct server-controlled opt-in for experimental single-folder creation (nc_files_create_folder). Default false, development-only. */
	public function folderCreateEnabled(): bool {
		return !$this->sharedMode() && $this->get()['development']
			&& $this->config->getAppValue(Application::APP_ID, 'folder_create_enabled', '0') === '1';
	}

	/** Release gate: backed by ticketed native DAV effect guard holding LOCK_SHARED. */
	public function folderDispatchSupported(): bool {
		return $this->config->getSystemValueBool('filelocking.enabled', true)
			&& $this->config->getSystemValueString('memcache.locking', '') === '';
	}

	public function save(string $serverUrl, string $agent, bool $enabled, bool $development): array {
		$origin = self::origin(trim($serverUrl), $development);
		if (!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $agent)) {
			throw new Problem('An agent identifier of letters, digits, hyphens and underscores is required.');
		}
		foreach (['server_url' => $origin, 'agent' => $agent, 'integration_enabled' => $enabled ? '1' : '0',
			'development' => $development ? '1' : '0'] as $key => $value) {
			$this->config->setAppValue(Application::APP_ID, $key, $value);
		}
		return $this->get();
	}

	/**
	 * The app's main switch alone, for shared AI's settings (server mode saves it with the server's address). Written as
	 * save() writes it, so both modes keep one value type.
	 */
	public function setEnabled(bool $enabled): void {
		$this->config->setAppValue(Application::APP_ID, 'integration_enabled', $enabled ? '1' : '0');
	}

	/** The server mode's check, unchanged. Server-only code (identity, policy, signer, journal) fails here with shared AI. */
	public function requireEnabled(): void {
		if ($this->sharedMode()) {
			throw new Problem('This works only with a Fadenstack server. Your administrator chose shared AI.', 403);
		}
		$c = $this->get();
		if (!$c['enabled'] || !$c['agent'] || !$c['serverUrl']) {
			throw new Problem('The administrator has not enabled and configured Fadenstack Agent.', 403);
		}
		self::origin($c['serverUrl'], $c['development']);
	}

	/**
	 * The read path's check in either mode. Server mode: requireEnabled(), unchanged. Shared AI: the main switch on, a valid
	 * address and a model. The key is optional (a local service may need none).
	 */
	public function requireActive(): void {
		if (!$this->sharedMode()) {
			$this->requireEnabled();
			return;
		}
		$url = $this->config->getAppValue(Application::APP_ID, Settings::URL_KEY, '');
		$model = $this->config->getAppValue(Application::APP_ID, Settings::MODEL_KEY, '');
		if (!$this->get()['enabled'] || $url === '' || !Settings::validModel($model)) {
			throw new Problem('The administrator has not enabled and configured Fadenstack Agent.', 403);
		}
		try {
			Address::parse($url);
		} catch (Problem) {
			throw new Problem('The administrator has not enabled and configured Fadenstack Agent.', 403);
		}
	}
}
