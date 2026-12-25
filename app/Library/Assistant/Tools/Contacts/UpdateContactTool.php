<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\ReversibleAction;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Contacts\ContactEditRecorder;
use App\Library\Contacts\ContactEmailIdentity;
use App\Models\Contacts;

/** Change a contact's name, company, email or notes. The phone number is its identity and is edited on the contact page. */
final class UpdateContactTool extends BaseAction implements ReversibleAction
{
    protected const KEY = 'update_contact';

    protected const TITLE = 'Update a contact';

    protected const MODULE = 'contacts';

    protected const PERMISSIONS = ['update_contact'];

    protected const REVERSIBLE = true;

    private const FIELDS = ['first_name' => 'FIRST_NAME', 'last_name' => 'LAST_NAME', 'company' => 'COMPANY', 'notes' => 'NOTES'];

    public function __construct(private readonly ContactEmailIdentity $emails, private readonly ContactEditRecorder $recorder)
    {
    }

    public function description(): string
    {
        return 'Change one existing contact. args: contact (name, phone or handle), and any of first_name, last_name, company, email, notes.';
    }

    public function rules(): array
    {
        return [
            'contact' => ['required', 'string', 'min:2', 'max:80'],
            'first_name' => ['nullable', 'string', 'max:120'],
            'last_name' => ['nullable', 'string', 'max:120'],
            'company' => ['nullable', 'string', 'max:191'],
            'email' => ['nullable', 'email', 'max:191'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $changes = array_filter(array_intersect_key($args, self::FIELDS + ['email' => true]), fn ($v) => $v !== null && $v !== '');

        if ($changes === []) {
            throw new AssistantMissingInformation(['What should I change on that contact?']);
        }

        $found = $this->oneContact($context, (string) $args['contact']);
        $contact = $this->contactOrRefuse($context, $found['uid']);
        $lines = [$this->line('Contact', trim(($found['name'] ?? '') . ' ' . $found['phone']))];

        foreach ($changes as $field => $value) {
            $before = $this->current($contact, $field);
            $lines[] = $this->line(ucfirst(str_replace('_', ' ', $field)), ($before === '' ? '(empty)' : $before) . ' → ' . $value);
        }

        return new ActionPreview(
            title: 'Update contact',
            lines: $lines,
            effects: ['Only the fields listed change. Nothing is sent to the contact.'],
            recipients: [],
            cost: null,
            resolved: ['contact_uid' => (string) $contact->uid, 'changes' => $changes],
            confirmLabel: 'Save changes',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $contact = $this->contactOrRefuse($context, (string) $resolved['contact_uid']);

        return array_map(fn (string $field): string => $this->current($contact, $field), array_combine(array_keys($resolved['changes']), array_keys($resolved['changes'])));
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $contact = $this->contactOrRefuse($context, (string) $resolved['contact_uid']);
        $changes = $resolved['changes'];
        $previous = [];
        $before = $this->recorder->snapshot($contact);

        foreach ($changes as $field => $value) {
            $previous[$field] = $this->current($contact, $field);
        }

        $fields = [];

        foreach (self::FIELDS as $field => $tag) {
            if (isset($changes[$field])) {
                $this->emails->ensureField($contact->contactGroup, $tag);
                $fields[$tag] = $changes[$field];
            }
        }

        if ($fields !== []) {
            $contact->load('contactGroup');
            $contact->updateFields($fields);
        }

        if (isset($changes['email'])) {
            try {
                $this->emails->save($contact->load('contactGroup'), (string) $changes['email']);
            } catch (\InvalidArgumentException $e) {
                throw new AssistantActionRefused('email_refused', $e->getMessage());
            }
        }

        $this->recorder->record($context->business, $contact->refresh(), $before, $this->recorder->snapshot($contact), (int) $context->user->id);

        return new ActionOutcome(
            'The contact was updated.',
            $this->url($context, 'customer.workspaces.businesses.people.show', [$contact->uid]),
            ['contact_uid' => (string) $contact->uid, 'previous' => $previous],
        );
    }

    public function inverse(AssistantContext $context, array $resolved, array $details): ?array
    {
        // A field that was empty before cannot be blanked by this tool, so it is left out of the undo.
        $previous = array_filter($details['previous'] ?? [], fn ($v) => $v !== '');

        return $previous === [] ? null : [self::KEY, ['contact' => (string) $this->contactOrRefuse($context, (string) $resolved['contact_uid'])->phone] + $previous];
    }

    private function current(Contacts $contact, string $field): string
    {
        if ($field === 'email') {
            return (string) ($this->emails->status($contact)['email'] ?? '');
        }

        return (string) $contact->getValueByTag(self::FIELDS[$field]);
    }
}
