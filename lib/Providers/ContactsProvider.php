<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\History\JournalIdentity;
use OCA\FadenstackAgent\History\JournalResource;
use OCA\FadenstackAgent\History\JournalService;
use OCA\FadenstackAgent\History\VerifiedReadback;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCP\ISession;
use OCP\IUserSession;

/** Native, current-session Contacts discovery, reads, and conditional mutations via CardDAV. */
final class ContactsProvider {
	private const KEY = 'fadenstack_contacts_state';
	private ?string $attemptId = null;

	public function __construct(
		private NativeApiBridge $bridge,
		private ProviderPolicy $policy,
		private Configuration $configuration,
		private ISession $session,
		private IUserSession $users,
		private JournalService $journal,
		private ProviderAuthority $authority,
		private DavProvenance $provenance,
	) {
	}

	private function state(): array {
		$state = $this->session->get(self::KEY);
		if (!is_array($state) || ($state['binding'] ?? null) !== $this->session->getId()) {
			$state = ['binding' => $this->session->getId(), 'proposals' => []];
			$this->session->set(self::KEY, $state);
		}
		return $state;
	}

	public function attemptId(): ?string {
		return $this->attemptId;
	}

	private function setState(array $state): void {
		$this->session->set(self::KEY, $state);
	}

	private function journalIdentity(array $policy): JournalIdentity {
		$state = $this->state();
		$binding = hash('sha256', json_encode([$state['binding'], $this->configuration->get(), $policy['policyVersion']], JSON_THROW_ON_ERROR));
		return new JournalIdentity($policy['actor'], JournalIdentity::nativeScope(), $binding);
	}

	private function assertProposalIdentity(array $proposal, array $policy): JournalIdentity {
		$identity = $this->journalIdentity($policy);
		if (($proposal['identityScope'] ?? null) !== $identity->scopeHash || ($proposal['identitySession'] ?? null) !== $identity->sessionHash) {
			throw new Problem('The account, device, profile or scope changed. Review a new proposal.', 409);
		}
		return $identity;
	}

	private function proposal(string $id): array {
		$p = $this->state()['proposals'][$id] ?? null;
		if (!$p || $p['expires'] < time()) {
			throw new Problem('The proposal expired or was already consumed.', 410);
		}
		return $p;
	}

	private function mutationPolicy(): array {
		try {
			$policy = $this->policy->contacts();
			$this->policy->assertDisclosure($policy);
			if (!$policy['writesEnabled']) {
				throw new Problem('Contacts mutations have been disabled by the administrator.', 403);
			}
			return $policy;
		} catch (Problem $error) {
			$state = $this->state();
			$state['proposals'] = [];
			$this->setState($state);
			throw $error;
		}
	}

