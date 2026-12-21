<?php

namespace App\Console\Commands;

use App\Library\SiteLeads\SiteLeadBusinessResolver;
use App\Library\SiteLeads\SiteLeadFieldMapper;
use App\Library\SiteLeads\SiteLeadFormRepairer;
use App\Library\SiteLeads\SiteLeadHistoryRecovery;
use App\Library\SiteLeads\SiteLeadRegistry;
use App\Library\SiteLeads\SiteLeadUnavailableException;
use App\Models\Business;
use App\Models\Form;
use App\Models\SiteLeadForm;
use Illuminate\Console\Command;

/**
 * Diagnoses and repairs the website quote forms of MotionGrove-hosted static sites (sites/site-leads.json), and
 * restores the inquiry details their past leads kept but never saved to the contact.
 *
 * DRY RUN BY DEFAULT: without --apply it reads only, creates no custom field and writes no form version.
 *   --apply            add the missing "Save answer to" mappings (creating a missing standard contact field), as a
 *                      new version of the same form: form id, link, deployments and automation triggers are kept.
 *   --restore-values   with --apply, also fill EMPTY contact fields from each contact's past inquiry
 *                      (SiteLeadHistoryRecovery: never overwrites, never mixes events, triggers nothing).
 *   --use-latest       for a contact who sent several different inquiries, take the latest one instead of skipping them.
 *   --details          list each contact's values, conflicts and skipped answers (contains customer data).
 *
 * Nothing it does sends a message, runs an automation, creates an opportunity or a contact, or fires a staff alert.
 */
class SiteLeadsRepairCommand extends Command
{
    protected $signature = 'site-leads:repair
        {--site= : One site key from sites/site-leads.json, e.g. maephotobooth}
        {--business= : One business uid}
        {--apply : Write the form mapping repair (default is a dry run)}
        {--restore-values : With --apply, also restore empty contact fields from past inquiries}
        {--use-latest : For contacts with several different inquiries, restore from their latest one}
        {--details : List every value, conflict and skipped answer (contains customer data)}';

    protected $description = 'Diagnose and repair website lead forms and restore their past inquiry details (dry run by default).';

