<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\Problem;

/**
 * Reading Forms: the forms a person owns and those shared with them, and one form's questions and options. Only the
 * named fields reach the AI (NativeFields): never the answers or their number, the people a form is shared with, user
 * IDs or the form's link. A form is read only when it is in one of the person's two lists. ASVS 5.0 V8.2.2, V15.3.1.
 */
final class FormsRead {
	/** A form in the list, and the head of one form. `expires` is null for a form without an end. */
	private const FORM = ['id' => 'id', 'title' => 'string', 'state' => 'int', 'expires' => '?utc'];
	/** A question: its text, its type, whether it must be answered, and the texts of its options. */
	private const QUESTION = ['question' => 'string@text', 'type' => 'string', 'required' => 'bool@isRequired', 'options' => ['?list', ['text' => 'string']]];
	/** The app's form states (Forms' Constants::FORM_STATE_*). */
	private const STATES = [0 => 'active', 1 => 'closed', 2 => 'archived'];
	public const MORE = 'There are more forms than the 50 shown, which are the ones changed last. Ask for a form by its formId.';

	public function __construct(
		private ContentAuthority $native,
	) {
	}

	/**
	 * Without formId: the person's own forms and those shared with them, the 50 changed last. With formId: that form with
	 * its questions, if it is in one of the two lists; the app is not asked for any other form.
	 *
	 * @return array{0: array<string, mixed>, 1: string} the answer and the form's audience
	 */
	public function read(array $policy, array $args): array {
		$entries = NativeList::entries($this->native->request($policy, 'forms', 'list'));
		$listed = array_flip(array_map(static fn (array $form): int => ContentAuthority::id($form['id']), $entries));
		foreach (NativeList::entries($this->native->request($policy, 'forms', 'list_shared')) as $form) {
			if (!isset($listed[ContentAuthority::id($form['id'])])) {
				$entries[] = $form;
				$listed[ContentAuthority::id($form['id'])] = true;
			}
		}
		if (!isset($args['formId'])) {
			$forms = array_map(static fn (array $form): array => ['form' => self::form($form), 'changed' => is_int($form['lastUpdated'] ?? null) ? $form['lastUpdated'] : 0], $entries);
			$part = NativeList::part($forms, NativeList::LIMIT, static fn (array $form): int => -$form['changed']);
			$part['entries'] = array_column($part['entries'], 'form');
			return [NativeList::answer('forms', $part, 0, self::MORE), 'unknown'];
		}
		$id = ContentAuthority::argumentId($args['formId'], 'formId');
		if (!isset($listed[$id])) {
			throw new Problem('This form is not among your forms. Call the tool without formId to get the list with the IDs.', 403);
		}
		$form = $this->native->request($policy, 'forms', 'metadata', $id);
		if (!is_array($form)) {
			throw NativeFields::unexpected();
		}
		ContentAuthority::assertFormMembership($form, $id);
		$questions = NativeList::entries($form['questions'] ?? null);
		usort($questions, static fn (array $a, array $b): int => (is_int($a['order'] ?? null) ? $a['order'] : 0) <=> (is_int($b['order'] ?? null) ? $b['order'] : 0));
		$questions = array_map(static function (array $question): array {
			$picked = NativeFields::pick($question, self::QUESTION);
			return [...$picked, 'options' => array_column($picked['options'] ?? [], 'text')];
		}, $questions);
		[$shown, $notes] = self::fit(self::form($form), $questions);
		return [['form' => [...self::form($form), 'questions' => $shown], 'complete' => $notes === [], 'note' => $notes ? implode(' ', $notes) : null],
			$this->native->privateForm($form, $policy['actor']) ? 'private' : 'unknown'];
	}

	/**
	 * The questions that fit in one answer (NativeList::BYTES), in order. A first question whose options alone do not fit
	 * gives its first options. The notes say what was left out.
	 *
	 * @return array{0: list<array<string, mixed>>, 1: list<string>}
	 */
	private static function fit(array $head, array $questions): array {
		$size = strlen(json_encode([...$head, 'questions' => []], JSON_THROW_ON_ERROR)) + 200;
		$shown = [];
		$notes = [];
		foreach ($questions as $question) {
			$bytes = strlen(json_encode($question, JSON_THROW_ON_ERROR)) + 1;
			if ($size + $bytes <= NativeList::BYTES) {
				$shown[] = $question;
				$size += $bytes;
				continue;
			}
			if ($shown === []) {
				$options = [];
				$size += strlen(json_encode([...$question, 'options' => []], JSON_THROW_ON_ERROR)) + 1;
				foreach ($question['options'] as $option) {
					$size += strlen(json_encode($option, JSON_THROW_ON_ERROR)) + 1;
					if ($size > NativeList::BYTES) {
						break;
					}
					$options[] = $option;
				}
				$shown[] = [...$question, 'options' => $options];
				$cut = 'Question 1 has ' . count($question['options']) . ' options. The first ' . count($options) . ' are shown.';
			}
			break;
		}
		if (count($shown) < count($questions)) {
			$notes[] = 'This form has ' . count($questions) . ' questions. The first ' . count($shown) . ' are shown, as more do not fit in one answer.';
		}
		if (isset($cut)) {
			$notes[] = $cut;
		}
		return [$shown, $notes];
	}

	/** @return array{id: int, title: string, state: string, expires: ?string} */
	private static function form(array $form): array {
		$picked = NativeFields::pick($form, self::FORM);
		// A state the app adds later is named "unknown"; the form is still listed.
		return [...$picked, 'state' => self::STATES[$picked['state']] ?? 'unknown'];
	}
}
