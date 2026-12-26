<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Enums\Automation\Workflow\ContactCreationSource;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Files\AssistantFileStore;
use App\Library\Assistant\Files\ColumnMapper;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsLocations;
use App\Library\BusinessEmail\BusinessEmailContactResolver;
use App\Library\Contacts\ContactEmailIdentity;
use App\Library\Contacts\ContactPhone;
use App\Models\AssistantFile;
use App\Models\ContactGroups;
use App\Models\Contacts;
use App\Repositories\Contracts\ContactsRepository;

/**
 * Import an uploaded list into one group. Existing phone numbers are skipped, never overwritten or re-subscribed, and
 * the preview states exactly how many rows will be added.
 */
final class ImportContactsTool extends BaseAction
{
    use SelectsLocations;

    protected const KEY = 'import_contacts';

    protected const TITLE = 'Import contacts from a file';

    protected const MODULE = 'contacts';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['create_contact'];

    public function __construct(
        private readonly ContactsRepository $contacts,
        private readonly ContactEmailIdentity $emails,
        private readonly AssistantFileStore $files,
    ) {
    }

    public function description(): string
    {
        return 'Import the attached CSV/Excel file into a contact group. args: group (required), file (file id, optional: latest), mapping (object field=>column heading, only to correct the automatic guess; fields: phone, first_name, last_name, full_name, email, company), location.';
    }

