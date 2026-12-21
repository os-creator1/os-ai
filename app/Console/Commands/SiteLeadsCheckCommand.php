<?php

namespace App\Console\Commands;

use App\Enums\Business\BusinessStatus;
use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Forms\FormDeploymentSource;
use App\Library\Entitlement\CustomerAccountAccessGuard;
use App\Library\Entitlement\EntitlementManager;
use App\Library\SiteLeads\SiteLeadBusinessResolver;
use App\Library\SiteLeads\SiteLeadRegistry;
use App\Library\SiteLeads\SiteLeadSite;
use App\Library\SiteLeads\SiteLeadUnavailableException;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\Form;
use App\Models\FormDeployment;
use App\Models\FormSubmission;
use App\Models\SiteLeadForm;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * php artisan site-leads:check — READ ONLY. For every site in sites/site-leads.json, answers "would a lead posted
 * now reach the right MotionGrove business?" by walking the same chain a lead walks: the registry entry, the business
 * it resolves to (business_uid, else the phone), an active Location, an active account and workspace, Forms access, and
 * the site's existing form and link being switched on.
 *
 * When no business resolves, it lists the businesses that MIGHT be the right one (same phone in any status, or a
 * similar name) with their uid, so the operator can confirm one and pin it as `business_uid`. It never picks one.
 * It also explains past submissions of the site's form that have no contact.
 *
 * Exit code 1 when any lead site is broken, so a site is never marked complete with a broken CRM connection.
 * Nothing here writes, sends, queues or creates anything.
 */
class SiteLeadsCheckCommand extends Command
{
    protected $signature = 'site-leads:check
        {--site= : One site key from sites/site-leads.json, e.g. luminaauraevents}
        {--search= : Also list businesses whose name contains this text (any status), e.g. --search="Elite"}
        {--details : List each submission without a contact (contains customer data)}';

    protected $description = 'Read-only: check that each registered website reaches its MotionGrove business, and find the uid to pin.';

    public function handle(
        SiteLeadRegistry $registry,
        SiteLeadBusinessResolver $resolver,
        CustomerAccountAccessGuard $accounts,
        EntitlementManager $entitlements,
    ): int {
        $filter = $this->option('site') !== null ? strtolower(trim((string) $this->option('site'))) : null;
        $keys = array_values(array_unique(array_merge($registry->keys(), SiteLeadForm::query()->pluck('site_key')->all())));
        sort($keys);
        $broken = [];
        $matched = 0;

        $this->line('<info>READ ONLY</info>: nothing is written.');

        foreach ($keys as $key) {
            if ($filter !== null && $key !== $filter) {
                continue;
            }

            $matched++;
            $this->newLine();
            $this->line('<options=bold>'.$key.'</>');

            if ($registry->hostingOnly($key)) {
                $this->line('  OK (hosting only): "leads": false, the site has no lead form.');

                continue;
            }

            ['site' => $site, 'problem' => $problem] = $registry->inspect($key);

            if ($site === null) {
                $broken[] = $key;
                $this->error('  BROKEN: the registry entry is unusable: '.$problem.'. Posts are refused (404).');
                $this->candidates($this->entry($key));

                continue;
            }

            try {
                [$business, $location] = $resolver->resolve($site);
            } catch (SiteLeadUnavailableException $e) {
                $broken[] = $key;
                $this->error('  BROKEN: '.$this->why($e->getMessage(), $site).' Leads are refused and the page falls back to email.');
                $this->candidates($this->entry($key), $site);
                $this->submissionsWithoutContact($key, null);

                continue;
            }

            $this->line(sprintf('  Business "%s" (uid %s), found by %s; lands at location "%s".',
                $business->name, $business->uid, $site->businessUid !== null ? 'its pinned business_uid' : 'phone '.$this->entry($key)['phone'], $location->name));

            $access = $this->access($business, $accounts, $entitlements) ?? $this->formState($key, $business, $location);

            if ($access !== null) {
                $broken[] = $key;
                $this->error('  BROKEN: '.$access.' Leads are refused and the page falls back to email.');
            } elseif ($site->businessUid === null) {
                $this->warn('  OK, but not pinned: a phone change or a second business with this number would stop leads.');
                $this->warn('  After confirming this is the right business, set in sites/site-leads.json: "business_uid": "'.$business->uid.'"');
            } else {
                $this->info('  OK: leads reach this business.');
            }

            $this->submissionsWithoutContact($key, $business);
        }

        if ($matched === 0) {
            $this->error('No site matched'.($filter !== null ? ' --site='.$filter : '').'.');

            return self::FAILURE;
        }

        $this->newLine();

        if ($broken !== []) {
            $this->error(count($broken).' site(s) cannot deliver leads: '.implode(', ', $broken).'.');

            return self::FAILURE;
        }

        $this->info('Every lead site reaches a business.');

        return self::SUCCESS;
    }

    /** @return array<string, mixed> the raw registry entry */
    private function entry(string $key): array
    {
        $raw = config('site_leads.sites.'.$key);

        return is_array($raw) ? $raw + ['phone' => null, 'business_name' => null] : ['phone' => null, 'business_name' => null];
    }

    private function why(string $reason, SiteLeadSite $site): string
    {
        return match ($reason) {
            'business_not_found' => $site->businessUid !== null
                ? 'the pinned business_uid '.$site->businessUid.' is not an active business.'
                : 'no active business has the registry phone.',
            'business_ambiguous' => 'several active businesses have the registry phone and none is named exactly "'.$site->businessName.'".',
            'no_active_location' => 'the business has no active location.',
            default => 'the business cannot take leads ('.$reason.').',
        };
    }

