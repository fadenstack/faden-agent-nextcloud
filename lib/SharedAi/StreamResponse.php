<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\SharedAi;

use OCA\FadenstackAgent\AppInfo\Application;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;
use Psr\Log\LoggerInterface;

/**
 * Passes one chat answer from the AI service to the browser as it comes, in an own curl_multi loop: Nextcloud's HTTP
 * client collects the whole answer first. Measured on Nextcloud 31 and 35 (brief, facts 1 to 7):
 *
 * - ignore_user_abort first, or PHP ends inside curl and the request to the AI goes on;
 * - callbacks never throw: they set a flag and return 0;
 * - a closed browser shows only after a write, so a comment line (`: wait`) goes out every BEAT seconds of silence. It
 *   also keeps nginx from ending a silent request after 60 s. The SDK ignores comment lines. The second write after the
 *   browser closed is the one that fails: with 1 s, a stopped silent answer ended within 1.8 s on Apache and 3.4 s behind
 *   nginx (2 s took up to 3.7 s and, behind one more proxy, 7.9 s; measured 18 Dec 2026);
 * - the status goes as a header line, which PHP-FPM needs; `X-Accel-Buffering: no` stops nginx from buffering.
 *
 * The answer's type is the relay's own (text/event-stream or application/json), never the service's, so a service cannot
 * serve a page on Nextcloud's origin. Errors 401, 403 and 429 and redirects get the relay's own text. After the relay has
 * sent anything, a later error comes as one SSE event `data: {"error": …}`.
 *
 * SGLang without its mark set up refuses the request for it (RequestBody::SGLANG_REFUSALS). The relay then sends the same
 * request once more without it (`unmarked`), and that answer says so: `X-Watermark: none`, which the SDK records as a mark
 * not applied, and `X-Fadenstack-Watermark-Missing` with the step left out (`flag` or `key`) for the settings page. Both
 * are set as soon as the refusal is in, before the second request: a long prefill sends wait lines, and the first of them
 * sends the headers. A refusal comes at once, before the first wait line; should a wait line have gone out already, the
 * headers cannot follow, and the answer claims no mark either.
 */
final class StreamResponse extends Response implements ICallbackResponse {
	public const BEAT = 1.0;
	public const MAX_BYTES = 33554432;
	public const TIMEOUT = 600;
	public const MISSING_HEADER = 'X-Fadenstack-Watermark-Missing';
	private int $status = 0;
	/** `flag` or `key` while the answer is the one sent without the request for SGLang's mark. */
	private ?string $missing = null;
	private string $type = '';
	private ?string $watermark = null;
	private ?int $retryAfter = null;
	private bool $committed = false;
	private bool $passing = false;
	private bool $stop = false;
	private bool $errorTooLarge = false;
	private string $error = '';
	private int $bytes = 0;
	private ?RelayProblem $late = null;
	private float $last = 0.0;

	public function __construct(
		private array $curl,
		private bool $sse,
		private Leases $leases,
		private ?Lease $lease,
		#[\SensitiveParameter]
		private ?string $key,
		private LoggerInterface $logger,
		private float $beat = self::BEAT,
		private ?string $unmarked = null,
	) {
		parent::__construct();
		$this->addHeader('Content-Type', $sse ? 'text/event-stream' : 'application/json');
		$this->addHeader('Cache-Control', 'no-store');
		$this->addHeader('X-Accel-Buffering', 'no');
	}

	public function callback(IOutput $output): void {
		while (ob_get_level() > 0) {
			ob_end_clean();
		}
		ignore_user_abort(true);
		@set_time_limit(0);
		$this->last = microtime(true);
		try {
			$this->loop($output);
		} catch (\Throwable $error) {
			// The class only: a message could name the address.
			$this->logger->warning('Shared AI relay failure ({class}).', ['app' => Application::APP_ID, 'class' => get_class($error)]);
			$this->late ??= new RelayProblem(RelayProblem::UNREACHABLE, 502, 'The AI service could not be reached.');
		} finally {
			if ($this->lease !== null) {
				try {
					$this->leases->release($this->lease);
				} catch (\Throwable) {
					// The lease runs out by itself (Leases::LEASE_SECONDS).
				}
			}
		}
		if ($this->late !== null && connection_aborted() === 0) {
			$this->fail($output, $this->late);
		}
	}

