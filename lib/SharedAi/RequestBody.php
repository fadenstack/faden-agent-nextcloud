<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\SharedAi;

/**
 * The only part of a chat request a browser sets: the JSON body. It passes when every top-level field is one SDK 0.3.2
 * sends in one of its dialects (chatClient.js requestBody, endpointWire.js endpointRequest); `model` is always replaced by
 * the administrator's (ASVS 5.0 V2.2.1, V4.1.1). `n`, `user` and anything else are refused.
 */
final class RequestBody {
	public const MAX_BYTES = 8388608;
	private const MAX_MESSAGES = 2000;
	/** Every top-level field the SDK's request builders write, in any dialect. */
	public const FIELDS = ['model', 'messages', 'stream', 'stream_options', 'temperature', 'top_p', 'max_tokens', 'max_completion_tokens',
		'seed', 'stop', 'reasoning_effort', 'response_format', 'tools', 'tool_choice', 'chat_template_kwargs', 'watermark', 'watermarking',
		'top_k', 'min_p', 'repetition_penalty', 'parallel_tool_calls'];
	private const EFFORTS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh'];
	/**
	 * SGLang's two refusals of a request for its mark, word for word (SGLang 0.5.23), by the step its operator left out: the
	 * flag `--enable-watermark`, or a key in `--watermark-config`. SGLang cannot mark without either.
	 */
	public const SGLANG_REFUSALS = [
		'flag' => 'request watermarking requires the server to enable --enable-watermark',
		'key' => 'request watermark enabled=true requires a server default key or request key',
	];

	/**
	 * The watermark fields are the relay's own, by the administrator's kind of server: SGLang is asked for its mark
	 * (`watermark: {"enabled": true}`), vLLM gets `watermarking: true`, which keeps the mark its operator turned on
	 * (`--watermark-config`). A browser's switch-off never reaches the service, for no kind: nothing in the panel marks a
	 * call unread (SDK 0.3.2), and the people read every answer (EU AI Act Art. 50(2); ASVS 5.0 V2.2.1, V2.2.2).
	 *
	 * For SGLang, `unmarked` is the same body without the request: the relay sends it once, only after one of SGLang's
	 * refusals (`SGLANG_REFUSALS`), and that answer says it carries no mark (StreamResponse). Every request asks again, so
	 * the mark comes back as soon as SGLang's operator turns it on.
	 *
	 * @return array{body: string, stream: bool, unmarked: ?string} the body to send, with the saved model
	 * @throws RelayProblem
	 */
	public static function chat(string $raw, string $model, string $kind): array {
		$body = self::decode($raw);
		foreach (array_keys(get_object_vars($body)) as $field) {
			if (!in_array($field, self::FIELDS, true)) {
				throw self::invalid(preg_match('/^[a-z_]{1,40}$/D', (string)$field) === 1
					? 'The relay does not pass the field "' . $field . '".' : 'The relay does not pass a field of this request.');
			}
		}
		if (!isset($body->messages) || !is_array($body->messages) || !array_is_list($body->messages) || $body->messages === []
			|| count($body->messages) > self::MAX_MESSAGES) {
			throw self::invalid('The request needs a list of messages.');
		}
		$stream = $body->stream ?? false;
		if (!is_bool($stream)) {
			throw self::invalid('"stream" must be true or false.');
		}
		self::shape($body, 'stream_options', ['include_usage' => 'bool']);
		self::shape($body, 'chat_template_kwargs', ['enable_thinking' => 'bool']);
		self::shape($body, 'watermark', ['enabled' => 'bool']);
		if (isset($body->watermarking) && !is_bool($body->watermarking)) {
			throw self::invalid('"watermarking" must be true or false.');
		}
		if (isset($body->reasoning_effort) && !in_array($body->reasoning_effort, self::EFFORTS, true)) {
			throw self::invalid('"reasoning_effort" has an unknown value.');
		}
		foreach (['tools', 'stop'] as $list) {
			if (isset($body->{$list}) && !is_array($body->{$list})) {
				throw self::invalid('"' . $list . '" must be a list.');
			}
		}
		foreach (['temperature', 'top_p', 'min_p', 'repetition_penalty'] as $number) {
			if (isset($body->{$number}) && !is_int($body->{$number}) && !is_float($body->{$number})) {
				throw self::invalid('"' . $number . '" must be a number.');
			}
		}
		foreach (['max_tokens', 'max_completion_tokens', 'seed', 'top_k'] as $integer) {
			if (isset($body->{$integer}) && !is_int($body->{$integer})) {
				throw self::invalid('"' . $integer . '" must be a whole number.');
			}
		}
		$body->model = $model;
		unset($body->watermark, $body->watermarking);
		$unmarked = null;
		if ($kind === 'sglang') {
			$unmarked = self::encode($body);
			$body->watermark = (object)['enabled' => true];
		} elseif ($kind === 'vllm') {
			$body->watermarking = true;
		}
		return ['body' => self::encode($body), 'stream' => $stream, 'unmarked' => $unmarked];
	}

	/**
	 * The step SGLang's operator left out (`flag` or `key`) when an error answer is one of SGLang's refusals of the
	 * request for its mark; null for every other answer, which passes to the browser as it is.
	 */
	public static function sglangRefusal(int $status, string $error): ?string {
		if ($status !== 400) {
			return null;
		}
		foreach (self::SGLANG_REFUSALS as $missing => $text) {
			if (str_contains($error, $text)) {
				return $missing;
			}
		}
		return null;
	}

	/** Ollama's api/show takes the model only: the browser's body is ignored. */
	public static function show(string $model): string {
		return self::encode((object)['model' => $model]);
	}

	private static function decode(string $raw): \stdClass {
		if (strlen($raw) > self::MAX_BYTES) {
			throw new RelayProblem(RelayProblem::TOO_LARGE, 413, 'The request is larger than 8 MiB.');
		}
		try {
			// Objects stay objects, so an empty JSON schema `{}` is sent as `{}` and not as `[]`.
			$body = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw self::invalid('The request is not valid JSON.');
		}
		if (!$body instanceof \stdClass) {
			throw self::invalid('The request must be a JSON object.');
		}
		return $body;
	}

	private static function encode(\stdClass $body): string {
		return json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
	}

	/** An optional object field with exactly the named members, each of its type. */
	private static function shape(\stdClass $body, string $field, array $members): void {
		if (!isset($body->{$field})) {
			return;
		}
		$value = $body->{$field};
		if (!$value instanceof \stdClass || array_diff(array_keys(get_object_vars($value)), array_keys($members)) !== []) {
			throw self::invalid('"' . $field . '" has fields the relay does not pass.');
		}
		foreach ($members as $name => $type) {
			if (isset($value->{$name}) && $type === 'bool' && !is_bool($value->{$name})) {
				throw self::invalid('"' . $field . '.' . $name . '" must be true or false.');
			}
		}
	}

	private static function invalid(string $message): RelayProblem {
		return new RelayProblem(RelayProblem::INVALID_REQUEST, 400, $message);
	}
}
