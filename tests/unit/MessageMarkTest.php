<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

require_once __DIR__ . '/SignedRecords.php';

use OCA\FadenstackAgent\Providers\EngineProvenance;
use OCA\FadenstackAgent\Providers\MessageMark;
use OCA\FadenstackAgent\Service\FileProvenance;
use OCA\FadenstackAgent\Service\Problem;
use PHPUnit\Framework\TestCase;

final class MessageMarkTest extends TestCase {
	use SignedRecords;

	private const ID = '0f8fad5b-d9cb-469f-a165-70867728950e';
	private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	private function refused(callable $call, int $status): Problem {
		try {
			$call();
		} catch (Problem $error) {
			self::assertSame($status, $error->status, $error->getMessage());
			return $error;
		}
		self::fail('Expected a refusal.');
	}

	public function testOnlyTheTextsHashLeavesNextcloudAndTheVerifiedRecordsIdIsKept(): void {
		[$signed, $anchors] = $this->signedRecord(self::ID);
		$mark = (new MessageMark(new EngineProvenance($this->cloudApi($signed, $anchors))))->sign("Hello Bob,\n\nsee you at three.", 'generated', self::TOKEN);
		self::assertSame(self::ID, $mark['id']);
		self::assertSame('generated', $mark['editKind']);
		self::assertSame(['content_sha256' => hash('sha256', FileProvenance::normalizeText("Hello Bob,\n\nsee you at three.")), 'media_type' => 'text/plain', 'edit_kind' => 'generated'], $this->posted[0]['json']);
		self::assertStringNotContainsString('Bob', json_encode($this->posted));
		self::assertSame(self::ID, json_decode($mark['record'], true)['record']['id']);
		self::assertSame('provenance/v1', json_decode($mark['record'], true)['contract']);
	}

	public function testASignerOtherThanThePinnedOneIsRefusedAndNothingIsMarked(): void {
		[$signed] = $this->signedRecord(self::ID);
		[, $otherAnchors] = $this->signedRecord(self::ID);
		$error = $this->refused(fn () => (new MessageMark(new EngineProvenance($this->cloudApi($signed, $otherAnchors))))->sign('Text', 'generated', self::TOKEN), 503);
		self::assertStringContainsString('Nothing was saved or sent', $error->getMessage());
	}

	public function testARecordOfAnotherKindOrWithoutAUuidIsRefused(): void {
		[$signed, $anchors] = $this->signedRecord(self::ID, 'rewritten');
		$this->refused(fn () => (new MessageMark(new EngineProvenance($this->cloudApi($signed, $anchors))))->sign('Text', 'generated', self::TOKEN), 503);
		[$signed, $anchors] = $this->signedRecord('record-1');
		$this->refused(fn () => (new MessageMark(new EngineProvenance($this->cloudApi($signed, $anchors))))->sign('Text', 'generated', self::TOKEN), 503);
	}

	public function testWithoutASignInOrForExemptTextNothingIsSigned(): void {
		[$signed, $anchors] = $this->signedRecord(self::ID);
		$marks = new MessageMark(new EngineProvenance($this->cloudApi($signed, $anchors)));
		$this->refused(fn () => $marks->sign('Text', 'generated', ''), 401);
		$this->refused(fn () => $marks->sign('Text', 'translated', self::TOKEN), 400);
		self::assertSame([], $this->posted);
	}

	public function testEditKindsAreTheSdksAndOnlyGeneratedRewrittenAndSummarisedAreMarked(): void {
		self::assertSame('generated', MessageMark::kind(null));
		foreach (['generated', 'rewritten', 'summarised'] as $kind) {
			self::assertTrue(MessageMark::marked(MessageMark::kind($kind)));
		}
		foreach (['translated', 'corrected', 'formatted', 'extracted'] as $kind) {
			self::assertFalse(MessageMark::marked(MessageMark::kind($kind)));
		}
		$this->refused(fn () => MessageMark::kind('dictated'), 400);
		$this->refused(fn () => MessageMark::kind(['generated']), 400);
	}

	public function testHtmlIsWrappedAsTheSdkWrapsIt(): void {
		self::assertSame('<p><span data-ai-generated="' . self::ID . '" title="AI-generated ' . self::ID . '">Hi<br>there</span></p>',
			MessageMark::wrap('<p>Hi<br>there</p>', self::ID, 'AI-generated ' . self::ID));
		self::assertSame('<div data-ai-generated="' . self::ID . '" title="&quot;x&quot; &lt;y&gt;"><p>One</p><p>Two</p></div>',
			MessageMark::wrap('<p>One</p><p>Two</p>', self::ID, '"x" <y>'));
		self::assertSame([self::ID], MessageMark::recordIds('<p><span data-ai-generated="' . strtoupper(self::ID) . '">x</span></p><div data-ai-generated=\'' . self::ID . '\'></div>'));
		self::assertSame([], MessageMark::recordIds('<p data-ai-generated="record-1">x</p>'));
	}

	public function testTalksReferenceCarriesTheRecordOrElseTheProposal(): void {
		self::assertSame('faden-' . self::ID, MessageMark::reference(['id' => self::ID], str_repeat('a', 48)));
		self::assertSame('faden-' . str_repeat('a', 48), MessageMark::reference(null, str_repeat('a', 48)));
		self::assertLessThanOrEqual(64, strlen(MessageMark::reference(null, str_repeat('a', 48))), 'Talk keeps 64 characters.');
	}
}
