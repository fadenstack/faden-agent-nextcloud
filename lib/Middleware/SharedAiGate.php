<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Middleware;

use OCA\FadenstackAgent\Http\SharedAiRoute;
use OCA\FadenstackAgent\Service\Configuration;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;

/**
 * With shared AI chosen, only methods marked #[SharedAiRoute] run; every other route of the app answers 403 before its
 * controller runs (deny by default, ASVS 5.0 V8.2.1). In server mode the gate does nothing, so that mode is unchanged.
 */
final class SharedAiGate extends Middleware {
	public const CODE = 'shared_ai_unavailable';

	public function __construct(
		private Configuration $configuration,
	) {
	}

	public function beforeController(Controller $controller, string $methodName): void {
		if (!$this->configuration->sharedMode() || self::allowed($controller, $methodName)) {
			return;
		}
		throw new SharedAiUnavailable();
	}

	public function afterException(Controller $controller, string $methodName, \Exception $exception): Response {
		if (!$exception instanceof SharedAiUnavailable) {
			throw $exception;
		}
		$response = new JSONResponse(['message' => 'This works only with a Fadenstack server. Your administrator chose shared AI.', 'code' => self::CODE], 403);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}

	/** Whether the method carries the mark. A method that cannot be reflected stays closed. */
	public static function allowed(object|string $controller, string $methodName): bool {
		try {
			return (new \ReflectionMethod($controller, $methodName))->getAttributes(SharedAiRoute::class) !== [];
		} catch (\ReflectionException) {
			return false;
		}
	}
}
