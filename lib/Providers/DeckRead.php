<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\Problem;

/**
 * Reading Deck. The person's boards are the ones Deck lists for them now ("personal"); an administrator can narrow them
 * to listed board IDs. A board gives its lists and up to 50 cards without their text, and a card gives its text. Only
 * named fields leave the server (NativeFields), so a read counts as changed only when one of them changes.
 *
 * ASVS 5.0 V8.2.1: access is checked against Deck's own list on each read. ASVS 5.0 V15.3.1: only the fields the tool needs.
 */
final class DeckRead {
	private const ARGS = ['boardId', 'stackId', 'cardId'];
	private const BOARD = ['id' => 'id', 'title' => 'string'];
	private const STACK = ['id' => 'id', 'title' => 'string'];
	private const CARD = ['id' => 'id', 'title' => 'string', 'stackId' => 'id', 'due' => '?utc@duedate', 'done' => '?utc@done'];

	public function __construct(
		private StructuredAuthority $native,
	) {
	}

	/** @return array{snapshot: array<string, mixed>, resource: array<string, mixed>} */
	public function read(array $args): array {
		if (array_diff(array_keys($args), self::ARGS) !== []) {
			throw new Problem('Use only boardId, stackId and cardId.', 400);
		}
		$selection = [];
		foreach (self::ARGS as $name) {
			if (array_key_exists($name, $args)) {
				$selection[$name] = ContentAuthority::argumentId($args[$name], $name);
			}
		}
		if (!isset($selection['boardId']) && isset($selection['cardId'])) {
			throw new Problem('Ask for a card together with its boardId.', 400);
		}
		if (!isset($selection['boardId']) && isset($selection['stackId'])) {
			throw new Problem('Ask for a list together with its boardId.', 400);
		}
		$policy = $this->native->policy('deck');
		$personal = in_array('personal', $policy['collections'], true);
		$inScope = static fn (array $board): bool => $personal || in_array((string)$board['id'], $policy['collections'], true);
		// The boards Deck lists for the person now, without those in the trash.
		$boards = array_values(array_filter(NativeList::entries($this->native->request($policy, 'deck', 'boards', 0)),
			static fn (array $board): bool => empty($board['deletedAt']) && (($board['permissions'] ?? [])['PERMISSION_READ'] ?? false) === true));
		if (!isset($selection['boardId'])) {
			$shown = array_values(array_filter($boards, $inScope));
			$snapshot = NativeList::answer('boards', NativeList::part(NativeFields::list($shown, self::BOARD)), count($boards) - count($shown),
				'There are more boards than the 50 shown. Ask for a board by its ID.');
			return $this->answer($policy, 'personal', $selection, $snapshot);
		}
		$id = $selection['boardId'];
		$board = array_values(array_filter($boards, static fn (array $board): bool => $board['id'] === $id))[0] ?? null;
		if ($board === null) {
			throw new Problem('This board is not among your boards. Call the tool without boardId to get the list with the IDs.', 404);
		}
		if (!$inScope($board)) {
			throw new Problem('This board is outside the configured scope.', 403);
		}
		$stacks = array_values(array_filter(NativeList::entries($this->native->request($policy, 'deck', 'stacks', $id)),
			static fn (array $stack): bool => empty($stack['deletedAt'])));
		foreach ($stacks as $stack) {
			if (($stack['boardId'] ?? null) !== $id) {
				throw new Problem('Malformed native stack membership.', 503);
			}
		}
		if (isset($selection['stackId'])) {
			$stacks = array_values(array_filter($stacks, static fn (array $stack): bool => $stack['id'] === $selection['stackId']));
			if ($stacks === []) {
				throw new Problem('This list is not on the board. Call the tool with boardId only to get the list with the IDs.', 404);
			}
		}
		$cards = [];
		foreach ($stacks as $stack) {
			foreach (NativeList::entries($stack['cards'] ?? []) as $card) {
				if (($card['stackId'] ?? null) !== $stack['id']) {
					throw new Problem('Malformed native card membership.', 503);
				}
				$cards[] = $card;
			}
		}
		$named = ['board' => NativeFields::pick($board, self::BOARD)];
		if (isset($selection['cardId'])) {
			$listed = array_values(array_filter($cards, static fn (array $card): bool => $card['id'] === $selection['cardId']))[0] ?? null;
			if ($listed === null) {
				throw new Problem('This card is not on the board. Call the tool with boardId only to get the list with the IDs.', 404);
			}
			$card = $this->native->request($policy, 'deck', 'card', $id, $listed['id'], $listed['stackId']);
			$value = self::card($card) + ['text' => NativeFields::pick($card, ['text' => '?string@description'])['text'] ?? ''];
			if ($value['id'] !== $listed['id'] || $value['stackId'] !== $listed['stackId']) {
				throw new Problem('Malformed native card membership.', 503);
			}
			$snapshot = $named + ['card' => $value, 'complete' => true, 'withheld' => 0, 'note' => null];
		} else {
			$snapshot = $named + ['stacks' => NativeFields::list($stacks, self::STACK)]
				+ NativeList::answer('cards', NativeList::part(array_map(self::card(...), $cards)), 0,
					'The board has more cards than the 50 shown. Ask for one list with stackId, or for a card by its ID.');
		}
		return $this->answer($policy, (string)$id, $selection, $snapshot);
	}

	/** A card's named fields: labels by title, assigned people by display name only; a person without one is left out. */
	private static function card(array $card): array {
		$value = NativeFields::pick($card, self::CARD);
		$value['labels'] = array_column(NativeFields::list($card['labels'] ?? [], ['title' => 'string']), 'title');
		$assigned = $card['assignedUsers'] ?? [];
		if (!is_array($assigned) || !array_is_list($assigned)) {
			throw NativeFields::unexpected();
		}
		$value['assigned'] = array_values(array_filter(array_map(static function (mixed $assignment): ?string {
			$name = is_array($assignment) && is_array($assignment['participant'] ?? null) ? ($assignment['participant']['displayname'] ?? null) : null;
			return is_string($name) && trim($name) !== '' ? $name : null;
		}, $assigned), 'is_string'));
		return $value;
	}

	/** The answer with its source: the board (or "personal") and what was asked, so it can be read again the same way. */
	private function answer(array $policy, string $collection, array $selection, array $snapshot): array {
		if ($this->native->policy('deck')['policyVersion'] !== $policy['policyVersion']) {
			throw new Problem('The native policy changed.', 409);
		}
		$filename = json_encode($selection ?: new \stdClass(), JSON_THROW_ON_ERROR);
		return ['snapshot' => $snapshot, 'resource' => ['provider' => 'deck', 'collectionId' => $collection,
			'resourceId' => 'nextcloud:deck:' . rtrim(strtr(base64_encode($collection . "\0" . $filename), '+/', '-_'), '='),
			'revision' => StructuredProvider::digest([$policy['policyVersion'], $snapshot]), 'policyVersion' => $policy['policyVersion'],
			'sourceClass' => $policy['sourceClass'], 'audience' => 'unknown', 'filename' => $filename]];
	}
}