	private function assertPrivateContact(string $vcf): void {
		if ($vcf === '' || strlen($vcf) > 65536 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $vcf)) {
			throw new Problem('Invalid vCard contact data.', 400);
		}
		// Refuse external photo fetch or embedded large binary attachments
		if (preg_match('/(?:^|\r?\n)PHOTO(?:;[^:]*)?:https?:\/\//i', $vcf)) {
			throw new Problem('External photo fetching is not permitted.', 400);
		}
	}

	private function document(array $response): \DOMXPath {
		return DavResponse::document($response, 'urn:ietf:params:xml:ns:carddav');
	}

	private function text(\DOMXPath $xpath, string $expression, \DOMNode $node): string {
		return (string)$xpath->evaluate('string(' . $expression . ')', $node);
	}

	public function capabilities(): array {
		try {
			$policy = $this->policy->contacts();
			$collections = $this->books();
		} catch (Problem $error) {
			if ($error->status === 403) {
				return [];
			}
			throw $error;
		}
		$writesEnabled = $this->configuration->providerWritesEnabled('contacts') && ($policy['writesEnabled'] ?? false);
		if (!$collections) {
			return [];
		}
		$tools = ['nc_contacts_list', 'nc_contacts_find', 'nc_contacts_read'];
		foreach (['create', 'patch', 'delete'] as $operation) {
			if ($writesEnabled && array_filter($collections, static fn (array $collection): bool => $collection['privileges'][$operation])) {
				$tools[] = 'nc_contacts_' . $operation;
			}
		}
		return [[
			'provider' => 'contacts',
			'apiVersion' => 'carddav-v1',
			'policyVersion' => $policy['policyVersion'],
			'enabled' => true,
			'tools' => $tools,
			'conflict' => 'conditional',
			'history' => 'audit-only',
			'refresh' => 'manual',
			'canRead' => true,
			'canWrite' => count($tools) > 3,
		]];
	}

	public function books(): array {
		$policy = $this->policy->contacts();
		$this->policy->assertDisclosure($policy);
		$xpath = $this->document($this->bridge->send(NativeRequest::addressbookCollections($policy['actor'])));
		$books = [];
		foreach ($xpath->query('/d:multistatus/d:response') as $response) {
			$href = $this->text($xpath, 'd:href', $response);
			$types = $xpath->query('d:propstat/d:prop/d:resourcetype/*', $response);
			$isBook = false;
			foreach ($types as $type) {
				if ($type->localName === 'addressbook' && $type->namespaceURI === 'urn:ietf:params:xml:ns:carddav') {
					$isBook = true;
					break;
				}
			}
			if (!$isBook) {
				continue;
			}
			if (!DavResponse::privileges($xpath, $response)['read']) {
				continue;
			}
			$id = DavReference::collection($this->bridge->base(), 'contacts', $policy['actor'], $href);
			if (!in_array($id, $policy['collections'], true)) {
				continue;
			}
			$title = $this->text($xpath, 'd:propstat/d:prop/d:displayname', $response);
			$books[] = [
				'provider' => 'contacts',
				'privileges' => DavResponse::privileges($xpath, $response),
				'resourceId' => 'nextcloud:contacts:' . rtrim(strtr(base64_encode($id), '+/', '-_'), '='),
				'collectionId' => $id,
				'revision' => hash('sha256', $response->C14N()),
				'sourceClass' => $policy['sourceClass'],
				'audience' => 'unknown',
				'policyVersion' => $policy['policyVersion'],
				'title' => $title !== '' ? $title : $id,
			];
		}
		return $books;
	}

	/** At most 20 matches across the first 10 books; entries the policy withholds are counted, not shown. */
	public function find(string $query): array {
		$policy = $this->policy->contacts();
		$this->policy->assertDisclosure($policy);
		if (strlen($query) < 1 || strlen($query) > 80) {
			throw new Problem('Use search text between 1 and 80 characters.', 400);
		}
		$books = $this->books();
		$found = [];
		$withheld = 0;
		$complete = true;
		foreach (array_slice($books, 0, 10) as $book) {
			$bookId = $book['collectionId'];
			$xpath = $this->document($this->bridge->send(NativeRequest::findAddressbookObjects($policy['actor'], $bookId, $query)));
			foreach ($xpath->query('/d:multistatus/d:response') as $response) {
				$href = $this->text($xpath, 'd:href', $response);
				$filename = DavReference::object($this->bridge->base(), 'contacts', $policy['actor'], $bookId, $href);
				if (!str_ends_with(strtolower($filename), '.vcf')) {
					continue;
				}
				$content = $this->text($xpath, 'd:propstat/d:prop/c:address-data', $response);
				if ($content === '') {
					continue;
				}
				$class = DavEntries::disclosed($this->policy, $policy, $content);
				if ($class === null) {
					$withheld++;
					continue;
				}
				if (count($found) >= 20) {
					$complete = false;
					continue;
				}
				if (strlen($content) > 65536) {
					throw new Problem('Narrow the contact request.', 413);
				}
				$etag = NativeRequest::strongEtag($this->text($xpath, 'd:propstat/d:prop/d:getetag', $response));
				$found[] = $this->summary($policy, $bookId, $filename, $etag, $class, $content);
			}
		}
		$note = DavEntries::note($complete, $withheld, 'More contacts match than the 20 shown. Use a longer search text.');
		return ['contacts' => $found, 'complete' => $complete, 'withheld' => $withheld, ...($note !== null ? ['note' => $note] : [])];
	}

	private function summary(array $policy, string $bookId, string $filename, string $etag, string $class, string $content): array {
		return [
			'provider' => 'contacts',
			'resourceId' => 'nextcloud:contacts:' . rtrim(strtr(base64_encode("{$bookId}\0{$filename}"), '+/', '-_'), '='),
			'collectionId' => $bookId,
			'filename' => $filename,
			'revision' => $etag,
			'sourceClass' => $class,
			'audience' => 'unknown',
			'policyVersion' => $policy['policyVersion'],
			'contentProfile' => 'vcard-xml-normalized',
			'content' => $content,
		];
	}

	/** One contact, or at most 50 of a book (the native order); entries the policy withholds are counted, not shown. */
	public function read(string $bookId, ?string $filename = null): array {
		$policy = $this->policy->contacts();
		$this->policy->assertDisclosure($policy);
		if (!in_array($bookId, $policy['collections'], true)) {
			throw new Problem('The address book is outside the configured scope.', 404);
		}
		if ($filename !== null && $filename !== '') {
			NativeRequest::segment($filename);
			$res = $this->bridge->send(NativeRequest::addressbookObject($policy['actor'], $bookId, $filename));
			if ($res['status'] !== 200) {
				throw new Problem('The contact resource is not available.', 404);
			}
			$class = DavEntries::assertEntry($this->policy, $policy, $res['body']);
			$etag = DavResponse::etag($res['etag'] ?? '');
			return [
				'provider' => 'contacts', 'collectionId' => $bookId, 'filename' => $filename,
				'resourceId' => 'nextcloud:contacts:' . rtrim(strtr(base64_encode($bookId . "\0" . $filename), '+/', '-_'), '='),
				'revision' => $etag, 'etag' => $etag, 'sourceClass' => $class,
				'audience' => 'unknown', 'policyVersion' => $policy['policyVersion'],
				'content' => $res['body'],
			];
		}

		$xpath = $this->document($this->bridge->send(NativeRequest::addressbookObjects($policy['actor'], $bookId)));
		$contacts = [];
		$withheld = 0;
		$complete = true;
		foreach ($xpath->query('/d:multistatus/d:response') as $response) {
			$href = $this->text($xpath, 'd:href', $response);
			$fn = DavReference::object($this->bridge->base(), 'contacts', $policy['actor'], $bookId, $href);
			if (!str_ends_with(strtolower($fn), '.vcf')) {
				continue;
			}
			$content = $this->text($xpath, 'd:propstat/d:prop/c:address-data', $response);
			if ($content === '') {
				continue;
			}
			$class = DavEntries::disclosed($this->policy, $policy, $content);
			if ($class === null) {
				$withheld++;
				continue;
			}
			if (count($contacts) >= DavEntries::LIMIT) {
				$complete = false;
				continue;
			}
			if (strlen($content) > 65536) {
				throw new Problem('Narrow the contact request.', 413);
			}
			$contacts[] = $this->summary($policy, $bookId, $fn, DavResponse::etag($this->text($xpath, 'd:propstat/d:prop/d:getetag', $response)), $class, $content);
		}
		$note = DavEntries::note($complete, $withheld, 'More contacts are in this address book than the 50 shown. Use nc_contacts_find with a name to narrow it.');
		return ['contacts' => $contacts, 'complete' => $complete, 'withheld' => $withheld, ...($note !== null ? ['note' => $note] : [])];
	}

	public function propose(string $operation, string $bookId, string $filename, string $vcardData, ?string $expectedEtag = null): array {
		$policy = $this->policy->contacts();
		$this->policy->assertDisclosure($policy);
		if (!($policy['writesEnabled'] ?? false)) {
			throw new Problem('Contacts mutations have been disabled by the administrator.', 403);
		}
		if (!in_array($bookId, $policy['collections'], true)) {
			throw new Problem('The address book is outside the configured scope.', 404);
		}
		NativeRequest::segment($filename);
		if (!str_ends_with(strtolower($filename), '.vcf')) {
			throw new Problem('A valid filename ending in .vcf is required.', 400);
		}
		if (!in_array($operation, ['create', 'patch', 'delete'], true)) {
			throw new Problem('Unsupported contacts operation.', 400);
		}
		if ($operation !== 'delete') {
			$this->assertPrivateContact($vcardData);
			$this->policy->assertDisclosure($policy, CalendarClassification::sourceClass($vcardData, $policy['sourceClass']));
		}
		$sign = $operation === 'create' && DavMark::signs($vcardData, null);

		$identity = $this->journalIdentity($policy);
		$this->authority->mutation('contacts', $bookId, $operation);

		if ($operation === 'create') {
			try {
				$existing = $this->bridge->send(NativeRequest::addressbookObject($policy['actor'], $bookId, $filename));
				if ($existing['status'] === 200) {
					throw new Problem('A contact with this name already exists.', 409);
				}
			} catch (Problem $probe) {
				if ($probe->status !== 404) {
					throw $probe;
				}
			}
			$expectedEtag = null;
		} elseif ($operation === 'patch') {
			if ($expectedEtag === null || $expectedEtag === '' || str_starts_with(trim($expectedEtag), 'W/') || str_starts_with(trim($expectedEtag), 'w/')) {
				throw new Problem('A strong native expectedEtag is required.', 400);
			}
			$current = $this->bridge->send(NativeRequest::addressbookObject($policy['actor'], $bookId, $filename));
			if ($current['status'] !== 200) {
				throw new Problem('The contact resource is not available.', 404);
			}
			$currentEtag = DavResponse::etag($current['etag']);
			$expectedEtag = NativeRequest::strongEtag($expectedEtag);
			if ($currentEtag !== $expectedEtag) {
				throw new Problem('The contact resource changed. Read it again before proposing a write.', 409);
			}
			DavEntries::assertEntry($this->policy, $policy, $current['body']);
			$this->assertPrivateContact($current['body']);
			$sign = DavMark::signs($vcardData, $current['body']);
		} else { // delete
			if ($expectedEtag === null || $expectedEtag === '' || str_starts_with(trim($expectedEtag), 'W/') || str_starts_with(trim($expectedEtag), 'w/')) {
				throw new Problem('A strong native expectedEtag is required.', 400);
			}
			$current = $this->bridge->send(NativeRequest::addressbookObject($policy['actor'], $bookId, $filename));
			if ($current['status'] !== 200) {
				throw new Problem('The contact resource is not available.', 404);
			}
			$currentEtag = DavResponse::etag($current['etag']);
			$expectedEtag = NativeRequest::strongEtag($expectedEtag);
			if ($currentEtag !== $expectedEtag) {
				throw new Problem('The contact resource changed. Read it again before proposing a write.', 409);
			}
			DavEntries::assertEntry($this->policy, $policy, $current['body']);
			$this->assertPrivateContact($current['body']);
			$vcardData = '';
		}

		$p = [
			'id' => bin2hex(random_bytes(24)),
			'operation' => $operation,
			'toolName' => 'nc_contacts_' . $operation,
			'collectionId' => $bookId,
			'filename' => $filename,
			'expectedEtag' => $expectedEtag,
			'content' => $vcardData,
			'sourceClass' => CalendarClassification::sourceClass($operation === 'create' ? $vcardData : $current['body'], $policy['sourceClass']),
			'hash' => hash('sha256', $vcardData),
			'sign' => $sign,
			'target' => "Address book {$bookId}, contact {$filename}",
			'expires' => time() + 600,
			'approved' => false,
			'identityScope' => $identity->scopeHash,
			'identitySession' => $identity->sessionHash,
		];

		$state = $this->state();
		$state['proposals'] = array_filter($state['proposals'] ?? [], fn ($item) => $item['expires'] > time());
		if (count($state['proposals']) >= 10) {
			throw new Problem('Too many pending proposals. Wait for them to expire.', 429);
		}
		$state['proposals'][$p['id']] = $p;
		$this->setState($state);

		return [
			'id' => $p['id'],
			'operation' => $p['operation'],
			'toolName' => $p['toolName'],
			'target' => $p['target'],
			'collectionId' => $bookId,
			'filename' => $filename,
			'hash' => $p['hash'],
			'expires' => $p['expires'],
		];
	}

	public function approve(string $id): array {
		$policy = $this->mutationPolicy();
		$p = $this->proposal($id);
		$this->assertProposalIdentity($p, $policy);
		$state = $this->state();
		$state['proposals'][$id]['approved'] = true;
		$this->setState($state);
		return ['approved' => true];
	}

	public function commit(string $id, #[\SensitiveParameter] string $cloudToken = ''): array {
		$policy = $this->mutationPolicy();
		$p = $this->proposal($id);
		$identity = $this->assertProposalIdentity($p, $policy);
		if (!($p['approved'] ?? false)) {
			throw new Problem('The proposal must be approved before execution.', 403);
		}

		$state = $this->state();
		unset($state['proposals'][$id]);
		$this->setState($state);

		// Sign before the journal and the PUT: a signer failure saves nothing. A delete writes no content and no mark.
		$recordId = null;
		if (($p['sign'] ?? false) === true) {
			$marked = $this->provenance->mark($p['content'], 'text/vcard', $p['operation'] === 'create' ? 'generated' : 'rewritten', $cloudToken);
			$p['content'] = $marked['content'];
			$recordId = $marked['recordId'];
		}

		$journalResource = new JournalResource('contacts', 'book:' . $p['collectionId'] . '/contact:' . $p['filename'], 'book:' . $p['collectionId']);
		$journalEntry = $this->journal->prepare($identity, $journalResource, $p['toolName'], ['content' => $p['content'], 'sourceClass' => $p['sourceClass']], [], ['etag' => $p['expectedEtag']]);
		$this->attemptId = $journalEntry['id'];
		$this->journal->markDispatched($identity, $journalEntry['id'], $journalEntry['ticket']);

		$this->session->close();

		$request = match ($p['operation']) {
			'create' => NativeRequest::createAddressbookObject($policy['actor'], $p['collectionId'], $p['filename'], $p['content']),
			'patch' => NativeRequest::updateAddressbookObject($policy['actor'], $p['collectionId'], $p['filename'], $p['content'], $p['expectedEtag']),
			'delete' => NativeRequest::deleteAddressbookObject($policy['actor'], $p['collectionId'], $p['filename'], $p['expectedEtag']),
		};

		try {
			$res = $this->bridge->send($request);
		} catch (Problem $err) {
			if ($err->status === 412) {
				// The native condition refused this attempt. Settle only with a
				// fresh authorized revision; loss of readback remains uncertain.
				try {
					$current = $this->bridge->send(NativeRequest::addressbookObject($policy['actor'], $p['collectionId'], $p['filename']));
					$this->journal->finish($identity, $journalEntry['id'], $journalEntry['ticket'], 'unchanged', new VerifiedReadback(DavResponse::etag($current['etag'])));
				} catch (\Throwable) {
					$this->journal->finish($identity, $journalEntry['id'], $journalEntry['ticket'], 'unknown');
				}
				throw new Problem('The contact resource was modified by another actor.', 412);
			}
			$this->journal->finish($identity, $journalEntry['id'], $journalEntry['ticket'], 'unknown');
			throw $err;
		}

		try {
			$verify = $this->bridge->send(NativeRequest::addressbookObject($policy['actor'], $p['collectionId'], $p['filename']));
			if ($p['operation'] === 'delete') {
				throw new Problem('The contact resource could not be confirmed deleted.', 409);
			}
			$finalEtag = DavResponse::verifyContent($verify, $p['content']);
			$this->journal->finish($identity, $journalEntry['id'], $journalEntry['ticket'], 'verified', new VerifiedReadback($finalEtag));
			return [
				'status' => 'saved',
				'actionId' => $journalEntry['id'],
				'outcome' => 'verified',
				'etag' => $finalEtag,
				'target' => $p['target'],
				'collectionId' => $p['collectionId'],
				'filename' => $p['filename'],
				...($recordId !== null ? ['recordId' => $recordId] : []),
			];
		} catch (Problem $verifyErr) {
			if ($p['operation'] === 'delete' && $verifyErr->status === 404) {
				try {
					$this->authority->collection('contacts', $p['collectionId']);
				} catch (\Throwable $error) {
					$this->journal->finish($identity, $journalEntry['id'], $journalEntry['ticket'], 'unknown');
					throw $error;
				}
				$this->journal->finish($identity, $journalEntry['id'], $journalEntry['ticket'], 'verified', new VerifiedReadback('absent'));
				return [
					'status' => 'deleted',
					'actionId' => $journalEntry['id'],
					'outcome' => 'verified',
					'target' => $p['target'],
					'collectionId' => $p['collectionId'],
					'filename' => $p['filename'],
				];
			}
			$this->journal->finish($identity, $journalEntry['id'], $journalEntry['ticket'], 'unknown');
			throw $verifyErr;
		}
	}
}
