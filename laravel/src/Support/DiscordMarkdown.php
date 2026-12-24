<?php

namespace MetaForge\Discord\Support;

class DiscordMarkdown
{
    /**
     * Text that a member wrote, on one line and without effect: a bot's message shows [words](address) as a link.
     */
    public static function plain(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return preg_replace('/([\\\\*_~`|>\[\]()#<:])/', '\\\\$1', mb_substr($text, 0, $max)) ?? '';
    }
}
