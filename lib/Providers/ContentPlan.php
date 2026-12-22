<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;

/** Final bounded native payloads; no model-controlled endpoint or recipe. */
final class ContentPlan {
	public const TOOLS = ['collectives' => ['nc_collectives_read', 'nc_collectives_create_page', 'nc_collectives_delete_page'],
		'forms' => ['nc_forms_read', 'nc_forms_create_form', 'nc_forms_submit_response'], 'notes' => ['nc_notes_read', 'nc_notes_create'], 'bookmarks' => ['nc_bookmarks_read', 'nc_bookmarks_create']];
	public const LIMITATION = 'Native last-write-wins: native editors are not locked by our final check. Individual approval applies to this exact payload and audience. Native notifications may occur. Stop prevents subsequent dispatch, not an in-flight native request. Partial private Forms and known native identifiers are retained; an uncertain request is never repeated automatically. Audit only; no Undo or Redo. Collaborative bodies are never replaced.';
	/** A note in a list: the named fields only (NativeFields), never its text. */
	private const NOTE = ['id' => 'id', 'title' => 'string', 'category' => 'string', 'changed' => 'utc@modified', 'favourite' => 'bool@favorite'];
	private const BOOKMARK = ['id' => 'id', 'title' => 'string', 'address' => 'string@url', 'tags' => 'strings', 'added' => 'utc'];
	/** A note's text comes in parts of this many characters. */
	public const NOTE_PART_CHARS = 50000;
	/** A bookmark's address is cut after this many characters, so 50 long ones still fit in one answer. */
	public const ADDRESS_CHARS = 800;
	/** A bookmark's title is cut after this many characters; the app keeps titles up to 1,024 bytes. */
	public const TITLE_CHARS = 200;

	public function __construct(
		private ContentAuthority $native,
		private Configuration $configuration,
	) {
	}
	public static function text(mixed $value, int $limit, bool $empty = false): string {
		if (!is_string($value) || mb_strlen($value) > $limit || (!$empty && trim($value) === '') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
			throw new Problem('Use bounded native content text.', 400);
		}
		return $value;
	}
	private static function title(mixed $value, int $limit = 200): string {
		$value = trim(self::text($value, $limit));
		if (preg_match('~[\r\n/\\\\]~', $value) || in_array($value, ['.', '..'], true)) {
			throw new Problem('Use a native title without path separators.', 400);
		}
		return $value;
	}
	public function resource(string $provider, string $collection, array $authority, mixed $snapshot, array $selection = [], ?string $class = null, ?string $audience = null): array {
		if ($provider === 'forms' && ($authority['data']['ownerId'] ?? null) === $authority['policy']['actor'] && in_array('personal', $authority['policy']['collections'], true)) {
			$collection = 'personal';
		}
		return ['provider' => $provider, 'collectionId' => $collection,
			'resourceId' => 'nextcloud:' . $provider . ':' . rtrim(strtr(base64_encode($collection . "\0" . json_encode($selection ?: new \stdClass(), JSON_THROW_ON_ERROR)), '+/', '-_'), '='),
			'revision' => StructuredProvider::digest([$authority['authorityRevision'], $snapshot]), 'policyVersion' => $authority['policy']['policyVersion'],
			'sourceClass' => self::stricter($authority['policy']['sourceClass'], $class), 'audience' => $audience ?? $authority['audience'],
			'filename' => json_encode($selection ?: new \stdClass(), JSON_THROW_ON_ERROR)];
	}

