<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Http;

/**
 * Marks a controller method that may run while the administrator chose shared AI. Every other method of the app answers
 * 403 in that mode (SharedAiGate): a new route starts closed (deny by default, ASVS 5.0 V8.2.1). Writes, history, workflow
 * engines and the development-only apps carry no mark.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class SharedAiRoute {
}
