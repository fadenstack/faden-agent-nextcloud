<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\FileService;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCA\FadenstackAgent\Service\ShareDownload;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserSession;

/** Public sibling APIs under the current native session; no sibling private tables. */
final class ContentAuthority {
	public function __construct(
		private NativeApiBridge $bridge,
		private ProviderPolicy $policies,
		private IAppManager $apps,
		private IUserSession $users,
		private IConfig $config,
		private IAppConfig $appConfig,
		private IGroupManager $groups,
		private IRootFolder $root,
		private ScopePolicy $files,
	) {
	}

	public const NOTE_DOWNLOAD_OFF = 'This note is in a share with download turned off, so the agent sees its name and details, not its text.';
	public const NOTE_UNREADABLE = 'The text of this note could not be read, so only its name and details are shown.';
	public const NOTE_TOO_LARGE = 'This note is larger than the agent reads, so only its name and details are shown.';
	/** At most this many entries of a list are checked by their files' classes in one answer. */
	public const CHECKS = 500;
	/** The note of a searched or narrowed list under class rules, which gives no count of what it leaves out. */
	public const NOT_SHOWN = 'Entries the agent may not read are not shown.';
	public const NOTE_NOT_TEXT = 'The text of this note is not plain text, so only its name and details are shown.';

	/**
	 * A note's text, through the file with the note's ID in the person's files. The file brings the checks of Files: the
	 * download setting of its share and of every folder above it, its class, and the size limit. Without a file, with
	 * download turned off, or on an error, the text stays out and `reason` says why: it fails closed. The class comes
	 * first, over all places of the file, and the strictest counts: a class that Files would refuse is refused (403), and
	 * under class rules so is a file that is not found. ASVS 5.0 V8.2.1: access is checked again on each read.
	 *
	 * @return array{text: ?string, reason: ?string, class: ?string, audience: string}
	 */
	public function noteText(array $policy, int $id): array {
		$none = static fn (string $reason): array => ['text' => null, 'reason' => $reason, 'class' => null, 'audience' => 'unknown'];
		$rules = !$this->files->everyClassAllowed();
		try {
			$home = $this->root->getUserFolder($policy['actor']);
			$nodes = array_values(array_filter($home->getById($id), static fn ($node) => $node instanceof File));
		} catch (\Throwable) {
			$nodes = [];
		}
		if ($nodes === []) {
			// Under class rules a file that is not found cannot be checked: refused, so its title does not come out either.
			if ($rules) {
				throw new Problem('This source is not allowed for the configured agent processing policy.', 403);
			}
			return $none(self::NOTE_UNREADABLE);
		}
		// The class first, over all places of the file: the strictest counts, before the download setting says anything.
		// A note without its text keeps that class.
		$class = $this->files->withRuleFoldersOnce(fn (): string => $this->files->readClassOfPlaces($nodes));
		$withoutText = static fn (string $reason): array => ['text' => null, 'reason' => $reason, 'class' => $class, 'audience' => 'unknown'];
		try {
			foreach ($nodes as $node) {
				if (!ShareDownload::allowed($node, $home->getPath())) {
					return $withoutText(self::NOTE_DOWNLOAD_OFF);
				}
				if (!$node->isReadable()) {
					return $withoutText(self::NOTE_UNREADABLE);
				}
			}
		} catch (\Throwable) {
			return $withoutText(self::NOTE_UNREADABLE);
		}
		$file = $nodes[0];
		$audience = $this->files->audience($file);
		if ($file->getSize() > FileService::MAX_TEXT_BYTES) {
			return ['text' => null, 'reason' => self::NOTE_TOO_LARGE, 'class' => $class, 'audience' => $audience];
		}
		try {
			$text = $file->getContent();
		} catch (\Throwable) {
			return $withoutText(self::NOTE_UNREADABLE);
		}
		if (!is_string($text) || strlen($text) > FileService::MAX_TEXT_BYTES || !mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
			return ['text' => null, 'reason' => self::NOTE_NOT_TEXT, 'class' => $class, 'audience' => $audience];
		}
		return ['text' => $text, 'reason' => null, 'class' => $class, 'audience' => $audience];
	}

	/** Whether class rules apply: then a list's entries are checked by their files' classes (readableNotes). */
	public function classRules(): bool {
		return !$this->files->everyClassAllowed();
	}

