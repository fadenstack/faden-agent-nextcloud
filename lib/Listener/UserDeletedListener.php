<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Listener;

use OCA\FadenstackAgent\BackgroundJob\EraseDeletedAccount;
use OCA\FadenstackAgent\History\JournalIdentity;
use OCA\FadenstackAgent\Service\DataErasure;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * When a Nextcloud account is deleted, its undo history and open tickets go with it (GDPR Art. 17) rather than
 * waiting out the 7- and 30-day expiry. A failure never blocks the deletion: it is logged with the exception's class
 * only (a database error can carry the user id), and a background job tries again every hour until it succeeds.
 *
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private DataErasure $erasure,
		private LoggerInterface $logger,
		private IJobList $jobs,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$uid = $event->getUser()->getUID();
		try {
			$count = $this->erasure->forUser($uid);
			$this->logger->info('Agent history of a deleted account erased.', ['app' => 'fadenstack_agent', 'changes' => $count]);
		} catch (\Throwable $error) {
			$this->logger->warning('Agent history of a deleted account could not be erased now ({class}); a background job tries again every hour.',
				['app' => 'fadenstack_agent', 'class' => get_class($error)]);
			try {
				// Keyed by the owner hash the journal tables already hold, never by the user id.
				$this->jobs->add(EraseDeletedAccount::class, ['owner' => JournalIdentity::ownerHashOf($uid)]);
			} catch (\Throwable $queued) {
				$this->logger->warning('The retry of a deleted account\'s erasure could not be queued ({class}); its entries expire as usual.',
					['app' => 'fadenstack_agent', 'class' => get_class($queued)]);
			}
		}
	}
}
