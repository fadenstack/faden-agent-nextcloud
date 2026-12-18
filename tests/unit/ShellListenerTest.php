<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Listener\ShellListener;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use PHPUnit\Framework\TestCase;

/** The page's policy: the server's origin in connect-src only while the panel uses the server (Compliance, 18 Dec). */
final class ShellListenerTest extends TestCase {
	private const CONFIG = ['enabled' => true, 'serverUrl' => 'https://ai.example.internal', 'agent' => 'nextcloud-agent', 'development' => false];

	public function testServerModeConnectsToTheServersOrigin(): void {
		$policy = ShellListener::policy(self::CONFIG, false)?->buildPolicy() ?? '';
		self::assertMatchesRegularExpression('/connect-src [^;]*https:\\/\\/ai\\.example\\.internal(;| )/', $policy);
		self::assertStringContainsString("worker-src 'self'", $policy);
	}

	public function testSharedAiLeavesAServerAddressSavedBeforeOutOfConnectSrc(): void {
		$policy = ShellListener::policy(self::CONFIG, true)?->buildPolicy() ?? '';
		self::assertStringNotContainsString('ai.example.internal', $policy);
		self::assertStringContainsString("worker-src 'self'", $policy);
	}

	public function testSharedAiWithoutAnyServerAddressStillAllowsThePanelsPdfWorker(): void {
		$policy = ShellListener::policy(['serverUrl' => ''] + self::CONFIG, true)?->buildPolicy() ?? '';
		self::assertStringContainsString("worker-src 'self'", $policy);
		self::assertStringNotContainsString('ai.example.internal', $policy);
	}

	public function testOnlyThePdfWorkerIsAddedWithoutAServerAddress(): void {
		foreach ([false, true] as $shared) {
			$policy = ShellListener::policy(['serverUrl' => ''] + self::CONFIG, $shared);
			$expected = new ContentSecurityPolicy();
			$expected->addAllowedWorkerSrcDomain("'self'");
			self::assertSame($expected->buildPolicy(), $policy?->buildPolicy());
		}
	}

	public function testNothingIsAddedWhileTheIntegrationIsOff(): void {
		foreach ([false, true] as $shared) {
			self::assertNull(ShellListener::policy(['enabled' => false] + self::CONFIG, $shared));
			self::assertNull(ShellListener::policy(['enabled' => false, 'serverUrl' => ''] + self::CONFIG, $shared));
		}
	}
}