    /** Why a resolved business would still refuse the lead (the public form's own checks), or null when it accepts. */
    private function access(Business $business, CustomerAccountAccessGuard $accounts, EntitlementManager $entitlements): ?string
    {
        $workspace = Workspace::query()->find($business->workspace_id);

        return match (true) {
            $workspace === null => 'the business has no workspace.',
            ! $workspace->is_active => 'the business\'s workspace is inactive.',
            $business->status !== BusinessStatus::Active => 'the business is not active.',
            $accounts->decisionForBusiness($business)->isLocked() => 'the customer account is locked.',
            ! $entitlements->decide($workspace, $business, PlatformFeature::Forms->value, (int) $business->customer_id)->allowed => 'the business has no Forms access on its plan.',
            default => null,
        };
    }

    /**
     * Why the site's existing form would refuse the lead (SiteLeadFormProvisioner::existingDeployment and the
     * controller's own checks), or null. With no form yet the first lead creates one, so there is nothing to refuse.
     */
    private function formState(string $key, Business $business, BusinessLocation $location): ?string
    {
        $link = SiteLeadForm::query()->where('site_key', $key)->first();
        $form = $link !== null && (int) $link->business_id === (int) $business->id
            ? Form::query()->where('id', $link->form_id)->where('business_id', $business->id)->first()
            : null;

        if ($form === null) {
            return null;
        }

        $deployment = FormDeployment::query()->where('form_id', $form->id)->where('business_location_id', $location->id)
            ->where('source', FormDeploymentSource::DirectLink->value)->first();
        $pages = $form->currentVersion()?->pageKeys() ?? [];

        return match (true) {
            ! $form->isActive() => 'the site\'s form "'.$form->name.'" (#'.$form->id.') is switched off.',
            $deployment !== null && ! $deployment->is_enabled => 'the direct link of the site\'s form "'.$form->name.'" (#'.$form->id.') is switched off at location "'.$location->name.'".',
            count($pages) > 1 => 'the site\'s form "'.$form->name.'" (#'.$form->id.') was turned into a questionnaire with several pages, which the website cannot answer.',
            default => null,
        };
    }

    /**
     * Businesses that might be the right one: the registry phone in ANY status, a name containing the registry name,
     * and --search. Listed only; the operator confirms one and pins its uid.
     *
     * @param  array<string, mixed>  $entry
     */
    private function candidates(array $entry, ?SiteLeadSite $site = null): void
    {
        $digits = preg_replace('/\D+/', '', (string) ($entry['phone'] ?? '')) ?? '';
        $found = new Collection;

        if (strlen($digits) >= 10) {
            $found = $found->merge(Business::query()->where('phone', 'like', '%'.substr($digits, -4))->get()
                ->filter(fn (Business $b) => SiteLeadBusinessResolver::samePhone($digits, (string) $b->phone)));
        }

        foreach (array_filter([trim((string) ($entry['business_name'] ?? '')), trim((string) $this->option('search'))]) as $name) {
            $found = $found->merge(Business::query()->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($name).'%'])->limit(20)->get());
        }

        if ($site?->businessUid !== null) {
            $found = $found->merge(Business::query()->where('uid', $site->businessUid)->get());
        }

        $found = $found->unique('id')->sortBy('id')->values();

        if ($found->isEmpty()) {
            $this->line('  No business has this phone or a similar name. Create the client\'s business in MotionGrove, or search with --search="<part of its name>".');

            return;
        }

        $this->line('  Possible businesses (confirm the right one, then pin its uid as "business_uid"):');

        foreach ($found as $business) {
            $active = BusinessLocation::query()->where('business_id', $business->id)->get()->contains(fn (BusinessLocation $l) => $l->isActive());
            $this->line(sprintf('    uid %s | "%s" | status %s | phone %s | %s',
                $business->uid, $business->name, $business->status?->value ?? '?', $business->phone ?: '(none)', $active ? 'has an active location' : 'NO active location'));
        }
    }

    /** Past submissions of the site's form that reached no contact, and why. */
    private function submissionsWithoutContact(string $key, ?Business $business): void
    {
        $link = SiteLeadForm::query()->where('site_key', $key)->first();

        if ($link === null) {
            return;
        }

        if ($business !== null && (int) $link->business_id !== (int) $business->id) {
            $this->warn('  The site\'s form belongs to another business (id '.$link->business_id.'): the next lead creates a new form at the business above.');
        }

        $form = Form::query()->find($link->form_id);
        $rows = $form === null ? collect() : FormSubmission::query()->where('form_id', $form->id)->whereNull('contact_id')->orderBy('id')->get();

        if ($rows->isEmpty()) {
            return;
        }

        $this->warn(sprintf('  %d submission(s) without a contact (answers kept on the submission):', $rows->count()));

        foreach ($rows->groupBy(fn (FormSubmission $s) => (string) ($s->contact_resolution?->value ?? $s->contact_resolution)) as $resolution => $group) {
            $this->line(sprintf('    %d %s', $group->count(), match ($resolution) {
                'ambiguous' => '"ambiguous": several contacts at the location share the phone, so none was picked. Merge the duplicates, then link the lead by hand.',
                'none' => '"none": the phone was missing or not a usable number, so no contact could be found or created.',
                'created', 'matched' => '"'.$resolution.'": a contact was linked, then deleted or merged away later.',
                default => '"'.$resolution.'".',
            }));

            if ($this->option('details')) {
                foreach ($group as $submission) {
                    $phone = (string) (((array) $submission->values)['phone'] ?? '');
                    $this->line(sprintf('      submission %s, %s, phone "%s"', $submission->uid, $submission->created_at, $phone));
                }
            }
        }
    }
}
