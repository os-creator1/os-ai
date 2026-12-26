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
use App\Library\Assistant\Tools\Support\SelectsContacts;
use App\Library\Contacts\ContactDirectory;
use App\Library\Contacts\ContactEmailIdentity;
use App\Models\AssistantFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** A CSV of the chosen contacts, downloadable only by the person who asked, for one day. Nothing leaves by itself. */
final class ExportContactsTool extends BaseAction
{
    use SelectsContacts;
    use RefusesInDemo;

    public const PATH = 'assistant-exports/';

    protected const KEY = 'export_contacts';

    protected const TITLE = 'Export contacts';

    protected const MODULE = 'contacts';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['view_contact', 'view_contact_group'];

    public function description(): string
    {
        return 'Export contacts to a CSV file to download. args: contacts, group, with_tag, segment, where or everyone.';
    }

    public function rules(): array
    {
        return $this->audienceRules();
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();
        $chosen = $this->selectContacts($context, $args);

        return new ActionPreview(
            title: 'Export contacts',
            lines: [$this->line('Who', $chosen['description']), $this->line('Columns', 'phone, first name, last name, email, status')],
            effects: ['Creates a file only you can download, for 24 hours. Nothing is sent anywhere.'],
            recipients: [],
            cost: null,
            resolved: ['ids' => $chosen['ids']],
            confirmLabel: 'Create file',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return $this->visible($context, $resolved['ids']);
    }

    public function canDownload(AssistantContext $context, AssistantFile $file): bool
    {
        $ids = $file->export_contact_ids;

        // A pre-upgrade CSV has no provable scope. Require a fresh export.
        return is_array($ids) && $ids !== [] && count($ids) === (int) $file->row_count
            && $this->visible($context, $ids) === $ids;
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $ids = $this->visible($context, $resolved['ids']);
        $status = \App\Models\Contacts::query()->whereIn('id', $ids)->pluck('status', 'id');
        $emails = app(ContactEmailIdentity::class);
        // A spreadsheet must never run a cell as a formula.
        $safe = fn (string $v): string => preg_match('/^[=+\-@\t\r]/', $v) === 1 ? "'" . $v : $v;
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['phone', 'first_name', 'last_name', 'email', 'status'], ',', '"', '');

        foreach (\App\Models\Contacts::query()->whereIn('id', $ids)->orderBy('id')->get() as $contact) {
            fputcsv($stream, [(string) $contact->phone, $safe((string) $contact->getValueByTag('FIRST_NAME')), $safe((string) $contact->getValueByTag('LAST_NAME')),
                $safe((string) ($emails->status($contact)['email'] ?? '')), $status[$contact->id] === 'subscribe' ? 'subscribed' : 'unsubscribed'], ',', '"', '');
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        $uid = (string) Str::uuid();
        Storage::disk('local')->put(self::PATH . $uid . '.csv', $csv);
        AssistantFile::query()->create([
            'uid' => $uid, 'business_id' => $context->business->id, 'user_id' => $context->user->id, 'original_name' => 'contacts.csv', 'path' => self::PATH . $uid . '.csv',
            'size_bytes' => strlen($csv), 'row_count' => count($ids), 'headers' => ['phone'], 'export_contact_ids' => $ids, 'sha256' => hash('sha256', $csv), 'expires_at' => now()->addDay(),
        ]);

        return new ActionOutcome(count($ids) . ' contacts exported.', $this->url($context, 'customer.workspaces.businesses.grove.files.download', [$uid]));
    }
}
