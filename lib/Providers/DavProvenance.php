<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\FileProvenance;
use OCA\FadenstackAgent\Service\Problem;

/**
 * The record id of a marked calendar event, task or contact, as Files' `ai-record-id`: signed at commit time, here, by
 * EngineProvenance::signContent (the person's short cloud token request-local and never journaled, the signer's anchors
 * pinned, its signature verified), over the hash of the approved data without any record-id line, normalised as Files'
 * text hash is. A signer failure saves nothing, as Files refuses a write it cannot sign.
 */
class DavProvenance {
	public function __construct(
		private EngineProvenance $signer,
		private Configuration $configuration,
	) {
	}

	/**
	 * The bytes to save and the record id put into them (null when marking is off, as Files' switch turns it off).
	 *
	 * @param string $media `text/calendar` or `text/vcard`
	 * @param string $kind `generated` for a create, `rewritten` for an edit (Files' kinds for a new and a replaced text)
	 * @return array{content: string, recordId: ?string}
	 */
	public function mark(string $data, string $media, string $kind, #[\SensitiveParameter] string $token): array {
		if (!in_array($media, ['text/calendar', 'text/vcard'], true) || !in_array($kind, ['generated', 'rewritten'], true)) {
			throw new Problem('Unsupported entry marking.', 400);
		}
		$base = DavMark::withoutRecord($data);
		if (!$this->configuration->fileProvenanceEnabled()) {
			return ['content' => $base, 'recordId' => null];
		}
		if ($token === '') {
			throw new Problem('Reload the page and sign in before saving a marked entry. Nothing was saved.', 401);
		}
		try {
			$signed = $this->signer->signContent($media, FileProvenance::normalizeText($base), $kind, $token);
		} catch (Problem $error) {
			// The signer's own words name engine actions; the outcome here is the same: nothing was written.
			throw new Problem($error->status === 503 ? 'A signed origin record could not be obtained or verified. Nothing was saved.' : $error->getMessage(), $error->status);
		}
		$id = $signed['record']->id;
		return ['content' => DavMark::withRecord($base, $id), 'recordId' => $id];
	}
}
