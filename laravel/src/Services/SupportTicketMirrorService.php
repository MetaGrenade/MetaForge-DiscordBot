<?php

namespace MetaForge\Discord\Services;

use Illuminate\Support\Facades\Log;
use MetaForge\Discord\Models\DiscordSupportTicketThread;
use MetaForge\Discord\Support\SupportTicketMirrorPayload;

class SupportTicketMirrorService
{
    public function __construct(
        private readonly DiscordOutboundMessenger $messenger,
    ) {}

    public function mirror(SupportTicketMirrorPayload $payload): void
    {
        if (! config('discord.support_ticket_mirror_enabled', true)) {
            return;
        }

        $channelId = (string) config('discord.support_ticket_channel_id', '');
        $webhookUrl = (string) config('discord.support_ticket_webhook_url', '');
        $useWebhook = $webhookUrl !== '' && $channelId === '';

        if ($channelId === '' && ! $useWebhook) {
            $fallback = (string) config('discord.default_webhook_url', '');
            if ($fallback === '') {
                Log::debug('Skipping support ticket mirror — no channel or webhook configured.', [
                    'ticket_id' => $payload->ticketId,
                    'kind' => $payload->kind,
                ]);

                return;
            }

            $webhookUrl = $fallback;
            $useWebhook = true;
        }

        $message = $this->buildMessagePayload($payload);

        if ($useWebhook) {
            $this->messenger->sendWebhook($webhookUrl, $message);

            return;
        }

        $threadPerTicket = (bool) config('discord.support_ticket_thread_per_ticket', false);

        if (! $threadPerTicket) {
            $this->messenger->sendToChannel($channelId, $message);

            return;
        }

        $record = DiscordSupportTicketThread::query()->firstOrCreate(
            ['ticket_id' => $payload->ticketId],
            ['channel_id' => $channelId],
        );

        if ($record->thread_id && $this->postInThread($record, $message)) {
            $record->update(['last_event_type' => $payload->kind]);

            return;
        }

        // Saved before the thread is made: if making it fails, the retry goes on from here and does not post the starter again.
        $isStarter = ! $record->starter_message_id;

        if ($isStarter) {
            $posted = $this->messenger->sendToChannel($channelId, $message);

            if (empty($posted['message_id'])) {
                return;
            }

            $record->update(['channel_id' => $channelId, 'starter_message_id' => $posted['message_id']]);
        }

        $record->update([
            'thread_id' => $this->startThread($record, $payload->ticketId),
            'last_event_type' => $payload->kind,
        ]);

        // A starter left by an earlier attempt may be about another event, so this one is still to be told. For the same event it is a
        // repeat inside the thread, which is better than an event nobody sees.
        if (! $isStarter && $record->thread_id) {
            $this->messenger->sendToThread($record->thread_id, $message);
        }
    }

    /**
     * @param  array<string, mixed>  $message
     * @return bool false when the thread is gone, and forgotten
     */
    private function postInThread(DiscordSupportTicketThread $record, array $message): bool
    {
        try {
            $this->messenger->sendToThread((string) $record->thread_id, $message);

            return true;
        } catch (DiscordApiException $exception) {
            if ($exception->discordCode() !== DiscordApiException::UNKNOWN_CHANNEL) {
                throw $exception;
            }
        }

        $record->update(['thread_id' => null, 'starter_message_id' => null]);

        return false;
    }

    private function startThread(DiscordSupportTicketThread $record, int $ticketId): ?string
    {
        $starter = (string) $record->starter_message_id;

        try {
            $thread = $this->messenger->startThreadFromMessage((string) $record->channel_id, $starter, sprintf('ticket-%d', $ticketId));
        } catch (DiscordApiException $exception) {
            // Made by an attempt whose answer never reached us. A thread has the id of the message it was started from.
            if ($exception->discordCode() === DiscordApiException::THREAD_ALREADY_CREATED) {
                return $starter;
            }

            throw $exception;
        }

        return $thread['thread_id'] !== '' ? $thread['thread_id'] : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMessagePayload(SupportTicketMirrorPayload $payload): array
    {
        $title = match ($payload->kind) {
            'opened' => 'Support ticket opened',
            'reply' => 'New support ticket reply',
            'closed' => 'Support ticket closed',
            default => 'Support ticket updated',
        };

        $fields = [
            ['name' => 'Ticket', 'value' => '#'.$payload->ticketId, 'inline' => true],
            ['name' => 'Status', 'value' => $payload->status, 'inline' => true],
        ];

        if ($payload->excerpt !== null && $payload->excerpt !== '') {
            $fields[] = ['name' => 'Excerpt', 'value' => $payload->excerpt, 'inline' => false];
        }

        $embed = [
            'title' => $title,
            'description' => mb_substr($payload->subject, 0, 256),
            'fields' => $fields,
            'color' => match ($payload->kind) {
                'opened' => 0x3498DB,
                'reply' => 0xF1C40F,
                'closed' => 0x95A5A6,
                default => 0x5865F2,
            },
        ];

        if ($payload->ticketUrl !== null && $payload->ticketUrl !== '') {
            $embed['url'] = $payload->ticketUrl;
        }

        return [
            'embeds' => [$embed],
            'allowed_mentions' => ['parse' => []],
        ];
    }
}
