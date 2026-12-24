<?php

namespace MetaForge\Discord\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MetaForge\Discord\Jobs\NotifyDiscordSupportTicketJob;
use MetaForge\Discord\Services\DiscordStaffAccessService;
use MetaForge\Discord\Services\SupportTicketEventExtractor;
use MetaForge\Discord\Services\SupportTicketSummaryService;
use MetaForge\Discord\Support\DiscordSnowflake;

class SupportTicketBotController
{
    public function ingest(Request $request, SupportTicketEventExtractor $extractor): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'ticket_id' => ['required', 'integer', 'min:1'],
            'kind' => ['nullable', 'string', 'in:opened,reply,updated,closed'],
            'subject' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'max:64'],
            'url' => ['nullable', 'string', 'url:http,https', 'max:2048'],
            'excerpt' => ['nullable', 'string', 'max:500'],
            'user_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $payload = $extractor->fromWebhook($data);
        if ($payload === null) {
            return response()->json(['ok' => false, 'message' => 'Invalid payload.'], 422);
        }

        NotifyDiscordSupportTicketJob::dispatch($payload);

        return response()->json(['ok' => true, 'queued' => true]);
    }

    public function summary(
        Request $request,
        DiscordStaffAccessService $staff,
        SupportTicketSummaryService $tickets,
    ): JsonResponse {
        $data = $request->validate([
            'discord_user_id' => ['required', 'string', DiscordSnowflake::RULE],
            'ticket_id' => ['required', 'integer', 'min:1'],
            'member_role_ids' => ['nullable', 'array', 'max:250'],
            'member_role_ids.*' => ['string', 'max:32'],
        ]);

        /** @var list<string> $roleIds */
        $roleIds = array_values(array_map(strval(...), $data['member_role_ids'] ?? []));

        if (! $staff->canAccessSupportTools($data['discord_user_id'], $roleIds)) {
            return response()->json(['ok' => false, 'message' => 'Forbidden.'], 403);
        }

        $summary = $tickets->summarize((int) $data['ticket_id']);

        if ($summary === null) {
            return response()->json(['ok' => false, 'message' => 'There is no ticket with that number.'], 404);
        }

        return response()->json(['ok' => true, 'ticket_id' => (int) $data['ticket_id'], 'summary' => $summary]);
    }
}
