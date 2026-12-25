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
use App\Library\Assistant\Tools\Support\ContactConditions;
use App\Library\Assistant\Tools\Support\SelectsContacts;
use App\Models\AssistantSegment;
use Illuminate\Support\Str;

/** Saves, replaces or removes a named set of conditions. Membership is never stored, so it is always current. */
final class SaveSegmentTool extends BaseAction
{
    use SelectsContacts;

    protected const KEY = 'save_segment';

    protected const TITLE = 'Save a contact segment';

    protected const MODULE = 'contacts';

    protected const PERMISSIONS = ['view_contact', 'create_contact_group'];

    public function description(): string
    {
        return 'Save a dynamic segment (kept up to date automatically) or delete one. args: name, where (object, as in find_contacts) , or name + delete=true. Use the segment name in other contact actions.';
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string', 'min:2', 'max:80'], 'delete' => ['nullable', 'boolean']] + ContactConditions::rules();
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $name = trim((string) $args['name']);
        $existing = AssistantSegment::query()->where('business_id', $context->business->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();

        if (! empty($args['delete'])) {
            if ($existing === null) {
                throw new AssistantMissingInformation(["There is no segment called \"{$name}\"."]);
            }

            return new ActionPreview('Delete segment', [$this->line('Segment', $existing->name)], ['The contacts themselves are not changed.'], [], null, ['name' => $existing->name, 'delete' => true], 'Delete segment');
        }

        $where = array_filter((array) ($args['where'] ?? []), fn ($v) => $v !== null && $v !== '');

        if ($where === []) {
            throw new AssistantMissingInformation(['Which contacts should the segment hold? Give me the conditions.']);
        }

        $now = count($this->matching($context, ['where' => $where]));

        return new ActionPreview(
            title: $existing ? 'Change segment' : 'Save segment',
            lines: [$this->line('Segment', $existing?->name ?? $name), $this->line('Conditions', $this->describeConditions($where)), $this->line('Matching now', $now > self::MAX_BULK ? 'more than ' . self::MAX_BULK : (string) $now)],
            effects: ['The segment updates itself: whoever matches at the time it is used is included.', 'It can be used with Ask MotionGrove. Newsletters and campaigns still use groups and tags.'],
            recipients: [],
            cost: null,
            resolved: ['name' => $existing?->name ?? $name, 'where' => $where, 'delete' => false],
            confirmLabel: 'Save segment',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $segment = AssistantSegment::query()->where('business_id', $context->business->id)->where('name', $resolved['name'])->first();

        return [$segment?->conditions];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $query = AssistantSegment::query()->where('business_id', $context->business->id)->where('name', $resolved['name']);

        if ($resolved['delete']) {
            $query->delete();

            return new ActionOutcome('The segment was deleted.');
        }

        $segment = $query->first() ?? new AssistantSegment(['uid' => (string) Str::uuid(), 'business_id' => $context->business->id, 'name' => $resolved['name'], 'created_by' => $context->user->id]);
        $segment->conditions = $resolved['where'];
        $segment->save();

        return new ActionOutcome('The segment "' . $resolved['name'] . '" was saved.');
    }
}
