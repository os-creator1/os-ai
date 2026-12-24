<?php

namespace App\Library\GuidedSetup\Agency;

use App\Library\GuidedSetup\Conversation\AnswerInterpreter;
use App\Library\GuidedSetup\Discovery\Fact;
use App\Library\GuidedSetup\EventLog;
use App\Library\GuidedSetup\Playbooks\PlaybookRegistry;
use App\Library\GuidedSetup\SessionManager;
use App\Library\GuidedSetup\SuggestionStore;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\Business;
use App\Models\GuidedSetupAgencyTemplate;
use App\Models\GuidedSetupBatch;
use App\Models\GuidedSetupSession;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Agency preparation of client accounts. A draft is only ever a draft: preparing one creates no Workspace, no
 * Business, no subscription, no invitation and sends nothing. It becomes real only when the linked client's own
 * owner opens it and builds it.
 */
final class AgencyOnboarding
{
    public function __construct(
        private readonly AgencyClientRelationshipManager $relationships,
        private readonly SessionManager $sessions,
        private readonly SuggestionStore $suggestions,
        private readonly AnswerInterpreter $conversation,
        private readonly PlaybookRegistry $playbooks,
        private readonly EventLog $events,
    ) {
    }

    /** @throws AuthorizationException */
    public function authorize(User $actor, Workspace $agency): void
    {
        if (! $this->relationships->agencyWorkspaceHasManagementEligibility($agency)
            || ! $this->relationships->actorHasAgencyAuthority((int) $actor->id, $agency)) {
            throw new AuthorizationException('Only an agency owner or admin can prepare client accounts.');
        }
    }

    /** @param array<string, mixed> $input */
    public function saveTemplate(User $actor, Workspace $agency, array $input): GuidedSetupAgencyTemplate
    {
        $this->authorize($actor, $agency);
        $name = trim((string) ($input['name'] ?? ''));

        if ($name === '') {
            throw new InvalidArgumentException('Give the template a name.');
        }

        $defaults = array_filter(array_map(fn ($v) => trim((string) $v), array_intersect_key($input, array_flip([
            'country_code', 'timezone', 'currency_code', 'deposit', 'cancellation',
        ]))), fn ($v) => $v !== '');

        return GuidedSetupAgencyTemplate::updateOrCreate(
            ['workspace_id' => $agency->id, 'name' => mb_substr($name, 0, 120)],
            [
                'created_by_user_id' => $actor->id,
                'playbook_key' => $this->playbooks->find($input['playbook_key'] ?? null)?->key,
                'defaults' => $defaults,
            ],
        );
    }

    /** @param array<string, mixed> $client name, website, email, type (kind of business), phone, city, region */
    public function draft(User $actor, Workspace $agency, array $client, ?GuidedSetupAgencyTemplate $template = null, ?GuidedSetupBatch $batch = null): GuidedSetupSession
    {
        $this->authorize($actor, $agency);

        if ($template !== null && (int) $template->workspace_id !== (int) $agency->id) {
            throw new AuthorizationException('That template belongs to another agency.');
        }

        $name = mb_substr(trim((string) ($client['name'] ?? '')), 0, 120);
        $website = trim((string) ($client['website'] ?? ''));

        if (mb_strlen($name) < 2) {
            throw new InvalidArgumentException('Each client needs a business name.');
        }

        $type = trim((string) ($client['type'] ?? ''));
        $playbook = $this->playbookFor($type) ?? $template?->playbook_key;
        $email = trim((string) ($client['email'] ?? ''));

        if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("\"{$email}\" is not an email address.");
        }

