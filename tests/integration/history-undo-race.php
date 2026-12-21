<?php

declare(strict_types=1);

/*
 * Two undos at the same time, then two redos at the same time, of one action: exactly one of each pair acts, the other
 * is refused and changes nothing. Both workers go the person's way (prepare, approve, execute in HistoryService) and
 * meet at a barrier between approval and execution, so both hold an approved preview of the same journal version.
 * ASVS 5.0 V15.4 (safe concurrency), V2.3 (business logic runs in order, once).
 *
 * A disposable test container only, as www-data, with the Fadenstack server stub (fadenstack-stub.php) configured and
 * the users faden-workflow-lab and pilot-bob present:
 *   FADEN_DISPOSABLE_TEST=undo-race-20261221 php history-undo-race.php setup
 *   ... php history-undo-race.php worker undo a  &  php history-undo-race.php worker undo b
 *   ... when /tmp/faden-undo-race-<round>.undo.a and .b exist: touch /tmp/faden-undo-race-<round>.undo.go
 *   php history-undo-race.php verify undo         (then the same three steps with redo)
 */
if (getenv('FADEN_DISPOSABLE_TEST') !== 'undo-race-20261221') {
	exit(2);
}
define('OC_CONSOLE', 1);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (\Throwable $error): never {
	fwrite(STDERR, $error::class . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . "\n");
	fwrite(STDERR, json_encode($GLOBALS['checks'] ?? [], JSON_THROW_ON_ERROR) . "\n");
	exit(1);
});

use OCA\FadenstackAgent\History\HistoryService;
use OCA\FadenstackAgent\History\JournalService;
use OCA\FadenstackAgent\Identity\CloudIdentityVerifier;
use OCA\FadenstackAgent\Service\FileService;
use OCA\FadenstackAgent\Service\Problem;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

const RACE_MARKER = '/tmp/faden-undo-race.json';
const RACE_ORIGINAL = "Synthetic original before the race.\n";
const RACE_GENERATED = "Synthetic generated content for the race.\n";

$checks = [];
$assert = static function (string $name, bool $condition) use (&$checks): void {
	$checks[] = ['case' => $name, 'pass' => $condition];
	if (!$condition) {
		throw new RuntimeException('Undo race assertion failed');
	}
};
$token = 'synthetic-principal-token-aaaa';
$mode = $argv[1] ?? '';
$user = Server::get(IUserManager::class)->get('faden-workflow-lab');
Server::get(IUserSession::class)->setUser($user);
$home = Server::get(IRootFolder::class)->getUserFolder($user->getUID());
$broker = Server::get(FileService::class);
$principal = Server::get(CloudIdentityVerifier::class)->verify($token);
$broker->bindCloudPrincipal($principal);
$broker->bindCloudToken($token);
$journal = Server::get(JournalService::class);
$history = Server::get(HistoryService::class);

if ($mode === 'setup') {
	file_put_contents('/tmp/faden-history-mode', 'normal');
	$folder = $home->newFolder('Undo race ' . bin2hex(random_bytes(5)));
	$file = $folder->newFile('race.md', RACE_ORIGINAL);
	$context = $broker->select($file->getId());
	$read = $broker->read($context['id']);
	$proposal = $broker->propose($context['id'], 'update', '', RACE_GENERATED, $read['file']['etag']);
	$broker->approve($proposal['id']);
	$result = $broker->commit($proposal['id']);
	$identity = $broker->pairedHistoryIdentity($principal);
	$assert('the action is applied before the race', $file->getContent() === RACE_GENERATED
		&& $journal->describe($identity, $result['actionId'])['state'] === 'applied');
	$marker = ['round' => bin2hex(random_bytes(4)), 'actionId' => $result['actionId'], 'fileId' => $file->getId(),
		'attempts' => count($journal->attempts($identity, $result['actionId']))];
	file_put_contents(RACE_MARKER, json_encode($marker, JSON_THROW_ON_ERROR));
	echo json_encode(['round' => $marker['round'], 'checks' => $checks], JSON_THROW_ON_ERROR) . "\n";
	exit(0);
}

