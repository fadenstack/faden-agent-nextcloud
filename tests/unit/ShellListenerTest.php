<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Listener\ShellListener;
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

	public function testNothingIsAddedWhenTheIntegrationIsOffOrHasNoServerAddress(): void {
		foreach ([false, true] as $shared) {
			self::assertNull(ShellListener::policy(['enabled' => false] + self::CONFIG, $shared));
			self::assertNull(ShellListener::policy(['serverUrl' => ''] + self::CONFIG, $shared));
		}
	}
}
