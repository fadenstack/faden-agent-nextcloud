<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

require_once __DIR__ . '/Catalogue.php';

use OCA\FadenstackAgent\Providers\AiDisclosure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AiDisclosureTest extends TestCase {
	use Catalogue;

	private function disclosure(string $language = 'en', string $name = 'Zoë Example'): AiDisclosure {
		return new AiDisclosure($this->l10nFactory($language), $this->person($name));
	}

	/** The Outlook agent's texts, word for word. */
	public static function lines(): array {
		return [
			'en' => ['en', 'This message was drafted with AI on behalf of Zoë Example.', 'This message was drafted with AI.'],
			'de' => ['de', 'Diese Nachricht wurde im Auftrag von Zoë Example mit KI verfasst.', 'Diese Nachricht wurde mit KI verfasst.'],
			'fr' => ['fr', "Ce message a été rédigé avec l'IA pour le compte de Zoë Example.", "Ce message a été rédigé avec l'IA."],
			'es' => ['es', 'Este mensaje se redactó con IA en nombre de Zoë Example.', 'Este mensaje se redactó con IA.'],
			'zh_CN' => ['zh_CN', '此邮件由 AI 代表Zoë Example起草。', '此邮件由 AI 起草。'],
		];
	}

	#[DataProvider('lines')]
	public function testTheLineIsInThePersonsLanguageWithTheNameOnlyWhenTheSenderIsKnown(string $language, string $named, string $plain): void {
		self::assertSame($named, $this->disclosure($language)->line(true));
		self::assertSame($plain, $this->disclosure($language)->line(false));
		self::assertSame($plain, $this->disclosure($language, "  \t ")->line(true), 'An empty name takes the form without it.');
	}

	public function testTheNameIsTrimmedAndTheFrenchApostropheIsStraight(): void {
		self::assertSame('This message was drafted with AI on behalf of Zoë Example.', $this->disclosure('en', "  Zoë Example \n")->line(true));
		self::assertStringContainsString("l'IA", $this->disclosure('fr')->line(true));
		self::assertStringNotContainsString("\u{2019}", $this->disclosure('fr')->line(true));
		self::assertSame('此邮件由 AI 代表张三起草。', $this->disclosure('zh_CN', '张三')->line(true), 'Spaces only around AI, a full-width stop.');
	}

	public function testTalkUsesItsOwnEntriesTheNameAlwaysAndSaysMessageInChinese(): void {
		self::assertSame('此消息由 AI 代表张三起草。', $this->disclosure('zh_CN', '张三')->line(false, true));
		self::assertSame('此消息由 AI 起草。', $this->disclosure('zh_CN', '')->line(true, true));
		self::assertSame('Diese Nachricht wurde im Auftrag von Zoë Example mit KI verfasst.', $this->disclosure('de')->line(false, true));
		self::assertSame('This message was drafted with AI.', $this->disclosure('en', '')->line(true, true));
		self::assertSame("Ce message a été rédigé avec l'IA.", $this->disclosure('fr', '')->line(true, true));
	}

	public function testTheLineCountsAsPresentInAnyOfTheFiveLanguagesWithNoBreakSpaces(): void {
		$disclosure = $this->disclosure('en');
		foreach (self::lines() as [, $named, $plain]) {
			self::assertTrue($disclosure->present("Hello\n" . $named . "\nBye"));
			self::assertTrue($disclosure->present($plain . "\n\nText"));
		}
		self::assertTrue($disclosure->present("This\u{00A0}message was drafted with\u{00A0}AI."));
		self::assertTrue($disclosure->present("Ce message a été rédigé avec l'IA pour le compte de\u{00A0}Zoë\u{00A0}Example."));
		self::assertFalse($disclosure->present('This message was written with AI.'));
		self::assertFalse($disclosure->present("Ce message a été rédigé avec l\u{2019}IA."), 'Exact substring: a curly apostrophe is another text.');
	}

	public function testTalkCountsBothChineseVariantsAndMailOnlyItsOwn(): void {
		$disclosure = $this->disclosure('en', '张三');
		self::assertTrue($disclosure->present('此消息由 AI 代表张三起草。', true));
		self::assertTrue($disclosure->present('此邮件由 AI 代表张三起草。', true));
		self::assertTrue($disclosure->present('此消息由 AI 起草。', true));
		self::assertFalse($disclosure->present('此消息由 AI 起草。'));
		self::assertTrue($disclosure->present('此邮件由 AI 起草。'));
	}

	public function testHtmlTextIsReadAsAReaderSeesIt(): void {
		$disclosure = $this->disclosure('fr');
		self::assertTrue($disclosure->presentInHtml('<p><i>Ce message a été rédigé avec l&#039;IA.</i></p><p>&nbsp;</p><p>Bonjour</p>'));
		self::assertTrue($disclosure->presentInHtml('<p><i>This message was drafted with <b>AI</b>.</i></p>'));
		self::assertFalse($disclosure->presentInHtml('<p>Bonjour</p>'));
	}

	public function testTheHtmlFormIsTheLineInItalicsThenAnEmptyParagraph(): void {
		self::assertSame('<p><i>This message was drafted with AI on behalf of Zoë &lt;Z&gt; &amp; Co.</i></p><p>&nbsp;</p>',
			AiDisclosure::html($this->disclosure('en', 'Zoë <Z> & Co')->line(true)));
		self::assertSame("Line\n\nText", AiDisclosure::plain('Line', 'Text'));
	}

	public function testOurMarksAreRecognisedByAttributeOrByATitleInAnyLanguage(): void {
		$disclosure = $this->disclosure('en');
		$id = '0f8fad5b-d9cb-469f-a165-70867728950e';
		self::assertSame('KI-generiert ' . $id, $this->disclosure('de')->title($id));
		self::assertSame('人工智能生成 ' . $id, $this->disclosure('zh_CN')->title($id));
		self::assertTrue($disclosure->markedHtml('<div data-ai-generated="' . $id . '"><p>x</p></div>'));
		self::assertTrue($disclosure->markedHtml('<span title="Généré par IA ' . $id . '">x</span>'));
		self::assertTrue($disclosure->markedHtml("<span title='人工智能生成 " . $id . "'>x</span>"));
		self::assertFalse($disclosure->markedHtml('<span title="Hello ' . $id . '">x</span>'));
		self::assertFalse($disclosure->markedHtml('<span data-ai-generated="not-a-record">x</span>'));
	}
}
