<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\SharedAi;

use OCA\FadenstackAgent\AppInfo\Application;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCP\IAppConfig;
use OCP\Security\ICrypto;

/**
 * The administrator's shared AI: address, key, model, server kind and limits, in Nextcloud's app config. The key is sealed
 * with ICrypto together with the address it belongs to, stored lazy and sensitive, and never returned by a route, a page or
 * a log (ASVS 5.0 V13.3.1, V14.2.4). A new address deletes the key; so does a sealed key that no longer opens.
 */
final class Settings {
	public const URL_KEY = 'shared_ai_url';
	public const MODEL_KEY = 'shared_ai_model';
	public const KIND_KEY = 'shared_ai_kind';
	public const PARALLEL_KEY = 'shared_ai_parallel';
	public const LOCAL_KEY = 'shared_ai_local';
	public const PLAIN_HTTP_KEY = 'shared_ai_plain_http';
	public const SECRET_KEY = 'shared_ai_key';
	public const CHECK_KEY = 'shared_ai_check';
	/** The SDK 0.3.2 dialects (EndpointDialect.all): the server kind the administrator picks. */
	public const KINDS = ['openai-compatible', 'openai', 'azure-openai', 'ollama', 'lm-studio', 'vllm', 'sglang', 'llama.cpp', 'litellm', 'openrouter', 'mistral'];
	public const DEFAULT_KIND = 'openai-compatible';
	public const DEFAULT_PARALLEL = 3;
	public const MAX_PARALLEL = 50;
	/** The read tools of contracts/nextcloud-agent.json (risk "read"): the only tools shared AI offers until writes are allowed. */
	public const READ_TOOLS = ['nc_get_selected_file', 'nc_get_file_metadata', 'nc_search_files', 'nc_search_in_file', 'nc_search_content',
		'nc_read_file', 'nc_list_folder', 'nc_files_organize_read', 'nc_files_shares_read', 'nc_calendar_list', 'nc_calendar_read',
		'nc_tasks_read', 'nc_contacts_list', 'nc_contacts_find', 'nc_contacts_read', 'nc_mail_read', 'nc_talk_read', 'nc_notes_read', 'nc_deck_read', 'nc_bookmarks_read', 'nc_forms_read', 'nc_tables_read', 'nc_collectives_read'];
	private const DOMAIN = 'fadenstack-shared-ai-key-v1';
	private const MAX_CHECK_BYTES = 16384;
	/** The steps SGLang's operator can leave out for its mark (RequestBody::SGLANG_REFUSALS), or none. */
	private const WATERMARK_STEPS = [null, 'flag', 'key'];

	public function __construct(
		private IAppConfig $config,
		private ICrypto $crypto,
	) {
	}

