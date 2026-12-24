<?php

namespace MetaForge\Discord\Tests\Feature;

use Illuminate\Support\Facades\Gate;
use MetaForge\Discord\Tests\TestCase;
use MetaForge\Discord\Tests\TestUser;

class RouteProtectionTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        if ($this->name() !== 'test_admin_routes_are_closed_until_the_host_opens_them') {
            return;
        }

        $defaults = require __DIR__.'/../../config/discord.php';

        $app['config']->set('discord.admin_middleware', $defaults['admin_middleware']);
        $app['config']->set('discord.user_middleware', $defaults['user_middleware']);
    }

    public function test_admin_routes_are_closed_until_the_host_opens_them(): void
    {
        $this->getJson('/discord/admin/role-mappings')->assertUnauthorized();

        $user = TestUser::query()->create(['name' => 'A', 'email' => 'a@example.test']);
        $this->actingAs($user)->getJson('/discord/admin/role-mappings')->assertForbidden();

        Gate::define('manage-discord', fn (TestUser $candidate) => $candidate->is($user));
        $this->getJson('/discord/admin/role-mappings')->assertOk();
    }

    public function test_a_host_that_still_has_the_old_api_only_list_is_not_open_to_guests(): void
    {
        $this->getJson('/discord/admin/role-mappings')->assertUnauthorized();
        $this->postJson('/discord/admin/sync/failures/retry')->assertUnauthorized();
        $this->getJson('/discord/user/notification-preferences')->assertUnauthorized();
    }

    public function test_a_bot_request_is_accepted_once(): void
    {
        config()->set('discord.bot_shared_secret', 'secret');
        $body = json_encode(['type' => 'bot.heartbeat'], JSON_THROW_ON_ERROR);
        $timestamp = (string) time();

        $this->sendSigned('/discord/bot/events', $body, $timestamp)->assertOk();
        $this->sendSigned('/discord/bot/events', $body, $timestamp)->assertConflict();
        $this->sendSigned('/discord/bot/events', $body, $timestamp.'x')->assertUnauthorized();
    }
}
