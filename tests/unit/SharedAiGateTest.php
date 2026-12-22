<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

require_once __DIR__ . '/SharedAiFakes.php';

use OCA\FadenstackAgent\Controller\ConfigController;
use OCA\FadenstackAgent\Controller\FilesController;
use OCA\FadenstackAgent\Middleware\SharedAiGate;
use OCA\FadenstackAgent\Middleware\SharedAiUnavailable;
use OCA\FadenstackAgent\Service\Configuration;
use OCP\AppFramework\Controller;
use PHPUnit\Framework\TestCase;

/**
 * With shared AI, only the marked routes run: the panel, its settings, the reads and the relay. Every other route of the
 * app, and every route added later without a mark, answers 403 (deny by default, ASVS 5.0 V8.2.1).
 */
final class SharedAiGateTest extends TestCase {
	/** Every route that runs with shared AI. Opening another one needs this list and a reason in its review. */
	private const OPEN = [
		'page#index', 'config#get', 'config#save', 'config#saveProviders', 'config#sendForMe', 'config#saveSharedAi', 'config#saveSharedAiCheck',
		'files#select', 'files#scope', 'files#searchPlan', 'files#searchResolve', 'files#searchCapabilities', 'files#searchContent',
		'files#read', 'files#content', 'files#listing', 'files#organize', 'files#shares',
		'providers#capabilities', 'providers#communicationRead', 'providers#calendarCollections', 'providers#calendarEvents',
		'providers#calendarEvent', 'providers#tasksLists', 'providers#tasksItems', 'providers#taskItem', 'providers#contactsBooks',
		'providers#contactsFind', 'providers#contactsRead', 'providers#contentRead', 'providers#structuredRead',
		'relay#chat', 'relay#models', 'relay#version', 'relay#show', 'relay#ps',
	];

	/** @return array<string, array{0: class-string, 1: string}> route name => controller class and method */
	private static function routes(): array {
		$routes = [];
		foreach ((require __DIR__ . '/../../appinfo/routes.php')['routes'] as $route) {
			[$controller, $method] = explode('#', $route['name']);
			$class = 'OCA\\FadenstackAgent\\Controller\\' . str_replace(' ', '', ucwords(str_replace('_', ' ', $controller))) . 'Controller';
			$routes[$route['name']] = [$class, $method];
		}
		return $routes;
	}

	public function testOnlyTheListedRoutesRunWithSharedAi(): void {
		$open = [];
		foreach (self::routes() as $name => [$class, $method]) {
			self::assertTrue(method_exists($class, $method), $name);
			if (SharedAiGate::allowed($class, $method)) {
				$open[] = $name;
			}
		}
		sort($open);
		$expected = self::OPEN;
		sort($expected);
		self::assertSame($expected, $open);
	}

	public function testNoOpenRouteProposesApprovesCommitsSendsOrUndoes(): void {
		foreach (self::OPEN as $name) {
			self::assertDoesNotMatchRegularExpression('/propose|approve|commit|cancel|execute|prepare|finish|connect|webhook|oauth|history|saveSendForMe/i', $name);
		}
		foreach (self::routes() as $name => [$class, $method]) {
			if (preg_match('/propose|approve|commit|cancel|execute|finish/i', $method) === 1) {
				self::assertFalse(SharedAiGate::allowed($class, $method), $name . ' runs with shared AI.');
			}
		}
	}

	public function testTheGateDoesNothingInServerModeAndRefusesUnmarkedMethodsInSharedMode(): void {
		$store = new SharedAiFakes();
		$gate = new SharedAiGate(new Configuration($store->config($this)));
		// Real controller objects (a mock's methods would not carry the mark), without their services.
		$files = (new \ReflectionClass(FilesController::class))->newInstanceWithoutConstructor();
		$gate->beforeController($files, 'propose');
		$gate->beforeController($files, 'read');
		$store->values[Configuration::MODE_KEY] = Configuration::MODE_SHARED;
		$gate->beforeController($files, 'read');
		$gate->beforeController((new \ReflectionClass(ConfigController::class))->newInstanceWithoutConstructor(), 'get');
		foreach (['propose', 'approve', 'commit', 'noSuchMethod'] as $method) {
			try {
				$gate->beforeController($files, $method);
				self::fail($method . ' ran with shared AI.');
			} catch (SharedAiUnavailable $refused) {
				$response = $gate->afterException($files, $method, $refused);
				self::assertSame(403, $response->getStatus());
				self::assertSame(SharedAiGate::CODE, $response->getData()['code']);
			}
		}
		$other = new \RuntimeException('not ours');
		$this->expectExceptionObject($other);
		$gate->afterException($this->createMock(Controller::class), 'x', $other);
	}
}
