<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\Problem;

/**
 * Reading Collectives. The person's collectives are the ones Collectives lists for them now ("personal"); an
 * administrator can narrow them to listed collective IDs. A collective gives its page titles, up to the 100 changed
 * last, and `query` searches them; a page gives its text in parts, through the file with the same ID (ContentAuthority::noteText), with the class
 * and the download check of Files. A page in a place the agent may not read is left out of the list and counted, as a
 * note is. Only named fields leave the server: never user IDs, paths, file names, circles or share tokens.
 *
 * ASVS 5.0 V8.2.1: access is checked against the app's own lists on each read. ASVS 5.0 V8.2.2: the class of each file.
 * ASVS 5.0 V15.3.1: only the fields the tool needs.
 */
final class CollectivesRead {
	private const COLLECTIVE = ['id' => 'id', 'title' => 'string@name'];
	private const PAGE = ['id' => 'id', 'title' => 'string', 'parent' => 'id@parentId', 'changed' => 'utc@timestamp'];
	/** The most page titles one answer gives. */
	public const PAGES = 100;

	public function __construct(
		private ContentAuthority $native,
	) {
	}

	/**
	 * @return array{0: array<string, mixed>, 1: string, 2: array<string, mixed>, 3: ?string, 4: ?string} the answer, the
	 *                                                                                                    collection, the authority of the source, the file's class and its audience
	 */
	public function read(array $policy, array $args): array {
		if ((isset($args['pageId']) && !isset($args['collectiveId'])) || (isset($args['part']) && !isset($args['pageId']))) {
			throw new Problem('Ask for a page with its collectiveId, and for a part with its pageId.', 400);
		}
		if (isset($args['part']) && (!is_int($args['part']) || $args['part'] < 1 || $args['part'] > 100)) {
			throw new Problem('Use a part from 1 to 100.', 400);
		}
		if (array_key_exists('query', $args) && (!isset($args['collectiveId']) || isset($args['pageId']))) {
			throw new Problem('Search the page titles with query together with collectiveId, and without pageId.', 400);
		}
		$query = array_key_exists('query', $args) ? trim(ContentPlan::text($args['query'], 200, true)) : '';
		$wanted = isset($args['collectiveId']) ? ContentAuthority::argumentId($args['collectiveId'], 'collectiveId') : null;
		$page = isset($args['pageId']) ? ContentAuthority::argumentId($args['pageId'], 'pageId') : null;
		$personal = in_array('personal', $policy['collections'], true);
		$inScope = static fn (array $collective): bool => $personal || in_array((string)$collective['id'], $policy['collections'], true);
		$all = $this->native->request($policy, 'collectives', 'list');
		// A collective in the trash, or one of which only a page is shared with the person, is not theirs.
		$mine = array_values(array_filter(NativeList::entries(is_array($all) ? ($all['collectives'] ?? null) : null),
			static fn (array $collective): bool => ($collective['trashTimestamp'] ?? null) === null && ($collective['isPageShare'] ?? true) === false));
		$collectives = NativeList::part(NativeFields::list($mine, self::COLLECTIVE), PHP_INT_MAX, static fn (array $c): int => $c['id'])['entries'];
		if ($wanted === null) {
			$shown = array_values(array_filter($collectives, $inScope));
			$snapshot = NativeList::answer('collectives', NativeList::part($shown), count($collectives) - count($shown),
				'There are more collectives than the 50 shown. Ask for a collective by its collectiveId.');
			return [$snapshot, 'personal', $this->authority($policy, 'personal', $shown), null, null];
		}
		$collective = array_values(array_filter($collectives, static fn (array $c): bool => $c['id'] === $wanted))[0] ?? null;
		if ($collective === null) {
			throw new Problem('This collective is not among your collectives. Call the tool without collectiveId to get the list with the IDs.', 404);
		}
		if (!$inScope($collective)) {
			throw new Problem('This collective is outside the configured scope.', 403);
		}
		$answer = $this->native->request($policy, 'collectives', 'pages', $wanted);
		$pages = array_values(array_filter(NativeList::entries(is_array($answer) ? ($answer['pages'] ?? null) : null),
			static fn (array $p): bool => ($p['trashTimestamp'] ?? null) === null));
		// A page at the top of the collective has the parent 0 in the app; here it has none.
		$pages = array_map(static fn (array $p): array => [...$p, 'parent' => $p['parent'] === 0 ? null : $p['parent']], NativeFields::list($pages, self::PAGE));
		$authority = $this->authority($policy, (string)$wanted, [$collective]);
		if ($page === null) {
			return [$this->pages($policy, $collective, $pages, $query), (string)$wanted, $authority, null, null];
		}
		$entry = array_values(array_filter($pages, static fn (array $p): bool => $p['id'] === $page))[0] ?? null;
		if ($entry === null) {
			throw new Problem('This page is not among the pages of this collective. Call the tool with collectiveId only to get the list with the IDs.', 404);
		}
		$read = $this->native->noteText($policy, $page);
		if ($read['text'] === null) {
			return [['collective' => $collective, 'page' => [...$entry, 'text' => null, 'part' => null, 'parts' => null], 'complete' => false, 'withheld' => 0,
				'note' => str_replace(['This note', 'this note'], ['This page', 'this page'], $read['reason'])], (string)$wanted, $authority, $read['class'], $read['audience']];
		}
		$part = ContentPlan::textPart($read['text'], $args['part'] ?? 1, 'page');
		return [['collective' => $collective, 'page' => [...$entry, 'text' => $part['text'], 'part' => $part['part'], 'parts' => $part['parts']],
			'complete' => $part['parts'] === 1, 'withheld' => 0, 'note' => $part['note']], (string)$wanted, $authority, $read['class'], $read['audience']];
	}

