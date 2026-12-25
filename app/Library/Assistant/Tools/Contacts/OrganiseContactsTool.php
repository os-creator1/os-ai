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
use App\Library\Crm\TagManager;
use App\Library\CustomFields\CustomFieldDefinitionManager;
use App\Models\ContactGroups;
use App\Models\CustomFieldDefinition;
use App\Models\Tag;

/** Rename or retire a tag, a custom field or a group. The records holding them are never deleted. */
final class OrganiseContactsTool extends BaseAction
{
    protected const KEY = 'organise_contacts';

    protected const TITLE = 'Rename or archive a tag, field or group';

    protected const MODULE = 'contacts';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['update_contact'];

    public function __construct(private readonly TagManager $tags, private readonly CustomFieldDefinitionManager $fields)
    {
    }

    public function description(): string
    {
        return 'Rename, archive or restore a tag or custom field, or rename a contact group. args: type (tag|field|group), name, action (rename|archive|restore), new_name (for rename).';
    }

    public function rules(): array
    {
        return ['type' => ['required', 'in:tag,field,group'], 'name' => ['required', 'string', 'max:120'], 'action' => ['required', 'in:rename,archive,restore'], 'new_name' => ['nullable', 'string', 'min:1', 'max:60']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        ['type' => $type, 'action' => $action] = $args;

        if ($type === 'group' && $action !== 'rename') {
            throw new AssistantActionRefused('not_supported', 'Groups can be renamed here, not archived.');
        }

        $this->assertMayChange($context, $type);

        if ($action === 'restore' && $type !== 'field') {
            throw new AssistantActionRefused('not_supported', 'Only archived custom fields can be restored here.');
        }

        if ($action === 'rename' && empty($args['new_name'])) {
            throw new AssistantMissingInformation(['What should the new name be?']);
        }

        $record = $this->find($context, $type, (string) $args['name'], null);
        $this->assertFreeGroupName($context, $record, $action === 'rename' ? trim((string) $args['new_name']) : '');
        $lines = [$this->line(ucfirst($type), $this->name($record))];

        if ($action === 'rename') {
            $lines[] = $this->line('New name', trim((string) $args['new_name']));
        }

        return new ActionPreview(
            title: ucfirst($action) . ' ' . $type,
            lines: $lines,
            effects: [$action === 'archive' ? 'It is hidden from new use. Existing contacts keep what they have.' : 'Contacts keep their values.'],
            recipients: [],
            cost: null,
            resolved: ['type' => $type, 'action' => $action, 'id' => $record->id, 'new_name' => trim((string) ($args['new_name'] ?? ''))],
            confirmLabel: ucfirst($action),
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        // Groups need their own permission, checked again at confirmation, not only when previewed.
        $this->assertMayChange($context, $resolved['type']);
        $record = $this->find($context, $resolved['type'], null, (int) $resolved['id']);

        return [$this->name($record), (string) ($record->archived_at ?? '')];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $this->assertMayChange($context, $resolved['type']);
        $record = $this->find($context, $resolved['type'], null, (int) $resolved['id']);
        $business = $context->business;
        $this->assertFreeGroupName($context, $record, $resolved['action'] === 'rename' ? $resolved['new_name'] : '');

        try {
            match (true) {
                $record instanceof Tag && $resolved['action'] === 'rename' => $this->tags->renameTag($business, $record, $resolved['new_name']),
                $record instanceof Tag => $this->tags->archiveTag($business, $record),
                $record instanceof CustomFieldDefinition && $resolved['action'] === 'rename' => $this->fields->update($business, $record, $resolved['new_name'], $record->options),
                $record instanceof CustomFieldDefinition && $resolved['action'] === 'archive' => $this->fields->archive($business, $record),
                $record instanceof CustomFieldDefinition => $this->fields->restore($business, $record),
                default => $record->forceFill(['name' => $resolved['new_name']])->save(),
            };
        } catch (\RuntimeException | \InvalidArgumentException | \Illuminate\Database\QueryException $e) {
            throw new AssistantActionRefused('not_changed', 'That name could not be used. Another one may already have it.');
        }

        return new ActionOutcome('Done.');
    }

    /** Group names are how audiences are chosen, so two may not share one. */
    private function assertFreeGroupName(AssistantContext $context, object $record, string $name): void
    {
        if ($record instanceof ContactGroups && $name !== '' && ContactGroups::query()->whereKeyNot($record->id)
            ->where(fn ($q) => $q->where('business_id', $context->business->id)->orWhere('customer_id', $record->customer_id))
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            throw new AssistantActionRefused('duplicate_name', "There is already a group called \"{$name}\".");
        }
    }

    private function assertMayChange(AssistantContext $context, string $type): void
    {
        if ($type === 'group' && ! $context->can('update_contact_group')) {
            throw new AssistantActionRefused('not_allowed', 'You are not allowed to change groups.');
        }
    }

    private function name(object $record): string
    {
        return (string) ($record instanceof CustomFieldDefinition ? $record->label : $record->name);
    }

    private function find(AssistantContext $context, string $type, ?string $name, ?int $id): Tag|CustomFieldDefinition|ContactGroups
    {
        $query = match ($type) {
            'tag' => Tag::query(),
            'field' => CustomFieldDefinition::query()->where('entity', CustomFieldDefinition::ENTITY_CONTACT),
            default => ContactGroups::query(),
        };
        $query->where('business_id', $context->business->id);
        $id !== null ? $query->whereKey($id) : $query->whereRaw('LOWER(' . ($type === 'field' ? 'label' : 'name') . ') = ?', [mb_strtolower(trim((string) $name))]);

        return $query->first() ?? throw new AssistantActionRefused('not_found', "I couldn't find that {$type}.");
    }
}
