<?php

namespace MetaForge\Discord\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use MetaForge\Discord\Support\DiscordObservability;
use MetaForge\Discord\Support\DiscordStructuredLog;

class DiscordOutboundMessenger
{
    public function __construct(
        private readonly DiscordApiClient $api,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  Discord message or webhook body
     * @return array{message_id?: string, channel_id?: string}
     */
    public function sendToChannel(string $channelId, array $payload): array
    {
        $payload = $this->withoutPings($payload);

        return $this->withOutboundLimit(function () use ($channelId, $payload) {
            $response = $this->api->createMessage($channelId, $payload);

            $result = [
                'message_id' => isset($response['id']) ? (string) $response['id'] : null,
                'channel_id' => isset($response['channel_id']) ? (string) $response['channel_id'] : $channelId,
            ];

            DiscordStructuredLog::info('discord.outbound.post', [
                'transport' => 'bot_api',
                'channel_id' => $result['channel_id'],
                'message_id' => $result['message_id'],
            ]);
            DiscordObservability::recordCounter('discord.outbound.post', [
                'transport' => 'bot_api',
            ]);

            return $result;
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function sendToThread(string $threadId, array $payload): array
    {
        return $this->sendToChannel($threadId, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function sendWebhook(string $webhookUrl, array $payload): void
    {
        $payload = $this->withoutPings($payload);

        $this->withOutboundLimit(function () use ($webhookUrl, $payload) {
            // Whoever has a webhook's address can post with it. The HTTP client puts the address in its connection errors, and an error
            // ends up in logs and in failed_jobs, so none of its exceptions leave this method.
            try {
                $response = Http::asJson()
                    ->timeout(max(1, (int) config('discord.api_timeout', 10)))
                    ->connectTimeout(max(1, (int) config('discord.api_connect_timeout', 5)))
                    ->post($webhookUrl, $payload);
            } catch (ConnectionException) {
                throw new DiscordApiException('Could not reach the Discord webhook.');
            }

            if (! $response->successful()) {
                $json = $response->json();
                $retryAfter = $response->header('Retry-After');

                throw new DiscordApiException(
                    'Discord webhook request failed with HTTP '.$response->status().'.',
                    $response->status(),
                    is_array($json) ? $json : null,
                    null,
                    is_numeric($retryAfter) ? (int) ceil((float) $retryAfter) : null,
                );
            }

            DiscordStructuredLog::info('discord.outbound.post', [
                'transport' => 'webhook',
                'webhook_host' => parse_url($webhookUrl, PHP_URL_HOST),
            ]);
            DiscordObservability::recordCounter('discord.outbound.post', [
                'transport' => 'webhook',
            ]);
        });
    }

    /**
     * Send a direct message. Whether the user accepts one is up to their privacy settings.
     *
     * @param  array<string, mixed>  $payload
     * @return bool false when the user takes no messages from the bot
     */
    public function sendDirectMessage(string $discordUserId, array $payload): bool
    {
        // Only a webhook can say who it speaks as.
        unset($payload['username'], $payload['avatar_url']);

        try {
            $channel = $this->api->createDirectMessageChannel($discordUserId);
            $this->sendToChannel((string) ($channel['id'] ?? ''), $payload);
        } catch (DiscordApiException $exception) {
            if ($exception->discordCode() === DiscordApiException::CANNOT_MESSAGE_USER) {
                return false;
            }

            throw $exception;
        }

        return true;
    }

    /**
     * @return array{thread_id: string}
     */
    public function startThreadFromMessage(string $channelId, string $messageId, string $threadName): array
    {
        return $this->withOutboundLimit(function () use ($channelId, $messageId, $threadName) {
            $response = $this->api->startThreadFromMessage(
                $channelId,
                $messageId,
                mb_substr($threadName, 0, 100),
                (int) config('discord.support_ticket_thread_auto_archive_minutes', 1440),
            );

            return [
                'thread_id' => (string) ($response['id'] ?? ''),
            ];
        });
    }

    /**
     * Titles, names and excerpts are written by members. Nobody is pinged by them unless the caller says who may be.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withoutPings(array $payload): array
    {
        return $payload + ['allowed_mentions' => ['parse' => []]];
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function withOutboundLimit(callable $callback): mixed
    {
        $key = 'discord-outbound';
        $maxAttempts = (int) config('discord.outbound_rate_limit_per_minute', 30);

        $executed = RateLimiter::attempt(
            $key,
            $maxAttempts,
            function () use ($callback) {
                return $callback();
            },
            60,
        );

        if ($executed === false) {
            throw new DiscordApiException(
                'Discord outbound rate limit exceeded.',
                429,
                null,
                null,
                max(1, RateLimiter::availableIn($key)),
            );
        }

        return $executed;
    }
}