	/**
	 * The page titles that fit the search, the best fit first, then the ones changed last. Under class rules the check
	 * stops at 100 the agent may read; fewer when long titles do not fit in one answer. A search gives no count under
	 * class rules, and always the same note. A search that nothing readable fits gives the 20 pages changed last.
	 */
	private function pages(array $policy, array $collective, array $pages, string $query): array {
		[$shown, $checked, $withheld, $fitting] = $this->fittingPages($policy, $pages, $query, self::PAGES);
		// A search that no page the agent may read fits gives the pages changed last instead, so the model has titles to
		// choose from. The choice looks only at the pages the agent may read: with or without a hidden match, the answer
		// is the same.
		$recent = false;
		if ($query !== '' && $shown === []) {
			$newest = $this->fittingPages($policy, $pages, '', NativeList::RECENT);
			if ($newest[0] !== []) {
				[$shown, $checked, $withheld, $fitting] = $newest;
				// Without class rules the check does not stop at the limit.
				$shown = array_slice($shown, 0, NativeList::RECENT);
				$recent = true;
			}
		}
		$part = NativeList::part($shown, self::PAGES);
		$size = strlen(json_encode(['collective' => $collective], JSON_THROW_ON_ERROR)) + 400;
		$fitted = [];
		foreach ($part['entries'] as $entry) {
			$size += strlen(json_encode($entry, JSON_THROW_ON_ERROR)) + 1;
			if ($size > NativeList::BYTES) {
				break;
			}
			$fitted[] = $entry;
		}
		// Under class rules a search is complete only with fewer pages shown than one answer holds and a check that ended
		// before its limit, so a hidden match does not change it.
		$hidden = $query !== '' && $this->native->classRules();
		$complete = !$recent && ($hidden ? count($part['entries']) < self::PAGES && $checked < ContentAuthority::CHECKS : $part['complete'] && $checked === $fitting)
			&& count($fitted) === count($part['entries']);
		$more = match (true) {
			$recent => 'No page title fits these words. These are the pages changed last; choose one by its title.',
			count($fitted) === self::PAGES => 'The collective has more pages than the 100 shown, ' . ($query === '' ? 'which are the ones changed last' : 'which fit the search best')
				. '. Search the titles with query.',
			default => 'The collective has more pages than the ' . count($fitted) . ' shown, as more do not fit in one answer. Search the titles with query.',
		};
		return ['collective' => $collective, ...NativeList::answer('pages', ['entries' => $fitted, 'complete' => $complete], $hidden ? 0 : $withheld, $more,
			$hidden ? ContentAuthority::NOT_SHOWN : null, atLeast: $checked < $fitting)];
	}

	/**
	 * The pages that fit the search, the best fit first, then the ones changed last, and the class check over them until
	 * `$limit` are found that the agent may read. The search goes first, so the class check and the limit see only the
	 * pages that fit it.
	 *
	 * @param list<array<string, mixed>> $pages
	 * @return array{0: list<array<string, mixed>>, 1: int, 2: int, 3: int} the pages shown, the pages checked, those withheld among them, and all that fit
	 */
	private function fittingPages(array $policy, array $pages, string $query, int $limit): array {
		$fit = [];
		foreach ($pages as $p) {
			$fit[$p['id']] = NativeList::score($p['title'], $query);
		}
		$pages = array_values(array_filter($pages, static fn (array $p): bool => $fit[$p['id']] > 0));
		$pages = NativeList::part($pages, PHP_INT_MAX, static fn (array $p): array => [-$fit[$p['id']], $p['changed'] === null ? 0 : -(int)strtotime($p['changed']), -$p['id']])['entries'];
		[$readable, $checked] = $this->native->readableNotes($policy, array_column($pages, 'id'), $limit);
		$readableIds = array_flip($readable);
		$shown = array_values(array_filter(array_slice($pages, 0, $checked), static fn (array $p): bool => isset($readableIds[$p['id']])));
		return [$shown, $checked, $checked - count($readable), count($pages)];
	}

	/** What the source stands on: the collection, and the collectives the app lists for the person now. */
	private function authority(array $policy, string $collection, array $members): array {
		return ['policy' => $policy, 'data' => [], 'canWrite' => false, 'audience' => 'unknown',
			'authorityRevision' => StructuredProvider::digest(['collectives', $collection, $policy['actor'], $members, $policy['policyVersion']])];
	}
}
