<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

require_once __DIR__ . '/Catalogue.php';
require_once __DIR__ . '/SignedRecords.php';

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
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\Share\IManager;
use PHPUnit\Framework\TestCase;

/** The planned native payload and the approval card's fields, before any ticket, journal or native write. */
final class CommunicationProviderTest extends TestCase {
	use Catalogue;
	use SignedRecords;

	private const ID = '0f8fad5b-d9cb-469f-a165-70867728950e';
	private array $signed = [];

	private function provider(string $provider, array $responses, string $language = 'en'): CommunicationProvider {
		$tools = ['nc_mail_read', 'nc_mail_save_draft', 'nc_mail_send_draft', 'nc_talk_read', 'nc_talk_send_message'];
		$scope = ['revision' => 'communications', 'sources' => [['kind' => 'user-files']], 'destinations' => [], 'tools' => $tools, 'sourceClasses' => ['standard'],
			'downstreamPolicy' => 'unverified', 'destinationAudiences' => ['unknown', 'shared'], 'movements' => [['source' => 'standard', 'destination' => 'unknown'], ['source' => 'standard', 'destination' => 'shared']],
			'classificationDefault' => 'standard'];
		$section = ['enabled' => true, 'writesEnabled' => true, 'collections' => [$provider === 'mail' ? '1' : 'abcd1234'], 'sourceClass' => 'standard'];
		$settings = ['integration_enabled' => '1', 'development' => '1', 'provider_reads_enabled' => '1', 'provider_writes_enabled' => '1', 'server_url' => 'https://cloud.test', 'agent' => 'test',
			'provider_policy' => json_encode(['version' => 1, $provider => $section]), 'scope_policy' => json_encode($scope), 'organisation_domains' => '["partner.test"]'];
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default = '') => $settings[$key] ?? $default);
		$config->method('getSystemValueString')->willReturnCallback(static fn ($key, $default = '') => $key === 'overwrite.cli.url' ? 'https://cloud.test' : $default);
		$config->method('getSystemValueBool')->willReturnCallback(static fn ($key, $default = false) => $default);
		$users = $this->person('Alice Example');
		$session = $this->createMock(ISession::class);
		$session->method('getId')->willReturn('native-session');
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn ($name) => $name === 'Cookie' ? 'session=synthetic' : 'csrf');
		$clients = $this->createMock(IClientService::class);
		$client = $this->createMock(IClient::class);
		$clients->method('newClient')->willReturn($client);
		$client->method('request')->willReturnCallback(function ($method, $url) use ($responses): IResponse {
			$path = substr($url, strlen('https://cloud.test'));
			self::assertArrayHasKey($path, $responses, 'No unexpected native read or write is permitted.');
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			$response->method('getBody')->willReturn(json_encode($responses[$path]));
			$response->method('getHeader')->willReturnCallback(static fn ($name) => $name === 'Content-Type' ? 'application/json' : '');
			return $response;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$apps->method('getAppVersion')->willReturn($provider === 'mail' ? '5.13.1' : '25.0.7');
		$configuration = new Configuration($config);
		$policy = new ProviderPolicy($config, $configuration, new ScopePolicy($config, $this->createMock(IRootFolder::class), $users, $this->createMock(IManager::class)), $users);
		$authority = new CommunicationAuthority(new NativeApiBridge($config, $clients, $request, $session, $users), $policy, $apps, $users);
		[$signed, $anchors] = $this->signedRecord(self::ID);
		$marks = new CommunicationMarks(new AiDisclosure($this->l10nFactory($language), $users), new OrganisationDomains($config), new MessageMark(new EngineProvenance($this->cloudApi($signed, $anchors))));
		// Planning reads natively and writes nothing: the ticket latch, journal and locks (database-backed) stay unset.
		$class = new \ReflectionClass(CommunicationProvider::class);
		$provider = $class->newInstanceWithoutConstructor();
		foreach (['native' => $authority, 'configuration' => $configuration, 'users' => $users, 'session' => $session, 'marks' => $marks] as $name => $value) {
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
}
