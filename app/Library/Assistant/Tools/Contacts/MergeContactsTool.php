<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\RefusesInDemo;
use App\Library\Contacts\ContactMerger;
use App\Library\Contacts\MergeRefused;
use App\Models\Contacts;
use App\Models\CustomFieldDefinition;

/** Two contacts into one, shown field by field first. Cannot be undone. */
final class MergeContactsTool extends BaseAction
{
    use RefusesInDemo;

    protected const KEY = 'merge_contacts';

    protected const TITLE = 'Merge two contacts';

    protected const MODULE = 'contacts';

    protected const RISK = Risk::High;

    protected const PERMISSIONS = ['view_contact', 'update_contact', 'delete_contact'];

    public function __construct(private readonly ContactMerger $merger)
    {
    }

    public function description(): string
    {
        return 'Merge duplicate contacts. args: keep (name, phone or handle of the record to keep), merge (the other one), prefer_other (array of field names where the other record wins: first_name, last_name, email, company, notes).';
    }

    public function rules(): array
    {
        return ['keep' => ['required', 'string', 'max:80'], 'merge' => ['required', 'string', 'max:80'], 'prefer_other' => ['nullable', 'array', 'max:10'], 'prefer_other.*' => ['string', 'max:40']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();
        $keep = $this->contactOrRefuse($context, $this->oneContact($context, (string) $args['keep'])['uid']);
        $other = $this->contactOrRefuse($context, $this->oneContact($context, (string) $args['merge'])['uid']);

        if ($keep->id === $other->id) {
            throw new AssistantMissingInformation(['That is the same contact twice. Which is the duplicate?']);
        }

        $prefer = array_values(array_map(fn (string $f): string => strtoupper(str_replace(' ', '_', $f)), (array) ($args['prefer_other'] ?? [])));
        $a = $this->merger->values($keep);
        $b = $this->merger->values($other);
        $lines = [$this->line('Phone', $keep->phone === $other->phone ? (string) $keep->phone : $keep->phone . ' is kept; ' . $other->phone . ' is dropped')];

        foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $tag) {
            $mine = $a[$tag] ?? '';
            $theirs = $b[$tag] ?? '';
            $result = $mine === '' || ($theirs !== '' && in_array($tag, $prefer, true)) ? $theirs : $mine;
            $lines[] = $this->line(ucfirst(strtolower(str_replace('_', ' ', $tag))), ($mine ?: '(empty)') . ' | ' . ($theirs ?: '(empty)') . ' → ' . $result);
        }

        $labels = CustomFieldDefinition::query()->where('business_id', $context->business->id)->pluck('label', 'id');
        $x = $this->merger->customValues($keep);
        $y = $this->merger->customValues($other);

        foreach (array_unique([...array_keys($x), ...array_keys($y)]) as $id) {
            $lines[] = $this->line((string) ($labels[$id] ?? 'Custom field'), ($x[$id] ?? '(empty)') . ' | ' . ($y[$id] ?? '(empty)') . ' → ' . ($x[$id] ?? $y[$id]));
        }

        $status = $keep->status === 'subscribe' && $other->status === 'subscribe' ? 'subscribed' : 'unsubscribed (an opt-out on either record is kept)';
        $lines[] = $this->line('Texting status', $status);

        $linked = $this->merger->linked($other);

        foreach ($linked as $table => $count) {
            $lines[] = $this->line('Moves ' . str_replace('_', ' ', $table), (string) $count);
        }

        return new ActionPreview(
            title: 'Merge contacts',
            lines: $lines,
            effects: array_values(array_filter(['The second record is removed after its tags, history and links move to the first.', 'This cannot be undone. Merging sends nothing by itself.',
                isset($linked['automation_enrollments']) || isset($linked['business_event_followups']) ? 'Automations or follow-ups still waiting on the removed record move to the kept contact and can message it later.' : null])),
            recipients: [],
            cost: null,
            resolved: ['keep_uid' => (string) $keep->uid, 'other_uid' => (string) $other->uid, 'prefer_other' => $prefer],
            confirmLabel: 'Merge',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return array_map(function (string $uid) use ($context): array {
            $c = $this->contactOrRefuse($context, $uid);

            return [(string) $c->phone, (string) $c->status, (int) $c->group_id, $this->merger->values($c), $this->merger->customValues($c), $this->merger->linked($c)];
        }, [$resolved['keep_uid'], $resolved['other_uid']]);
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $keep = $this->contactOrRefuse($context, (string) $resolved['keep_uid']);

        try {
            $this->merger->merge($keep, $this->contactOrRefuse($context, (string) $resolved['other_uid']), $resolved['prefer_other']);
        } catch (MergeRefused $e) {
            throw new AssistantActionRefused('merge_refused', $e->getMessage());
        }

        return new ActionOutcome('The contacts were merged.', $this->url($context, 'customer.workspaces.businesses.people.show', [$keep->uid]));
    }
}
