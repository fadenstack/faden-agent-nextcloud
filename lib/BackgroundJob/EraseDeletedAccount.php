<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\BackgroundJob;

use OCA\FadenstackAgent\Service\DataErasure;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Finishes the erasure of a deleted account's journal rows and open tickets when it failed at the deletion (GDPR
 * Art. 17). It tries every hour until it succeeds, then removes itself. Its argument is the owner hash the journal
 * tables already hold, never the user id; the log gets the exception's class only (ASVS 5.0 V16.3).
 */
final class EraseDeletedAccount extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private DataErasure $erasure,
		private IJobList $jobs,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		$owner = is_array($argument) ? ($argument['owner'] ?? null) : null;
		if (!is_string($owner) || preg_match('/^[0-9a-f]{64}$/D', $owner) !== 1) {
			$this->jobs->remove($this, $argument);
			return;
		}
		try {
			$count = $this->erasure->forOwner($owner);
		} catch (\Throwable $error) {
			$this->logger->warning('Agent history of a deleted account could not be erased yet ({class}); the next try is in an hour.',
				['app' => 'fadenstack_agent', 'class' => get_class($error)]);
			return;
		}
		$this->jobs->remove($this, $argument);
		$this->logger->info('Agent history of a deleted account erased.', ['app' => 'fadenstack_agent', 'changes' => $count]);
	}
}