        // One open draft per client name: importing the same list twice makes nothing new.
        $existing = GuidedSetupSession::query()->where('agency_workspace_id', $agency->id)->whereNull('business_id')
            ->where('status', '!=', GuidedSetupSession::ABANDONED)->where('label', $name)->first();

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($actor, $agency, $client, $template, $batch, $name, $website, $type, $playbook, $email) {
            $session = GuidedSetupSession::create([
                'user_id' => $actor->id,
                'agency_workspace_id' => $agency->id,
                'agency_template_id' => $template?->id,
                'batch_id' => $batch?->id,
                'label' => $name,
                'playbook_key' => $playbook,
                'business_type' => $type === '' ? null : mb_substr($type, 0, 40),
                'client_email' => $email === '' ? null : mb_strtolower(mb_substr($email, 0, 191)),
                'status' => GuidedSetupSession::OPEN,
                'step' => 'discover',
                'started_at' => now(),
                'last_activity_at' => now(),
            ]);

            $this->suggestions->state($session, 'business.name', '', ['text' => $name]);

            foreach (['email' => 'business.email', 'phone' => 'business.phone', 'city' => 'location.city', 'region' => 'location.region'] as $key => $field) {
                $value = trim((string) ($client[$key] ?? ''));

                if ($value !== '' && ($key !== 'email' || filter_var($value, FILTER_VALIDATE_EMAIL))) {
                    $this->suggestions->state($session, $field, '', ['text' => mb_substr($value, 0, 150)]);
                }
            }

            $defaults = $template?->defaults ?? [];

            if (! empty($defaults['country_code']) && ! empty($defaults['timezone']) && ! empty($defaults['currency_code'])) {
                $this->sessions->answer($session, 'locale', array_filter([
                    'country_code' => $defaults['country_code'],
                    'timezone' => $defaults['timezone'],
                    'currency_code' => $defaults['currency_code'],
                    'city' => trim((string) ($client['city'] ?? '')) ?: null,
                    'region' => trim((string) ($client['region'] ?? '')) ?: null,
                    'service_mode' => 'service_area',
                ]));
            }

            if (! empty($defaults['cancellation'])) {
                $this->suggestions->propose($session, 'policy.cancellation', ['text' => $defaults['cancellation']], "Suggested by your agency. Check it's your policy.");
            }

            if (! empty($defaults['deposit'])) {
                $this->suggestions->propose($session, 'policy.deposit', ['required' => true, 'text' => $defaults['deposit']], "Suggested by your agency. Check it's your policy.");
            }

            $this->events->record($session, 'started', ['agency' => true], (int) $actor->id);
            $this->sessions->say($session, "Draft for {$name}. Add anything you know, then hand it to the client.", 'welcome');

            if ($website !== '') {
                $this->conversation->shareWebsite($session, $website);
            }

            return $session->refresh();
        });
    }

    /** A playbook from what an agency typed: its key, its name, or words its businesses use. */
    public function playbookFor(string $type): ?string
    {
        $type = mb_strtolower(trim($type));

        if ($type === '') {
            return null;
        }

        foreach ($this->playbooks->all() as $key => $playbook) {
            if ($type === $key || $type === mb_strtolower($playbook->label)) {
                return $key;
            }
        }

        return $this->playbooks->detect(' '.$type.' ')?->key;
    }

    /**
     * The first sheet of an .xlsx file as CSV text, so one reader handles both.
     */
    public function spreadsheetToCsv(string $path): string
    {
        $zip = new \ZipArchive();

        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException('That spreadsheet could not be opened.');
        }

        $size = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $size += $zip->statIndex($i)['size'] ?? 0;
        }
        $zip->close();

        // A small file must not unpack into an enormous one.
        if ($size > 8_000_000) {
            throw new InvalidArgumentException('That spreadsheet is too large. Keep it to the client list only.');
        }

        try {
            $sheets = \Maatwebsite\Excel\Facades\Excel::toArray(new class {}, $path, null, \Maatwebsite\Excel\Excel::XLSX);
        } catch (\Throwable) {
            throw new InvalidArgumentException('That spreadsheet could not be read. Save it as CSV and try again.');
        }

        $handle = fopen('php://temp', 'r+');

        foreach (array_slice($sheets[0] ?? [], 0, 1000) as $row) {
            if (array_filter($row, fn ($v) => $v !== null && $v !== '') !== []) {
                fputcsv($handle, array_map(fn ($v) => (string) $v, $row), ',', '"', '');
            }
        }

        rewind($handle);

        return (string) stream_get_contents($handle);
    }

    /**
     * A CSV with a header row: name, website, email, phone, city, region.
     *
     * @return array{created: int, existing: int, errors: list<string>, batch: ?GuidedSetupBatch}
     */
    public function import(User $actor, Workspace $agency, string $csv, ?GuidedSetupAgencyTemplate $template = null, ?string $batchName = null): array
    {
        $this->authorize($actor, $agency);

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv);
        rewind($handle);
        $header = array_map(fn ($h) => mb_strtolower(trim((string) $h)), fgetcsv($handle, 8000, ',', '"', '') ?: []);
        $alias = ['business name' => 'name', 'business' => 'name', 'url' => 'website', 'website url' => 'website', 'client email' => 'email', 'business type' => 'type', 'industry' => 'type'];
        $header = array_map(fn ($h) => $alias[$h] ?? $h, $header);

        if (! in_array('name', $header, true)) {
            fclose($handle);
            throw new InvalidArgumentException('The first row needs a "name" column.');
        }

        $rows = [];
        while (($row = fgetcsv($handle, 8000, ',', '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            $rows[] = array_combine($header, array_pad(array_slice($row, 0, count($header)), count($header), ''));
        }
        fclose($handle);

        $max = (int) config('guided_setup.agency.max_import_rows', 50);

        if ($rows === [] || count($rows) > $max) {
            throw new InvalidArgumentException($rows === [] ? 'That file has no clients in it.' : "Import up to {$max} clients at a time.");
        }

        $batch = GuidedSetupBatch::create(['workspace_id' => $agency->id, 'created_by_user_id' => $actor->id, 'name' => mb_substr($batchName ?: 'Import of '.now()->toDateString(), 0, 120)]);
        $created = $existing = 0;
        $errors = [];

        foreach ($rows as $i => $row) {
            try {
                $session = $this->draft($actor, $agency, $row, $template, $batch);
                $session->wasRecentlyCreated || (int) $session->batch_id === (int) $batch->id ? $created++ : $existing++;
            } catch (InvalidArgumentException $e) {
                $errors[] = 'Row '.($i + 2).': '.$e->getMessage();
            }
        }

        return ['created' => $created, 'existing' => $existing, 'errors' => $errors, 'batch' => $batch];
    }

    /** Make a draft visible to one linked, active client account. Nothing is sent to the client. */
    public function share(User $actor, Workspace $agency, GuidedSetupSession $session, Workspace $client): void
    {
        $this->authorize($actor, $agency);

        if ((int) $session->agency_workspace_id !== (int) $agency->id || $session->business_id !== null) {
            throw new AuthorizationException('That draft is not available.');
        }

        $relationship = $this->relationships->findActiveForClientWorkspace((int) $client->id);

        if ($relationship === null || (int) $relationship->agency_workspace_id !== (int) $agency->id) {
            throw new AuthorizationException('That account is not one of your active clients.');
        }

        $session->update(['shared_with_workspace_id' => $client->id]);
        $this->events->record($session, 'shared_with_client', [], (int) $actor->id);
    }

    /** @return \Illuminate\Support\Collection<int, GuidedSetupSession> drafts waiting for this client owner */
    public function waitingFor(User $actor): \Illuminate\Support\Collection
    {
        $ids = Workspace::query()->where('owner_user_id', $actor->id)->pluck('id');

        return GuidedSetupSession::query()->whereIn('shared_with_workspace_id', $ids)->whereNull('business_id')
            ->where('status', '!=', GuidedSetupSession::ABANDONED)->orderBy('id')->get()
            ->filter(function (GuidedSetupSession $s) {
                // The link may have ended since the draft was shared.
                $relationship = $this->relationships->findActiveForClientWorkspace((int) $s->shared_with_workspace_id);

                return $relationship !== null && (int) $relationship->agency_workspace_id === (int) $s->agency_workspace_id;
            })->values();
    }

    /** The client owner takes the draft over for their own Business. */
    public function claim(User $actor, GuidedSetupSession $session, Business $business): GuidedSetupSession
    {
        if (! $this->waitingFor($actor)->contains('id', $session->id)
            || (int) $business->workspace_id !== (int) $session->shared_with_workspace_id) {
            throw new AuthorizationException('That setup is not available.');
        }

        $claimed = GuidedSetupSession::query()->whereKey($session->id)->whereNull('business_id')
            ->update(['user_id' => $actor->id, 'business_id' => $business->id, 'last_activity_at' => now(), 'updated_at' => now()]);

        if ($claimed !== 1) {
            throw new AuthorizationException('That setup is not available.');
        }

        $this->events->record($session, 'claimed_by_client', [], (int) $actor->id);

        return $session->refresh();
    }
}
