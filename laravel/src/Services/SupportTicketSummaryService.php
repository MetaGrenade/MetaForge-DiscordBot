<?php

namespace MetaForge\Discord\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use MetaForge\Discord\Support\DiscordMarkdown;

/**
 * What the staff command `/ticket` answers: the ticket's subject and state and where to open it. Never what was written in it, nor by whom.
 */
class SupportTicketSummaryService
{
    /**
     * @return string|null null when there is no such ticket
     */
    public function summarize(int $ticketId): ?string
    {
        $ticketClass = config('discord.support_ticket_model');

        if (! is_string($ticketClass) || ! is_subclass_of($ticketClass, Model::class)) {
            return sprintf('Ticket #%d: open the support desk for details.', $ticketId);
        }

        $ticket = $ticketClass::query()->find($ticketId);

        if (! $ticket instanceof Model) {
            return null;
        }

        $lines = [sprintf('**Ticket #%d**: %s', $ticketId, $this->plain($ticket->getAttribute('subject'), 200) ?? '(no subject)')];

        foreach (['status' => 'Status', 'priority' => 'Priority'] as $attribute => $label) {
            $value = $this->plain($ticket->getAttribute($attribute), 60);

            if ($value !== null) {
                $lines[] = "{$label}: {$value}";
            }
        }

        $url = $this->url($ticketId);

        if ($url !== null) {
            $lines[] = "<{$url}>";
        }

        return implode("\n", $lines);
    }

    private function url(int $ticketId): ?string
    {
        $template = (string) config('discord.support_ticket_url_template', '');

        if ($template !== '') {
            return str_replace('{id}', (string) $ticketId, $template);
        }

        return Route::has('acp.support.tickets.show') ? route('acp.support.tickets.show', $ticketId) : null;
    }

    /**
     * One line of text that Discord shows as it was typed: a member wrote the subject, and could otherwise dress a link up as another.
     */
    private function plain(mixed $value, int $max): ?string
    {
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

        if (! is_scalar($value)) {
            return null;
        }

        return DiscordMarkdown::plain((string) $value, $max) ?: null;
    }
}
