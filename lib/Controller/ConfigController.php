<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Controller;

use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\FileService;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\SendForMe;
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
	) {
		parent::__construct($appName, $request);
	}
	/** The person's "Send for me (preview)" setting. A person's own route: no administrator, a valid CSRF token. */
	#[NoAdminRequired]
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
	public function get(): DataResponse {
		$r = new DataResponse($this->files->identity());
		$r->addHeader('Cache-Control', 'no-store');
		return $r;
	}
	// Nextcloud's default middleware requires an administrator and a valid CSRF token.
	public function saveProviders(array $apps = [], array $organisationDomains = []): DataResponse {
		try {
			return new DataResponse($this->config->saveProviders($apps, $organisationDomains));
		} catch (Problem $e) {
			return new DataResponse(['message' => $e->getMessage()], $e->status);
		}
	}
	// Nextcloud's default middleware requires an administrator and a valid CSRF token.
	public function save(string $serverUrl, string $agent, bool $enabled = false, bool $development = false): DataResponse {
		try {
			return new DataResponse($this->config->save($serverUrl, $agent, $enabled, $development));
		} catch (Problem $e) {
			return new DataResponse(['message' => $e->getMessage()], $e->status);
		}
	}
}
