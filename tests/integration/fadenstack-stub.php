<?php

declare(strict_types=1);

/*
 * A stand-in for the three Fadenstack server routes the live history scripts reach (history-boundaries.php,
 * history-undo-race.php). Disposable test containers only, never a real server. It runs inside the Nextcloud container,
 * so it reads the same /tmp/faden-history-mode the scripts write:
 *
 *   PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:18990 tests/integration/fadenstack-stub.php   (workers: the race runs two
 *   scripts at once)
 *   occ config:app:set fadenstack_agent server_url --value=http://127.0.0.1:18990   (plus agent=history-stub-agent,
 *   development=1, integration_enabled=1, history_enabled=1, ai_mode unset or server)
 *
 * - GET  /v1/agents/<agent>/profile: a published profile. Its device changes when the mode file says new-device.
 * - POST /v1/agents/<agent>/tools/check: "ask" for a destructive history command, with stamps derived from the request,
 *   so the dispatch check sees the stamps of its prepare check.
 * - GET  /v1/agents/<agent>/provenance/policy: a policy that exempts the content (internal_technical), so a write
 *   needs no signed record. Marks on files are not under test here; their own unit tests cover them.
 * - Anything else: 404. A wrong token: 401.
 */
const STUB_TOKEN = 'synthetic-principal-token-aaaa';
const STUB_AGENT = 'history-stub-agent';

$send = static function (int $status, array $body): bool {
	http_response_code($status);
	header('Content-Type: application/json');
	echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
	return true;
};
if (!hash_equals('Bearer ' . STUB_TOKEN, (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''))) {
	return $send(401, ['error' => 'unauthorized']);
}
$mode = is_file('/tmp/faden-history-mode') ? trim((string)file_get_contents('/tmp/faden-history-mode')) : 'normal';
$principal = ['tenant_id' => 'stub-tenant', 'user_id' => 'stub-user', 'agent_id' => STUB_AGENT,
	'device_id' => $mode === 'new-device' ? 'stub-device-b' : 'stub-device-a'];
$base = '/v1/agents/' . STUB_AGENT . '/';
$path = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET' && $path === $base . 'profile') {
	return $send(200, ['object' => 'agent.profile', 'id' => STUB_AGENT, 'slug' => STUB_AGENT, 'version' => 1, 'draft' => false,
		'enabled' => true, 'host_tool_contract' => [], 'tool_modes' => new stdClass(), 'extensions' => new stdClass(),
		'principal' => $principal]);
}
if ($method === 'POST' && $path === $base . 'tools/check') {
	$request = json_decode((string)file_get_contents('php://input'), true, 16, JSON_THROW_ON_ERROR);
	$name = (string)($request['name'] ?? '');
	$arguments = json_encode($request['arguments'] ?? [], JSON_THROW_ON_ERROR);
	return $send(200, ['principal' => $principal, 'decision' => 'ask', 'tool_class' => 'destructive',
		'profile_stamp' => hash('sha256', 'stub-profile:' . $principal['device_id']),
		'arguments_stamp' => hash('sha256', 'stub-arguments:' . $name . ':' . $arguments),
		'decision_stamp' => hash('sha256', 'stub-decision:' . $name . ':ask')]);
}
if ($method === 'GET' && $path === $base . 'provenance/policy') {
	return $send(200, ['on_missing' => 'record', 'exempt_edit_kinds' => [], 'internal_technical' => true,
		'visible_label' => false, 'short_text_tokens' => 200]);
}
return $send(404, ['error' => 'not_found']);
