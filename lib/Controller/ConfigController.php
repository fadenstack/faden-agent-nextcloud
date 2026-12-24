<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Controller;

use OCA\FadenstackAgent\Http\SharedAiRoute;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\FileService;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\SendForMe;
use OCA\FadenstackAgent\SharedAi\Settings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

class ConfigController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private Configuration $config,
		private FileService $files,
		private SendForMe $sendForMe,
		private ?Settings $sharedAi = null,
	) {
		parent::__construct($appName, $request);
	}
	/** The person's "Send for me (preview)" setting. A person's own route: no administrator, a valid CSRF token. */
	#[NoAdminRequired]
	#[SharedAiRoute]
	public function sendForMe(): DataResponse {
		$r = new DataResponse($this->sendForMe->state());
		$r->addHeader('Cache-Control', 'no-store');
		return $r;
	}
	/** Turns "Send for me (preview)" on (kept with the time and the text's version) or off (deleted). */
	#[NoAdminRequired]
	public function saveSendForMe(mixed $on = null): DataResponse {
		if (!is_bool($on)) {
			return new DataResponse(['message' => 'Send on as true or false.'], 400);
		}
		try {
			$r = new DataResponse($this->sendForMe->set($on));
			$r->addHeader('Cache-Control', 'no-store');
			return $r;
		} catch (Problem $e) {
			return new DataResponse(['message' => $e->getMessage()], $e->status);
		}
	}
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UseSession]
	#[SharedAiRoute]
	public function get(): DataResponse {
		$r = new DataResponse($this->files->identity());
		$r->addHeader('Cache-Control', 'no-store');
		return $r;
	}
	// Nextcloud's default middleware requires an administrator and a valid CSRF token.
	#[SharedAiRoute]
	public function saveProviders(array $apps = [], array $organisationDomains = []): DataResponse {
		try {
			return new DataResponse($this->config->saveProviders($apps, $organisationDomains));
		} catch (Problem $e) {
			return new DataResponse(['message' => $e->getMessage()], $e->status);
		}
	}
	/**
	 * Shared AI's settings. Nextcloud's default middleware requires an administrator and a valid CSRF token. A field left
	 * out stays as it is; the key is write-only and never comes back (ASVS 5.0 V13.3.1).
	 */
	#[SharedAiRoute]
	public function saveSharedAi(mixed $mode = null, mixed $enabled = null, mixed $url = null, mixed $model = null, mixed $kind = null,
		mixed $parallel = null, mixed $local = null, mixed $plainHttp = null, #[\SensitiveParameter] mixed $key = null, mixed $removeKey = null): DataResponse {
		$input = array_filter(compact('mode', 'url', 'model', 'kind', 'parallel', 'local', 'plainHttp', 'key', 'removeKey'),
			static fn (mixed $value): bool => $value !== null);
		try {
			if ($enabled !== null && !is_bool($enabled)) {
				throw new Problem('Check the own AI settings.', 400);
			}
			// Own AI is not turned on without a model. The check uses the state after this save, where a field left out keeps
			// its saved value, and it comes before anything is stored (ASVS 5.0 V2.2.3).
			$settings = $this->sharedAi();
			$modelAfter = $model ?? $settings->model();
			if (($mode ?? $settings->mode()) === Configuration::MODE_SHARED && ($enabled ?? $this->config->get()['enabled'])
				&& is_string($modelAfter) && trim($modelAfter) === '') {
				throw new Problem('Choose a model before you turn on the integration.', 400);
			}
			$settings->save($input);
			if ($enabled !== null) {
				$this->config->setEnabled($enabled);
			}
			$r = new DataResponse($this->sharedAiView());
		} catch (Problem $e) {
			$r = new DataResponse(['message' => $e->getMessage()], $e->status);
		}
		$r->addHeader('Cache-Control', 'no-store');
		return $r;
	}

	/**
	 * Keeps the result of the settings page's check for the panel, and what the relay said of SGLang's mark during it.
	 * Administrators only, as above.
	 */
	#[SharedAiRoute]
	public function saveSharedAiCheck(mixed $report = null, mixed $watermarkMissing = null): DataResponse {
		try {
			$this->sharedAi()->storeCheck($report, $watermarkMissing);
			$r = new DataResponse($this->sharedAiView());
		} catch (Problem $e) {
			$r = new DataResponse(['message' => $e->getMessage()], $e->status);
		}
		$r->addHeader('Cache-Control', 'no-store');
		return $r;
	}

	/** The settings page's view of shared AI, with the main switch both modes share. */
	private function sharedAiView(): array {
		return [...$this->sharedAi()->adminView(), 'enabled' => $this->config->get()['enabled']];
	}

	/** Nextcloud's container always gives the settings; only a hand-built controller lacks them. */
	private function sharedAi(): Settings {
		return $this->sharedAi ?? throw new Problem('Shared AI is unavailable.', 503);
	}

	// Nextcloud's default middleware requires an administrator and a valid CSRF token.
	#[SharedAiRoute]
	public function save(string $serverUrl, string $agent, bool $enabled = false, bool $development = false): DataResponse {
		try {
			return new DataResponse($this->config->save($serverUrl, $agent, $enabled, $development));
		} catch (Problem $e) {
			return new DataResponse(['message' => $e->getMessage()], $e->status);
		}
	}
}