	/**
	 * The notes among `$ids` whose file the agent may read by its class (ScopePolicy::readClassOfPlaces), as Files lists a
	 * file only then. A note in a protected folder is left out, so its title does not reach the AI. A file in several
	 * places has the strictest class of them. Under class rules, a note whose file is not found cannot be checked and is
	 * left out as well. Without class rules, and with a default class the agent may read, no file is looked up.
	 * ASVS 5.0 V8.2.2.
	 * The IDs are checked in their order. The check stops once `$limit` readable notes are found, or after CHECKS IDs,
	 * so a long list is not looked up whole; the folders of the class rules are resolved once.
	 *
	 * @param list<int> $ids
	 * @return array{0: list<int>, 1: int} the readable IDs in their order, and how many IDs were checked
	 */
	public function readableNotes(array $policy, array $ids, int $limit = PHP_INT_MAX): array {
		if ($ids === [] || $this->files->everyClassAllowed()) {
			return [$ids, count($ids)];
		}
		$home = $this->root->getUserFolder($policy['actor']);
		return $this->files->withRuleFoldersOnce(function () use ($home, $ids, $limit): array {
			$readable = [];
			$checked = 0;
			foreach ($ids as $id) {
				if (count($readable) >= $limit || $checked >= self::CHECKS) {
					break;
				}
				$checked++;
				try {
					$this->files->readClassOfPlaces(array_values(array_filter($home->getById($id), static fn ($node) => $node instanceof File)));
					$readable[] = $id;
				} catch (\Throwable) {
					// A class that is not allowed (403), or a file that cannot be found or checked: the note is left out.
				}
			}
			return [$readable, $checked];
		});
	}
	public function policy(string $provider, bool $audit = false): array {
		$policy = $this->policies->content($provider, $audit);
		$this->policies->assertDisclosure($policy);
		// The versions table decides (NativeAppVersions); a later minor version is read, never written.
		if (!NativeAppVersions::usable($this->apps, $provider, $this->users->getUser())) {
			throw new Problem('This native content app version has not been enabled and tested.', 403);
		}
		if ($policy['writesEnabled'] && !NativeAppVersions::usable($this->apps, $provider, $this->users->getUser(), true)) {
			$policy['writesEnabled'] = false;
		}
		return $policy;
	}
	public function request(array $policy, string $provider, string $operation, int $collection = 0, int $item = 0, array $payload = []): mixed {
		return $this->answer($provider, $this->bridge->send(NativeRequest::content($policy['actor'], $provider, $operation, $collection, $item, $payload)));
	}

	/** The person's bookmarks as the app lists them now (NativeRequest::bookmarks). */
	public function bookmarks(array $policy, int $limit, int $page, string $search): array {
		return NativeList::entries($this->answer('bookmarks', $this->bridge->send(NativeRequest::bookmarks($policy['actor'], $limit, $page, $search)))['data'] ?? null);
	}

	private function answer(string $provider, array $response): mixed {
		try {
			$data = json_decode($response['body'], true, 64, JSON_THROW_ON_ERROR);
		} catch (\Throwable) {
			throw new Problem('Malformed native content JSON.', 503);
		}
		if (in_array($provider, ['forms', 'collectives'], true)) {
			if (!is_array($data) || !isset($data['ocs']['meta']) || !array_key_exists('data', $data['ocs']) || !in_array($data['ocs']['meta']['statuscode'] ?? null, [100, 200, 201], true) || ($data['ocs']['meta']['status'] ?? '') !== 'ok') {
				throw new Problem('The native content OCS operation was refused.', 503);
			}
			$data = $data['ocs']['data'];
		} elseif ($provider === 'bookmarks') {
			if (!is_array($data) || ($data['status'] ?? '') !== 'success') {
				throw new Problem('The native Bookmarks operation was refused.', 503);
			}
		} elseif (!is_array($data) || !empty($data['errorMessage']) || (($data['error'] ?? false) !== false)) {
			throw new Problem('The native Notes operation was refused.', 503);
		}
		return $data;
	}
	/**
	 * An ID a read tool was given, by its name: a positive number, as the tool's list gives it. Otherwise the refusal
	 * names the next step, so a small model asks for the list instead of guessing again.
	 */
	public static function argumentId(mixed $value, string $name): int {
		if (!is_int($value) || $value < 1 || $value > 999999999999999) {
			throw new Problem('Use the ID from the list, as a number. Call the tool without ' . $name . ' to get the list.', 400);
		}
		return $value;
	}

