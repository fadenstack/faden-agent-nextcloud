<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Controller\RelayController;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use PHPUnit\Framework\TestCase;

/**
 * Fault class: a signed-in person floods the shared AI relay. ASVS 5.0 V2.4 (anti-automation and limits).
 * The attribute is only a declaration. Nextcloud's own rate-limit middleware reads it and enforces it at run time,
 * so these tests pin the declared numbers and make a new route without a limit fail the build.
 */
final class SharedAiRelayLimitsTest extends TestCase {
	/** @return array<string, \ReflectionMethod> the public action methods declared by RelayController itself */
	private static function actions(): array {
		$actions = [];
		foreach ((new \ReflectionClass(RelayController::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
			if ($method->getDeclaringClass()->getName() === RelayController::class && !$method->isConstructor() && !$method->isStatic()) {
				$actions[$method->getName()] = $method;
			}
		}
		return $actions;
	}

	/** @return array{limit: int, period: int}|null */
	private static function limitOf(\ReflectionMethod $method): ?array {
		$attributes = $method->getAttributes(UserRateLimit::class);
		if (count($attributes) !== 1) {
			return null;
		}
		$arguments = $attributes[0]->getArguments();
		return ['limit' => $arguments['limit'] ?? $arguments[0] ?? 0, 'period' => $arguments['period'] ?? $arguments[1] ?? 0];
	}

	public function testTheRelayHasTheFiveFixedRoutes(): void {
		$names = array_keys(self::actions());
		sort($names);
		self::assertSame(['chat', 'models', 'ps', 'show', 'version'], $names);
	}

	public function testTheChatRouteAllowsSixtyRequestsPerSixtySecondsPerUser(): void {
		self::assertSame(['limit' => 60, 'period' => 60], self::limitOf(new \ReflectionMethod(RelayController::class, 'chat')));
	}

	public function testTheOtherRelayRoutesAllowThirtyRequestsPerSixtySeconds(): void {
		foreach (['models', 'version', 'show', 'ps'] as $name) {
			self::assertSame(['limit' => 30, 'period' => 60], self::limitOf(new \ReflectionMethod(RelayController::class, $name)), $name);
		}
	}

	public function testEveryPublicActionOfTheRelayCarriesAUserRateLimit(): void {
		foreach (self::actions() as $name => $method) {
			$limit = self::limitOf($method);
			self::assertNotNull($limit, $name . ' has no single #[UserRateLimit]; add one before adding a route.');
			self::assertGreaterThan(0, $limit['limit'], $name);
			self::assertGreaterThan(0, $limit['period'], $name);
		}
	}

	public function testNoRelayRouteIsLimitedMoreLooselyThanTheChatRoute(): void {
		$chat = self::limitOf(new \ReflectionMethod(RelayController::class, 'chat'));
		foreach (self::actions() as $name => $method) {
			$limit = self::limitOf($method);
			self::assertLessThanOrEqual($chat['limit'] / $chat['period'], $limit['limit'] / $limit['period'], $name);
		}
	}
}
