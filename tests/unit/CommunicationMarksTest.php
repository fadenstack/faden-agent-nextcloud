<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

require_once __DIR__ . '/Catalogue.php';
require_once __DIR__ . '/SignedRecords.php';

use OCA\FadenstackAgent\Providers\AiDisclosure;
use OCA\FadenstackAgent\Providers\CommunicationMarks;
use OCA\FadenstackAgent\Providers\EngineProvenance;
use OCA\FadenstackAgent\Providers\MailHtml;
use OCA\FadenstackAgent\Providers\MessageMark;
use OCA\FadenstackAgent\Providers\OrganisationDomains;
use OCA\FadenstackAgent\Service\Problem;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

final class CommunicationMarksTest extends TestCase {
	use Catalogue;
	use SignedRecords;

	private const ID = '0f8fad5b-d9cb-469f-a165-70867728950e';
	private const SENDER = 'zoe@example.com';
	private array $signed = [];

	private function marks(string $language = 'en', string $name = 'Zoë Example'): CommunicationMarks {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default = '') => $key === 'organisation_domains' ? '["partner.org"]' : $default);
		[$signed, $anchors] = $this->signedRecord(self::ID);
		return new CommunicationMarks(new AiDisclosure($this->l10nFactory($language), $this->person($name)), new OrganisationDomains($config), new MessageMark(new EngineProvenance($this->cloudApi($signed, $anchors))));
	}

	private function sign(): \Closure {
		return function (string $text, string $kind): array {
			$this->signed[] = [$text, $kind];
			return ['id' => self::ID, 'editKind' => $kind, 'record' => '{}'];
		};
	}

	public function testAMarkedDraftToAnOutsiderStartsWithTheLineInBothPartsAndCarriesTheRecord(): void {
		$value = $this->marks('de')->draft(self::SENDER, ['bob@example.com', 'eve@elsewhere.net'], "Hallo Eve,\n\nbis morgen.", 'generated', $this->sign());
		self::assertSame("Diese Nachricht wurde im Auftrag von Zoë Example mit KI verfasst.\n\nHallo Eve,\n\nbis morgen.", $value['bodyPlain']);
		self::assertTrue($value['isAiGenerated']);
		self::assertTrue($value['isHtml']);
		self::assertSame([["Hallo Eve,\n\nbis morgen.", 'generated']], $this->signed, 'The record is of the agent\'s text, without the line.');
		$html = $value['bodyHtml'];
		self::assertMatchesRegularExpression('/<body>\s*<p><i>Diese Nachricht wurde im Auftrag von Zoë Example mit KI verfasst\.<\/i><\/p><p>(?:&nbsp;|\x{00A0})<\/p><div data-ai-generated="' . self::ID . '" title="KI-generiert ' . self::ID . '"><p>Hallo Eve,<\/p><p>bis morgen\.<\/p><\/div>/u', $html);
		self::assertSame($html, MailHtml::native($html), 'Mail keeps the approved HTML as it is.');
		self::assertSame([self::ID], MessageMark::recordIds($html));
		self::assertSame('Bearbeitungsart generated. X-AI-Generated: 1 (KI-Markierung von Mail). Signierter KI-Nachweis ' . self::ID . ' im HTML-Teil.', $value['display'][1]['after']);
	}

	public function testAMarkedDraftInsideTheOrganisationHasNoLineButKeepsItsMarks(): void {
		$value = $this->marks()->draft(self::SENDER, ['bob@example.com', 'carol@eu.partner.org'], 'Hi team', 'rewritten', $this->sign());
		self::assertSame('Hi team', $value['bodyPlain']);
		self::assertTrue($value['isAiGenerated']);
		self::assertStringNotContainsString('drafted with AI', $value['bodyHtml']);
		self::assertStringContainsString('<p><span data-ai-generated="' . self::ID . '" title="AI-generated ' . self::ID . '">Hi team</span></p>', $value['bodyHtml']);
		self::assertSame('Not needed: every recipient is inside your organisation.', $value['display'][0]['after']);
	}

	public function testExemptTextGetsNoLineNoFlagNoRecordAndStaysPlain(): void {
		foreach (['translated', 'corrected', 'formatted', 'extracted'] as $kind) {
			$value = $this->marks()->draft(self::SENDER, ['eve@elsewhere.net'], 'Bonjour', $kind, $this->sign());
			self::assertSame('Bonjour', $value['bodyPlain']);
			self::assertNull($value['bodyHtml']);
			self::assertFalse($value['isHtml']);
			self::assertFalse($value['isAiGenerated']);
			self::assertNull($value['mark']);
			self::assertSame('None: edit kind ' . $kind . ' is exempt.', $value['display'][1]['after']);
		}
		self::assertSame([], $this->signed);
	}

	public function testAnExemptEditOfAnAiWrittenDraftKeepsTheFlagAndTheLineButSignsNothing(): void {
		$value = $this->marks()->draft(self::SENDER, ['eve@elsewhere.net'], 'Hi Eve, see you tomorrow.', 'corrected', $this->sign(), true);
		self::assertTrue($value['isAiGenerated']);
		self::assertSame("This message was drafted with AI on behalf of Zoë Example.\n\nHi Eve, see you tomorrow.", $value['bodyPlain']);
		self::assertNull($value['mark']);
		self::assertNull($value['bodyHtml']);
		self::assertSame([], $this->signed);
		self::assertStringContainsString('no new record', $value['display'][1]['after']);
	}

	public function testTheLineIsPutInOnceAndWithoutTheNameWhenTheSenderIsUnknown(): void {
		$body = "Ce message a été rédigé avec l'IA.\n\nBonjour";
		$value = $this->marks('en')->draft(self::SENDER, ['eve@elsewhere.net'], $body, 'generated', $this->sign());
		self::assertSame($body, $value['bodyPlain']);
		self::assertSame('Already in the body.', $value['display'][0]['after']);
		$value = $this->marks('en')->draft('', ['eve@elsewhere.net'], 'Hello', 'generated', $this->sign());
		self::assertSame("This message was drafted with AI.\n\nHello", $value['bodyPlain']);
		$value = $this->marks('en')->draft(self::SENDER, [], 'Hello', 'generated', $this->sign());
		self::assertStringStartsWith('This message was drafted with AI on behalf of Zoë Example.', $value['bodyPlain'], 'No recipients yet.');
	}

	public function testSendingPutsTheLineInWhenRecipientsChangedAndNothingIsSigned(): void {
		$marks = $this->marks();
		$draft = $marks->draft(self::SENDER, ['bob@example.com'], 'Hi Bob', 'generated', $this->sign());
		$this->signed = [];
		$value = $marks->send(self::SENDER, ['bob@example.com', 'eve@elsewhere.net'], $draft['bodyPlain'], $draft['bodyHtml'], true);
		self::assertSame("This message was drafted with AI on behalf of Zoë Example.\n\nHi Bob", $value['bodyPlain']);
		self::assertTrue($value['isAiGenerated']);
		self::assertMatchesRegularExpression('/<body><p><i>This message was drafted with AI on behalf of Zoë Example\.<\/i><\/p><p>(?:&nbsp;|\x{00A0})<\/p>\s*<p><span data-ai-generated="' . self::ID . '"/u', $value['bodyHtml']);
		self::assertSame($value['bodyHtml'], MailHtml::native($value['bodyHtml']));
		self::assertStringStartsWith('Added before sending', $value['display'][0]['after']);
		self::assertSame([], $this->signed);
		$again = $marks->send(self::SENDER, ['eve@elsewhere.net'], $value['bodyPlain'], $value['bodyHtml'], true);
		self::assertSame($value['bodyPlain'], $again['bodyPlain'], 'Once only.');
		self::assertSame($value['bodyHtml'], $again['bodyHtml']);
		self::assertSame('Already in the body.', $again['display'][0]['after']);
	}

	public function testADraftCountsAsAiWrittenByItsFlagItsMarkOrItsLine(): void {
		$marks = $this->marks();
		$outside = ['eve@elsewhere.net'];
		self::assertFalse($marks->send(self::SENDER, $outside, 'My own words', null, false)['isAiGenerated'], 'A person\'s draft is sent as it is.');
		self::assertSame('My own words', $marks->send(self::SENDER, $outside, 'My own words', null, false)['bodyPlain']);
		self::assertStringStartsWith('This message', $marks->send(self::SENDER, $outside, 'Text', null, true)['bodyPlain']);
		$titled = $marks->send(self::SENDER, $outside, 'Text', '<p><span title="KI-generiert ' . self::ID . '">Text</span></p>', false);
		self::assertTrue($titled['isAiGenerated'], 'Mail\'s editor kept only the title.');
		self::assertStringStartsWith('This message', $titled['bodyPlain']);
		$lined = $marks->send(self::SENDER, $outside, "This message was drafted with AI.\n\nText", null, false);
		self::assertTrue($lined['isAiGenerated']);
		self::assertSame("This message was drafted with AI.\n\nText", $lined['bodyPlain']);
		self::assertSame('None: the draft carries no AI mark.', $marks->send(self::SENDER, $outside, 'Mine', null, false)['display'][0]['after']);
	}

	public function testTalkHasTheLineOnEveryMessageAndTheRecordOnlyForMarkedKinds(): void {
		$marks = $this->marks('zh_CN', '张三');
		$value = $marks->talk('明天见', 'generated', $this->sign());
		self::assertSame("此消息由 AI 代表张三起草。\n\n明天见", $value['message']);
		self::assertSame(self::ID, $value['mark']['id']);
		self::assertSame([['明天见', 'generated']], $this->signed);
		$this->signed = [];
		$exempt = $marks->talk('明天见', 'translated', $this->sign());
		self::assertSame("此消息由 AI 代表张三起草。\n\n明天见", $exempt['message'], 'The owner\'s rule: every Talk message gets the line.');
		self::assertNull($exempt['mark']);
		self::assertSame([], $this->signed);
		self::assertSame("此邮件由 AI 起草。\n\n明天见", $marks->talk("此邮件由 AI 起草。\n\n明天见", 'generated', $this->sign())['message'], 'Either Chinese variant counts.');
	}

	public function testEveryFixedTextOfTheCardIsInThePersonsLanguage(): void {
		$outside = ['eve@elsewhere.net'];
		$de = $this->marks('de');
		$send = $de->send(self::SENDER, $outside, 'Text', null, false);
		self::assertSame(['KI-Zeile', 'KI-Kennzeichnungen'], array_column($send['display'], 'label'));
		self::assertSame('Keine: Der Entwurf trägt keine KI-Kennzeichnung.', $send['display'][0]['after']);
		self::assertSame('Keine.', $send['display'][1]['after']);
		$draft = $de->draft(self::SENDER, ['bob@example.com'], 'Hallo', 'translated', $this->sign());
		self::assertSame('Keine: Text der Bearbeitungsart translated ist ausgenommen.', $draft['display'][0]['after']);
		self::assertSame('Keine: Bearbeitungsart translated ist ausgenommen.', $draft['display'][1]['after']);
		$talk = $de->talk('Hallo', 'generated', $this->sign());
		self::assertSame('Erste Zeile der Nachricht: Diese Nachricht wurde im Auftrag von Zoë Example mit KI verfasst.', $talk['display'][0]['after']);
		self::assertSame('Bearbeitungsart generated. Signierter KI-Nachweis ' . self::ID . ' als Talk-Referenz der Nachricht (faden-' . self::ID . ').', $talk['display'][1]['after']);
		self::assertSame('Bereits in der Nachricht vorhanden.', $de->talk($talk['message'], 'translated', $this->sign())['display'][0]['after']);
		$fr = $this->marks('fr')->send(self::SENDER, $outside, 'Texte', null, false);
		self::assertSame("Aucune\u{00A0}: le brouillon ne porte aucune marque IA.", $fr['display'][0]['after']);
		$zh = $this->marks('zh_CN')->send(self::SENDER, $outside, '文本', null, false);
		self::assertSame('无：该草稿不带 AI 标记。', $zh['display'][0]['after']);
		$es = $this->marks('es')->send(self::SENDER, ['bob@example.com'], 'Texto', null, false);
		self::assertSame('Ninguna: el borrador no lleva ninguna marca de IA.', $es['display'][0]['after']);
	}

	public function testAMissingRecordFailsClosed(): void {
		$this->expectException(Problem::class);
		$this->marks()->talk('Hi', 'generated', static fn (): ?array => null);
	}

	public function testHtmlThatMailWouldChangeOrThatIsTooLongIsRefused(): void {
		try {
			MailHtml::part('<p>' . str_repeat('x', MailHtml::MAX_BYTES) . '</p>');
			self::fail('An oversize HTML part must be refused.');
		} catch (Problem $error) {
			self::assertSame(413, $error->status);
		}
		self::assertSame('<p>a &amp; b &lt;c&gt;<br>d</p><p>e</p>', MailHtml::fromText("a & b <c>\nd\n\n\ne"));
		self::assertSame("<!DOCTYPE html>\n<html><body><p>Line</p><p>x</p></body></html>", MailHtml::prepend("<!DOCTYPE html>\n<html><body><p>x</p></body></html>", '<p>Line</p>'));
		self::assertSame('<p>Line</p><p>x</p>', MailHtml::prepend('<p>x</p>', '<p>Line</p>'));
	}

	public function testTheNativeFormIsStableUnderMailsOwnRewrite(): void {
		$html = MailHtml::part(AiDisclosure::html("Ce message a été rédigé avec l'IA pour le compte de Zoë <Z> & Co.") . MessageMark::wrap(MailHtml::fromText("Ligne 1\nLigne 2 — ü 😀\n\nFin \"x\" 'y'"), self::ID, 'Généré par IA ' . self::ID));
		self::assertSame($html, MailHtml::native($html));
		self::assertSame($html, MailHtml::native(MailHtml::native($html)));
		self::assertStringContainsString('😀', $html, 'UTF-8 stays UTF-8.');
	}
}
