<?php

namespace MetaForge\Discord\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MetaForge\Discord\Services\DiscordMemberLookupService;
use MetaForge\Discord\Support\DiscordSnowflake;

class BotMemberController
{
    public function linkStatus(Request $request, DiscordMemberLookupService $lookup): JsonResponse
    {
        $data = $request->validate([
            'discord_user_id' => ['required', 'string', DiscordSnowflake::RULE],
        ]);

        return response()->json($lookup->linkStatus($data['discord_user_id']));
    }

    public function roles(Request $request, DiscordMemberLookupService $lookup): JsonResponse
    {
        $data = $request->validate([
            'discord_user_id' => ['required', 'string', DiscordSnowflake::RULE],
        ]);

        return response()->json($lookup->rolesForDiscordMember($data['discord_user_id']));
    }
}
