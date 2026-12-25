<?php

namespace App\Library\Assistant\Tools\Calling;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\Redactor;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Voice\CallingAuthority;
use App\Models\BusinessVoiceCall;
use App\Models\Contacts;
use Illuminate\Support\Str;

/**
 * Call records this person may see, with the same rules as the call screens: an inbound call only for someone it rang
 * or who answered it. It never places a call; the link opens the contact, where the dialer is.
 */
final class CallHistoryTool extends BaseRead
{
    protected const KEY = 'call_history';

    protected const TITLE = 'Call history';

    protected const MODULE = 'calling';

    protected const PERMISSIONS = ['view_contact'];

    public function description(): string
    {
        return 'Search calls. args: missed (true = unanswered incoming calls), contact (name or phone), days (default 14). To call someone back, open the contact; calls are never placed from chat.';
    }

    public function rules(): array
    {
        return ['missed' => ['nullable', 'boolean'], 'contact' => ['nullable', 'string', 'max:80'], 'days' => ['nullable', 'integer', 'min:1', 'max:365']];
    }

    public function available(AssistantContext $context): bool
    {
        return parent::available($context) && app(CallingAuthority::class)->mayCall($context->user, $context->business);
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $userId = (int) $context->user->id;
        $query = BusinessVoiceCall::query()->where('business_id', $context->business->id)->whereIn('kind', ['customer', 'inbound'])
            ->where('created_at', '>=', now()->subDays((int) ($args['days'] ?? 14)))
            ->where(fn ($q) => $q->where('kind', 'customer')->orWhere('answered_by_user_id', $userId)->orWhereHas('legs', fn ($l) => $l->where('user_id', $userId)));

        if (! empty($args['missed'])) {
            $query->where('kind', 'inbound')->whereNull('answered_at')->whereIn('status', [BusinessVoiceCall::STATUS_ENDED, BusinessVoiceCall::STATUS_FAILED]);
        }

        if (! empty($args['contact'])) {
            $query->where('contact_id', $this->contactOrRefuse($context, $this->oneContact($context, (string) $args['contact'])['uid'])->id);
        }

        $calls = $query->orderByDesc('id')->limit(100)->get();
        $contacts = Contacts::query()->where('business_id', $context->business->id)->whereIn('id', $calls->pluck('contact_id')->filter())->get()->keyBy('id');
        $rows = [];
        $links = [];

        foreach ($calls as $call) {
            $contact = $call->contact_id === null ? null : $contacts->get($call->contact_id);

            if ($contact !== null) {
                try {
                    $contact = $this->contactOrRefuse($context, (string) $contact->uid);
                } catch (\App\Library\Assistant\AssistantActionRefused) {
                    continue; // another location's contact
                }
            }

            $who = $contact === null ? ((string) $call->caller_number ?: 'Unknown number') : (trim((string) $contact->getFullName(null)) ?: (string) $contact->phone);
            $missed = $call->kind === 'inbound' && $call->answered_at === null;
            $rows[] = [$who, $call->kind === 'inbound' ? ($missed ? 'Missed' : 'Incoming') : 'Outgoing', $call->created_at?->diffForHumans() ?? '', $call->duration_seconds ? $call->duration_seconds . ' s' : '—', (string) $call->wrapup_note];

            if ($contact !== null && count($links) < 5 && ($url = $this->url($context, 'customer.workspaces.businesses.people.show', [$contact->uid])) !== null) {
                $links[$contact->id] = ['label' => 'Call back ' . $who, 'url' => $url];
            }

            if (count($rows) >= 15) {
                break;
            }
        }

        return new ToolResult(
            $this->key(),
            // No names or numbers go to the model: what happened and the notes staff wrote, redacted.
            ['count' => count($rows), 'calls' => array_map(fn (array $r): array => ['type' => $r[1], 'when' => $r[2], 'length' => $r[3], 'note' => Str::limit(Redactor::text($r[4]), 120)], $rows)],
            [['label' => ! empty($args['missed']) ? 'Missed calls' : 'Calls', 'value' => (string) count($rows)]],
            array_values($links),
            ['Calls are not recorded or transcribed; only the notes written after a call are available.'],
            blocks: Blocks::list(Blocks::table(['Who', 'Type', 'When', 'Length', 'Note'], $rows, 'Calls')),
        );
    }
}
