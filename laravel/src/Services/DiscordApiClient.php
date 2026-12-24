<?php

namespace MetaForge\Discord\Services;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class DiscordApiClient
{
    public function __construct(
        private readonly ?string $botToken,
        private readonly string $apiBase,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            config('discord.bot_token'),
            (string) config('discord.api_base'),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getGuildMember(string $guildId, string $userId): ?array
    {
        $response = $this->send(fn (): Response => $this->request()->get("/guilds/{$guildId}/members/{$userId}"));

        // Only when it is the member that is unknown. A wrong guild id is a 404 as well, and is not "everybody has left".
        if ($response->status() === 404) {
            $code = $response->json('code');

            if ($code === null || in_array((int) $code, [DiscordApiException::UNKNOWN_MEMBER, DiscordApiException::UNKNOWN_USER], true)) {
                return null;
            }
        }

        return $this->decode($response);
    }

    /**
     * @param  list<string>  $roleIds
     * @return array<string, mixed>
     */
    public function modifyGuildMemberRoles(string $guildId, string $userId, array $roleIds): array
    {
        $response = $this->send(fn (): Response => $this->request()->patch("/guilds/{$guildId}/members/{$userId}", [
            'roles' => array_values(array_unique($roleIds)),
        ]));

        return $this->decode($response);
    }

    /**
     * @return array<string, mixed>
     */
    public function getCurrentUser(): array
    {
        $response = $this->send(fn (): Response => $this->request()->get('/users/@me'));

        return $this->decode($response);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listGuildRoles(string $guildId): array
    {
        $response = $this->send(fn (): Response => $this->request()->get("/guilds/{$guildId}/roles"));
        /** @var list<array<string, mixed>> $roles */
        $roles = $this->decode($response);

        return $roles;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createMessage(string $channelId, array $payload): array
    {
        $response = $this->send(fn (): Response => $this->request()->post("/channels/{$channelId}/messages", $payload));

        return $this->decode($response);
    }

    /**
     * @return array<string, mixed>
     */
    public function startThreadFromMessage(
        string $channelId,
        string $messageId,
        string $name,
        int $autoArchiveDurationMinutes = 1440,
    ): array {
        $response = $this->send(fn (): Response => $this->request()->post("/channels/{$channelId}/messages/{$messageId}/threads", [
            'name' => $name,
            'auto_archive_duration' => $autoArchiveDurationMinutes,
        ]));

        return $this->decode($response);
    }

    /**
     * Open (or find) the direct message channel with a user.
     *
     * @return array<string, mixed>
     */
    public function createDirectMessageChannel(string $userId): array
    {
        $response = $this->send(fn (): Response => $this->request()->post('/users/@me/channels', ['recipient_id' => $userId]));

        return $this->decode($response);
    }

    private function request(): PendingRequest
    {
        if (! $this->botToken) {
            throw new DiscordApiException('DISCORD_BOT_TOKEN is not configured.');
        }

        $retryMaxWait = max(1, (int) config('discord.api_retry_max_wait', 5));
        $apiTimeout = max(1, (int) config('discord.api_timeout', 10));
        $connectTimeout = max(1, (int) config('discord.api_connect_timeout', 5));

        return Http::baseUrl($this->apiBase)
            ->acceptJson()
            ->asJson()
            ->withToken($this->botToken, 'Bot')
            ->timeout($apiTimeout)
            ->connectTimeout($connectTimeout)
            ->retry(
                times: (int) config('discord.api_retry_times', 5),
                sleepMilliseconds: function (int $attempt, \Throwable $exception) use ($retryMaxWait) {
                    if ($exception instanceof RequestException) {
                        $response = $exception->response;

                        if ($response->status() === 429) {
                            $retryAfter = $response->header('Retry-After');

                            if (is_numeric($retryAfter) && (int) $retryAfter > $retryMaxWait) {
                                throw new DiscordApiException(
                                    'Discord API rate limited (Retry-After: '.$retryAfter.' seconds exceeds cap of '.$retryMaxWait.' seconds).',
                                    429,
                                    is_array($response->json()) ? $response->json() : null,
                                    null,
                                    (int) ceil((float) $retryAfter),
                                );
                            }

                            $seconds = is_numeric($retryAfter) ? (int) $retryAfter : min(30, $attempt * 2);

                            return max(1000, min($seconds, $retryMaxWait) * 1000);
                        }
                    }

                    return min(8000, 500 * $attempt);
                },
                when: fn (\Throwable $exception) => $exception instanceof RequestException
                    && $exception->response->status() === 429,
                throw: false,
            );
    }

    private function send(Closure $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $exception) {
            throw new DiscordApiException(
                'Could not reach Discord: '.$this->connectionFailureSummary($exception),
                0,
                null,
                $exception,
            );
        }
    }

    private function connectionFailureSummary(ConnectionException $exception): string
    {
        $message = trim($exception->getMessage());
        $firstLine = Str::before($message, "\n");

        return Str::limit($firstLine !== '' ? $firstLine : $message, 300);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        if ($response->successful()) {
            /** @var array<string, mixed> $json */
            $json = $response->json() ?? [];

            return $json;
        }

        $json = $response->json();
        $body = $response->body();

        if (is_array($json) && isset($json['message']) && is_string($json['message'])) {
            $errorMessage = 'Discord API request failed: '.$json['message'];
        } else {
            $errorMessage = 'Discord API request failed: '.Str::limit($body, 300);
        }

        throw new DiscordApiException(
            $errorMessage,
            $response->status(),
            is_array($json) ? $json : null,
            null,
            is_numeric($response->header('Retry-After')) ? (int) ceil((float) $response->header('Retry-After')) : null,
        );
    }
}