    public function rules(): array
    {
        return [
            'group' => ['required', 'string', 'max:120'],
            'file' => ['nullable', 'string', 'max:64'],
            'mapping' => ['nullable', 'array'],
            'mapping.*' => ['string', 'max:80'],
            'location' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $file = $this->files->find($context, $args['file'] ?? null);
        $groups = ContactGroups::query()->where('business_id', $context->business->id)->orderBy('id')->get();
        $group = $groups->first(fn ($g): bool => mb_strtolower((string) $g->name) === mb_strtolower(trim((string) $args['group'])))
            ?? throw new AssistantMissingInformation(["I couldn't find a group called \"{$args['group']}\". Which group should they go in? I can also create it first."], $groups->pluck('name')->take(8)->all());
        $location = $this->oneLocation($context, $args['location'] ?? null);
        $mapping = ColumnMapper::map($file->headers, (array) ($args['mapping'] ?? []));

        if (! isset($mapping['phone'])) {
            throw new AssistantMissingInformation(['Which column holds the phone numbers?'], array_slice($file->headers, 0, 10));
        }

        $plan = $this->analyse($context, $file, $mapping, (int) $location->id);
        $lines = [
            $this->line('File', (string) $file->original_name),
            $this->line('Group', (string) $group->name),
            $this->line('Location', (string) ($location->name ?: 'Main location')),
        ];

        foreach ($mapping as $field => $column) {
            $lines[] = $this->line(ucfirst(str_replace('_', ' ', $field)), 'column "' . $file->headers[$column] . '"');
        }

        $lines[] = $this->line('New contacts', (string) count($plan['new']));
        $lines[] = $this->line('Already contacts (skipped)', (string) $plan['existing']);
        $lines[] = $this->line('Repeated in file (skipped)', (string) $plan['repeated']);
        $lines[] = $this->line('No valid phone (skipped)', (string) $plan['invalid']);

        if ($plan['new'] === []) {
            if ($plan['existing'] > 0 && $plan['invalid'] === 0) {
                throw new AssistantActionRefused('nothing_to_change', 'All contacts in the file already exist.');
            }
            throw new AssistantActionRefused('nothing_to_import', 'There is nothing new in that file: every row is already a contact, repeated, or has no valid phone number.');
        }

        return new ActionPreview(
            title: 'Import ' . count($plan['new']) . ' contacts',
            lines: $lines,
            effects: array_values(array_filter([
                'New contacts are added as subscribed. Only import people who agreed to hear from you.',
                'Existing contacts are not changed or re-subscribed.',
                $group->send_welcome_sms || $group->signup_sms ? 'MESSAGES WILL BE SENT: this group texts each new contact an automatic welcome, up to ' . count($plan['new']) . ' texts at your usual texting rate. Turn the welcome off in the group first if you do not want that.' : 'This group sends no automatic welcome text.',
                ($running = $this->startedAutomations($context, $group)) === []
                    ? 'No automation currently starts when a contact is added.'
                    : 'AUTOMATIONS WILL START for each new contact and may message them: ' . implode(', ', $running) . '. Pause them first if you do not want that.',
            ])),
            recipients: [],
            cost: null,
            resolved: [
                'file_uid' => $file->uid, 'sha256' => $file->sha256, 'mapping' => $mapping,
                'group_uid' => (string) $group->uid, 'location_uid' => (string) $location->uid,
            ],
            confirmLabel: 'Import ' . count($plan['new']) . ' contacts',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $file = $this->files->find($context, (string) $resolved['file_uid']);
        $location = $this->locationByUid($context, (string) $resolved['location_uid']);
        $group = $this->group($context, (string) $resolved['group_uid']);
        $plan = $this->analyse($context, $file, $resolved['mapping'], (int) $location->id);

        return ['sha' => $file->sha256, 'new' => array_column($plan['new'], 'phone'), 'welcome' => (bool) ($group->send_welcome_sms || $group->signup_sms), 'automations' => $this->startedAutomations($context, $group)];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $file = $this->files->find($context, (string) $resolved['file_uid']);
        $location = $this->locationByUid($context, (string) $resolved['location_uid']);
        $group = $this->group($context, (string) $resolved['group_uid']);
        $plan = $this->analyse($context, $file, $resolved['mapping'], (int) $location->id);
        $this->emails->ensureField($group);

        if (isset($resolved['mapping']['company'])) {
            $this->emails->ensureField($group, 'COMPANY');
        }

        $group->refresh();
        $added = 0;
        $failed = 0;

        foreach ($plan['new'] as $row) {
            try {
                [, $subscriber] = $this->contacts->createContactFromRequest(
                    $group,
                    array_filter(['PHONE' => $row['phone'], 'FIRST_NAME' => $row['first_name'], 'LAST_NAME' => $row['last_name'], 'EMAIL' => $row['email'], 'COMPANY' => $row['company']], fn ($v) => $v !== null),
                    ContactCreationSource::Other,
                    (int) $location->id,
                );
                $subscriber === null ? $failed++ : $added++;
            } catch (\Illuminate\Validation\ValidationException) {
                $failed++;
            }
        }

        if ($added === 0) {
            throw new AssistantActionRefused('import_failed', 'None of those rows could be imported.');
        }

        return new ActionOutcome(
            $added . ' contacts were imported into "' . $group->name . '".' . ($failed > 0 ? ' ' . $failed . ' rows could not be saved.' : ''),
            $this->url($context, 'customer.workspaces.businesses.people.index'),
            ['added' => $added, 'failed' => $failed],
        );
    }

    /**
     * @param  array<string, int>  $mapping
     * @return array{new: array<int, array<string, ?string>>, existing: int, repeated: int, invalid: int}
     */
    private function analyse(AssistantContext $context, AssistantFile $file, array $mapping, int $locationId): array
    {
        [, $rows] = $this->files->parse($file->path);
        $region = ContactPhone::regionFor($context->business);
        $seen = [];
        $candidates = [];
        $invalid = 0;
        $repeated = 0;

        foreach ($rows as $row) {
            $cell = fn (string $field): string => isset($mapping[$field]) ? trim((string) ($row[$mapping[$field]] ?? '')) : '';
            $phone = $cell('phone') === '' ? '' : ContactPhone::canonical($cell('phone'), $region);

            // Digits only: the shared normaliser keeps letters, so "not-a-number" would pass a length check.
            if (preg_match('/^\d{8,15}$/', $phone) !== 1) {
                $invalid++;

                continue;
            }

            if (isset($seen[$phone])) {
                $repeated++;

                continue;
            }

            $seen[$phone] = true;
            $first = $this->plain($cell('first_name'));
            $last = $this->plain($cell('last_name'));

            if ($first === '' && $last === '' && $cell('full_name') !== '') {
                [$first, $last] = array_pad(preg_split('/\s+/', $this->plain($cell('full_name')), 2) ?: [''], 2, '');
            }

            $email = $cell('email') !== '' && filter_var($cell('email'), FILTER_VALIDATE_EMAIL) ? BusinessEmailContactResolver::normalize($cell('email')) : null;
            $candidates[$phone] = ['phone' => $phone, 'first_name' => mb_substr($first, 0, 120), 'last_name' => mb_substr($last, 0, 120), 'email' => $email, 'company' => $this->plain($cell('company')) === '' ? null : mb_substr($this->plain($cell('company')), 0, 191)];
        }

        $existing = Contacts::query()->where('business_id', $context->business->id)
            ->where(fn ($query) => $query->where('location_id', $locationId)->orWhereNull('location_id'))->distinct()
            ->whereIn('phone', array_map('strval', array_keys($candidates)))->pluck('phone')->map(fn ($p): string => (string) $p)->all();

        foreach ($existing as $phone) {
            unset($candidates[$phone]);
        }

        return ['new' => array_values($candidates), 'existing' => count($existing), 'repeated' => $repeated, 'invalid' => $invalid];
    }

    /** @return array<int, string> names of switched-on automations that a new contact in this group would start */
    private function startedAutomations(AssistantContext $context, ContactGroups $group): array
    {
        $workflows = \App\Models\AutomationWorkflow::query()->where('automation_workflows.business_id', $context->business->id)
            ->where('automation_workflows.status', 'published')
            ->join('automation_workflow_versions as v', 'v.id', '=', 'automation_workflows.published_version_id')
            ->where('v.trigger_type', 'contact_created')->pluck('automation_workflows.name');
        $legacy = \App\Models\Automation::query()->where('business_id', $context->business->id)->where('status', \App\Models\Automation::STATUS_ACTIVE)
            ->where('trigger_type', 'contact_created')->get()
            ->filter(fn ($a): bool => ($a->trigger_config['contact_group_id'] ?? null) === null || (int) $a->trigger_config['contact_group_id'] === (int) $group->id)
            ->pluck('name');

        return $workflows->concat($legacy)->map(fn ($n): string => (string) $n)->sort()->values()->all();
    }

    /** A cell is data: a leading formula character would run when the list is later opened in a spreadsheet. */
    private function plain(string $value): string
    {
        return ltrim($value, "=+@-\t\r ");
    }

    private function group(AssistantContext $context, string $uid): ContactGroups
    {
        return ContactGroups::query()->where('business_id', $context->business->id)->where('uid', $uid)->first()
            ?? throw new AssistantActionRefused('group_gone', 'That group no longer exists, so nothing was imported.');
    }
}