	public static function validModel(string $model): bool {
		return preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/@+\-]{0,199}$#D', $model) === 1;
	}

	private function get(string $key, string $default = ''): string {
		return $this->config->getValueString(Application::APP_ID, $key, $default);
	}

	public function mode(): string {
		return $this->get(Configuration::MODE_KEY, Configuration::MODE_SERVER) === Configuration::MODE_SHARED ? Configuration::MODE_SHARED : Configuration::MODE_SERVER;
	}

	public function shared(): bool {
		return $this->mode() === Configuration::MODE_SHARED;
	}

	/** The saved address, or null when none is saved or it no longer parses. */
	public function address(): ?Address {
		try {
			$url = $this->get(self::URL_KEY);
			return $url === '' ? null : Address::parse($url);
		} catch (Problem) {
			return null;
		}
	}

	public function model(): string {
		$model = $this->get(self::MODEL_KEY);
		return self::validModel($model) ? $model : '';
	}

	public function kind(): string {
		$kind = $this->get(self::KIND_KEY, self::DEFAULT_KIND);
		return in_array($kind, self::KINDS, true) ? $kind : self::DEFAULT_KIND;
	}

	public function parallel(): int {
		$value = $this->get(self::PARALLEL_KEY);
		return ctype_digit($value) && (int)$value >= 1 && (int)$value <= self::MAX_PARALLEL ? (int)$value : self::DEFAULT_PARALLEL;
	}

	public function localAllowed(): bool {
		return $this->get(self::LOCAL_KEY) === '1';
	}

	public function plainHttpAllowed(): bool {
		return $this->get(self::PLAIN_HTTP_KEY) === '1';
	}

	public function keySaved(): bool {
		return $this->config->getValueString(Application::APP_ID, self::SECRET_KEY, '', true) !== '';
	}

	/**
	 * The key for the saved address, or null when none is saved. A sealed key that does not open, or that belongs to
	 * another address (changed with occ), is never sent: the caller gets a Problem.
	 */
	public function key(): ?string {
		$sealed = $this->config->getValueString(Application::APP_ID, self::SECRET_KEY, '', true);
		if ($sealed === '') {
			return null;
		}
		$address = $this->address();
		try {
			$value = json_decode($this->crypto->decrypt($sealed), true, 4, JSON_THROW_ON_ERROR);
		} catch (\Throwable) {
			throw new Problem('The saved key cannot be read. Ask your administrator to enter it again.', 503);
		}
		if (!is_array($value) || ($value['domain'] ?? null) !== self::DOMAIN || $address === null
			|| !is_string($value['address'] ?? null) || !hash_equals($value['address'], $address->base())
			|| !is_string($value['key'] ?? null) || !self::validKey($value['key'])) {
			throw new Problem('The saved key does not belong to this address. Ask your administrator to enter it again.', 503);
		}
		return $value['key'];
	}

	private static function validKey(string $key): bool {
		// Printable ASCII without spaces: nothing that could end or add a header line (ASVS 5.0 V1.2.4).
		return preg_match('/^[\x21-\x7E]{1,4096}$/D', $key) === 1;
	}

	/** What the administrator's settings page shows. Never the key: only whether one is saved. */
	public function adminView(): array {
		return ['mode' => $this->mode(), 'url' => $this->get(self::URL_KEY), 'model' => $this->model(), 'kind' => $this->kind(),
			'parallel' => $this->parallel(), 'local' => $this->localAllowed(), 'plainHttp' => $this->plainHttpAllowed(),
			'keySaved' => $this->keySaved(), 'check' => $this->check(), 'watermarkMissing' => $this->watermarkMissing(), 'kinds' => self::KINDS,
			'maxParallel' => self::MAX_PARALLEL];
	}

	/** What the panel needs in shared mode: where the text goes (for the person to read) and how to talk to the relay. */
	public function panelView(): ?array {
		$address = $this->address();
		if (!$this->shared() || $address === null) {
			return null;
		}
		return ['origin' => $address->origin(), 'host' => $address->bareHost(), 'model' => $this->model(), 'kind' => $this->kind(), 'check' => $this->check()];
	}

	/**
	 * Saves what the page sent; a field left out stays as it is. A new address deletes the saved key unless the same save
	 * brings one. A change of mode, address, model or server kind deletes the stored check result.
	 */
	public function save(#[\SensitiveParameter] array $input): array {
		$before = $this->stamp();
		$mode = $input['mode'] ?? $this->mode();
		if (!in_array($mode, [Configuration::MODE_SERVER, Configuration::MODE_SHARED], true)) {
			throw new Problem('Choose a Fadenstack server or own AI.', 400);
		}
		$url = array_key_exists('url', $input) ? $input['url'] : $this->get(self::URL_KEY);
		$model = array_key_exists('model', $input) ? $input['model'] : $this->model();
		$kind = $input['kind'] ?? $this->kind();
		$parallel = $input['parallel'] ?? $this->parallel();
		$local = $input['local'] ?? $this->localAllowed();
		$plainHttp = $input['plainHttp'] ?? $this->plainHttpAllowed();
		$key = $input['key'] ?? '';
		$removeKey = $input['removeKey'] ?? false;
		if (!is_string($url) || !is_string($model) || !is_string($kind) || !is_int($parallel) || !is_bool($local) || !is_bool($plainHttp)
			|| !is_string($key) || !is_bool($removeKey)) {
			throw new Problem('Check the own AI settings.', 400);
		}
		$url = trim($url);
		$model = trim($model);
		$address = $url === '' ? null : Address::parse($url);
		if ($mode === Configuration::MODE_SHARED && $address === null) {
			throw new Problem('Enter the AI service\'s address, for example https://ai.example.com/v1.', 400);
		}
		if ($address !== null && !$address->https()) {
			if (!$plainHttp) {
				throw new Problem('This address uses plain http. Tick "Allow plain http" to accept that, or use https.', 400);
			}
			if (!$address->loopbackName() && !$local) {
				throw new Problem('Plain http goes only to this computer or to an allowed local address. Tick "Allow local addresses" or use https.', 400);
			}
		}
		if ($model !== '' && !self::validModel($model)) {
			throw new Problem('Enter the model\'s name as the service lists it, for example qwen3:4b.', 400);
		}
		if (!in_array($kind, self::KINDS, true)) {
			throw new Problem('Choose the kind of server.', 400);
		}
		if ($parallel < 1 || $parallel > self::MAX_PARALLEL) {
			throw new Problem('Answers at the same time: a number from 1 to ' . self::MAX_PARALLEL . '.', 400);
		}
		$key = trim($key);
		if ($key !== '' && !self::validKey($key)) {
			throw new Problem('The key has characters a key cannot have. Paste it again.', 400);
		}
		if ($key !== '' && $address === null) {
			throw new Problem('Enter the address the key belongs to.', 400);
		}
		$newAddress = ($address?->base() ?? '') !== ($this->address()?->base() ?? '');
		$app = Application::APP_ID;
		$this->config->setValueString($app, self::URL_KEY, $address?->base() ?? '');
		$this->config->setValueString($app, self::MODEL_KEY, $model);
		$this->config->setValueString($app, self::KIND_KEY, $kind);
		$this->config->setValueString($app, self::PARALLEL_KEY, (string)$parallel);
		$this->config->setValueString($app, self::LOCAL_KEY, $local ? '1' : '0');
		$this->config->setValueString($app, self::PLAIN_HTTP_KEY, $plainHttp ? '1' : '0');
		if ($key !== '') {
			$sealed = $this->crypto->encrypt(json_encode(['domain' => self::DOMAIN, 'address' => $address->base(), 'key' => $key], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
			$this->config->setValueString($app, self::SECRET_KEY, $sealed, true, true);
		} elseif ($removeKey || $newAddress) {
			$this->config->deleteKey($app, self::SECRET_KEY);
		}
		$this->config->setValueString($app, Configuration::MODE_KEY, $mode);
		if ($this->stamp() !== $before) {
			$this->config->deleteKey($app, self::CHECK_KEY);
		}
		return $this->adminView();
	}

	/** What the mode, address, model and server kind are now: a change ends the stored check result and the panel's scope. */
	public function stamp(): string {
		return hash('sha256', json_encode([$this->mode(), $this->get(self::URL_KEY), $this->model(), $this->kind()], JSON_THROW_ON_ERROR));
	}

	/**
	 * Keeps the administrator's last check result for the panel (pictures, tool calls, context length): the SDK's report,
	 * without the models list. It holds no secret. A later change of mode, address, model or kind deletes it.
	 * `watermarkMissing` is what the relay said during the check: the step SGLang's operator left out for its mark (`flag` or
	 * `key`, StreamResponse::MISSING_HEADER), for the settings page; null when the relay said nothing.
	 */
	public function storeCheck(mixed $report, mixed $watermarkMissing = null): array {
		if (!$this->shared() || $this->address() === null || $this->model() === '') {
			throw new Problem('Save own AI with an address and a model first.', 409);
		}
		if (!is_array($report) || array_is_list($report) || !in_array($watermarkMissing, self::WATERMARK_STEPS, true)) {
			throw new Problem('The check result is invalid.', 400);
		}
		unset($report['models'], $report['baseUrl']);
		$raw = json_encode(['stamp' => $this->stamp(), 'report' => $report, 'watermarkMissing' => $watermarkMissing],
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
		if ($raw === false || strlen($raw) > self::MAX_CHECK_BYTES) {
			throw new Problem('The check result is too large.', 400);
		}
		$this->config->setValueString(Application::APP_ID, self::CHECK_KEY, $raw, true);
		return $this->adminView();
	}

	/** The stored check result while it still fits the settings; null otherwise. */
	public function check(): ?array {
		$stored = $this->stored();
		return is_array($stored['report'] ?? null) ? $stored['report'] : null;
	}

	/** The step SGLang's operator left out for its mark, as the last check found it while it still fits the settings. */
	public function watermarkMissing(): ?string {
		$missing = $this->stored()['watermarkMissing'] ?? null;
		return in_array($missing, self::WATERMARK_STEPS, true) ? $missing : null;
	}

	/** What storeCheck kept, while it still fits the settings; null otherwise. */
	private function stored(): ?array {
		$raw = $this->config->getValueString(Application::APP_ID, self::CHECK_KEY, '', true);
		if ($raw === '' || strlen($raw) > self::MAX_CHECK_BYTES) {
			return null;
		}
		try {
			$value = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}
		return is_array($value) && ($value['stamp'] ?? null) === $this->stamp() ? $value : null;
	}
}
