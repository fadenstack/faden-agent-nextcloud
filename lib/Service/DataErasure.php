<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Service;

use OCA\FadenstackAgent\AppInfo\Application;
use OCA\FadenstackAgent\History\JournalIdentity;
use OCA\FadenstackAgent\History\SqlJournalStore;
use OCA\FadenstackAgent\Providers\StructuredTickets;
use OCA\FadenstackAgent\SharedAi\Leases;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * Erases what the app keeps about people (GDPR Art. 5(1)(e) and Art. 17): the undo journal with its encrypted
 * snapshots, open provider tickets, each user's sealed workflow-engine credentials and "Send for me" choice (user
 * preferences, all of them gone with deleteAppFromAllUsers when the app is switched off). The organisation's settings
 * (server address, agent, policies, shared AI's address and sealed key) are not personal data and stay, so a switched-off
 * app comes back paired. Shared AI's leases (a hash of the user id, for at most 30 s per answer) go.
 * Files the agent wrote keep their AI marking: that belongs to the file, not to the app.
 */
final class DataErasure {
	private const TABLES = ['fdn_journal', 'fdn_jr_alloc', 'fdn_jr_attempts', 'fdn_jr_owners', 'fdn_jr_resources',
		'fdn_jr_barriers', 'fdn_jr_control', 'fdn_provider_tickets'];

	public function __construct(
		private IDBConnection $db,
		private SqlJournalStore $journal,
		private StructuredTickets $tickets,
		private IConfig $config,
		private ?Leases $leases = null,
	) {
	}

	/**
	 * A deleted Nextcloud user: their "Send for me" choice, their journal rows and open tickets. Nextcloud itself also
	 * deletes the user's preferences, which hold the sealed engine credentials; the choice is erased here first, so it
	 * goes even when the journal cannot be erased now. Returns the number of journal actions erased.
	 */
	public function forUser(string $uid): int {
		$this->config->deleteUserValue($uid, Application::APP_ID, SendForMe::KEY);
		// Shared AI's running answer, if any: a hash of the user id that would else stay until the next answer.
		$this->leases?->erase($uid);
		return $this->forOwner(JournalIdentity::ownerHashOf($uid));
	}

	/**
	 * A deleted user's journal rows and open tickets, by the owner hash the tables hold. The retry of a failed
	 * erasure (EraseDeletedAccount) has only this hash, never the user id. Returns the number of journal actions erased.
	 */
	public function forOwner(string $owner): int {
		if (!$this->installed()) {
			return 0;
		}
		$count = $this->journal->atomic(fn (): int => $this->journal->eraseOwner($owner));
		$this->tickets->erase($owner);
		return $count;
	}

	/**
	 * The app is switched off or removed. Nextcloud runs the same uninstall steps for both, so nothing here may break
	 * a later re-enable: the tables stay (empty), and the organisation's settings stay.
	 */
	public function everything(): void {
		if ($this->installed()) {
			$this->journal->atomic(function (): void {
				$this->journal->eraseAll();
			});
			$this->tickets->erase(null);
		}
		$this->leases?->erase(null);
		$this->config->deleteAppFromAllUsers(Application::APP_ID);
	}

	private function installed(): bool {
		foreach (self::TABLES as $table) {
			if (!$this->db->tableExists($table)) {
				return false;
			}
		}
		return true;
	}
}
