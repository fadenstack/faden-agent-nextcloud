<?php

declare(strict_types=1);

// A stand-in AI service for SharedAiRelayTest, served by PHP's built-in server on 127.0.0.1. The first path part names the
// case; the rest is the route the relay asked for.
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/s/([a-z0-9-]+)(/.*)$#D', $path, $match) !== 1) {
	http_response_code(404);
	return;
}
[, $case, $route] = $match;
if ($case === 'scripted' && $route !== '/v1/chat/completions' && $route !== '/active') {
	$case = 'probe';
}
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$key = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : '';
$event = static function (array $data): void {
	echo 'data: ' . json_encode($data) . "\n\n";
	flush();
};
$chunk = static fn (string $text): array => ['choices' => [['index' => 0, 'delta' => ['content' => $text]]]];

switch ($case) {
	case 'stream':
		header('Content-Type: text/event-stream');
		header('X-Watermark: true');
		foreach (['Hello', ' from', ' the service'] as $text) {
			$event($chunk($text));
			usleep(100000);
		}
		echo "data: [DONE]\n\n";
		break;
	case 'silent':
		sleep(2);
		header('Content-Type: text/event-stream');
		$event($chunk('after a long think'));
		echo "data: [DONE]\n\n";
		break;
	case 'refused':
		http_response_code(401);
		header('Content-Type: application/json');
		echo json_encode(['error' => ['message' => 'Incorrect API key provided: ' . $key]]);
		break;
	case 'late-refused':
		sleep(2);
		http_response_code(403);
		header('Content-Type: application/json');
		echo json_encode(['error' => ['message' => 'Key ' . $key . ' has no access']]);
		break;
	case 'limited':
		http_response_code(429);
		header('Retry-After: 12');
		echo '{"error":{"message":"slow down"}}';
		break;
	case 'bad-request':
		http_response_code(400);
		header('Content-Type: application/json');
		echo '{"error":{"message":"This model\'s maximum context length is 4096 tokens."}}';
		break;
	case 'leak':
		http_response_code(400);
		header('Content-Type: application/json');
		echo json_encode(['error' => ['message' => 'Bad key ' . substr($key, 0, 8) . '…']]);
		break;
	case 'huge-error':
		http_response_code(500);
		echo str_repeat('x', 40000);
		break;
	case 'redirect':
		http_response_code(302);
		header('Location: http://127.0.0.1:9/elsewhere');
		break;
	case 'html':
		header('Content-Type: text/html');
		echo '<script>parent.alert(document.cookie)</script>';
		break;
	case 'echo':
		header('Content-Type: application/json');
		echo json_encode(['key' => $key !== '' ? 'present' : 'absent', 'agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
			'body' => json_decode((string)file_get_contents('php://input')), 'route' => $route, 'method' => $_SERVER['REQUEST_METHOD']]);
		break;
	case 'sglang-marked':
	case 'sglang-flag':
	case 'sglang-key':
	case 'sglang-again':
	case 'sglang-other':
	case 'sglang-slow':
		// SGLang 0.5.23 and the request for its mark: set up (marked), without --enable-watermark (flag), with it but no key
		// (key), a second refusal after the relay left the request out (again), another watermark error (other), and a
		// second request whose first byte comes after a long prefill (slow).
		$body = json_decode((string)file_get_contents('php://input'), true);
		// vLLM's field counts too, so a test can show that only SGLang gets a request without it.
		$asked = ($body['watermark']['enabled'] ?? null) === true || ($body['watermarking'] ?? null) === true;
		$error = static function (string $message): void {
			http_response_code(400);
			header('Content-Type: application/json');
			echo json_encode(['object' => 'error', 'message' => $message, 'type' => 'BadRequestError', 'param' => null, 'code' => 400]);
		};
		if ($asked && $case !== 'sglang-marked') {
			$error(match ($case) {
				'sglang-key' => 'request watermark enabled=true requires a server default key or request key',
				'sglang-other' => 'watermark key must be 1 to 16 hex digits',
				default => 'request watermarking requires the server to enable --enable-watermark',
			});
			break;
		}
		if ($case === 'sglang-again') {
			$error('the second request was refused too');
			break;
		}
		if ($case === 'sglang-slow') {
			sleep(1);
		}
		header('Content-Type: text/event-stream');
		// A service that claims a mark on any answer: the relay must not pass that claim on an answer sent without the request.
		header('X-Watermark: true');
		$event($chunk($asked ? 'asked for the mark' : 'sent without the request'));
		echo "data: [DONE]\n\n";
		break;
	case 'long-list':
	case 'too-long-list':
		// A public provider's list: many models, each with a long description and pricing. About 1.9 MiB, or about 4.4 MiB.
		header('Content-Type: application/json');
		$entry = static fn (int $i): array => ['id' => 'vendor/model-' . $i, 'object' => 'model', 'created' => 1, 'context_length' => 131072,
			'description' => str_repeat('A model with a long description. ', 90), 'pricing' => ['prompt' => '0.000001', 'completion' => '0.000002'],
			'architecture' => ['input_modalities' => ['text'], 'tokenizer' => 'Other'], 'supported_parameters' => ['tools', 'temperature']];
		echo json_encode(['object' => 'list', 'data' => array_map($entry, range(1, $case === 'long-list' ? 600 : 1400))]);
		break;
	case 'probe':
		header('Content-Type: application/json');
		echo json_encode(match ($route) {
			'/v1/models' => ['object' => 'list', 'data' => [
				['id' => 'qwen3:4b', 'object' => 'model', 'owned_by' => 'library', 'created' => 1, 'max_model_len' => 32768, 'root' => '/models/secret-path', 'permission' => [['key' => $key]]],
				['id' => 'other-model', 'object' => 'model', 'architecture' => ['input_modalities' => ['text', 'image']]],
			], 'echo' => $key],
			'/version' => ['version' => '0.11.0', 'build' => $key],
			'/api/show' => ['model_info' => ['qwen3.context_length' => 40960, 'qwen3.embedding_length' => 2560, 'general.license' => $key],
				'parameters' => "num_ctx                        8192\nstop \"<|im_end|>\"\ntemperature 0.6", 'license' => 'long text', 'modelfile' => 'FROM ' . $key,
				'request' => json_decode((string)file_get_contents('php://input'))],
			'/api/ps' => ['models' => [['name' => 'qwen3:4b', 'model' => 'qwen3:4b', 'context_length' => 8192, 'size_vram' => 5, 'digest' => $key],
				['name' => 'secret-other:1b', 'model' => 'secret-other:1b', 'context_length' => 2048]]],
			default => ['route' => $route],
		});
		break;
	case 'scripted':
		// For tests/integration/shared-ai.mjs: the last message says what to do ("fast", "drip 30", "quiet 75"), so one
		// saved address serves every step. Streams that run are listed under the temp folder until they end.
		$active = sys_get_temp_dir() . '/shared-ai-upstream';
		if ($route === '/active') {
			header('Content-Type: application/json');
			echo json_encode(['active' => count(glob($active . '/*') ?: [])]);
			break;
		}
		$messages = json_decode((string)file_get_contents('php://input'), true)['messages'] ?? [];
		// The panel's message may carry content parts and context beside the person's words: find the command in it.
		$last = json_encode(end($messages) ?: [], JSON_UNESCAPED_SLASHES) ?: '';
		[$command, $seconds] = preg_match('/\b(fast|drip|quiet) (\d+(?:\.\d+)?)\b/', $last, $found) === 1 ? [$found[1], $found[2]] : ['fast', '0'];
		ignore_user_abort(true);
		@mkdir($active);
		$mine = $active . '/' . getmypid() . '-' . bin2hex(random_bytes(4));
		touch($mine);
		register_shutdown_function(static fn () => @unlink($mine));
		header('Content-Type: text/event-stream');
		$end = microtime(true) + (float)$seconds;
		if ($command === 'drip') {
			while (microtime(true) < $end && connection_status() === CONNECTION_NORMAL) {
				$event($chunk('.'));
				usleep(200000);
			}
		} elseif ($command === 'quiet') {
			while (microtime(true) < $end) {
				usleep(250000);
			}
		}
		$event($chunk('done'));
		echo "data: [DONE]\n\n";
		break;
	case 'fault-drop':
		// SharedAiRelayFaultsTest: the service closes the connection in the middle of a streamed answer (it promises more bytes
		// than it sends), and puts an internal detail in a header that must not reach the browser.
		header('Content-Type: text/event-stream');
		header('X-Watermark: true');
		header('X-Upstream-Detail: internal-gpu-node-7');
		header('Content-Length: 100000');
		$event($chunk('Hello'));
		break;
	case 'fault-drop-mid-event':
		// The same, but the connection goes in the middle of an event line.
		header('Content-Type: text/event-stream');
		header('Content-Length: 100000');
		echo 'data: {"choices":[{"index":0,"delta":{"content":"Hel';
		flush();
		break;
	case 'fault-no-done':
		// A streamed answer that ends cleanly, but without [DONE].
		header('Content-Type: text/event-stream');
		$event($chunk('Hello'));
		$event($chunk(' half'));
		break;
	case 'fault-big':
		// More than the relay's 32 MiB cap (about 50 MiB), generated on the fly. The count of pieces sent is left in a file,
		// so the test can see the service stopped when the relay closed the connection.
		header('Content-Type: text/event-stream');
		ignore_user_abort(true);
		$sent = 0;
		$piece = 'data: ' . json_encode($chunk(str_repeat('a', 65000))) . "\n\n";
		register_shutdown_function(static function () use (&$sent): void {
			file_put_contents(sys_get_temp_dir() . '/shared-ai-faults-big.txt', (string)$sent);
		});
		while ($sent < 768 && connection_aborted() === 0) {
			echo $piece;
			flush();
			$sent++;
		}
		echo "data: [DONE]\n\n";
		break;
	case 'fault-list-not-json':
	case 'fault-list-scalar':
	case 'fault-list-wrong-shape':
	case 'fault-list-bad-entries':
		// A broken model list: not JSON (and the key in it), a bare string, a list instead of an object, or an object whose
		// entries have the wrong shape.
		header('Content-Type: application/json');
		echo match ($case) {
			'fault-list-not-json' => '<html>internal error, key ' . $key,
			'fault-list-scalar' => '"models"',
			'fault-list-wrong-shape' => '[{"id":"a"},{"id":"b"}]',
			default => '{"object":"list","data":[1,"x",null,{"id":5},{"id":["a"]},{"nope":1},{"id":"qwen3:4b"}]}',
		};
		break;
	default:
		http_response_code(404);
}
