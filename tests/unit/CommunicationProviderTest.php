<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

require_once __DIR__ . '/Catalogue.php';
require_once __DIR__ . '/SignedRecords.php';
require_once __DIR__ . '/DbalStubs.php';

use OCA\FadenstackAgent\History\AccessResolverRegistry;
use OCA\FadenstackAgent\History\JournalCipher;
use OCA\FadenstackAgent\History\JournalService;
use OCA\FadenstackAgent\History\SqlJournalStore;
use OCA\FadenstackAgent\Providers\AiDisclosure;
use OCA\FadenstackAgent\Providers\CommunicationAuthority;
use OCA\FadenstackAgent\Providers\CommunicationMarks;
use OCA\FadenstackAgent\Providers\CommunicationProvider;
use OCA\FadenstackAgent\Providers\EngineProvenance;
use OCA\FadenstackAgent\Providers\MailHtml;
use OCA\FadenstackAgent\Providers\MessageMark;
use OCA\FadenstackAgent\Providers\NativeApiBridge;
use OCA\FadenstackAgent\Providers\OrganisationDomains;
use OCA\FadenstackAgent\Providers\ProviderPolicy;
use OCA\FadenstackAgent\Providers\StructuredProvider;
use OCA\FadenstackAgent\Providers\StructuredTickets;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCA\FadenstackAgent\Service\SendForMe;
use OCP\App\IAppManager;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\ISession;
use OCP\Lock\ILockingProvider;
use OCP\Security\ICrypto;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// As in DataErasureTest: OCP's unused quote() default references DBAL constants the stubs do not ship.
interface CommunicationConnection extends IDBConnection {
	public function quote($input, $type = null);
}

/** The planned native payload and the approval card's fields, before any ticket, journal or native write. */
final class CommunicationProviderTest extends TestCase {
	use Catalogue;
	use SignedRecords;

	private const ID = '0f8fad5b-d9cb-469f-a165-70867728950e';
	private array $signed = [];
	/** The person's preferences (`send_for_me`): "Send for me" on unless a test turns it off. */
	private array $preferences = [];
	/** The native requests the provider made: method and path. */
	private array $requests = [];
	private array $sessionState = [];
	/** An HTTP status a native path answers with in place of 200. */
	private array $statuses = [];