	public static function id(mixed $value): int {
		if (!is_int($value) || $value < 1 || $value > 999999999999999) {
			throw new Problem('Use a positive native content identifier.', 400);
		}
		return $value;
	}
	public static function assertFormMembership(array $form, int $id): void {
		if (($form['id'] ?? null) !== $id) {
			throw new Problem('Unverified native form membership.', 503);
		}
		foreach (NativeList::entries($form['questions'] ?? null) as $question) {
			if (($question['formId'] ?? null) !== $id || !is_string($question['type'] ?? null) || !is_string($question['text'] ?? null) || !is_bool($question['isRequired'] ?? null)) {
				throw new Problem('Unverified native question membership.', 503);
			}
			foreach (NativeList::entries($question['options'] ?? null) as $option) {
				if (($option['questionId'] ?? null) !== $question['id'] || !is_string($option['text'] ?? null)) {
					throw new Problem('Unverified native option membership.', 503);
				}
			}
		}
	}

	/** Current public filesystem authority for Notes' configured destination, not private Notes tables. */
	public function notesDestination(array $policy, array $settings, string $category = ''): array {
		$path = $settings['notesPath'] ?? null;
		if (!is_string($path) || strlen($path) > 2048 || str_contains($path, '\\')) {
			throw new Problem('A canonical native Notes folder is required.', 503);
		}
		$parts = [...($path === '' ? [] : explode('/', $path)), ...($category === '' ? [] : explode('/', $category))];
		if (count($parts) > 32) {
			throw new Problem('Narrow the Notes folder depth.', 413);
		}
		foreach ($parts as $part) {
			if ($part === '' || $part === '.' || $part === '..' || preg_match('/[\x00-\x1f\x7f\\\\]/', $part)) {
				throw new Problem('Use a canonical native Notes category.', 400);
			}
		}
		$folder = $this->root->getUserFolder($policy['actor']);
		$missing = [];
		foreach ($parts as $i => $part) {
			if (!$folder->isReadable()) {
				throw new Problem('The native Notes folder is unreadable.', 403);
			}
			if (!$folder->nodeExists($part)) {
				$missing = array_slice($parts, $i);
				break;
			}
			$node = $folder->get($part);
			if (!$node instanceof Folder || !$node->isReadable()) {
				throw new Problem('The native Notes folder is unavailable.', 403);
			}
			$folder = $node;
		}
		if (!$folder->isReadable()) {
			throw new Problem('The native Notes folder is unreadable.', 403);
		}
		return ['canWrite' => $folder->isCreatable(), 'binding' => StructuredProvider::digest([$policy['actor'], $path, $category, $folder->getId(), $folder->getPermissions(), $missing])];
	}
	public function collection(string $provider, string $id, bool $audit = false): array {
		$policy = $this->policy($provider, $audit);
		$personal = in_array('personal', $policy['collections'], true);
		// With personal, a form or a collective by its ID; the app's own lists decide below whether it is the person's.
		if (!in_array($id, $policy['collections'], true) && !(in_array($provider, ['forms', 'collectives'], true) && $personal && preg_match('/^[1-9][0-9]{0,14}$/D', $id))) {
			throw new Problem('This native content collection is outside the configured scope.', 403);
		}
		$canWrite = false;
		$audience = 'unknown';
		if ($provider === 'collectives' && $id === 'personal') {
			// The collectives the app lists for the person now; a page is changed only in a collective given by its ID.
			$data = array_values(array_filter(NativeList::entries($this->request($policy, $provider, 'list')['collectives'] ?? null),
				static fn (array $c): bool => ($c['trashTimestamp'] ?? null) === null && ($c['isPageShare'] ?? true) === false));
			$authority = [$policy['actor'], array_column($data, 'id')];
		} elseif ($provider === 'collectives') {
			$all = $this->request($policy, $provider, 'list');
			$items = NativeList::entries($all['collectives'] ?? null);
			$data = array_values(array_filter($items, static fn ($c) => (string)$c['id'] === $id))[0] ?? null;
			if (!$data || ($data['trashTimestamp'] ?? null) !== null || ($data['isPageShare'] ?? true) !== false || !is_bool($data['canEdit'] ?? null) || !is_string($data['name'] ?? null)) {
				throw new Problem('Current collective membership is required.', 403);
			}
			$canWrite = $data['canEdit'];
			$audience = 'unknown'; // Page shares can expose content outside the team; do not invent a complete audience inventory.
			$authority = array_intersect_key($data, array_flip(['id', 'name', 'circleId', 'level', 'editPermissionLevel', 'sharePermissionLevel', 'canEdit', 'canShare', 'shareToken']));
		} elseif ($provider === 'forms' && $id !== 'personal') {
			$this->assertListedForm($policy, (int)$id);
			$data = $this->request($policy, $provider, 'metadata', (int)$id);
			if (!is_array($data) || ($data['id'] ?? null) !== (int)$id || !is_string($data['ownerId'] ?? null) || !is_array($data['permissions'] ?? null) || !in_array('submit', $data['permissions'], true)) {
				throw new Problem('Current native form permission is required.', 403);
			}
			if (!in_array($id, $policy['collections'], true) && $data['ownerId'] !== $policy['actor']) {
				throw new Problem('The form is outside the personal collection.', 403);
			}
			self::assertFormMembership($data, (int)$id);
			$canWrite = ($data['canSubmit'] ?? null) === true;
			$audience = $this->privateForm($data, $policy['actor']) ? 'private' : 'unknown';
			$authority = array_intersect_key($data, array_flip(['id', 'ownerId', 'access', 'shares', 'permissions', 'isAnonymous', 'state', 'expires', 'confirmationEmailEnabled', 'fileId', 'fileFormat']));
		} elseif ($provider === 'forms') {
			$data = NativeList::entries($this->request($policy, $provider, 'list'));
			// Native type=owned is checked again against each full form before use.
			// Public OCP configuration/group interfaces, matching the pinned Forms
			// creation policy. The native POST independently enforces the same rule.
			$restricted = $this->appConfig->getValueBool('forms', 'restrictCreation', false);
			$allowed = $this->appConfig->getValueArray('forms', 'creationAllowedGroups', []);
			$canWrite = !$restricted || array_intersect($this->groups->getUserGroupIds($this->users->getUser()), $allowed) !== [];
			$audience = 'private';
			$authority = [$policy['actor'], $canWrite];
		} elseif ($provider === 'notes') {
			$data = $this->request($policy, $provider, 'settings');
			if (!is_string($data['notesPath'] ?? null) || !is_string($data['fileSuffix'] ?? null)) {
				throw new Problem('Unverified native Notes destination.', 503);
			}
			$destination = $this->notesDestination($policy, $data);
			$canWrite = $destination['canWrite'];
			$authority = [$policy['actor'], $data, $destination['binding']]; // Never claim that the Notes folder is unshared.
		} else {
			$data = $this->request($policy, $provider, 'root');
			if (!is_array($data['data'] ?? null)) {
				throw new Problem('Unverified personal Bookmarks collection.', 503);
			}
			// Native crawling must retain Nextcloud's DNS/redirect-aware local-network
			// protection. A URL syntax check alone cannot enforce this boundary.
			$canWrite = $this->config->getSystemValue('allow_local_remote_servers', false) === false;
			$authority = [$policy['actor'], 'personal-root'];
		}
		return ['policy' => $policy, 'data' => $data, 'canWrite' => $canWrite, 'audience' => $audience,
			'authorityRevision' => StructuredProvider::digest([$provider, $id, $authority, $policy['policyVersion']])];
	}
	/** Do not probe configured IDs that the native user cannot discover. Repeated
	 * forbidden metadata requests can engage Forms' instance-IP brute-force gate.
	 * A listed ID is only a prefilter; full metadata still rechecks current rights.
	 */
	public function assertListedForm(array $policy, int $id): void {
		foreach (['list', 'list_shared'] as $operation) {
			foreach (NativeList::entries($this->request($policy, 'forms', $operation)) as $form) {
				if ($form['id'] === $id) {
					return;
				}
			}
		}
		throw new Problem('The form is not in your native owned or shared Forms list.', 403);
	}
	public function privateForm(array $form, string $actor): bool {
		return ($form['ownerId'] ?? null) === $actor && ($form['access']['permitAllUsers'] ?? null) === false && ($form['access']['showToAllUsers'] ?? null) === false && ($form['shares'] ?? null) === [] && ($form['fileId'] ?? null) === null && ($form['confirmationEmailEnabled'] ?? false) === false;
	}
}