	/** The stricter of two classes: the app's own and the file's in Files. */
	private static function stricter(string $class, ?string $other): string {
		foreach (['unknown', 'protected', 'standard'] as $candidate) {
			if ($class === $candidate || $other === $candidate) {
				return $candidate;
			}
		}
		return 'unknown';
	}
	public function read(string $provider, array $args, bool $audit = false): array {
		if (!isset(self::TOOLS[$provider])) {
			throw new Problem('Unsupported native content provider.', 400);
		}
		$allowed = match ($provider) {
			'collectives' => ['collectiveId', 'query', 'pageId', 'part'], 'forms' => ['formId'], 'notes' => ['query', 'category', 'noteId', 'part'], 'bookmarks' => ['query', 'page']
		};
		if (array_diff(array_keys($args), $allowed)) {
			throw new Problem('Unexpected native content read fields.', 400);
		}
		$policy = $this->native->policy($provider, $audit);
		$id = 'personal';
		$value = $provider === 'collectives' ? [] : $this->native->collection($provider, $id, $audit);
		$class = null;
		$audience = null;
		if ($provider === 'collectives') {
			// The person's collectives, a collective's page titles, a page's text in parts (CollectivesRead).
			[$snapshot, $id, $value, $class, $audience] = (new CollectivesRead($this->native))->read($policy, $args);
		} elseif ($provider === 'forms') {
			// The person's own forms and those shared with them; a form by its ID only from these two lists (FormsRead).
			[$snapshot, $audience] = (new FormsRead($this->native))->read($policy, $args);
		} elseif ($provider === 'notes') {
			$category = isset($args['category']) ? self::text($args['category'], 200, true) : null;
			$query = isset($args['query']) ? self::text($args['query'], 200, true) : '';
			if (isset($args['part']) && !isset($args['noteId'])) {
				throw new Problem('Ask for a part together with noteId.', 400);
			}
			// The person's notes as the app lists them now, without their text: the named fields only.
			$notes = NativeFields::list(NativeList::entries($this->native->request($policy, $provider, 'list')), self::NOTE);
			// Native first-use discovery can initialize the configured Notes folder.
			// Bind the resulting public authority, rather than the pre-initialization path.
			$value = $this->native->collection($provider, $id, $audit);
			if (isset($args['noteId'])) {
				[$snapshot, $class, $audience] = $this->note($policy, $notes, ContentAuthority::argumentId($args['noteId'], 'noteId'), $args['part'] ?? 1);
			} else {
				[$shown, $checked, $withheld, $fitting] = $this->fittingNotes($policy, $notes, $category, $query, NativeList::LIMIT);
				// A search that no note the agent may read fits gives the notes changed last instead (in the category, if one
				// is chosen), so the model has titles to choose from. The choice looks only at the notes the agent may read:
				// with or without a hidden match, the answer is the same.
				$recent = false;
				if ($query !== '' && $shown === []) {
					$newest = $this->fittingNotes($policy, $notes, $category, '', NativeList::RECENT);
					if ($newest[0] !== []) {
						[$shown, $checked, $withheld, $fitting] = $newest;
						// Without class rules the check does not stop at the limit.
						$shown = array_slice($shown, 0, NativeList::RECENT);
						$recent = true;
					}
				}
				$part = NativeList::part($shown);
				// Under class rules a search or a category gives no count: search by search, it would tell which titles
				// the agent may not read. The same note stands with or without a hit. Such a list is complete only with
				// fewer notes shown than one answer holds and a check that ended before its limit, so a hidden match does
				// not change it either.
				$hidden = ($category !== null || $query !== '') && $this->native->classRules();
				// Otherwise, notes left unchecked: the list goes on, and the number withheld is a lower bound.
				$part['complete'] = !$recent && ($hidden
					? count($part['entries']) < NativeList::LIMIT && $checked < ContentAuthority::CHECKS
					: $part['complete'] && $checked === $fitting);
				$more = $recent
					? 'No note title fits these words. These are the notes changed last' . ($category === null ? '' : ' in this category') . '; choose one by its title.'
					: 'More notes match than the ' . count($part['entries']) . ' shown, ' . ($query === '' ? 'which are the ones changed last' : 'which fit the search best')
						. '. Search the titles with query, or choose a category.';
				$snapshot = NativeList::answer('notes', $part, $hidden ? 0 : $withheld, $more, $hidden ? ContentAuthority::NOT_SHOWN : null, atLeast: !$part['complete']);
			}
		} else {
			$query = isset($args['query']) ? self::text($args['query'], 200, true) : '';
			$page = $args['page'] ?? 1;
			if (!is_int($page) || $page < 1 || $page > 200) {
				throw new Problem('Use a page from 1 to 200.', 400);
			}
			// The app's own list, newest first, 50 at a time; a search is the app's own. Only the named fields.
			$items = NativeFields::list($this->native->bookmarks($policy, NativeList::LIMIT, $page - 1, $query), self::BOOKMARK);
			// The user name and password go first, also from a title, which Bookmarks takes from the address when the page
			// gives none; then a long title or address is cut, so the page is answered whole.
			$cut = ['title' => false, 'address' => false];
			foreach ($items as &$bookmark) {
				$bookmark['title'] = self::withoutCredentials($bookmark['title']);
				$bookmark['address'] = self::addressWithoutCredentials($bookmark['address']);
				foreach (['title' => self::TITLE_CHARS, 'address' => self::ADDRESS_CHARS] as $field => $chars) {
					if (mb_strlen($bookmark[$field]) > $chars) {
						$bookmark[$field] = mb_substr($bookmark[$field], 0, $chars) . '…';
						$cut[$field] = true;
					}
				}
			}
			unset($bookmark);
			// Exactly 50: the app is asked for the next one, to tell whether the list goes on.
			$more = count($items) === NativeList::LIMIT && $this->native->bookmarks($policy, 1, $page * NativeList::LIMIT, $query) !== [];
			$snapshot = NativeList::answer('bookmarks', ['entries' => $items, 'complete' => !$more], 0,
				'There are more bookmarks than the 50 shown. Ask for page ' . ($page + 1) . ', or search with query.',
				implode(' ', array_filter([$cut['title'] ? 'Titles longer than 200 characters are cut, and end with "…".' : null,
					$cut['address'] ? 'Addresses longer than 800 characters are cut, and end with "…".' : null])) ?: null);
		}
		if ($this->native->policy($provider, $audit)['policyVersion'] !== $policy['policyVersion']) {
			throw new Problem('The content policy changed.', 409);
		}
		return [...$snapshot, 'resource' => $this->resource($provider, $id, $value, $snapshot, $args, $class, $audience)];
	}

