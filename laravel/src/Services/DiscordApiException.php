<?php

namespace MetaForge\Discord\Services;

use RuntimeException;
use Throwable;

class DiscordApiException extends RuntimeException
{
    /** Discord JSON error codes (https://discord.com/developers/docs/topics/opcodes-and-status-codes#json). */
    public const UNKNOWN_CHANNEL = 10003;

    public const UNKNOWN_MEMBER = 10007;

    public const UNKNOWN_USER = 10013;

    public const CANNOT_MESSAGE_USER = 50007;

    public const THREAD_ALREADY_CREATED = 160004;

    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?array $body = null,
        ?Throwable $previous = null,
        /** Seconds to wait before trying again, when Discord (or our own limiter) said so. */
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public function discordCode(): ?int
    {
        $code = $this->body['code'] ?? null;

        return is_numeric($code) ? (int) $code : null;
    }

    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }

    /**
     * Whether trying the same request again cannot help (bad token, missing permission, unknown channel...). Repeating those also
     * counts towards Discord's invalid-request limit, which ends in a temporary ban of the server's address.
     */
    public function isPermanent(): bool
    {
        return in_array($this->status, [400, 401, 403, 404], true);
    }
}
