<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Controller;

use OCA\FadenstackAgent\AppInfo\Application;
use OCA\FadenstackAgent\Http\SharedAiRoute;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\FileService;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\SharedAi\Address;
use OCA\FadenstackAgent\SharedAi\Leases;
use OCA\FadenstackAgent\SharedAi\RelayProblem;
use OCA\FadenstackAgent\SharedAi\RequestBody;
use OCA\FadenstackAgent\SharedAi\Settings;
use OCA\FadenstackAgent\SharedAi\StreamResponse;
use OCA\FadenstackAgent\SharedAi\Upstream;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Shared AI: the panel's same-origin AI address. Five fixed routes, each mapped to one fixed route of the administrator's
 * service: chat completions, the model list, and the SDK's three probes at the server's root (vLLM's version, Ollama's
 * api/show and api/ps). A browser sets only the chat body; address, key and model are the server's (ASVS 5.0 V12.3).
 * Signed-in people with Nextcloud's request token and the panel's session binding, as for every read route.
 * No #[UseSession]: Nextcloud closes the PHP session first, so the person's other requests go on.
 */
final class RelayController extends Controller {
	/** A public provider's model list is near 1 MiB (19 Dec 2026); the relay reads at most 4 MiB and passes only what the SDK reads. */
	private const MAX_LIST_BYTES = 4194304;
	private const MAX_PROBE_BYTES = 1048576;
	private const MAX_MODELS = 1000;