	/**
	 * The notes that fit the search and the category, the best fit first, then the ones changed last, and the class check
	 * over them until `$limit` are found that the agent may read. A note the agent may not read is left out, and counted.
	 *
	 * @param list<array<string, mixed>> $notes
	 * @return array{0: list<array<string, mixed>>, 1: int, 2: int, 3: int} the notes shown, the notes checked, those withheld among them, and all that fit
	 */
	private function fittingNotes(array $policy, array $notes, ?string $category, string $query, int $limit): array {
		$fit = [];
		foreach ($notes as $note) {
			$fit[$note['id']] = NativeList::score($note['title'], $query);
		}
		$notes = array_values(array_filter($notes, static fn (array $note): bool => ($category === null || $note['category'] === $category) && $fit[$note['id']] > 0));
		$notes = NativeList::part($notes, PHP_INT_MAX, static fn (array $note): array => [-$fit[$note['id']], $note['changed'] === null ? 0 : -(int)strtotime($note['changed'])])['entries'];
		[$readable, $checked] = $this->native->readableNotes($policy, array_column($notes, 'id'), $limit);
		$readableIds = array_flip($readable);
		$shown = array_values(array_filter(array_slice($notes, 0, $checked), static fn (array $note): bool => isset($readableIds[$note['id']])));
		return [$shown, $checked, $checked - count($readable), count($notes)];
	}

	/**
	 * One note of the person's list, with its text in parts, read through its file (ContentAuthority::noteText). A note
	 * that is not in the list is refused before any file is looked at.
	 *
	 * @return array{0: array<string, mixed>, 1: ?string, 2: ?string} the answer, the file's class and its audience
	 */
	private function note(array $policy, array $notes, int $id, mixed $part): array {
		$entry = array_values(array_filter($notes, static fn (array $note): bool => $note['id'] === $id))[0] ?? null;
		if ($entry === null) {
			throw new Problem('This note is not among your notes. Call the tool without noteId to get the list with the IDs.', 404);
		}
		$read = $this->native->noteText($policy, $id);
		if ($read['text'] === null) {
			return [[...$entry, 'text' => null, 'part' => null, 'parts' => null, 'complete' => false, 'withheld' => 0, 'note' => $read['reason']], $read['class'], $read['audience']];
		}
		$text = self::textPart($read['text'], $part, 'note');
		return [[...$entry, 'text' => $text['text'], 'part' => $text['part'], 'parts' => $text['parts'], 'complete' => $text['parts'] === 1, 'withheld' => 0,
			'note' => $text['note']], $read['class'], $read['audience']];
	}

