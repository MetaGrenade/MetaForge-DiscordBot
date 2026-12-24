<?php

namespace MetaForge\Discord\Models;

use Illuminate\Database\Eloquent\Model;

class DiscordSyncFailure extends Model
{
    public const OPERATION_OUTBOUND_ROLE_SYNC = 'outbound_role_sync';

    public const OPERATION_INBOUND_ROLE_SYNC = 'inbound_role_sync';

    protected $fillable = [
        'operation',
        'user_id',
        'discord_user_id',
        'guild_id',
        'payload',
        'error',
        'attempts',
        'last_failed_at',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'last_failed_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * Record a failure. A member has one open row for each operation: failing again updates it and counts up its attempts.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function record(
        string $operation,
        string $error,
        ?int $userId = null,
        ?string $discordUserId = null,
        ?string $guildId = null,
        array $payload = [],
    ): self {
        $failure = $userId === null && $discordUserId === null ? null : self::query()
            ->whereNull('resolved_at')
            ->where('operation', $operation)
            ->where('user_id', $userId)
            ->where('discord_user_id', $discordUserId)
            ->where('guild_id', $guildId)
            ->first();

        $failure ??= new self([
            'operation' => $operation,
            'user_id' => $userId,
            'discord_user_id' => $discordUserId,
            'guild_id' => $guildId,
        ]);

        $failure->fill([
            'payload' => $payload === [] ? null : $payload,
            'error' => mb_substr($error, 0, 2000),
            'attempts' => (int) $failure->attempts + 1,
            'last_failed_at' => now(),
        ])->save();

        return $failure;
    }

    /**
     * The operation has worked for this user since, so what failed before is settled.
     */
    public static function resolveOpen(string $operation, int $userId): void
    {
        self::query()
            ->whereNull('resolved_at')
            ->where('operation', $operation)
            ->where('user_id', $userId)
            ->update(['resolved_at' => now()]);
    }

    public function markResolved(): void
    {
        $this->forceFill(['resolved_at' => now()])->save();
    }
}
