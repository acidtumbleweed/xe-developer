<?php

namespace XeDeveloper;

use XeAgent\Client\XeAgentError;

require_once __DIR__ . '/../lib/XeAgent.php';

/** An assistant request that didn't work, with the HTTP status for the page and a message for the person. */
final class AiError extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400, public readonly string $type = '')
    {
        parent::__construct($message);
    }

    public static function From(XeAgentError $e): self
    {
        $message = match ($e->type) {
            'pending' => 'Allow xe-developer in xe-agent first (it\'s waiting in its window).',
            'blocked' => 'xe-developer is blocked in xe-agent.',
            'rejected' => 'You said no in xe-agent: nothing was asked.',
            'not_confirmed' => 'Nobody answered xe-agent\'s question in time.',
            'app_limit', 'no_capacity' => $e->getMessage() . ($e->resetsAt ? ' (Budgets start again ' . date('H:i', strtotime($e->resetsAt) ?: time()) . '.)' : ''),
            'unavailable' => 'xe-agent stopped answering: is it still running?',
            default => $e->getMessage(),
        };
        $status = match ($e->type) {
            'pending', 'blocked', 'rejected' => 403,
            'not_confirmed' => 408,
            'app_limit', 'no_capacity' => 429,
            'unavailable' => 503,
            default => 502,
        };
        return new self($message, $status, $e->type);
    }
}