	/**
	 * One part of a text, NOTE_PART_CHARS characters long, so a long note or page comes whole in several answers.
	 *
	 * @return array{text: string, part: int, parts: int, note: ?string}
	 */
	public static function textPart(string $text, mixed $part, string $what): array {
		$parts = max(1, (int)ceil(mb_strlen($text) / self::NOTE_PART_CHARS));
		if (!is_int($part) || $part < 1 || $part > $parts) {
			throw new Problem('Ask for a part from 1 to ' . $parts . '.', 400);
		}
		return ['text' => mb_substr($text, ($part - 1) * self::NOTE_PART_CHARS, self::NOTE_PART_CHARS), 'part' => $part, 'parts' => $parts,
			'note' => $parts === 1 ? null : 'This is part ' . $part . ' of ' . $parts . ' of the ' . $what . '\'s text.' . ($part < $parts ? ' Ask with part ' . ($part + 1) . ' for the next.' : '')];
	}
	public function prepare(string $tool, array $args): array {
		$provider = explode('_', $tool)[1] ?? '';
		if (!isset(self::TOOLS[$provider]) || !in_array($tool, array_slice(self::TOOLS[$provider], 1), true)) {
			throw new Problem('Unsupported native content mutation.', 400);
		}
		$policy = $this->native->policy($provider);
		if (!$policy['writesEnabled'] || !$this->configuration->folderDispatchSupported() || !in_array($tool, $policy['processing']['tools'], true)) {
			throw new Problem('This native content write is disabled.', 403);
		}
		$operation = substr($tool, strlen('nc_' . $provider . '_'));
		$allowed = match ($tool) {
			'nc_collectives_create_page' => ['collectiveId', 'parentId', 'title'], 'nc_collectives_delete_page' => ['pageId'],
			'nc_forms_create_form' => ['title', 'questions'], 'nc_forms_submit_response' => ['formId', 'answers'],
			'nc_notes_create' => ['title', 'content', 'category'], 'nc_bookmarks_create' => ['url', 'title', 'tags'],
		};
		if (array_diff(array_keys($args), $allowed)) {
			throw new Problem('Unexpected native content mutation fields.', 400);
		}
		$before = null;
		$destinationBinding = null;
		$steps = [];
		$item = 0;
		if ($provider === 'collectives') {
			if ($operation === 'create_page') {
				$id = (string)ContentAuthority::id($args['collectiveId'] ?? null);
			} else {
				$item = ContentAuthority::id($args['pageId'] ?? null);
				$matches = [];
				foreach ($policy['collections'] as $candidate) {
					try {
						$snapshot = $this->read($provider, ['collectiveId' => (int)$candidate]);
					} catch (Problem $e) {
						if (in_array($e->status, [403, 404], true)) {
							continue;
						} throw $e;
					}
					foreach ($snapshot['pages'] as $page) {
						if ($page['id'] === $item) {
							$matches[] = [$candidate, $page];
						}
					}
				}
				if (count($matches) !== 1) {
					throw new Problem('The page must belong to one configured collective.', 403);
				}
				[$id, $before] = $matches[0];
			}
			$value = $this->native->collection($provider, $id);
			$current = $this->read($provider, ['collectiveId' => (int)$id]);
			if (!$value['canWrite']) {
				throw new Problem('Current native collective edit permission is required.', 403);
			}
			if ($operation === 'create_page') {
				$item = isset($args['parentId']) ? ContentAuthority::id($args['parentId']) : (array_values(array_filter($current['pages'], static fn ($p) => $p['parentId'] === 0))[0]['id'] ?? 0);
				if (!array_filter($current['pages'], static fn ($p) => $p['id'] === $item)) {
					throw new Problem('The parent is outside this collective.', 403);
				}
				$title = self::title($args['title'] ?? null, 255);
				foreach ($current['pages'] as $page) {
					if ($page['parentId'] === $item && mb_strtolower($page['title']) === mb_strtolower($title)) {
						throw new Problem('That native page title already exists.', 409);
					}
				}
				$payload = ['title' => $title];
			} else {
				if (!$before['parentId'] || array_filter($current['pages'], static fn ($p) => $p['parentId'] === $item)) {
					throw new Problem('Only a leaf page may be moved to the native trash. The home page and subtrees require the native app.', 403);
				}
				$payload = [];
			}
			$resource = $current['resource'];
			$target = 'Collective ' . $value['data']['name'] . ': ' . ($payload['title'] ?? $before['title']);
		} elseif ($provider === 'forms') {
			$id = $operation === 'create_form' ? 'personal' : (string)ContentAuthority::id($args['formId'] ?? null);
			$value = $this->native->collection($provider, $id);
			if (!$value['canWrite']) {
				throw new Problem('Current native Forms permission is required.', 403);
			}
			if ($operation === 'create_form') {
				$payload = ['title' => self::title($args['title'] ?? null, 255), 'questions' => self::questions($args['questions'] ?? null)];
				$steps = [['operation' => 'create_form'], ['operation' => 'configure_form']];
				foreach ($payload['questions'] as $index => $q) {
					$steps[] = ['operation' => 'create_question', 'question' => $index];
					if ($q['isRequired']) {
						$steps[] = ['operation' => 'configure_question', 'question' => $index];
					}
					if ($q['options']) {
						$steps[] = ['operation' => 'create_options', 'question' => $index];
					}
				}
				$before = null;
				$resource = $this->read('forms', [])['resource'];
			} else {
				$before = $value['data'];
				if (($before['confirmationEmailEnabled'] ?? false) || ($before['fileId'] ?? null) !== null) {
					throw new Problem('Forms with confirmation emails or linked exports require the native submission UI.', 403);
				}
				$payload = ['answers' => self::answers($args['answers'] ?? null, $before['questions'])];
				$resource = $this->read('forms', ['formId' => (int)$id])['resource'];
			}
			$target = $operation === 'create_form' ? 'New private form: ' . $payload['title'] : 'Submit to ' . $before['title'] . ' (owner ' . $before['ownerId'] . ')';
		} elseif ($provider === 'notes') {
			$id = 'personal';
			$current = $this->read($provider, []);
			$value = $this->native->collection($provider, $id);
			$category = self::text($args['category'] ?? '', 200, true);
			$destination = $this->native->notesDestination($policy, $value['data'], $category);
			if (!$destination['canWrite']) {
				throw new Problem('Current native Notes category creation permission is required.', 403);
			}
			$destinationBinding = $destination['binding'];
			foreach (explode('/', $category) as $part) {
				if ($part !== '') {
					self::title($part);
				}
			}
			$payload = ['title' => self::title($args['title'] ?? null), 'content' => self::text($args['content'] ?? null, 65536, true), 'category' => $category];
			foreach ($current['notes'] as $note) {
				if (($note['category'] ?? '') === $category && mb_strtolower($note['title']) === mb_strtolower($payload['title'])) {
					throw new Problem('That note title already exists. Existing note bodies are never replaced.', 409);
				}
			}
			$resource = $current['resource'];
			$target = 'New note: ' . $value['data']['notesPath'] . '/' . ($category === '' ? '' : $category . '/') . $payload['title'];
		} else {
			$id = 'personal';
			$value = $this->native->collection($provider, $id);
			$url = self::bookmarkUrl($args['url'] ?? null);
			$parts = parse_url($url);
			if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || !str_contains($parts['host'] ?? '', '.') || filter_var($parts['host'], FILTER_VALIDATE_IP) || preg_match('/(?:^|\.)(?:localhost|local|internal)$/i', $parts['host'])) {
				throw new Problem('Use a public HTTP(S) URL without credentials, a custom port, or a local/IP host.', 400);
			}
			$tags = $args['tags'] ?? [];
			if (!is_array($tags) || !array_is_list($tags) || count($tags) > 20) {
				throw new Problem('Use at most 20 bookmark tags.', 400);
			}
			$tags = array_map(static fn ($tag) => trim(self::text($tag, 80)), $tags);
			if (count(array_unique($tags)) !== count($tags)) {
				throw new Problem('Bookmark tags must be unique.', 400);
			}
			// Supplying both title and description prevents native synchronous
			// scraping. The separately disclosed background crawl still occurs.
			$payload = ['url' => $url, 'title' => isset($args['title']) ? trim(self::text($args['title'], 255)) : $url, 'description' => '', 'tags' => $tags];
			$current = $this->read($provider, []);
			foreach ($current['bookmarks'] as $bookmark) {
				if (($bookmark['address'] ?? null) === $url) {
					throw new Problem('That bookmark already exists. The create tool will not merge or overwrite it.', 409);
				}
			}
			$resource = $current['resource'];
			$target = 'New bookmark: ' . $url;
		}
		if (!$value['canWrite']) {
			throw new Problem('The native content destination or URL-fetch protection does not permit this write.', 403);
		}
		if (!in_array($value['audience'], $policy['processing']['destinationAudiences'], true) || !in_array(['source' => $policy['sourceClass'], 'destination' => $value['audience']], $policy['processing']['movements'], true)) {
			throw new Problem('The native destination audience is outside the movement policy.', 403);
		}
		$display = [['label' => 'Native account', 'after' => $policy['actor']], ['label' => 'Native destination', 'after' => $target]];
		if ($provider === 'notes') {
			$display = [...$display, ['label' => 'Title', 'after' => $payload['title']], ['label' => 'Body', 'after' => $payload['content']], ['label' => 'Category', 'after' => $payload['category'] === '' ? 'Uncategorized' : $payload['category']]];
		}
		if ($provider === 'forms' && $operation === 'create_form') {
			$display[] = ['label' => 'Title', 'after' => $payload['title']];
			foreach ($payload['questions'] as $i => $q) {
				$display[] = ['label' => 'Question ' . ($i + 1) . ': ' . $q['text'], 'after' => match ($q['type']) {
					'multiple_unique' => 'Single choice', 'multiple' => 'Checkboxes', 'short' => 'Short text', 'long' => 'Long text'
				} . ($q['isRequired'] ? ' · Required' : ' · Optional') . ($q['options'] ? "\n" . implode("\n", $q['options']) : '')];
			}
		}
		if ($provider === 'collectives') {
			$display[] = ['label' => $operation === 'create_page' ? 'Native parent page' : 'Page to move to trash', 'after' => '#' . $item . ($before ? ': ' . $before['title'] : '')];
		}
		if ($provider === 'bookmarks') {
			$display = [...$display, ['label' => 'URL', 'after' => $payload['url']], ['label' => 'Title', 'after' => $payload['title']], ['label' => 'Tags', 'after' => implode(', ', $payload['tags']) ?: 'None']];
			$display[] = ['label' => 'Native URL fetching', 'after' => 'Bookmarks queues a crawl of this URL. Its configured metadata, favicon, preview and archive services may fetch the target or contact external services. The destination website can observe Nextcloud’s request.'];
		}
		if ($tool === 'nc_forms_submit_response') {
			foreach ($before['questions'] as $q) {
				$answers = $payload['answers'][$q['id']] ?? [];
				if (in_array($q['type'], ['multiple_unique', 'multiple'], true)) {
					$answers = array_map(static fn ($id) => (array_values(array_filter($q['options'], static fn ($o) => (string)$o['id'] === $id))[0]['text'] ?? 'Unavailable option') . ' (option ' . $id . ')', $answers);
				}
				$display[] = ['label' => $q['text'] . ' (question ' . $q['id'] . ')', 'after' => $answers ? implode("\n", $answers) : 'No answer'];
			}
			$display[] = ['label' => 'Irreversible submission', 'after' => 'Answers are submitted as the signed-in native user; the form owner and authorized results readers can see them. Native owner notifications may occur. Submission cannot be undone.'];
		}
		return ['provider' => $provider, 'toolName' => $tool, 'args' => $args, 'operation' => $operation, 'collectionId' => $id, 'itemId' => $item, 'payload' => $payload, 'before' => $before, 'destinationBinding' => $destinationBinding,
			'target' => $target, 'resource' => $resource, 'authority' => $value['authorityRevision'], 'display' => $display, 'steps' => $steps, 'history' => 'audit-only', 'limitation' => self::LIMITATION];
	}
	/**
	 * A text without the user name and password of any address in it: after a scheme and any slashes or backslashes,
	 * everything up to the last @ before the path goes. Applied to whole texts, so an address inside a title is cleaned too.
	 */
	public static function withoutCredentials(string $text): string {
		return preg_replace('~([a-z][a-z0-9+.-]*:)([/\\\\]*)[^/?#\\\\\s]*@~i', '$1$2', $text) ?? throw NativeFields::unexpected();
	}

	/**
	 * An address field without the user name and password: after its scheme and any slashes or backslashes, everything up
	 * to the last @ before the path goes, spaces included, as the field holds one address. Any further address in it is
	 * cleaned as in a text.
	 */
	public static function addressWithoutCredentials(string $address): string {
		$address = preg_replace('~^(\s*[a-z][a-z0-9+.-]*:)([/\\\\]*)[^/?#\\\\]*@~i', '$1$2', $address) ?? throw NativeFields::unexpected();
		return self::withoutCredentials($address);
	}

	/** Restricted canonical URL surface avoids native WHATWG normalization merging an existing bookmark. */
	public static function bookmarkUrl(mixed $input): string {
		$url = trim(self::text($input, 2048));
		$parts = parse_url($url);
		if (!is_array($parts) || !preg_match('/^https?:\/\//D', $url) || preg_match('/[^\x21-\x7e]|\\\\/', $url) || strpbrk($url, "\"<>`^{}'") !== false
			|| !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}$/D', $parts['host'] ?? '')
			|| isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || preg_match('/%(?![a-fA-F0-9]{2})/', $url)) {
			throw new Problem('Use a canonical public ASCII HTTP(S) URL without credentials or a custom port.', 400);
		}
		$path = $parts['path'] ?? '/';
		if (preg_match('~(?:^|/)(?:\.|%2e){1,2}(?:/|$)~i', $path)) {
			throw new Problem('Normalize the bookmark URL path before proposing it.', 400);
		}
		return $parts['scheme'] . '://' . $parts['host'] . $path . (isset($parts['query']) ? '?' . $parts['query'] : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
	}
	private static function questions(mixed $questions): array {
		if (!is_array($questions) || !array_is_list($questions) || count($questions) < 1 || count($questions) > 50) {
			throw new Problem('Use between 1 and 50 questions.', 400);
		}
		$result = [];
		foreach ($questions as $q) {
			if (!is_array($q) || array_diff(array_keys($q), ['text', 'type', 'mandatory', 'options']) || !in_array($q['type'] ?? null, ['short', 'long', 'multiple', 'checkbox'], true) || (isset($q['mandatory']) && !is_bool($q['mandatory']))) {
				throw new Problem('Unsupported native Forms question.', 400);
			}
			$options = $q['options'] ?? [];
			if (!is_array($options) || !array_is_list($options) || count($options) > 50 || (in_array($q['type'], ['multiple', 'checkbox'], true) ? count($options) < 2 : $options !== [])) {
				throw new Problem('Choice questions need 2–50 distinct options; text questions have none.', 400);
			}
			$options = array_map(static fn ($s) => trim(self::text($s, 500)), $options);
			if (count(array_unique($options)) !== count($options)) {
				throw new Problem('Duplicate choice labels would change answer meaning.', 400);
			}
			$result[] = ['text' => self::text($q['text'] ?? null, 500), 'type' => match ($q['type']) {
				'multiple' => 'multiple_unique', 'checkbox' => 'multiple', default => $q['type']
			}, 'isRequired' => $q['mandatory'] ?? false, 'options' => $options];
		}
		if (strlen(json_encode($result, JSON_THROW_ON_ERROR)) > 100000) {
			throw new Problem('Narrow the aggregate form definition.', 413);
		}
		return $result;
	}
	private static function answers(mixed $answers, array $questions): array {
		if (!is_array($answers) || count($answers) > 50) {
			throw new Problem('Use answers keyed by native question ID.', 400);
		}
		$result = [];
		foreach ($answers as $id => $answer) {
			if (!preg_match('/^[1-9][0-9]{0,14}$/D', (string)$id)) {
				throw new Problem('Use native question IDs.', 400);
			}
			$q = array_values(array_filter($questions, static fn ($q) => $q['id'] === (int)$id))[0] ?? null;
			if (!$q || !in_array($q['type'], ['short', 'long', 'multiple_unique', 'multiple'], true)) {
				throw new Problem('Unsupported or foreign native question.', 400);
			}
			$values = is_array($answer) && array_is_list($answer) ? $answer : [$answer];
			if (count($values) > 50 || ($q['type'] !== 'multiple' && count($values) > 1)) {
				throw new Problem('Answer cardinality does not match the native question.', 400);
			}
			$values = array_map(static fn ($v) => self::text($v, 4000, true), $values);
			if (in_array($q['type'], ['multiple_unique', 'multiple'], true)) {
				foreach ($values as $v) {
					if (!ctype_digit($v) || !in_array((int)$v, array_column($q['options'], 'id'), true)) {
						throw new Problem('Use native option IDs, preserving their displayed meaning.', 400);
					}
				}
			}
			if (count(array_unique($values)) !== count($values)) {
				throw new Problem('Duplicate answers are unsupported.', 400);
			}
			$result[$id] = $values;
		}
		foreach ($questions as $q) {
			if (($q['isRequired'] ?? false) && (!isset($result[$q['id']]) || !$result[$q['id']] || $result[$q['id']] === [''])) {
				throw new Problem('Every required question needs an answer.', 400);
			}
		}
		return $result;
	}
}
