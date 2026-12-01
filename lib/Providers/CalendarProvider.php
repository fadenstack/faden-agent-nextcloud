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

/** Native, current-session Calendar discovery, reads, and conditional mutations. */
final class CalendarProvider {
	private const KEY = 'fadenstack_calendar_state';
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
			$policy = $this->policy->calendar();
			$this->policy->assertDisclosure($policy);
			if (!$policy['writesEnabled']) {
				throw new Problem('Calendar mutations have been disabled by the administrator.', 403);
			}
			return $policy;
		} catch (Problem $error) {
			// Observing a disabled/invalid policy retires this session's pending approvals.
			// Re-enabling the same configuration must not revive those approvals.
			$state = $this->state();
			$state['proposals'] = [];
			$this->setState($state);
			throw $error;
		}
	}

	private function assertPrivateEvent(string $ics): void {
		if ($ics === '' || strlen($ics) > 65536 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $ics)) {
			throw new Problem('Invalid iCalendar data.', 400);
		}
		// Unfolded first (RFC 5545 3.1), so a property name folded across lines is still found.
		if (preg_match('/(?:^|\n)(?:ATTENDEE|ORGANIZER|METHOD)[;:]/i', preg_replace('/\r?\n[ \t]/', '', $ics) ?? '')) {
			throw new Problem('Attendee notifications and scheduling require a separate explicitly approved operation.', 400);
		}
		if (preg_match('/(?:^|\r?\n)(?:RRULE|RECURRENCE-ID|RDATE|EXDATE)[;:]/i', $ics)) {
			throw new Problem('Recurring resources and exceptions require a separate editor; no write sent.', 400);
		}
	}

	private function document(array $response): \DOMXPath {
		return DavResponse::document($response, 'urn:ietf:params:xml:ns:caldav');
	}

	private function text(\DOMXPath $xpath, string $expression, \DOMNode $node): string {
		return (string)$xpath->evaluate('string(' . $expression . ')', $node);
	}

	private function collectionFromHref(string $href, string $actor): ?string {
		$parts = parse_url($href);
		if ($parts === false || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
			throw new Problem('Invalid native Calendar reference.', 503);
		}
		$base = parse_url($this->bridge->base());
		if (isset($parts['host']) && (($parts['scheme'] ?? '') !== $base['scheme'] || $parts['host'] !== $base['host'] || ($parts['port'] ?? null) !== ($base['port'] ?? null))) {
			throw new Problem('Foreign native Calendar reference.', 503);
		}
		$prefix = ($base['path'] ?? '') . '/remote.php/dav/calendars/' . rawurlencode($actor) . '/';
		$path = $parts['path'] ?? '';
		if ($path === $prefix) {
			return null;
		}
		if (!str_starts_with($path, $prefix)) {
			throw new Problem('Foreign native Calendar reference.', 503);
		}
		$id = rawurldecode(rtrim(substr($path, strlen($prefix)), '/'));
		NativeRequest::segment($id);
		return $id;
	}

	public function collections(): array {
		$policy = $this->policy->calendar();
		$this->policy->assertDisclosure($policy);
		$xpath = $this->document($this->bridge->send(NativeRequest::calendarCollections($policy['actor'])));
		$result = [];
		foreach ($xpath->query('/d:multistatus/d:response') as $response) {
			$id = $this->collectionFromHref($this->text($xpath, 'd:href', $response), $policy['actor']);
			if ($id === null || !in_array($id, $policy['collections'], true)) {
				continue;
			}
			$property = $xpath->query('d:propstat[contains(d:status," 200 ")]/d:prop', $response)->item(0);
			if ($property === null || !$xpath->query('d:resourcetype/c:calendar', $property)->length
				|| !$xpath->query('c:supported-calendar-component-set/c:comp[@name="VEVENT"]', $property)->length) {
				continue;
			}
			if (!DavResponse::privileges($xpath, $property)['read']) {
				continue;
			}
			$ref = 'nextcloud:calendar:' . rtrim(strtr(base64_encode($id), '+/', '-_'), '=');
			$result[] = ['provider' => 'calendar', 'resourceId' => $ref, 'collectionId' => $id,
				'privileges' => DavResponse::privileges($xpath, $property),
				'revision' => hash('sha256', $property->C14N()),
				'title' => $this->text($xpath, 'd:displayname', $property), 'policyVersion' => $policy['policyVersion'],
				'sourceClass' => $policy['sourceClass'], 'audience' => 'unknown'];
		}
		$this->assertCurrent($policy);
		return ['provider' => 'calendar', 'apiVersion' => 'caldav-v1', 'policyVersion' => $policy['policyVersion'],
			'collections' => $result, 'completeWithinConfiguredScope' => true, 'writesEnabled' => $policy['writesEnabled']];
	}

	public function capabilities(): array {
		try {
			$collections = $this->collections();
		} catch (Problem $error) {
			if ($error->status === 403) {
				return [];
			}
			throw $error;
		}
		if (!$collections['collections']) {
			return [];
		}
		$canWrite = false;
		$tools = ['nc_calendar_list', 'nc_calendar_read'];
		foreach (['create', 'patch', 'delete'] as $operation) {
			if ($collections['writesEnabled'] && array_filter($collections['collections'], static fn (array $collection): bool => $collection['privileges'][$operation])) {
				$tools[] = 'nc_calendar_' . $operation;
				$canWrite = true;
			}
		}
		return [['provider' => 'calendar', 'apiVersion' => 'caldav-v1', 'policyVersion' => $collections['policyVersion'],
			'enabled' => true, 'tools' => $tools, 'conflict' => $canWrite ? 'conditional' : 'read-only',
			'history' => $canWrite ? 'audit-only' : 'not-applicable', 'refresh' => 'manual', 'canRead' => true, 'canWrite' => $canWrite]];
	}

	/** At most 50 events of a date window, the earliest first; entries the policy withholds are counted, not shown. */
	public function events(string $collectionId, ?string $start = null, ?string $end = null): array {
		$policy = $this->policy->calendar();
		$this->policy->assertDisclosure($policy);
		if (!in_array($collectionId, $policy['collections'], true)) {
			throw new Problem('The Calendar collection is outside the configured scope.', 404);
		}
		$range = DavEntries::range($start, $end, time());
		$xpath = $this->document($this->bridge->send(NativeRequest::calendarObjects($policy['actor'], $collectionId, 'VEVENT', $range)));
		$items = [];
		$withheld = 0;
		foreach ($xpath->query('/d:multistatus/d:response') as $response) {
			$properties = $xpath->query('d:propstat[contains(d:status," 200 ")]/d:prop', $response)->item(0);
			if ($properties === null) {
				continue;
			}
			$href = $this->text($xpath, 'd:href', $response);
			$path = parse_url($href, PHP_URL_PATH);
			if (!is_string($path)) {
				throw new Problem('Invalid native event reference.', 503);
			}
			$filename = rawurldecode(basename($path));
			NativeRequest::segment($filename);
			$prefix = substr($href, 0, strrpos($href, '/') + 1);
			if ($this->collectionFromHref($prefix, $policy['actor']) !== $collectionId) {
				throw new Problem('Foreign native event reference.', 503);
			}
			$raw = $this->text($xpath, 'c:calendar-data', $properties);
			$etag = $this->text($xpath, 'd:getetag', $properties);
			if ($raw === '' || $etag === '') {
				throw new Problem('The native event result is incomplete.', 503);
			}
			$class = DavEntries::disclosed($this->policy, $policy, $raw);
			if ($class === null) {
				$withheld++;
				continue;
			}
			if (strlen($raw) > 65536) {
				throw new Problem('One event is too large to read. Narrow the Calendar range.', 413);
			}
			$items[] = ['key' => DavEntries::start($raw), 'entry' => ['provider' => 'calendar', 'collectionId' => $collectionId, 'filename' => $filename,
				'resourceId' => 'nextcloud:calendar:' . rtrim(strtr(base64_encode($collectionId . "\0" . $filename), '+/', '-_'), '='),
				'revision' => DavResponse::etag($etag), 'content' => $raw, 'contentProfile' => 'icalendar-xml-normalized',
				'sourceClass' => $class, 'audience' => 'unknown', 'policyVersion' => $policy['policyVersion']]];
		}
		$this->assertCurrent($policy);
		$shown = DavEntries::earliest($items);
		$note = DavEntries::note($shown['complete'], $withheld, 'More events match than the 50 shown, which are the earliest by start. Narrow the range with start and end to see the others.');
		return ['provider' => 'calendar', 'policyVersion' => $policy['policyVersion'], 'events' => $shown['entries'], 'complete' => $shown['complete'],
			'withheld' => $withheld, 'range' => ['start' => DavEntries::isoTime($range['start']), 'end' => DavEntries::isoTime($range['end'])],
			...($note !== null ? ['note' => $note] : [])];
	}

	public function event(string $collectionId, string $filename): array {
		$policy = $this->policy->calendar();
		$this->policy->assertDisclosure($policy);
		if (!in_array($collectionId, $policy['collections'], true)) {
			throw new Problem('The Calendar collection is outside the configured scope.', 404);
		}
		NativeRequest::segment($filename);
		$resp = $this->bridge->send(NativeRequest::calendarObject($policy['actor'], $collectionId, $filename));
		if ($resp['status'] !== 200) {
			throw new Problem('The calendar resource is not available.', 404);
		}
		$etag = DavResponse::etag($resp['etag']);
		$class = DavEntries::assertEntry($this->policy, $policy, $resp['body']);
		// The full source shape lets the browser re-authorize an event it read outside today's default window.
		return ['provider' => 'calendar', 'collectionId' => $collectionId, 'filename' => $filename,
			'resourceId' => 'nextcloud:calendar:' . rtrim(strtr(base64_encode($collectionId . "\0" . $filename), '+/', '-_'), '='),
			'revision' => $etag, 'etag' => $etag, 'content' => $resp['body'], 'contentProfile' => 'icalendar-xml-normalized',
			'sourceClass' => $class, 'audience' => 'unknown', 'policyVersion' => $policy['policyVersion']];
	}

	public function propose(string $operation, string $collectionId, string $filename, string $icsData, ?string $expectedEtag = null): array {
		$policy = $this->policy->calendar();
		$this->policy->assertDisclosure($policy);
		if (!($policy['writesEnabled'] ?? false)) {
			throw new Problem('Calendar mutations have been disabled by the administrator.', 403);
		}
		if (!in_array($collectionId, $policy['collections'], true)) {
			throw new Problem('The Calendar collection is outside the configured scope.', 404);
		}
		NativeRequest::segment($filename);
		if (!str_ends_with(strtolower($filename), '.ics')) {
			throw new Problem('A valid filename ending in .ics is required.', 400);
		}
		if (!in_array($operation, ['create', 'patch', 'delete'], true)) {
			throw new Problem('Unsupported calendar operation.', 400);
		}
		if ($operation !== 'delete') {
			$this->assertPrivateEvent($icsData);
			// The generated event can be more restricted than its collection
			// (for example CLASS:PRIVATE). Reject before approval/dispatch rather
			// than committing content whose mandatory readback would be denied.
			$this->policy->assertDisclosure($policy, CalendarClassification::sourceClass($icsData, $policy['sourceClass']));
		}
		$sign = $operation === 'create' && DavMark::signs($icsData, null);

		$identity = $this->journalIdentity($policy);
		$this->authority->mutation('calendar', $collectionId, $operation);

		if ($operation === 'create') {
			try {
				$existing = $this->bridge->send(NativeRequest::calendarObject($policy['actor'], $collectionId, $filename));
				if ($existing['status'] === 200) {
					throw new Problem('An event with this name already exists.', 409);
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
			$current = $this->bridge->send(NativeRequest::calendarObject($policy['actor'], $collectionId, $filename));
			if ($current['status'] !== 200) {
				throw new Problem('The calendar resource is not available.', 404);
			}
			$currentEtag = DavResponse::etag($current['etag']);
			$expectedEtag = NativeRequest::strongEtag($expectedEtag);
			if ($currentEtag !== $expectedEtag) {
				throw new Problem('The calendar resource changed. Read it again before proposing a write.', 409);
			}
			DavEntries::assertEntry($this->policy, $policy, $current['body']);
			$this->assertPrivateEvent($current['body']);
			$sign = DavMark::signs($icsData, $current['body']);
		} else { // delete
			if ($expectedEtag === null || $expectedEtag === '' || str_starts_with(trim($expectedEtag), 'W/') || str_starts_with(trim($expectedEtag), 'w/')) {
				throw new Problem('A strong native expectedEtag is required.', 400);
			}
			$current = $this->bridge->send(NativeRequest::calendarObject($policy['actor'], $collectionId, $filename));
			if ($current['status'] !== 200) {
				throw new Problem('The calendar resource is not available.', 404);
			}
			$currentEtag = DavResponse::etag($current['etag']);
			$expectedEtag = NativeRequest::strongEtag($expectedEtag);
			if ($currentEtag !== $expectedEtag) {
				throw new Problem('The calendar resource changed. Read it again before proposing a write.', 409);
			}
			DavEntries::assertEntry($this->policy, $policy, $current['body']);
			$this->assertPrivateEvent($current['body']);
			$icsData = '';
		}

		$p = [
			'id' => bin2hex(random_bytes(24)),
			'operation' => $operation,
			'toolName' => 'nc_calendar_' . $operation,
			'collectionId' => $collectionId,
			'filename' => $filename,
			'expectedEtag' => $expectedEtag,
			'content' => $icsData,
			'sourceClass' => CalendarClassification::sourceClass($operation === 'create' ? $icsData : $current['body'], $policy['sourceClass']),
			'hash' => hash('sha256', $icsData),
			'sign' => $sign,
			'target' => "Calendar {$collectionId}, event {$filename}",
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
			'collectionId' => $collectionId,
			'filename' => $filename,
			'hash' => $p['hash'],
			'expectedEtag' => $expectedEtag,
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
		if (!$p['approved']) {
			throw new Problem('This operation requires explicit approval.', 403);
		}

		$state = $this->state();
		unset($state['proposals'][$id]); // Single-use consumption
		$this->setState($state);

		// Sign before the journal and the PUT: a signer failure saves nothing. A delete writes no content and no mark.
		$recordId = null;
		if (($p['sign'] ?? false) === true) {
			$marked = $this->provenance->mark($p['content'], 'text/calendar', $p['operation'] === 'create' ? 'generated' : 'rewritten', $cloudToken);
			$p['content'] = $marked['content'];
			$recordId = $marked['recordId'];
		}

		$resource = new JournalResource('calendar', 'collection:' . $p['collectionId'] . '/event:' . $p['filename'], 'collection:' . $p['collectionId']);
		$journalEntry = $this->journal->prepare(
			$identity,
			$resource,
			$p['toolName'],
			['content' => $p['content'], 'sourceClass' => $p['sourceClass']],
			[],
			['etag' => $p['expectedEtag']]
		);

		$this->attemptId = $journalEntry['id'];
		$this->journal->markDispatched($identity, $journalEntry['id'], $journalEntry['ticket']);

		try {
			if ($p['operation'] === 'create') {
				$req = NativeRequest::createCalendarObject($policy['actor'], $p['collectionId'], $p['filename'], $p['content']);
			} elseif ($p['operation'] === 'patch') {
				$req = NativeRequest::updateCalendarObject($policy['actor'], $p['collectionId'], $p['filename'], $p['content'], $p['expectedEtag']);
			} else {
				$req = NativeRequest::deleteCalendarObject($policy['actor'], $p['collectionId'], $p['filename'], $p['expectedEtag']);
			}
			$this->bridge->send($req);
		} catch (Problem $err) {
			if ($err->status === 412) {
				// The native condition refused this attempt. Settle only with a
				// fresh authorized revision; loss of readback remains uncertain.
				try {
					$current = $this->bridge->send(NativeRequest::calendarObject($policy['actor'], $p['collectionId'], $p['filename']));
					$this->journal->finish($identity, $journalEntry['id'], $journalEntry['ticket'], 'unchanged', new VerifiedReadback(DavResponse::etag($current['etag'])));
				} catch (\Throwable) {
					$this->journal->finish($identity, $journalEntry['id'], $journalEntry['ticket'], 'unknown');
				}
				throw new Problem('The calendar resource was modified by another actor.', 412);
			}
			$this->journal->finish($identity, $journalEntry['id'], $journalEntry['ticket'], 'unknown');
			throw $err;
		}

		try {
			$verify = $this->bridge->send(NativeRequest::calendarObject($policy['actor'], $p['collectionId'], $p['filename']));
			if ($p['operation'] === 'delete') {
				throw new Problem('The calendar resource could not be confirmed deleted.', 409);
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
					$this->authority->collection('calendar', $p['collectionId']);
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

	private function assertCurrent(array $policy): void {
		if ($this->policy->calendar()['policyVersion'] !== $policy['policyVersion']) {
			throw new Problem('The provider policy changed. Start a new request.', 409);
		}
	}
}
