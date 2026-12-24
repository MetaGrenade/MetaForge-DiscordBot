<?php

namespace MetaForge\Discord\Tests;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use MetaForge\Discord\DiscordServiceProvider;
use MetaForge\Discord\Models\DiscordRoleMapping;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            DiscordServiceProvider::class,
            PermissionServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        config()->set('auth.defaults.guard', 'web');
        config()->set('discord.admin_middleware', ['api']);
        config()->set('discord.user_middleware', ['api']);
        config()->set('discord.user_model', TestUser::class);
        config()->set('discord.social_account_model', TestSocialAccount::class);
        config()->set('discord.role_sync_enabled', true);
        config()->set('discord.guild_id', '123456789012345678');
        config()->set('discord.preserve_unmapped_roles', true);
        config()->set('permission.models.role', Role::class);
        config()->set('permission.models.permission', Permission::class);
        config()->set('permission.testing', true);
    }

    /**
     * Post to a bot route the way the gateway bot does.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function signedPost(string $path, array $payload): TestResponse
    {
        config()->set('discord.bot_shared_secret', 'secret');

        $body = json_encode([...$payload, 'request_id' => Str::uuid()->toString()], JSON_THROW_ON_ERROR);

        return $this->sendSigned($path, $body, (string) time());
    }

    protected function sendSigned(string $path, string $body, string $timestamp): TestResponse
    {
        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DISCORD_BOT_TIMESTAMP' => $timestamp,
            'HTTP_X_DISCORD_BOT_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, 'secret'),
        ], $body);
    }

    /**
     * A user with a linked Discord account. No events: they would queue the sync that a test wants to look at.
     */
    protected function linkedUser(string $discordUserId, string $name = 'Member'): TestUser
    {
        $user = TestUser::query()->create(['name' => $name, 'email' => $discordUserId.'@example.test']);

        TestSocialAccount::withoutEvents(fn () => TestSocialAccount::query()->create([
            'user_id' => $user->id,
            'provider' => 'discord',
            'provider_id' => $discordUserId,
        ]));

        return $user;
    }

    protected function map(string $role, string $discordRoleId, bool $toDiscord = true, bool $fromDiscord = false): DiscordRoleMapping
    {
        Role::findOrCreate($role);

        return DiscordRoleMapping::query()->create([
            'spatie_role_name' => $role,
            'discord_role_id' => $discordRoleId,
            'sync_to_discord' => $toDiscord,
            'sync_from_discord' => $fromDiscord,
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/migrations');
    }
}
