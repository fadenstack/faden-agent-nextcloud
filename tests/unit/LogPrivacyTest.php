<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

use OCA\FadenstackAgent\Service\ProvenanceService;
use OCP\Files\File;
use OCP\FilesMetadata\IFilesMetadataManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A failure from Nextcloud's file, share or metadata interfaces can carry a file path or a user id in its message and
 * trace. The app's warnings name only what failed (a fixed text) and the exception's class, never the exception
 * itself (ASVS 5.0 V16.3; the data inventory lists no paths or user ids in Nextcloud's log).
 */
final class LogPrivacyTest extends TestCase {
	private const PATH = '/alice/files/Board/Salary review 2027.md';
	private const USER = 'alice';

	/** @var list<array{string, array<string, mixed>}> each warning's message and context */
	private array $warnings = [];

	private function logger(): LoggerInterface {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
			$this->warnings[] = [(string)$message, $context];
		});
		return $logger;
	}

	private function failure(): \RuntimeException {
		return new \RuntimeException('Share of ' . self::PATH . ' with ' . self::USER . ' failed', 0, new \LogicException(self::PATH));
	}

	/** Every warning is a fixed text with {class}, and its context holds the app and the exception's class only. */
	private function assertOnlyTheClassIsLogged(int $count): void {
		self::assertCount($count, $this->warnings);
		foreach ($this->warnings as [$message, $context]) {
			self::assertStringEndsWith(' ({class}).', $message);
			self::assertSame(['app' => 'fadenstack_agent', 'class' => \RuntimeException::class], $context);
			$logged = json_encode([$message, $context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
			self::assertStringNotContainsString(self::PATH, $logged);
			self::assertStringNotContainsString(self::USER, $logged);
		}
	}

	public function testProvenanceFailuresLogOnlyTheirClass(): void {
		$metadata = $this->createMock(IFilesMetadataManager::class);
		$metadata->method('getMetadata')->willThrowException($this->failure());
		$service = new ProvenanceService($metadata, $this->logger());
		self::assertFalse($service->store(42, '{}'));
		self::assertNull($service->stored(42));
		$source = $this->createMock(File::class);
		$source->method('getId')->willReturn(7);
		$target = $this->createMock(File::class);
		$target->method('getId')->willThrowException($this->failure());
		$service->copy($source, $target);
		self::assertSame([
			'A provenance record could not be kept as file metadata ({class}).',
			'The file metadata could not be read ({class}).',
			'Provenance records could not be copied to a copy ({class}).',
		], array_column($this->warnings, 0));
		$this->assertOnlyTheClassIsLogged(3);
	}

	/**
	 * No log call in the app passes an exception object. The guarded Files action (a Sabre plugin) and the share flow
	 * (Operations, final, behind Nextcloud's share stack) cannot be reached in unit tests: their lines are checked here.
	 */
	public function testNoWarningPassesAWholeException(): void {
		$root = dirname(__DIR__, 2) . '/lib';
		$found = [];
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}
			foreach (file($file->getPathname()) as $number => $line) {
				if (str_contains($line, "'exception' =>")) {
					$found[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($number + 1);
				}
			}
		}
		// Deleted-account erasure: proposed for the same change, pending the go.
		self::assertSame(['Listener/UserDeletedListener.php:35'], str_replace('\\', '/', $found));
		foreach ([
			'/DAV/FileOperationsGuardPlugin.php' => 'A guarded Files action requires inspection ({class}).',
			'/Files/Operations.php' => 'A Files sharing action requires inspection ({class}).',
		] as $path => $message) {
			self::assertStringContainsString("\$this->logger->warning('$message', ['app' => 'fadenstack_agent', 'class' => get_class(\$error)]);", file_get_contents($root . $path));
		}
	}
}
