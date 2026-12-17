<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\SharedAi;

use OCA\FadenstackAgent\Service\Problem;

/**
 * A relay refusal or failure with a stable code. The panel shows its own text for each code, in the person's language;
 * the English message is the fallback. Never carries the key, the content or the AI service's own text.
 */
final class RelayProblem extends Problem {
	public const BUSY = 'shared_ai_busy';
	public const BUSY_SELF = 'shared_ai_busy_self';
	public const KEY_REFUSED = 'shared_ai_key_refused';
	public const KEY_UNREADABLE = 'shared_ai_key_unreadable';
	public const RATE_LIMITED = 'shared_ai_rate_limited';
	public const UNREACHABLE = 'shared_ai_unreachable';
	public const TLS = 'shared_ai_tls';
	public const TIMEOUT = 'shared_ai_timeout';
	public const REDIRECT = 'shared_ai_redirect';
	public const LOCAL_REFUSED = 'shared_ai_local_refused';
	public const PLAIN_HTTP_REFUSED = 'shared_ai_plain_http_refused';
	public const TOO_LARGE = 'shared_ai_too_large';
	public const INVALID_REQUEST = 'shared_ai_invalid_request';
	public const INVALID_ANSWER = 'shared_ai_invalid_answer';
	public const NOT_CONFIGURED = 'shared_ai_not_configured';
	public const ERROR = 'shared_ai_error';

	public function __construct(
		public readonly string $reason,
		int $status,
		string $message,
		public readonly ?int $retryAfter = null,
	) {
		parent::__construct($message, $status);
	}

	/** The OpenAI-shaped error body the SDK reads (`error.message`, `error.code`). */
	public function body(): array {
		return ['error' => ['message' => $this->getMessage(), 'type' => 'fadenstack_relay', 'code' => $this->reason]];
	}

	public static function busy(int $parallel): self {
		return new self(self::BUSY, 429, 'The AI is busy: all ' . $parallel . ' answers at the same time are in use. Try again in a moment.', 5);
	}
}
