<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\SharedAi\RelayProblem;
use OCA\FadenstackAgent\SharedAi\RequestBody;
use OCA\FadenstackAgent\SharedAi\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The relay's check of a chat body. Every request the SDK builds, in every dialect (tests/fixtures/shared-ai/requests.json,
 * kept current by tests/unit/shared-ai.test.ts), passes unchanged apart from the model and the watermark fields, which
 * the relay sets by the kind of server; anything else is refused.
 */
final class SharedAiRequestBodyTest extends TestCase {
	private const MODEL = 'qwen3:4b';

	/** @return list<array{dialect: string, case: string, stream: bool, body: \stdClass}> */
	private static function requests(): array {
		return json_decode((string)file_get_contents(__DIR__ . '/../fixtures/shared-ai/requests.json'), false, 64, JSON_THROW_ON_ERROR);
	}

	public function testEveryDialectsRequestPassesWithTheAdministratorsModel(): void {
		$requests = self::requests();
		self::assertCount(192, $requests);
		$dialects = [];
		foreach ($requests as $request) {
			$raw = json_encode($request->body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
			$result = RequestBody::chat($raw, self::MODEL, $request->dialect);
			$expected = clone $request->body;
			$expected->model = self::MODEL;
			// The watermark fields are the relay's own (see the next test).
			unset($expected->watermark, $expected->watermarking);
			if ($request->dialect === 'sglang') {
				$expected->watermark = (object)['enabled' => true];
			} elseif ($request->dialect === 'vllm') {
				$expected->watermarking = true;
			}
			self::assertEquals($expected, json_decode($result['body'], false, 64, JSON_THROW_ON_ERROR), $request->dialect . ' ' . $request->case);
			self::assertSame($request->stream, $result['stream']);
			$dialects[$request->dialect] = true;
		}
		self::assertCount(12, $dialects);
	}

	/**
	 * Compliance condition 3: the relay asks SGLang and vLLM for their mark on every request, and a browser cannot switch it
	 * off, also not with a hand-made request (the SDK's own `unread` switch-off included: nothing in the panel sends it).
	 */
	public function testTheWatermarkRequestIsTheRelaysByKindAndNoSwitchOffPasses(): void {
		foreach (self::requests() as $request) {
			$body = RequestBody::chat(json_encode($request->body, JSON_THROW_ON_ERROR), self::MODEL, $request->dialect)['body'];
			$sent = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
			$label = $request->dialect . ' ' . $request->case;
			if ($request->dialect === 'sglang') {
				self::assertEquals((object)['enabled' => true], $sent->watermark, $label);
				self::assertObjectNotHasProperty('watermarking', $sent, $label);
			} elseif ($request->dialect === 'vllm') {
				self::assertTrue($sent->watermarking, $label);
				self::assertObjectNotHasProperty('watermark', $sent, $label);
			} else {
				self::assertObjectNotHasProperty('watermark', $sent, $label);
				self::assertObjectNotHasProperty('watermarking', $sent, $label);
			}
			if ($request->case === 'schema') {
				// An empty JSON schema stays an object; PHP's arrays would turn it into [].
				self::assertStringContainsString('"schema":{}', $body);
			}
		}
		$messages = '"messages":[{"role":"user","content":"Hi"}]';
		foreach (Settings::KINDS as $kind) {
			$body = RequestBody::chat('{' . $messages . ',"watermarking":false,"watermark":{"enabled":false}}', self::MODEL, $kind)['body'];
			self::assertStringNotContainsString('false', $body, $kind);
		}
	}

	/**
	 * Compliance, 18 Dec: SGLang without its mark set up refuses the request for it. The relay then sends the same body once
	 * without it (StreamResponse); every request asks first.
	 */
	public function testSglangsBodyWithoutTheMarkIsTheSameBodyAndOnlyTwoRefusalsCount(): void {
		$sglang = 0;
		foreach (self::requests() as $request) {
			$result = RequestBody::chat(json_encode($request->body, JSON_THROW_ON_ERROR), self::MODEL, $request->dialect);
			$label = $request->dialect . ' ' . $request->case;
			if ($request->dialect !== 'sglang') {
				self::assertNull($result['unmarked'], $label);
				continue;
			}
			$sglang++;
			$expected = json_decode($result['body'], false, 64, JSON_THROW_ON_ERROR);
			unset($expected->watermark);
			self::assertEquals($expected, json_decode((string)$result['unmarked'], false, 64, JSON_THROW_ON_ERROR), $label);
			self::assertStringNotContainsString('watermark', (string)$result['unmarked'], $label);
		}
		self::assertGreaterThan(0, $sglang);
		$error = static fn (string $message): string => json_encode(['object' => 'error', 'message' => $message, 'type' => 'BadRequestError', 'param' => null, 'code' => 400]);
		self::assertSame('flag', RequestBody::sglangRefusal(400, $error('request watermarking requires the server to enable --enable-watermark')));
		self::assertSame('key', RequestBody::sglangRefusal(400, $error('request watermark enabled=true requires a server default key or request key')));
		self::assertNull(RequestBody::sglangRefusal(422, $error('request watermarking requires the server to enable --enable-watermark')));
		self::assertNull(RequestBody::sglangRefusal(500, $error('request watermark enabled=true requires a server default key or request key')));
		foreach (['watermark key must be 1 to 16 hex digits', 'request watermarking is not supported', ''] as $other) {
			self::assertNull(RequestBody::sglangRefusal(400, $error($other)), $other);
		}
	}

	public static function refused(): array {
		$messages = '"messages":[{"role":"user","content":"Hi"}]';
		return [
			'not json' => ['{', RelayProblem::INVALID_REQUEST],
			'a list' => ['[]', RelayProblem::INVALID_REQUEST],
			'no messages' => ['{"model":"x"}', RelayProblem::INVALID_REQUEST],
			'empty messages' => ['{"messages":[]}', RelayProblem::INVALID_REQUEST],
			'messages as object' => ['{"messages":{"a":1}}', RelayProblem::INVALID_REQUEST],
			'n' => ['{' . $messages . ',"n":5}', RelayProblem::INVALID_REQUEST],
			'user' => ['{' . $messages . ',"user":"someone"}', RelayProblem::INVALID_REQUEST],
			'gateway session' => ['{' . $messages . ',"session_id":"x"}', RelayProblem::INVALID_REQUEST],
			'logit bias' => ['{' . $messages . ',"logit_bias":{"1":100}}', RelayProblem::INVALID_REQUEST],
			'stream as text' => ['{' . $messages . ',"stream":"yes"}', RelayProblem::INVALID_REQUEST],
			'stream option extra' => ['{' . $messages . ',"stream_options":{"include_usage":true,"x":1}}', RelayProblem::INVALID_REQUEST],
			'template extra' => ['{' . $messages . ',"chat_template_kwargs":{"enable_thinking":false,"tools_in_user_message":true}}', RelayProblem::INVALID_REQUEST],
			'watermark extra' => ['{' . $messages . ',"watermark":{"enabled":true,"key":"x"}}', RelayProblem::INVALID_REQUEST],
			'watermarking as text' => ['{' . $messages . ',"watermarking":"false"}', RelayProblem::INVALID_REQUEST],
			'unknown effort' => ['{' . $messages . ',"reasoning_effort":"ultra"}', RelayProblem::INVALID_REQUEST],
			'temperature as text' => ['{' . $messages . ',"temperature":"0.2"}', RelayProblem::INVALID_REQUEST],
			'max tokens as float' => ['{' . $messages . ',"max_tokens":1.5}', RelayProblem::INVALID_REQUEST],
			'too deep' => ['{' . $messages . ',"tools":' . str_repeat('[', 70) . str_repeat(']', 70) . '}', RelayProblem::INVALID_REQUEST],
			'too many messages' => ['{"messages":[' . implode(',', array_fill(0, 2001, '{"role":"user","content":"x"}')) . ']}', RelayProblem::INVALID_REQUEST],
			'too large' => ['{"messages":[{"role":"user","content":"' . str_repeat('a', RequestBody::MAX_BYTES) . '"}]}', RelayProblem::TOO_LARGE],
		];
	}

	#[DataProvider('refused')]
	public function testAnythingElseIsRefusedWithAStableCode(string $raw, string $code): void {
		try {
			RequestBody::chat($raw, self::MODEL, 'vllm');
			self::fail('The request passed.');
		} catch (RelayProblem $problem) {
			self::assertSame($code, $problem->reason);
			self::assertContains($problem->status, [400, 413]);
		}
	}

	public function testTheBrowsersModelNeverReachesTheService(): void {
		$body = RequestBody::chat('{"model":"gpt-5-expensive","messages":[{"role":"user","content":"Hi"}]}', self::MODEL, 'ollama')['body'];
		self::assertStringNotContainsString('gpt-5-expensive', $body);
		self::assertSame('{"model":"qwen3:4b"}', RequestBody::show(self::MODEL));
	}
}
