<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\SharedAi\RelayProblem;
use OCA\FadenstackAgent\SharedAi\RequestBody;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The relay's check of a chat body. Every request the SDK builds, in every dialect (tests/fixtures/shared-ai/requests.json,
 * kept current by tests/unit/shared-ai.test.ts), passes unchanged apart from the model; anything else is refused.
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
			$result = RequestBody::chat($raw, self::MODEL);
			$expected = clone $request->body;
			$expected->model = self::MODEL;
			self::assertEquals($expected, json_decode($result['body'], false, 64, JSON_THROW_ON_ERROR), $request->dialect . ' ' . $request->case);
			self::assertSame($request->stream, $result['stream']);
			$dialects[$request->dialect] = true;
		}
		self::assertCount(12, $dialects);
	}

	public function testTheWatermarkRequestAndAnEmptySchemaPassAsTheSdkWroteThem(): void {
		foreach (self::requests() as $request) {
			$body = RequestBody::chat(json_encode($request->body, JSON_THROW_ON_ERROR), self::MODEL)['body'];
			if ($request->dialect === 'sglang' && $request->case === 'plain') {
				self::assertStringContainsString('"watermark":{"enabled":true}', $body);
			}
			if ($request->dialect === 'vllm' && $request->case === 'unread') {
				self::assertStringContainsString('"watermarking":false', $body);
			}
			if ($request->case === 'schema') {
				// An empty JSON schema stays an object; PHP's arrays would turn it into [].
				self::assertStringContainsString('"schema":{}', $body);
			}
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
			RequestBody::chat($raw, self::MODEL);
			self::fail('The request passed.');
		} catch (RelayProblem $problem) {
			self::assertSame($code, $problem->reason);
			self::assertContains($problem->status, [400, 413]);
		}
	}

	public function testTheBrowsersModelNeverReachesTheService(): void {
		$body = RequestBody::chat('{"model":"gpt-5-expensive","messages":[{"role":"user","content":"Hi"}]}', self::MODEL)['body'];
		self::assertStringNotContainsString('gpt-5-expensive', $body);
		self::assertSame('{"model":"qwen3:4b"}', RequestBody::show(self::MODEL));
	}
}