	private function loop(IOutput $output): void {
		$errno = $this->transfer($output, $this->curl);
		if ($errno === null) {
			return;
		}
		$missing = $this->unmarked !== null && $errno === CURLE_OK && !$this->passing && !$this->errorTooLarge
			? RequestBody::sglangRefusal($this->status, $this->error) : null;
		if ($missing !== null) {
			// Once, and only for this answer: the next request asks for the mark again.
			$this->missing = $missing;
			$this->status = 0;
			$this->error = '';
			if (!$this->committed) {
				// Whatever the service says, this answer carries no mark (head() passes no claim of its own).
				$output->setHeader('X-Watermark: none');
				$output->setHeader(self::MISSING_HEADER . ': ' . $missing);
			}
			$errno = $this->transfer($output, [CURLOPT_POSTFIELDS => $this->unmarked] + $this->curl);
			if ($errno === null) {
				return;
			}
		}
		if ($this->status >= 300 && !$this->passing) {
			$this->complete($output);
		} elseif ($errno !== CURLE_OK && $this->late === null) {
			$this->late = Upstream::transport($errno);
		} elseif ($this->status === 0 && $this->late === null) {
			$this->late = new RelayProblem(RelayProblem::INVALID_ANSWER, 502, 'The AI service gave no answer.');
		}
	}

	/** One request to the service, passed on as it comes; its curl result, or null when the relay stopped it. */
	private function transfer(IOutput $output, array $curl): ?int {
		$handle = curl_init();
		curl_setopt_array($handle, $curl + [
			CURLOPT_TIMEOUT => self::TIMEOUT,
			CURLOPT_HEADERFUNCTION => fn ($curl, string $line): int => $this->header($output, $line),
			CURLOPT_WRITEFUNCTION => fn ($curl, string $data): int => $this->body($output, $data),
		]);
		$multi = curl_multi_init();
		curl_multi_add_handle($multi, $handle);
		try {
			do {
				$code = curl_multi_exec($multi, $running);
				if ($this->stop || !$this->wait($output)) {
					return null;
				}
				$this->renew();
				if ($running) {
					curl_multi_select($multi, 0.25);
				}
			} while ($running && $code === CURLM_OK);
			return self::result(curl_multi_info_read($multi));
		} finally {
			curl_multi_remove_handle($multi, $handle);
			curl_multi_close($multi);
		}
	}

	/**
	 * The curl result of the one transfer. Without one, as when curl_multi stopped before the transfer ended, the answer
	 * counts as broken (CURLE_RECV_ERROR), never as a good end: the browser gets the relay's error event (ASVS 5.0 V16.5.3).
	 */
	public static function result(array|false $info): int {
		$result = is_array($info) ? ($info['result'] ?? null) : null;
		return is_int($result) ? $result : CURLE_RECV_ERROR;
	}

