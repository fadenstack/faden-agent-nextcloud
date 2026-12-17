<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Middleware;

/** A route without #[SharedAiRoute] while shared AI is chosen. Turned into a 403 by SharedAiGate. */
final class SharedAiUnavailable extends \Exception {
}
