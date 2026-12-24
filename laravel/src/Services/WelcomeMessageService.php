<?php

namespace MetaForge\Discord\Services;

use MetaForge\Discord\Support\DiscordMarkdown;

class WelcomeMessageService
{
    public function __construct(
        private readonly DiscordOutboundMessenger $messenger,
        private readonly DiscordMemberLookupService $members,
    ) {}

    public function sendForMember(string $discordUserId): void
    {
        if (! config('discord.welcome_enabled', false)) {
            return;
        }

        $channelId = (string) config('discord.welcome_channel_id', '');
        if ($channelId === '') {
            return;
        }

        $linkedOnly = (bool) config('discord.welcome_linked_only', true);
        $link = $this->members->linkStatus($discordUserId);

        if ($linkedOnly && ! $link['linked']) {
            return;
        }

        $template = (string) config(
            'discord.welcome_message_template',
            'Welcome <@{discord_user_id}> — link your MetaForge account via Discord OAuth on the site.',
        );

        $content = str_replace(
            ['{discord_user_id}', '{user_id}', '{user_name}'],
            [
                $discordUserId,
                isset($link['user']['id']) ? (string) $link['user']['id'] : '',
                DiscordMarkdown::plain($link['user']['name'] ?? '', 100) ?: 'there',
            ],
            $template,
        );

        $this->messenger->sendToChannel($channelId, [
            'content' => mb_substr($content, 0, 2000),
            'allowed_mentions' => ['users' => [$discordUserId]],
        ]);
    }
}