	private function header(IOutput $output, string $line): int {
		if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
			$this->status = (int)$match[1];
			$this->type = '';
			$this->watermark = null;
			$this->retryAfter = null;
			return strlen($line);
		}
		$header = Upstream::header($line);
		if ($header !== null) {
			[$name, $value] = $header;
			if ($name === 'content-type') {
				$this->type = strtolower($value);
			} elseif ($name === 'retry-after') {
				$this->retryAfter = Upstream::retryAfter($value);
			} elseif ($name === 'x-watermark' && preg_match('/^[A-Za-z_]{1,20}$/D', $value) === 1) {
				// The SDK reads the service's watermark confirmation from this header (endpointWire.js).
				$this->watermark = $value;
			}
			return strlen($line);
		}
		if (trim($line) === '' && $this->status >= 200) {
			$this->head($output);
		} elseif (trim($line) === '' && $this->status >= 100) {
			$this->status = 0; // 100 Continue: the real status follows
		}
		return strlen($line);
	}

	/** The service's status and headers are in: pass a 2xx answer, refuse what must not pass, buffer other errors. */
	private function head(IOutput $output): void {
		$problem = Upstream::problemFor($this->status, $this->retryAfter);
		if ($problem !== null) {
			$this->late = $problem;
			$this->stop = true;
			return;
		}
		if ($this->status >= 300) {
			return;
		}
		$this->passing = true;
		if (!$this->committed) {
			$json = str_starts_with($this->type, 'application/json') || !$this->sse;
			$output->setHeader('Content-Type: ' . ($json ? 'application/json' : 'text/event-stream'));
			if ($this->missing === null && $this->watermark !== null) {
				$output->setHeader('X-Watermark: ' . $this->watermark);
			}
			if ($this->status !== 200) {
				$this->statusLine($output, $this->status);
			}
		}
	}

	private function body(IOutput $output, string $data): int {
		if ($this->stop) {
			return 0;
		}
		if (!$this->passing) {
			if (strlen($this->error) + strlen($data) > Upstream::MAX_ERROR_BYTES) {
				$this->errorTooLarge = true;
				return 0;
			}
			$this->error .= $data;
			return strlen($data);
		}
		$this->bytes += strlen($data);
		if ($this->bytes > self::MAX_BYTES) {
			$this->late = new RelayProblem(RelayProblem::TOO_LARGE, 502, 'The AI service\'s answer is too large.');
			$this->stop = true;
			return 0;
		}
		if (!$this->write($output, $data)) {
			$this->stop = true;
			return 0;
		}
		return strlen($data);
	}

	/** A comment line after BEAT seconds of silence; false when the browser is gone. */
	private function wait(IOutput $output): bool {
		if (!$this->sse || microtime(true) - $this->last < $this->beat || ($this->status !== 0 && !$this->passing)) {
			return true;
		}
		if (!$this->write($output, ": wait\n\n")) {
			$this->stop = true;
			return false;
		}
		return true;
	}

	private function write(IOutput $output, string $data): bool {
		$output->setOutput($data);
		flush();
		$this->committed = true;
		$this->last = microtime(true);
		return connection_aborted() === 0;
	}

	private function renew(): void {
		if ($this->lease === null) {
			return;
		}
		try {
			$this->leases->renew($this->lease);
		} catch (\Throwable) {
			// A slow database must not end a running answer; the lease then runs out by itself.
		}
	}

	/** Another error of the service, after its whole body: its JSON when safe, else the relay's own. */
	private function complete(IOutput $output): void {
		if ($this->committed) {
			$this->late = new RelayProblem(RelayProblem::ERROR, $this->status, 'The AI service answered with an error (HTTP ' . $this->status . ').');
			return;
		}
		$this->statusLine($output, $this->status);
		$output->setHeader('Content-Type: application/json');
		$output->setOutput(Upstream::errorBody($this->status, $this->errorTooLarge ? '' : $this->error, $this->key));
		$this->committed = true;
	}

	private function fail(IOutput $output, RelayProblem $problem): void {
		$body = json_encode($problem->body(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if ($this->committed) {
			if ($this->sse) {
				// The answer may stop inside an event: a blank line first ends it, so the client skips that broken event and
				// reads this one. A blank line between whole events is ignored.
				$output->setOutput("\n\ndata: " . $body . "\n\n");
				flush();
			}
			return;
		}
		$this->statusLine($output, $problem->status);
		$output->setHeader('Content-Type: application/json');
		if ($problem->retryAfter !== null) {
			$output->setHeader('Retry-After: ' . $problem->retryAfter);
		}
		$output->setOutput((string)$body);
		$this->committed = true;
	}

	/**
	 * The status as a status line header, which sets it with mod_php and PHP-FPM alike. Nextcloud has already sent its own
	 * status line (AppFramework App::main), after which http_response_code() has no effect: PHP-FPM answers 200 (brief, fact
	 * 7), and PHP 8.5 logs a warning.
	 */
	private function statusLine(IOutput $output, int $status): void {
		$output->setHeader('HTTP/1.1 ' . $status . ' ' . ($status < 400 ? 'OK' : 'AI service error'));
	}
}