	/**
	 * `$send`: the administrator's "Allow sending" for this app; `$sendForMe`: the person's own setting. `$scopePolicy`:
	 * 'wide' (a configured policy with unknown and shared movements), 'none' (no scope policy: the product default) or
	 * 'private' (a configured policy with only private movements). `$sourceClass`: the app's kind of data.
	 */
	private function provider(string $provider, array $responses, string $language = 'en', bool $send = true, bool $sendForMe = true, string $scopePolicy = 'wide', string $sourceClass = 'standard', array $otherSections = []): CommunicationProvider {
		$tools = ['nc_mail_read', 'nc_mail_save_draft', 'nc_mail_send_draft', 'nc_talk_read', 'nc_talk_send_message'];
		$scope = ['revision' => 'communications', 'sources' => [['kind' => 'user-files']], 'destinations' => [], 'tools' => $tools, 'sourceClasses' => ['standard'],
			'downstreamPolicy' => 'unverified', 'destinationAudiences' => ['unknown', 'shared'], 'movements' => [['source' => 'standard', 'destination' => 'unknown'], ['source' => 'standard', 'destination' => 'shared']],
			'classificationDefault' => 'standard'];
		if ($scopePolicy === 'private') {
			$scope = [...$scope, 'destinationAudiences' => ['private'], 'movements' => [['source' => 'standard', 'destination' => 'private']]];
		}
		$section = ['enabled' => true, 'writesEnabled' => true, 'collections' => [$provider === 'mail' ? '1' : 'abcd1234'], 'sourceClass' => $sourceClass, 'sendEnabled' => $send];
		$settings = ['integration_enabled' => '1', 'development' => '1', 'provider_reads_enabled' => '1', 'provider_writes_enabled' => '1', 'server_url' => 'https://cloud.test', 'agent' => 'test',
			'provider_policy' => json_encode(['version' => 1, $provider => $section, ...$otherSections]), 'organisation_domains' => '["partner.test"]',
			...($scopePolicy === 'none' ? [] : ['scope_policy' => json_encode($scope)])];
		$this->preferences = $sendForMe ? [SendForMe::KEY => json_encode(['on' => true, 'at' => '2026-12-01T09:00:00Z', 'text' => SendForMe::TEXT])] : [];
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default = '') => $settings[$key] ?? $default);
		$config->method('getUserValue')->willReturnCallback(fn ($uid, $app, $key, $default = '') => $uid === 'alice' && $app === 'fadenstack_agent' ? $this->preferences[$key] ?? $default : $default);
		$config->method('getSystemValueString')->willReturnCallback(static fn ($key, $default = '') => $key === 'overwrite.cli.url' ? 'https://cloud.test' : $default);
		$config->method('getSystemValueBool')->willReturnCallback(static fn ($key, $default = false) => $default);
		$users = $this->person('Alice Example');
		$session = $this->createMock(ISession::class);
		$session->method('getId')->willReturn('native-session');
		$session->method('get')->willReturnCallback(fn ($key) => $this->sessionState[$key] ?? null);
		$session->method('set')->willReturnCallback(function ($key, $value): void {
			$this->sessionState[$key] = $value;
		});
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn ($name) => $name === 'Cookie' ? 'session=synthetic' : 'csrf');
		$clients = $this->createMock(IClientService::class);
		$client = $this->createMock(IClient::class);
		$clients->method('newClient')->willReturn($client);
		$client->method('request')->willReturnCallback(function ($method, $url) use ($responses): IResponse {
			// An app's route comes through index.php (NativeApiBridge::entry).
			$path = preg_replace('~^/index\.php(?=/apps/)~', '', substr($url, strlen('https://cloud.test')));
			$this->requests[] = [$method, $path];
			self::assertArrayHasKey($path, $responses, 'No unexpected native read or write is permitted.');
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn($this->statuses[$path] ?? 200);
			$response->method('getBody')->willReturn(json_encode($responses[$path]));
			$response->method('getHeader')->willReturnCallback(static fn ($name) => $name === 'Content-Type' ? 'application/json' : '');
			return $response;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$apps->method('getAppVersion')->willReturnCallback(static fn ($app) => $app === 'mail' ? '5.13.1' : '25.0.7');
		$configuration = new Configuration($config);
		$policy = new ProviderPolicy($config, $configuration, new ScopePolicy($config, $this->createMock(IRootFolder::class), $users, $this->createMock(IManager::class)), $users);
		$authority = new CommunicationAuthority(new NativeApiBridge($config, $clients, $request, $session, $users), $policy, $apps, $users);
		[$signed, $anchors] = $this->signedRecord(self::ID);
		$marks = new CommunicationMarks(new AiDisclosure($this->l10nFactory($language), $users), new OrganisationDomains($config), new MessageMark(new EngineProvenance($this->cloudApi($signed, $anchors))));
		$sending = new SendForMe($config, $configuration, $users, $apps, $this->l10nFactory($language));
		// Planning reads natively and writes nothing: the ticket latch, journal and locks (database-backed) stay unset.
		$class = new \ReflectionClass(CommunicationProvider::class);
		$provider = $class->newInstanceWithoutConstructor();
		foreach (['native' => $authority, 'configuration' => $configuration, 'users' => $users, 'session' => $session, 'marks' => $marks, 'sending' => $sending] as $name => $value) {
			$class->getProperty($name)->setValue($provider, $value);
		}
		return $provider;
	}

	private function plan(CommunicationProvider $provider, string $toolName, array $args, ?\Closure $sign = null): array {
		$method = new \ReflectionMethod($provider, 'plan');
		return $method->invoke($provider, $toolName, $args, $sign ?? function (string $text, string $kind): array {
			$this->signed[] = [$text, $kind];
			return ['id' => self::ID, 'editKind' => $kind, 'record' => '{}'];
		});
	}

	private static function display(array $plan): array {
		return array_column($plan['display'], 'after', 'label');
	}

	private function mailResponses(array $extra = []): array {
		$ok = static fn ($data) => $data;
		return [
			'/apps/mail/api/accounts/1' => ['accountId' => 1, 'name' => 'Alice Example', 'emailAddress' => 'alice@example.test', 'draftsMailboxId' => 2, 'sentMailboxId' => 3],
			'/apps/mail/api/mailboxes?accountId=1' => ['id' => 1, 'mailboxes' => [['databaseId' => 2, 'accountId' => 1, 'displayName' => 'Drafts', 'specialRole' => 'drafts', 'mailboxes' => []],
				['databaseId' => 3, 'accountId' => 1, 'displayName' => 'Sent', 'specialRole' => 'sent', 'mailboxes' => []]]],
			'/apps/mail/api/mailboxes/2/sync' => $ok([]), '/apps/mail/api/mailboxes/3/sync' => $ok([]),
			'/apps/mail/api/messages?mailboxId=2&limit=20&view=singleton' => [], '/apps/mail/api/messages?mailboxId=3&limit=20&view=singleton' => [],
			...$extra,
		];
	}

	/** A Mail search fits the subject, the preview or the sender, with the whole phrase or at least half of its words. */
	public function testAMailSearchFitsTheSenderTooAndHalfItsWords(): void {
		$messages = [
			['databaseId' => 11, 'mailboxId' => 4, 'subject' => 'Invoice December', 'previewText' => 'Please find attached', 'from' => [['label' => 'Carol Partner', 'email' => 'carol@partner.test']], 'dateInt' => 1797800001],
			['databaseId' => 12, 'mailboxId' => 4, 'subject' => 'Lunch', 'previewText' => 'Shall we meet', 'from' => [['label' => 'Bob', 'email' => 'bob@example.test']], 'dateInt' => 1797800002],
		];
		$responses = $this->mailResponses(['/apps/mail/api/mailboxes/4/sync' => [], '/apps/mail/api/messages?mailboxId=4&limit=20&view=singleton' => $messages]);
		$responses['/apps/mail/api/mailboxes?accountId=1']['mailboxes'][] = ['databaseId' => 4, 'accountId' => 1, 'displayName' => 'Inbox', 'specialRole' => 'inbox', 'mailboxes' => []];
		$provider = $this->provider('mail', $responses);
		foreach ([['carol', [11]], ['the invoice from carol', [11]], ['LUNCH', [12]], ['bob@example.test', [12]], ['', [12, 11]]] as [$query, $ids]) {
			$answer = $provider->read('mail', ['accountId' => 1, 'query' => $query]);
			self::assertSame($ids, array_column($answer['messages'], 'databaseId'), $query);
			self::assertArrayNotHasKey('note', $answer, $query);
		}
		// A search that no mail fits gives the latest mails of the mailbox instead, with a note.
		$none = $provider->read('mail', ['accountId' => 1, 'query' => 'travel']);
		self::assertSame([12, 11], array_column($none['messages'], 'databaseId'));
		self::assertSame('No mail fits these words. These are the latest mails of this mailbox; choose one by its subject and sender.', $none['note']);
	}

	/** In an empty mailbox a search stays empty, without a note. */
	public function testAMailSearchInAnEmptyMailboxStaysEmpty(): void {
		$responses = $this->mailResponses(['/apps/mail/api/mailboxes/4/sync' => [], '/apps/mail/api/messages?mailboxId=4&limit=20&view=singleton' => []]);
		$responses['/apps/mail/api/mailboxes?accountId=1']['mailboxes'][] = ['databaseId' => 4, 'accountId' => 1, 'displayName' => 'Inbox', 'specialRole' => 'inbox', 'mailboxes' => []];
		$answer = $this->provider('mail', $responses)->read('mail', ['accountId' => 1, 'query' => 'travel']);
		self::assertSame([], $answer['messages']);
		self::assertArrayNotHasKey('note', $answer);
	}

	public function testTheAgentsDraftCarriesTheFlagTheRecordAndTheLineAndTheCardNamesEveryRecipient(): void {
		$provider = $this->provider('mail', $this->mailResponses());
		$plan = $this->plan($provider, 'nc_mail_save_draft', ['accountRef' => '1', 'subject' => 'Plan', 'body' => "Hi all,\n\nthe plan is attached.", 'recipients' => ['bob@example.test'],
			'cc' => [['label' => 'Carol', 'email' => 'carol@partner.test']], 'bcc' => ['eve@elsewhere.test']]);
		self::assertTrue($plan['payload']['isAiGenerated']);
		self::assertTrue($plan['payload']['isHtml']);
		self::assertSame("This message was drafted with AI on behalf of Alice Example.\n\nHi all,\n\nthe plan is attached.", $plan['payload']['bodyPlain']);
		self::assertSame([self::ID], MessageMark::recordIds($plan['payload']['bodyHtml']));
		self::assertSame(self::ID, $plan['mark']['id']);
		self::assertSame([["Hi all,\n\nthe plan is attached.", 'generated']], $this->signed);
		$card = self::display($plan);
		self::assertSame("To: bob@example.test\nCc: Carol <carol@partner.test>\nBcc: eve@elsewhere.test", $card['To / Cc / Bcc']);
		self::assertSame('First line of the body: This message was drafted with AI on behalf of Alice Example.', $card['AI line']);
		self::assertStringContainsString('Signed AI record ' . self::ID, $card['AI marks']);
		self::assertStringStartsWith("Plan\n\nThis message was drafted with AI", $card['Subject / body']);
	}

	public function testAGermanProposalShowsGermanLabelsAndSentencesAroundUntouchedData(): void {
		$args = ['accountRef' => '1', 'subject' => 'Plan', 'body' => "Hallo zusammen,\n\nder Plan.", 'recipients' => ['bob@example.test'],
			'cc' => [['label' => 'Carol', 'email' => 'carol@partner.test']], 'bcc' => ['eve@elsewhere.test']];
		$german = $this->provider('mail', $this->mailResponses(), 'de');
		$plan = $this->plan($german, 'nc_mail_save_draft', $args);
		self::assertSame(['Konto / Von', 'An / Cc / Bcc', 'Betreff / Text', 'KI-Zeile', 'KI-Kennzeichnungen', 'Anhänge', 'Ursprünglicher Entwurf'], array_column($plan['display'], 'label'));
		$card = self::display($plan);
		self::assertSame('Alice Example <alice@example.test> (Konto 1)', $card['Konto / Von']);
		self::assertSame("An: bob@example.test\nCc: Carol <carol@partner.test>\nBcc: eve@elsewhere.test", $card['An / Cc / Bcc'], 'Addresses and names stay as given.');
		self::assertSame('Erste Zeile des Textes: Diese Nachricht wurde im Auftrag von Alice Example mit KI verfasst.', $card['KI-Zeile']);
		self::assertSame('Bearbeitungsart generated. X-AI-Generated: 1 (KI-Markierung von Mail). Signierter KI-Nachweis ' . self::ID . ' im HTML-Teil.', $card['KI-Kennzeichnungen']);
		self::assertSame('Keine', $card['Anhänge']);
		self::assertStringContainsString("\n\nHTML-Quelltext (inaktiv):\n", $card['Betreff / Text']);
		self::assertSame('Einen neuen Entwurf erstellen.', $card['Ursprünglicher Entwurf']);
		// The language is the proposing person's: the approved plan is checked again in it and gives the same digest ...
		$again = $this->plan($german, 'nc_mail_save_draft', $args, static fn (): ?array => $plan['mark']);
		self::assertSame(StructuredProvider::digest($plan), StructuredProvider::digest($again));
		// ... and a change of language between proposal and approval is a changed plan (409), never a silent mix.
		$english = $this->plan($this->provider('mail', $this->mailResponses(), 'en'), 'nc_mail_save_draft', $args, static fn (): ?array => $plan['mark']);
		self::assertNotSame(StructuredProvider::digest($plan), StructuredProvider::digest($english));
	}

	public function testFrenchAndChineseCardsFollowTheirCataloguesPunctuation(): void {
		$args = ['accountRef' => '1', 'subject' => 'Plan', 'body' => 'Bonjour', 'recipients' => ['bob@example.test'], 'bcc' => ['eve@elsewhere.test']];
		$french = self::display($this->plan($this->provider('mail', $this->mailResponses(), 'fr'), 'nc_mail_save_draft', $args));
		self::assertSame("À\u{00A0}: bob@example.test\nCc\u{00A0}: Aucun\nCci\u{00A0}: eve@elsewhere.test", $french['À / Cc / Cci']);
		self::assertStringStartsWith("Première ligne du corps\u{00A0}: Ce message a été rédigé avec l'IA pour le compte de Alice Example.", $french['Ligne IA']);
		$chinese = self::display($this->plan($this->provider('mail', $this->mailResponses(), 'zh_CN'), 'nc_mail_save_draft', $args));
		self::assertSame("收件人：bob@example.test\n抄送：无\n密送：eve@elsewhere.test", $chinese['收件人 / 抄送 / 密送']);
		self::assertSame('无', $chinese['附件']);
	}

	public function testRecheckingAnApprovedPlanSignsNothingAndYieldsTheSamePlan(): void {
		$provider = $this->provider('mail', $this->mailResponses());
		$args = ['accountRef' => '1', 'subject' => 'Plan', 'body' => 'Hi Bob', 'recipients' => ['bob@example.test']];
		$first = $this->plan($provider, 'nc_mail_save_draft', $args);
		$again = $this->plan($provider, 'nc_mail_save_draft', $args, static fn (): ?array => $first['mark']);
		self::assertSame(StructuredProvider::digest($first), StructuredProvider::digest($again));
		self::assertCount(1, $this->signed);
		self::assertSame('Hi Bob', $first['payload']['bodyPlain'], 'Inside the organisation: no line.');
		self::assertTrue($first['payload']['isAiGenerated']);
	}

	public function testExemptTextIsSavedPlainWithoutFlagOrRecord(): void {
		$provider = $this->provider('mail', $this->mailResponses());
		$plan = $this->plan($provider, 'nc_mail_save_draft', ['accountRef' => '1', 'subject' => 'Übersetzung', 'body' => 'Hallo Eve', 'recipients' => ['eve@elsewhere.test'], 'editKind' => 'translated']);
		self::assertFalse($plan['payload']['isAiGenerated']);
		self::assertFalse($plan['payload']['isHtml']);
		self::assertNull($plan['payload']['bodyHtml']);
		self::assertSame('Hallo Eve', $plan['payload']['bodyPlain']);
		self::assertNull($plan['mark']);
		self::assertSame([], $this->signed);
		try {
			$this->plan($provider, 'nc_mail_save_draft', ['accountRef' => '1', 'subject' => 'x', 'body' => 'x', 'recipients' => ['eve@elsewhere.test'], 'editKind' => 'dictated']);
			self::fail('An unknown edit kind must be refused.');
		} catch (Problem $error) {
			self::assertSame(400, $error->status);
		}
	}

	public function testSendingAnAgentDraftToANewOutsiderPutsTheLineInAndKeepsTheFlag(): void {
		$raw = "From: Alice Example <alice@example.test>\r\nTo: bob@example.test\r\nCc: eve@elsewhere.test\r\nSubject: Plan\r\nX-AI-Generated: 1\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nHi Bob\r\n";
		$ocs = static fn ($data) => ['ocs' => ['meta' => ['status' => 'ok', 'statuscode' => 200], 'data' => $data]];
		$provider = $this->provider('mail', $this->mailResponses([
			'/apps/mail/api/accounts' => [['accountId' => 1, 'name' => 'Alice Example', 'emailAddress' => 'alice@example.test', 'isDelegated' => false]],
			'/apps/mail/api/messages/7' => ['databaseId' => 7, 'mailboxId' => 2, 'uid' => 5, 'flags' => ['draft' => true], 'attachments' => []],
			'/ocs/v2.php/apps/mail/message/7/raw?format=json' => $ocs($raw),
		]));
		$plan = $this->plan($provider, 'nc_mail_send_draft', ['draftId' => 7, 'expectedRevision' => hash('sha256', $raw)], static fn () => throw new \LogicException('Sending signs nothing.'));
		self::assertTrue($plan['payload']['isAiGenerated']);
		self::assertSame("This message was drafted with AI on behalf of Alice Example.\n\nHi Bob", $plan['payload']['bodyPlain']);
		self::assertSame(['messageId' => 7, 'revision' => hash('sha256', $raw)], $plan['before'], 'The draft\'s own revision is unchanged; the outbox and Sent copy are checked against the payload.');
		self::assertStringStartsWith('Added before sending', self::display($plan)['AI line']);
		self::assertSame("To: bob@example.test\nCc: eve@elsewhere.test\nBcc: None", self::display($plan)['To / Cc / Bcc']);
	}

	private function talkRoundTrip(string $language, string $reference, string $line): void {
		$ocs = static fn ($data) => ['ocs' => ['meta' => ['status' => 'ok', 'statuscode' => 200], 'data' => $data]];
		$room = ['token' => 'abcd1234', 'actorType' => 'users', 'actorId' => 'alice', 'participantType' => 3, 'type' => 2, 'permissions' => 502, 'displayName' => 'Team', 'readOnly' => 0, 'lobbyState' => 0, 'isArchived' => false, 'listable' => 0];
		$provider = $this->provider('talk', [
			'/ocs/v2.php/apps/spreed/api/v4/room/abcd1234?format=json' => $ocs($room),
			'/ocs/v2.php/apps/spreed/api/v4/room/abcd1234/participants?format=json&includeStatus=false' => $ocs([['roomToken' => 'abcd1234', 'actorId' => 'alice', 'actorType' => 'users', 'displayName' => 'Alice', 'participantType' => 3, 'permissions' => 502]]),
		], $language);
		$plan = $this->plan($provider, 'nc_talk_send_message', ['roomToken' => 'abcd1234', 'message' => 'Team']);
		$rows = array_column($plan['display'], 'after');
		self::assertStringContainsString($reference . self::ID . ')', implode("\n", $rows));
		self::assertStringContainsString($line, implode("\n", $rows));
		if ($language === 'de') {
			self::assertSame(['Raum und Teilnehmende', 'Nachricht', 'Antwort auf', 'KI-Zeile', 'KI-Kennzeichnungen'], array_column($plan['display'], 'label'));
			self::assertSame('Neue Nachricht', $rows[2]);
			self::assertStringStartsWith("Team\n", $plan['display'][0]['after'], 'Room names and members are data.');
		}
	}

	public function testTalkMessagesStartWithTheLineAndMarkedOnesCarryTheRecord(): void {
		$this->talkRoundTrip('en', 'Talk reference (faden-', 'This message was drafted with AI on behalf of Alice Example.');
		$this->talkRoundTrip('de', 'Talk-Referenz der Nachricht (faden-', 'Diese Nachricht wurde im Auftrag von Alice Example mit KI verfasst.');
		$ocs = static fn ($data) => ['ocs' => ['meta' => ['status' => 'ok', 'statuscode' => 200], 'data' => $data]];
		$room = ['token' => 'abcd1234', 'actorType' => 'users', 'actorId' => 'alice', 'participantType' => 3, 'type' => 2, 'permissions' => 502, 'displayName' => 'Team', 'readOnly' => 0, 'lobbyState' => 0, 'isArchived' => false, 'listable' => 0];
		$provider = $this->provider('talk', [
			'/ocs/v2.php/apps/spreed/api/v4/room/abcd1234?format=json' => $ocs($room),
			'/ocs/v2.php/apps/spreed/api/v4/room/abcd1234/participants?format=json&includeStatus=false' => $ocs([['roomToken' => 'abcd1234', 'actorId' => 'alice', 'actorType' => 'users', 'displayName' => 'Alice', 'participantType' => 3, 'permissions' => 502]]),
		]);
		$plan = $this->plan($provider, 'nc_talk_send_message', ['roomToken' => 'abcd1234', 'message' => ' See you at three. ']);
		self::assertSame("This message was drafted with AI on behalf of Alice Example.\n\nSee you at three.", $plan['payload']['message']);
		self::assertSame('faden-' . self::ID, MessageMark::reference($plan['mark'], str_repeat('a', 48)));
		self::assertStringContainsString('Talk reference (faden-' . self::ID . ')', self::display($plan)['AI marks']);
		$exempt = $this->plan($provider, 'nc_talk_send_message', ['roomToken' => 'abcd1234', 'message' => 'Bis morgen.', 'editKind' => 'translated']);
		self::assertStringStartsWith('This message was drafted with AI', $exempt['payload']['message']);
		self::assertNull($exempt['mark']);
		self::assertSame('faden-' . str_repeat('a', 48), MessageMark::reference($exempt['mark'], str_repeat('a', 48)));
		try {
			$this->plan($provider, 'nc_talk_send_message', ['roomToken' => 'abcd1234', 'message' => str_repeat('x', 3990)]);
			self::fail('The line must not push a message past Talk\'s bound unseen.');
		} catch (Problem $error) {
			self::assertSame(413, $error->status);
		}
		self::assertSame(MailHtml::MAX_BYTES, 65536);
	}

	private function talk(): array {
		$ocs = static fn ($data) => ['ocs' => ['meta' => ['status' => 'ok', 'statuscode' => 200], 'data' => $data]];
		$room = ['token' => 'abcd1234', 'actorType' => 'users', 'actorId' => 'alice', 'participantType' => 3, 'type' => 2, 'permissions' => 502, 'displayName' => 'Team', 'readOnly' => 0, 'lobbyState' => 0, 'isArchived' => false, 'listable' => 0];
		return [
			'/ocs/v2.php/apps/spreed/api/v4/room/abcd1234?format=json' => $ocs($room),
			'/ocs/v2.php/apps/spreed/api/v4/room/abcd1234/participants?format=json&includeStatus=false' => $ocs([['roomToken' => 'abcd1234', 'actorId' => 'alice', 'actorType' => 'users', 'displayName' => 'Alice', 'participantType' => 3, 'permissions' => 502]]),
		];
	}

	// The Mail and Talk rule of 2 Dec 2026: with no scope policy of the
	// organisation's own, the person's own Mail and the Talk conversations they are in open for Normal data.

	public function testWithoutAScopePolicyTheAgentDraftsInThePersonsOwnMail(): void {
		$provider = $this->provider('mail', $this->mailResponses(), scopePolicy: 'none');
		$plan = $this->plan($provider, 'nc_mail_save_draft', ['accountRef' => '1', 'subject' => 'Plan', 'body' => 'The dates are 12 and 26 January.', 'recipients' => ['bob@partner.test']]);
		self::assertSame('The dates are 12 and 26 January.', $plan['payload']['bodyPlain']);
		self::assertSame("To: bob@partner.test\nCc: None\nBcc: None", self::display($plan)['To / Cc / Bcc']);
	}

	public function testWithoutAScopePolicyTheAgentPostsInAConversationOfItsMembers(): void {
		$provider = $this->provider('talk', $this->talk(), scopePolicy: 'none');
		$plan = $this->plan($provider, 'nc_talk_send_message', ['roomToken' => 'abcd1234', 'message' => 'The call is on Friday at 2 pm.']);
		self::assertStringEndsWith('The call is on Friday at 2 pm.', $plan['payload']['message']);
		self::assertStringContainsString('Alice (users:alice)', self::display($plan)['Room and audience']);
	}

	public function testWithoutAScopePolicyAPublicConversationIsRefusedWithItsReason(): void {
		$ocs = static fn ($data) => ['ocs' => ['meta' => ['status' => 'ok', 'statuscode' => 200], 'data' => $data]];
		$responses = $this->talk();
		$responses['/ocs/v2.php/apps/spreed/api/v4/room/abcd1234?format=json'] = $ocs(['token' => 'abcd1234', 'actorType' => 'users', 'actorId' => 'alice', 'participantType' => 3, 'type' => 3,
			'permissions' => 502, 'displayName' => 'Team', 'readOnly' => 0, 'lobbyState' => 0, 'isArchived' => false, 'listable' => 0]);
		try {
			$this->plan($this->provider('talk', $responses, scopePolicy: 'none'), 'nc_talk_send_message', ['roomToken' => 'abcd1234', 'message' => 'Hello.']);
			self::fail('A public conversation stays closed on the default policy.');
		} catch (Problem $error) {
			self::assertSame([403, CommunicationProvider::PUBLIC_ROOM], [$error->status, $error->getMessage()]);
		}
		self::assertSame([], $this->signed, 'Nothing is signed for a refused post.');
	}

	public function testWithoutAScopePolicyAProtectedAppIsRefusedWithItsReason(): void {
		try {
			$this->plan($this->provider('mail', $this->mailResponses(), scopePolicy: 'none', sourceClass: 'protected'), 'nc_mail_save_draft',
				['accountRef' => '1', 'subject' => 'Plan', 'body' => 'Text.', 'recipients' => ['bob@partner.test']]);
			self::fail('Protected Mail stays closed on the default policy.');
		} catch (Problem $error) {
			self::assertSame(403, $error->status);
			// The default policy processes Normal data only, so a Protected app is refused already at processing.
			self::assertContains($error->getMessage(), [CommunicationProvider::PROTECTED_DESTINATION, 'This provider source cannot be processed under the configured policy.'], $error->getMessage());
		}
		self::assertSame([], $this->signed);
	}

	public function testAConfiguredScopePolicyKeepsItsOwnMovements(): void {
		foreach (['nc_mail_save_draft' => ['mail', $this->mailResponses(), ['accountRef' => '1', 'subject' => 'Plan', 'body' => 'Text.', 'recipients' => ['bob@partner.test']]],
			'nc_talk_send_message' => ['talk', $this->talk(), ['roomToken' => 'abcd1234', 'message' => 'Hello.']]] as $tool => [$app, $responses, $args]) {
			try {
				$this->plan($this->provider($app, $responses, scopePolicy: 'private'), $tool, $args);
				self::fail($tool . ': a configured policy with only private movements keeps Mail and Talk closed.');
			} catch (Problem $error) {
				self::assertSame([403, CommunicationProvider::OUTSIDE_POLICY], [$error->status, $error->getMessage()]);
			}
		}
	}

	public static function switches(): array {
		return ['the administrator\'s "Allow sending" off' => [false, true], 'the person\'s "Send for me" off' => [true, false], 'both off' => [false, false]];
	}

	#[DataProvider('switches')]
	public function testNoSendWithoutBothSwitches(bool $send, bool $sendForMe): void {
		foreach (['nc_mail_send_draft' => ['draftId' => 7, 'expectedRevision' => str_repeat('a', 64)], 'nc_talk_send_message' => ['roomToken' => 'abcd1234', 'message' => 'See you at three.']] as $tool => $args) {
			$provider = $this->provider(str_starts_with($tool, 'nc_mail_') ? 'mail' : 'talk', [], 'en', $send, $sendForMe);
			$this->requests = [];
			try {
				$this->plan($provider, $tool, $args);
				self::fail($tool . ' must be refused without both switches.');
			} catch (Problem $error) {
				self::assertSame(403, $error->status);
				self::assertStringStartsWith('Sending is off.', $error->getMessage());
			}
			self::assertSame([], $this->requests, 'Refused before any native read.');
			self::assertSame([], $this->signed, 'Nothing is signed for a refused send.');
		}
	}

	public function testTheOffMessageSaysTheDraftIsInMailInThePersonsLanguage(): void {
		$args = ['draftId' => 7, 'expectedRevision' => str_repeat('a', 64)];
		$messages = [
			'en' => 'Sending is off. The draft is saved in Mail; send it there yourself, or turn on Send for me in the settings.',
			'de' => 'Senden ist aus. Der Entwurf liegt in Mail; senden Sie ihn dort selbst, oder schalten Sie „Für mich senden“ in den Einstellungen ein.',
			'fr' => "L’envoi est désactivé. Le brouillon est enregistré dans Mail\u{00A0}; envoyez-le vous-même depuis Mail, ou activez Envoyer pour moi dans les paramètres.",
		];
		foreach ($messages as $language => $message) {
			try {
				$this->plan($this->provider('mail', [], $language, true, false), 'nc_mail_send_draft', $args);
				self::fail('Sending is off.');
			} catch (Problem $error) {
				self::assertSame($message, $error->getMessage());
			}
		}
	}

	public function testDraftsAreStillSavedWithSendingOff(): void {
		$plan = $this->plan($this->provider('mail', $this->mailResponses(), 'en', false, false), 'nc_mail_save_draft',
			['accountRef' => '1', 'subject' => 'Plan', 'body' => 'Hi Bob', 'recipients' => ['bob@example.test']]);
		self::assertSame(['save_local_draft', 'persist_imap'], $plan['steps']);
	}

	public function testTalkIsReadOnlyForTheAgentWithoutBothSwitchesWhileMailKeepsItsSendTool(): void {
		$talk = fn (bool $send, bool $sendForMe): array => $this->provider('talk', $this->talk(), 'en', $send, $sendForMe)->capabilities()[0];
		self::assertSame(['nc_talk_read', 'nc_talk_send_message'], $talk(true, true)['tools']);
		foreach ([[false, true], [true, false], [false, false]] as [$send, $sendForMe]) {
			$capability = $talk($send, $sendForMe);
			self::assertSame(['nc_talk_read'], $capability['tools'], 'nc_talk_send_message is not offered.');
			self::assertFalse($capability['canWrite']);
			self::assertSame('read-only', $capability['conflict']);
		}
		// Mail: the send tool stays, so the model can say that sending is off; its proposal answers so (above).
		$mail = $this->provider('mail', $this->mailResponses(), 'en', false, false)->capabilities()[0];
		self::assertSame(['nc_mail_read', 'nc_mail_save_draft', 'nc_mail_send_draft'], $mail['tools']);
	}

	/** One broken app does not take the others along. Both apps are on; one of them answers with an error. */
	private function both(): CommunicationProvider {
		$mail = ['enabled' => true, 'writesEnabled' => true, 'collections' => ['1'], 'sourceClass' => 'standard', 'sendEnabled' => true];
		return $this->provider('talk', [...$this->talk(), ...$this->mailResponses()], otherSections: ['mail' => $mail]);
	}

	public static function brokenApps(): array {
		return [
			'Mail answers 500' => ['/apps/mail/api/accounts/1', 500, 'mail', 'talk', 503],
			'Mail is limited' => ['/apps/mail/api/accounts/1', 429, 'mail', 'talk', 429],
			'Talk answers 502' => ['/ocs/v2.php/apps/spreed/api/v4/room/abcd1234?format=json', 502, 'talk', 'mail', 503],
		];
	}

	#[DataProvider('brokenApps')]
	public function testABrokenAppIsWithheldAloneAndTheOtherStaysUsable(string $path, int $status, string $broken, string $healthy, int $reported): void {
		$this->statuses[$path] = $status;
		$capabilities = array_column($this->both()->capabilities(), null, 'provider');
		self::assertFalse($capabilities[$broken]['enabled']);
		self::assertSame([], $capabilities[$broken]['tools']);
		self::assertFalse($capabilities[$broken]['canRead']);
		self::assertSame($reported, $capabilities[$broken]['nativeStatus']);
		self::assertTrue($capabilities[$healthy]['enabled']);
		self::assertSame('nc_' . $healthy . '_read', $capabilities[$healthy]['tools'][0]);
	}

	public function testANativeRefusalStillHidesTheAppWithoutAnEntry(): void {
		$this->statuses['/apps/mail/api/accounts/1'] = 403;
		self::assertSame(['talk'], array_column($this->both()->capabilities(), 'provider'));
	}

	/** A proposal as propose() and approve() leave it in the session: allowed, its ticket approved. */
	private function approved(CommunicationProvider $provider, string $tool, array $args): array {
		$p = $this->plan($provider, $tool, $args);
		$p['id'] = str_repeat('b', 48);
		$p['expires'] = time() + 600;
		$p['binding'] = (new \ReflectionMethod($provider, 'binding'))->invoke($provider, $p['resource']);
		$p['approved'] = false;
		$p['digest'] = StructuredProvider::digest($p);
		// Not a journal id: the journal (which holds nothing here) refuses it at once.
		[$p['actionId'], $p['ticket'], $p['approved']] = ['synthetic-action', 'synthetic-ticket', true];
		$this->sessionState['fadenstack_agent.communications'] = [$p['id'] => $p];
		return [$p['id'], $p['digest']];
	}

	/**
	 * What a commit needs beyond planning: the ticket latch over a scripted database that answers `$state`, a journal
	 * that holds nothing, and locks. Returns the ticket states the commit writes, in order.
	 */
	private function committing(CommunicationProvider $provider, string $state): \ArrayObject {
		$moves = new \ArrayObject();
		$result = $this->createMock(IResult::class);
		$result->method('fetchOne')->willReturn($state);
		$query = $this->createMock(IQueryBuilder::class);
		foreach (['where', 'andWhere', 'select', 'from', 'update'] as $method) {
			$query->method($method)->willReturnSelf();
		}
		$query->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
		$query->method('createNamedParameter')->willReturnArgument(0);
		$query->method('set')->willReturnCallback(static function ($key, $value) use ($query, $moves) {
			$moves[] = $value;
			return $query;
		});
		$query->method('executeQuery')->willReturn($result);
		$query->method('executeStatement')->willReturn(1);
		$tickets = $this->getMockBuilder(CommunicationConnection::class)->getMock();
		$tickets->method('getQueryBuilder')->willReturn($query);
		$journal = $this->getMockBuilder(CommunicationConnection::class)->disableAutoReturnValueGeneration()->getMock();
		$journal->expects(self::never())->method('getQueryBuilder');
		$class = new \ReflectionClass(CommunicationProvider::class);
		$locks = $this->createMock(ILockingProvider::class);
		foreach (['tickets' => new StructuredTickets($tickets, $locks), 'locks' => $locks,
			'journal' => new JournalService(new SqlJournalStore($journal), new JournalCipher($this->createMock(ICrypto::class)), new AccessResolverRegistry())] as $name => $value) {
			$class->getProperty($name)->setValue($provider, $value);
		}
		return $moves;
	}

	public function testTurningSendForMeOffAfterAllowStopsTheSendAtCommit(): void {
		$args = ['roomToken' => 'abcd1234', 'message' => 'See you at three.'];
		// Still on: the commit gets as far as dispatching (the empty journal then stops it before Talk is asked).
		$provider = $this->provider('talk', $this->talk());
		[$id, $digest] = $this->approved($provider, 'nc_talk_send_message', $args);
		$moves = $this->committing($provider, 'approved');
		try {
			$provider->commit($id, $digest, 0);
			self::fail('The empty journal stops the fixture before Talk.');
		} catch (Problem $error) {
			self::assertStringNotContainsString('Sending is off', $error->getMessage());
		} catch (\Throwable) {
			// The journal's own refusal.
		}
		self::assertSame(['dispatching', 'finished'], $moves->getArrayCopy());

		// Turned off after Allow: the commit checks again and refuses before anything is dispatched.
		$provider = $this->provider('talk', $this->talk());
		[$id, $digest] = $this->approved($provider, 'nc_talk_send_message', $args);
		$moves = $this->committing($provider, 'approved');
		$this->preferences = [];
		$this->requests = [];
		try {
			$provider->commit($id, $digest, 0);
			self::fail('The send must be refused.');
		} catch (Problem $error) {
			self::assertSame(403, $error->status);
			self::assertSame('Sending is off. Post the message in Talk yourself, or turn on Send for me in the settings.', $error->getMessage());
		}
		self::assertSame(['finished'], $moves->getArrayCopy(), 'Never dispatching; the ticket is finished.');
		self::assertSame([], array_filter($this->requests, static fn ($request) => $request[0] !== 'GET'), 'Nothing was sent to Talk.');
	}

	public function testEveryLaterStepThatCanSendChecksBothSwitchesAgain(): void {
		// A step after the first is not planned again: the commit's own check stops it (Talk's ticket made to wait here).
		$provider = $this->provider('talk', $this->talk());
		[$id, $digest] = $this->approved($provider, 'nc_talk_send_message', ['roomToken' => 'abcd1234', 'message' => 'See you at three.']);
		$moves = $this->committing($provider, 'awaiting_step');
		$this->preferences = [];
		$this->requests = [];
		try {
			$provider->commit($id, $digest, 0);
			self::fail('The send must be refused.');
		} catch (Problem $error) {
			self::assertSame(403, $error->status);
			self::assertStringStartsWith('Sending is off.', $error->getMessage());
		}
		self::assertSame(['finished'], $moves->getArrayCopy());
		self::assertSame([], array_filter($this->requests, static fn ($request) => $request[0] !== 'GET'));
	}
}
