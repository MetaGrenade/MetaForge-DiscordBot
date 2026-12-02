<?php

namespace MetaForge\Discord\Services;

use RuntimeException;
use Throwable;

class DiscordApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?array $body = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }
}