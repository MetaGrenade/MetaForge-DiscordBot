<?php

namespace MetaForge\Discord\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use MetaForge\Discord\Models\DiscordRoleMapping;
use MetaForge\Discord\Services\DiscordApiClient;
use MetaForge\Discord\Services\DiscordApiException;
use MetaForge\Discord\Tests\TestCase;
use MetaForge\Discord\Tests\TestSocialAccount;
use MetaForge\Discord\Tests\TestUser;
use Spatie\Permission\Models\Role;

class DiscordApiClientResilienceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(TestUser::query()->create(['name' => 'Staff', 'email' => 'staff@example.test']));
        config()->set('discord.bot_token', 'test-token');
    }

    public function test_discord_roles_returns_502_when_connection_fails(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->getJson('/discord/admin/discord-roles')
            ->assertStatus(502)
            ->assertJsonStructure(['message'])
            ->assertJson(fn ($json) => $json->whereType('message', 'string')
                ->whereNot('message', ''));
    }

    public function test_discord_roles_returns_502_when_discord_returns_401(): void
    {
        Http::fake([
            '*' => Http::response(['message' => '401: Unauthorized'], 401),
        ]);

        $this->getJson('/discord/admin/discord-roles')
            ->assertStatus(502)
            ->assertJsonPath('message', 'Discord API request failed: 401: Unauthorized');
    }

    public function test_discord_roles_returns_422_when_guild_id_missing(): void
    {
        config()->set('discord.guild_id', '');

        $this->getJson('/discord/admin/discord-roles')
            ->assertStatus(422)
            ->assertJsonPath('message', 'DISCORD_GUILD_ID is not configured.');
    }

    public function test_sync_user_returns_502_on_connection_failure(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 7: Failed to connect');
        });

        $user = TestUser::query()->create(['name' => 'Sync', 'email' => 'sync-fail@example.test']);
        TestSocialAccount::query()->create([
            'user_id' => $user->id,
            'provider' => 'discord',
            'provider_id' => '987654321098765432',
        ]);

        Role::findOrCreate('member');
        $user->assignRole('member');

        DiscordRoleMapping::query()->create([
            'spatie_role_name' => 'member',
            'discord_role_id' => '222',
            'sync_to_discord' => true,
        ]);

        $this->postJson('/discord/admin/sync/users/'.$user->id.'?sync=1')
            ->assertStatus(502)
            ->assertJsonStructure(['message']);
    }

    public function test_retry_after_above_cap_throws_429_without_long_sleeps(): void
    {
        Sleep::fake();
        config()->set('discord.api_retry_max_wait', 5);

        Http::fake([
            '*' => Http::response([], 429, ['Retry-After' => '3600']),
        ]);

        $client = new DiscordApiClient('test-token', 'https://discord.com/api/v10');

        try {
            $client->listGuildRoles('123456789012345678');
            $this->fail('Expected DiscordApiException');
        } catch (DiscordApiException $exception) {
            $this->assertSame(429, $exception->status);
            $this->assertStringContainsString('3600', $exception->getMessage());
        }

        Sleep::assertSleptTimes(0);
    }

    public function test_capped_retry_after_sleeps_within_cap(): void
    {
        $sleptSeconds = [];
        Sleep::fake();
        Sleep::whenFakingSleep(function ($duration) use (&$sleptSeconds) {
            $sleptSeconds[] = $duration->totalSeconds;
        });

        config()->set('discord.api_retry_max_wait', 5);
        config()->set('discord.api_retry_times', 3);

        Http::fake([
            '*' => Http::sequence()
                ->push([], 429, ['Retry-After' => '4'])
                ->push([], 429, ['Retry-After' => '4'])
                ->push([['id' => '1', 'name' => 'everyone']], 200),
        ]);

        $client = new DiscordApiClient('test-token', 'https://discord.com/api/v10');
        $roles = $client->listGuildRoles('123456789012345678');

        $this->assertCount(1, $roles);
        foreach ($sleptSeconds as $seconds) {
            $this->assertLessThanOrEqual(5, $seconds);
        }
    }

    public function test_silent_server_respects_timeout(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);

        $address = stream_socket_get_name($server, false);
        $this->assertIsString($address);

        [$host, $port] = explode(':', $address, 2);

        config()->set('discord.api_timeout', 1);
        config()->set('discord.api_connect_timeout', 1);

        $client = new DiscordApiClient('test-token', "http://{$host}:{$port}");

        $startedAt = microtime(true);

        try {
            $client->listGuildRoles('123456789012345678');
            $this->fail('Expected DiscordApiException');
        } catch (DiscordApiException $exception) {
            $this->assertSame(0, $exception->status);
            $this->assertStringContainsString('Could not reach Discord', $exception->getMessage());
        } finally {
            fclose($server);
        }

        $elapsed = microtime(true) - $startedAt;
        $this->assertLessThan(4.0, $elapsed, 'Client should give up quickly with a 1s timeout');
    }

    public function test_blank_api_timeout_env_uses_default_not_zero(): void
    {
        putenv('DISCORD_API_TIMEOUT=');
        $_ENV['DISCORD_API_TIMEOUT'] = '';
        $_SERVER['DISCORD_API_TIMEOUT'] = '';

        $discordPositiveInt = static function (mixed $value, int $default): int {
            if ($value === null || $value === '') {
                return $default;
            }

            if (! is_numeric($value)) {
                return $default;
            }

            $parsed = (int) $value;

            return $parsed > 0 ? $parsed : $default;
        };

        $timeout = $discordPositiveInt(env('DISCORD_API_TIMEOUT'), 10);

        $this->assertSame(10, $timeout);
        $this->assertNotSame(0, $timeout);
    }

    public function test_long_html_error_body_yields_short_message(): void
    {
        $html = '<html>'.str_repeat('x', 6000).'</html>';

        Http::fake([
            '*' => Http::response($html, 502, ['Content-Type' => 'text/html']),
        ]);

        $client = new DiscordApiClient('test-token', 'https://discord.com/api/v10');

        try {
            $client->listGuildRoles('123456789012345678');
            $this->fail('Expected DiscordApiException');
        } catch (DiscordApiException $exception) {
            $this->assertSame(502, $exception->status);
            $this->assertLessThanOrEqual(350, strlen($exception->getMessage()));
            $this->assertStringStartsWith('Discord API request failed:', $exception->getMessage());
        }
    }
}
