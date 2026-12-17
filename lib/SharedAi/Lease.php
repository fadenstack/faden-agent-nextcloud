<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\SharedAi;

/** One running answer's slot. */
final class Lease {
	public function __construct(
		public readonly int $slot,
		public readonly string $id,
		public int $renewedAt,
	) {
	}
}