    public function handle(
        SiteLeadRegistry $registry,
        SiteLeadBusinessResolver $resolver,
        SiteLeadFieldMapper $mapper,
        SiteLeadFormRepairer $repairer,
        SiteLeadHistoryRecovery $recovery,
    ): int {
        $apply = (bool) $this->option('apply');
        $restore = (bool) $this->option('restore-values');

        if ($restore && ! $apply) {
            $this->error('--restore-values needs --apply. Run without both first to see what would change.');

            return self::INVALID;
        }

        $siteFilter = $this->option('site') !== null ? strtolower(trim((string) $this->option('site'))) : null;
        $businessFilter = $this->option('business') !== null ? trim((string) $this->option('business')) : null;

        $this->line($apply
            ? '<comment>APPLY</comment>: mappings will be repaired'.($restore ? ' and empty contact fields restored' : '').'.'
            : '<info>DRY RUN</info>: nothing will be written. Add --apply to repair mappings, and --restore-values to restore values.');

        $keys = array_values(array_unique(array_merge($registry->keys(), SiteLeadForm::query()->pluck('site_key')->all())));
        sort($keys);
        $matched = 0;
        $totals = ['changes' => 0, 'restorable' => 0, 'restored' => 0, 'conflicts' => 0, 'skipped' => 0, 'multiple' => 0];

        foreach ($keys as $key) {
            if ($siteFilter !== null && $key !== $siteFilter) {
                continue;
            }

            $link = SiteLeadForm::query()->where('site_key', $key)->first();

            if ($registry->hostingOnly($key) && $link === null) {
                if ($siteFilter !== null) {
                    $matched++;
                    $this->newLine();
                    $this->line('<options=bold>'.$key.'</> — hosting only ("leads": false): no lead form, nothing to repair.');
                }

                continue;
            }

            ['site' => $site, 'problem' => $problem] = $registry->inspect($key);
            $reason = null;
            $business = $link !== null ? Business::query()->find($link->business_id) : null;
            $registered = null;

            if ($site !== null) {
                try {
                    [$registered] = $resolver->resolve($site);
                } catch (SiteLeadUnavailableException $e) {
                    $registered = null;
                    $reason = $e->getMessage();
                }
            }

            $business ??= $registered;

            if ($businessFilter !== null && ($business === null || $business->uid !== $businessFilter)) {
                continue;
            }

            $matched++;
            $this->newLine();
            $this->line('<options=bold>'.$key.'</>'.($business !== null ? ' — business "'.$business->name.'" ('.$business->uid.')' : ''));

            if ($site === null) {
                $this->warn('  Not a usable entry in sites/site-leads.json ('.$problem.'): the site cannot post leads.');
            }

            if ($business === null) {
                $this->warn('  No business resolved'.($reason !== null ? ' ('.$reason.')' : '').': leads are refused and the page falls back to email.');
                $this->warn('  Run php artisan site-leads:check --site='.$key.' to see why and which business uid to pin.');

                continue;
            }

            if ($registered !== null && $link !== null && (int) $registered->id !== (int) $link->business_id) {
                $this->warn('  The registry now resolves to business '.$registered->uid.'; its next lead will create a new form there. Reporting the linked business.');
            }

            $form = $link !== null ? Form::query()->where('id', $link->form_id)->where('business_id', $business->id)->first() : null;

            if ($form === null) {
                $this->line('  No form yet (no lead received). The first lead creates it with every answer mapped.');
                $this->reportMappings($mapper->resolve($business, false));

                continue;
            }

            $this->line(sprintf('  Form #%d "%s", version %d, %s.', $form->id, $form->name, $form->current_version, $form->isActive() ? 'active' : 'switched off'));

            if ($apply) {
                $result = $repairer->apply($business, $form);
                $form->refresh();
                $fields = $form->currentVersion()?->fields ?? [];
                $this->line($result['version_written']
                    ? '  Repaired: wrote version '.$form->current_version.' of the same form.'
                    : '  Mappings already complete: no new version written.');
            } else {
                $result = $repairer->plan($business, $form, false);
                $fields = $result['fields'];
            }

            foreach ($result['changes'] as $change) {
                $this->line('  '.($apply ? 'done' : 'would').': '.$change);
            }

            foreach ($result['conflicts'] as $conflict) {
                $this->warn('  not mapped: '.$conflict);
            }

            $totals['changes'] += count($result['changes']);

            $destinations = $repairer->destinations($business, $fields, $result['mappings']);
            $report = $recovery->run($business, $form, $destinations, $site?->fieldAliases ?? [], $apply && $restore, (bool) $this->option('use-latest'));

            $this->line(sprintf('  Past leads: %d submission(s) from %d contact(s)%s; every answer is kept on its submission.',
                $report['submissions'], $report['contacts'], $report['no_contact'] > 0 ? ', '.$report['no_contact'].' without a contact' : ''));
            $this->line(sprintf('  Contact fields: %d %s, %d already correct, %d conflict(s) left alone, %d answer(s) skipped, %d contact(s) with several different inquiries%s.',
                $apply && $restore ? $report['restored'] : count($report['restorable']),
                $apply && $restore ? 'restored' : 'restorable',
                $report['unchanged'], count($report['conflicts']), count($report['skipped']), count($report['multiple_events']),
                $this->option('use-latest') ? ' (restored from their latest)' : ' (skipped; --use-latest takes their latest)'));

            $totals['restorable'] += count($report['restorable']);
            $totals['restored'] += $report['restored'];
            $totals['conflicts'] += count($report['conflicts']);
            $totals['skipped'] += count($report['skipped']);
            $totals['multiple'] += count($report['multiple_events']);

            if ($this->option('details')) {
                $this->details($report);
            }
        }

        if ($matched === 0) {
            $this->error('No site matched'.($siteFilter !== null ? ' --site='.$siteFilter : '').($businessFilter !== null ? ' --business='.$businessFilter : '').'.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->info(sprintf('%d site(s). Mapping changes %s: %d. Contact values %s: %d. Conflicts: %d. Skipped answers: %d. Contacts with several inquiries: %d.',
            $matched, $apply ? 'made' : 'needed', $totals['changes'],
            $apply && $restore ? 'restored' : 'restorable', $apply && $restore ? $totals['restored'] : $totals['restorable'],
            $totals['conflicts'], $totals['skipped'], $totals['multiple']));

        return self::SUCCESS;
    }

    /** @param array<string, array<string, mixed>> $mappings */
    private function reportMappings(array $mappings): void
    {
        foreach ($mappings as $key => $mapping) {
            $this->line(sprintf('    %s → %s', $key, match ($mapping['status']) {
                SiteLeadFieldMapper::REUSED => 'existing field "'.$mapping['label'].'"',
                SiteLeadFieldMapper::TO_CREATE => 'new field "'.$mapping['label'].'"',
                default => 'not saved to a field: '.$mapping['reason'],
            }));
        }
    }

    private function details(array $report): void
    {
        foreach ($report['restorable'] as $row) {
            $this->line(sprintf('    contact #%d: %s = "%s" (from %s)%s', $row['contact_id'], $row['field'], $row['value'], $row['submission'], $row['pending_field'] ? ' [field created on --apply]' : ''));
        }

        foreach ($report['conflicts'] as $row) {
            $this->line(sprintf('    CONFLICT contact #%d: %s is "%s" on the contact, "%s" on submission %s — left as is', $row['contact_id'], $row['field'], $row['contact_value'], $row['submission_value'], $row['submission']));
        }

        foreach ($report['skipped'] as $row) {
            $this->line(sprintf('    SKIPPED contact #%d: %s "%s" (submission %s): %s', $row['contact_id'], $row['question'], $row['value'], $row['submission'], $row['reason']));
        }

        foreach ($report['multiple_events'] as $row) {
            $this->line(sprintf('    SEVERAL INQUIRIES contact #%d: %d submissions with different details (latest %s) — not restored', $row['contact_id'], $row['submissions'], $row['latest']));
        }
    }
}