	public function __construct(
		string $appName,
		IRequest $request,
		private Configuration $configuration,
		private Settings $settings,
		private FileService $files,
		private Upstream $upstream,
		private Leases $leases,
		private IUserSession $users,
		private IGroupManager $groups,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[SharedAiRoute]
	#[UserRateLimit(limit: 60, period: 60)]
	public function chat(): Response {
		return $this->guard(function (): Response {
			[$uid, $address] = $this->ready(true);
			$request = RequestBody::chat($this->body(), $this->settings->model(), $this->settings->kind());
			$prepared = $this->upstream->prepare($address, $address->route('chat/completions'), $request['body'], $request['stream']);
			$lease = $this->leases->claim($uid, $this->settings->parallel());
			return new StreamResponse($prepared['curl'], $request['stream'], $this->leases, $lease, $prepared['key'], $this->logger,
				unmarked: $request['unmarked']);
		});
	}

	/** The service's model list: the saved model's entry for people, the whole list for administrators (to pick one). */
	#[NoAdminRequired]
	#[SharedAiRoute]
	#[UserRateLimit(limit: 30, period: 60)]
	public function models(): Response {
		return $this->guard(function (): Response {
			[$uid, $address] = $this->ready(false);
			$admin = $this->groups->isAdmin($uid);
			$value = $this->json($this->upstream->send($address, $address->route('models'), null, self::MAX_LIST_BYTES));
			if ($value instanceof Response) {
				return $value;
			}
			$model = $this->settings->model();
			$entries = [];
			foreach (is_array($value['data'] ?? null) ? $value['data'] : [] as $entry) {
				if (!is_array($entry) || !is_string($entry['id'] ?? null) || strlen($entry['id']) > 200 || (!$admin && $entry['id'] !== $model)) {
					continue;
				}
				$entries[] = self::model($entry);
				if (count($entries) >= self::MAX_MODELS) {
					break;
				}
			}
			return self::answer(['object' => 'list', 'data' => $entries]);
		});
	}

	/** vLLM's and SGLang's version, for the SDK's watermark table. */
	#[NoAdminRequired]
	#[SharedAiRoute]
	#[UserRateLimit(limit: 30, period: 60)]
	public function version(): Response {
		return $this->guard(function (): Response {
			[, $address] = $this->ready(false);
			$value = $this->json($this->upstream->send($address, $address->root('version'), null, self::MAX_PROBE_BYTES));
			if ($value instanceof Response) {
				return $value;
			}
			$version = $value['version'] ?? null;
			return self::answer(is_string($version) && strlen($version) <= 64 ? ['version' => $version] : new \stdClass());
		});
	}

	/** Ollama's api/show for the saved model: only the context lengths the SDK reads. The browser's body is ignored. */
	#[NoAdminRequired]
	#[SharedAiRoute]
	#[UserRateLimit(limit: 30, period: 60)]
	public function show(): Response {
		return $this->guard(function (): Response {
			[, $address] = $this->ready(true);
			$value = $this->json($this->upstream->send($address, $address->root('api/show'), RequestBody::show($this->settings->model()), self::MAX_PROBE_BYTES));
			if ($value instanceof Response) {
				return $value;
			}
			$info = [];
			foreach (is_array($value['model_info'] ?? null) ? $value['model_info'] : [] as $name => $length) {
				if (is_string($name) && str_ends_with($name, '.context_length') && strlen($name) <= 100 && is_int($length)) {
					$info[$name] = $length;
				}
			}
			$parameters = [];
			foreach (explode("\n", is_string($value['parameters'] ?? null) ? $value['parameters'] : '') as $line) {
				if (preg_match('/^num_ctx[ \t]+[+-]?\d{1,10}$/D', trim($line)) === 1) {
					$parameters[] = trim($line);
				}
			}
			return self::answer(['model_info' => $info === [] ? new \stdClass() : $info, 'parameters' => implode("\n", $parameters)]);
		});
	}

	/** Ollama's api/ps: the saved model's running context length only. */
	#[NoAdminRequired]
	#[SharedAiRoute]
	#[UserRateLimit(limit: 30, period: 60)]
	public function ps(): Response {
		return $this->guard(function (): Response {
			[, $address] = $this->ready(true);
			$value = $this->json($this->upstream->send($address, $address->root('api/ps'), null, self::MAX_PROBE_BYTES));
			if ($value instanceof Response) {
				return $value;
			}
			$model = $this->settings->model();
			$models = [];
			foreach (is_array($value['models'] ?? null) ? $value['models'] : [] as $entry) {
				$same = static fn (mixed $name): bool => is_string($name) && ($name === $model || $name === $model . ':latest');
				if (is_array($entry) && ($same($entry['name'] ?? null) || $same($entry['model'] ?? null)) && is_int($entry['context_length'] ?? null)) {
					$models[] = ['name' => $model, 'model' => $model, 'context_length' => $entry['context_length']];
				}
			}
			return self::answer(['models' => $models]);
		});
	}

	/**
	 * Who may use the relay now. People: shared AI chosen, switched on and complete. Administrators also before the
	 * main switch is on, so the settings page can list models and run the check first.
	 *
	 * @return array{0: string, 1: Address}
	 */
	private function ready(bool $needsModel): array {
		$uid = $this->users->getUser()?->getUID();
		if ($uid === null) {
			throw new Problem('Sign in to Nextcloud.', 401);
		}
		$this->files->checkSession($this->request->getHeader('X-Fadenstack-Session'));
		$notReady = new RelayProblem(RelayProblem::NOT_CONFIGURED, 403, 'Your administrator has not set up shared AI.');
		if (!$this->settings->shared()) {
			throw $notReady;
		}
		if (!$this->groups->isAdmin($uid)) {
			try {
				$this->configuration->requireActive();
			} catch (Problem) {
				throw $notReady;
			}
		}
		$address = $this->settings->address();
		if ($address === null || ($needsModel && $this->settings->model() === '')) {
			throw $notReady;
		}
		return [$uid, $address];
	}

	/** The request body, bounded: a larger one is refused before it is read in full. */
	private function body(): string {
		$length = $this->request->getHeader('Content-Length');
		if ($length !== '' && (!ctype_digit($length) || (float)$length > RequestBody::MAX_BYTES)) {
			throw new RelayProblem(RelayProblem::TOO_LARGE, 413, 'The request is larger than 8 MiB.');
		}
		$raw = file_get_contents('php://input', false, null, 0, RequestBody::MAX_BYTES + 1);
		return is_string($raw) ? $raw : '';
	}

	/** A short answer's JSON object, or the response for its error. */
	private function json(array $answer): array|Response {
		$problem = Upstream::problemFor($answer['status'], $answer['retryAfter']);
		if ($problem !== null) {
			throw $problem;
		}
		if ($answer['status'] >= 300) {
			$response = new JSONResponse(json_decode(Upstream::errorBody($answer['status'], $answer['body'], $answer['key']), true), $answer['status']);
			$response->addHeader('Cache-Control', 'no-store');
			return $response;
		}
		try {
			$value = json_decode($answer['body'], true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new RelayProblem(RelayProblem::INVALID_ANSWER, 502, 'The AI service gave an invalid answer.');
		}
		if (!is_array($value) || ($value !== [] && array_is_list($value))) {
			throw new RelayProblem(RelayProblem::INVALID_ANSWER, 502, 'The AI service gave an invalid answer.');
		}
		return $value;
	}

	/** One model entry with only the fields the SDK reads. */
	private static function model(array $entry): array {
		$out = ['id' => $entry['id'], 'object' => 'model'];
		if (is_string($entry['owned_by'] ?? null) && strlen($entry['owned_by']) <= 100) {
			$out['owned_by'] = $entry['owned_by'];
		}
		if (is_int($entry['created'] ?? null)) {
			$out['created'] = $entry['created'];
		}
		if (is_int($entry['max_model_len'] ?? null)) {
			$out['max_model_len'] = $entry['max_model_len'];
		}
		$modalities = $entry['architecture']['input_modalities'] ?? null;
		if (is_array($modalities) && array_is_list($modalities) && count($modalities) <= 10) {
			$out['architecture'] = ['input_modalities' => array_values(array_filter($modalities, static fn (mixed $m): bool => is_string($m) && strlen($m) <= 32))];
		}
		return $out;
	}

	private static function answer(array|\stdClass $value): JSONResponse {
		$response = new JSONResponse($value);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}

	private function guard(callable $work): Response {
		try {
			return $work();
		} catch (RelayProblem $problem) {
			return self::refuse($problem);
		} catch (Problem $problem) {
			return self::refuse(new RelayProblem($problem->status === 401 ? 'shared_ai_session' : RelayProblem::NOT_CONFIGURED, $problem->status, $problem->getMessage()));
		} catch (\Throwable $error) {
			$this->logger->warning('Shared AI relay failure ({class}).', ['app' => Application::APP_ID, 'class' => get_class($error)]);
			return self::refuse(new RelayProblem(RelayProblem::UNREACHABLE, 502, 'The AI service could not be reached.'));
		}
	}

	private static function refuse(RelayProblem $problem): JSONResponse {
		$response = new JSONResponse($problem->body(), $problem->status);
		$response->addHeader('Cache-Control', 'no-store');
		if ($problem->retryAfter !== null) {
			$response->addHeader('Retry-After', (string)$problem->retryAfter);
		}
		return $response;
	}
}