$marker = json_decode((string)file_get_contents(RACE_MARKER), true, 8, JSON_THROW_ON_ERROR);
$direction = $argv[2] ?? '';
if (!in_array($direction, ['undo', 'redo'], true)) {
	fwrite(STDERR, "usage: setup | worker undo|redo a|b | verify undo|redo\n");
	exit(2);
}
$gate = '/tmp/faden-undo-race-' . $marker['round'] . '.' . $direction;

if ($mode === 'worker') {
	$who = $argv[3] ?? '';
	if (!in_array($who, ['a', 'b'], true)) {
		exit(2);
	}
	$pending = $history->prepare($token, $marker['actionId'], $direction);
	$history->approve($token, $pending['id'], $pending['digest']);
	file_put_contents($gate . '.' . $who, 'ready');
	$deadline = microtime(true) + 30;
	while (!is_file($gate . '.go')) {
		if (microtime(true) > $deadline) {
			fwrite(STDERR, "race release timeout\n");
			exit(3);
		}
		usleep(2000);
	}
	try {
		$result = $history->execute($token, $pending['id'], $pending['digest']);
		echo json_encode(['who' => $who, 'outcome' => 'acted', 'state' => $result['state']], JSON_THROW_ON_ERROR) . "\n";
	} catch (Problem $error) {
		echo json_encode(['who' => $who, 'outcome' => 'refused', 'status' => $error->status, 'message' => $error->getMessage()], JSON_THROW_ON_ERROR) . "\n";
	}
	exit(0);
}

if ($mode === 'verify') {
	// The runner passes both workers' answers as JSON lines in FADEN_RACE_OUTCOMES.
	$outcomes = array_map(static fn (string $line) => json_decode($line, true, 4, JSON_THROW_ON_ERROR),
		array_values(array_filter(explode("\n", (string)getenv('FADEN_RACE_OUTCOMES')))));
	$acted = array_values(array_filter($outcomes, static fn (array $o) => $o['outcome'] === 'acted'));
	$refused = array_values(array_filter($outcomes, static fn (array $o) => $o['outcome'] === 'refused'));
	$assert($direction . ': both workers answered', count($outcomes) === 2);
	$assert($direction . ': exactly one worker acted', count($acted) === 1);
	$assert($direction . ': the other was refused with a conflict, a lock or a used approval',
		count($refused) === 1 && in_array($refused[0]['status'], [409, 410, 423], true));
	$identity = $broker->pairedHistoryIdentity($principal);
	$file = $home->getById($marker['fileId'])[0];
	$wanted = $direction === 'undo' ? RACE_ORIGINAL : RACE_GENERATED;
	$assert($direction . ': the file holds the result of one ' . $direction, $file->getContent() === $wanted);
	$state = $journal->describe($identity, $marker['actionId'])['state'];
	$assert($direction . ': the action is ' . ($direction === 'undo' ? 'undone' : 'applied'), $state === ($direction === 'undo' ? 'undone' : 'applied'));
	$attempts = $journal->attempts($identity, $marker['actionId']);
	$new = array_slice($attempts, $marker['attempts']);
	// A finished undo leaves the receipt "undone", a finished redo "applied" (JournalService::complete).
	$count = static fn (string $outcome) => count(array_filter($new, static fn (array $a) => $a['direction'] === $direction && $a['outcome'] === $outcome));
	$assert($direction . ': the journal holds one claim, so the other worker never claimed', $count('claimed') === 1);
	$assert($direction . ': the journal holds one finished ' . $direction, $count($direction === 'undo' ? 'undone' : 'applied') === 1);
	$marker['attempts'] = count($attempts);
	file_put_contents(RACE_MARKER, json_encode($marker, JSON_THROW_ON_ERROR));
	echo json_encode(['direction' => $direction, 'outcomes' => $outcomes,
		'receipts' => array_map(static fn (array $a) => [$a['direction'], $a['outcome'], $a['version']], $new), 'checks' => $checks],
		JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
	exit(0);
}
exit(2);
