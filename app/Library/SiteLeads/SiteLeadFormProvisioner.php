<?php

namespace App\Library\SiteLeads;

use App\Enums\Forms\FormDeploymentSource;
use App\Library\Forms\FormManager;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\Form;
use App\Models\FormDeployment;
use App\Models\SiteLeadForm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The Forms V1 form a registered static site's leads are filed through.
 *
 * On a site's first lead (or after its form row is gone, or the registry points the site at another Business) this
 * creates, through FormManager like the owner's own builder would, one ACTIVE form "Website quote request (<key>)"
 * with the standard inquiry questions (SiteLeadFieldCatalog), each saving its answer to the business's matching
 * Contact custom field, creating a Contact and an Opportunity per response, offered at the resolved Location. After
 * that it keeps the form's mappings complete (SiteLeadFormRepairer) and otherwise only reads: an owner who switches
 * that form or its link off is respected, and the site's page falls back to email.
 *
 * The Business row is locked first, so two first leads arriving together create one form; the unique site_key index
 * is the backstop.
 */
final class SiteLeadFormProvisioner
{
    public function __construct(
        private readonly FormManager $forms,
        private readonly SiteLeadFormRepairer $repairer,
    ) {
    }

    /**
     * @throws SiteLeadUnavailableException
     */
    public function deploymentFor(SiteLeadSite $site, Business $business, BusinessLocation $location): FormDeployment
    {
        return DB::transaction(function () use ($site, $business, $location): FormDeployment {
            $business = Business::query()->whereKey($business->id)->lockForUpdate()->firstOrFail();

            $link = SiteLeadForm::query()->where('site_key', $site->key)->lockForUpdate()->first();
            $form = $link !== null && $link->business_id === (int) $business->id
                ? Form::query()->where('id', $link->form_id)->where('business_id', $business->id)->first()
                : null;

            if ($form !== null) {
                $deployment = $this->existingDeployment($business, $form, $location);
                $this->repair($site, $business, $form);

                return $deployment;
            }

            $form = $this->forms->create($business, [
                'name' => 'Website quote request ('.$site->key.')',
                'intro' => 'Quote requests sent from the '.$site->key.' website.',
                'submit_label' => 'Request my quote',
                'create_opportunity' => true,
                // Every standard answer already has its "Save answer to" contact field in the first version.
                'fields' => $this->repairer->standardFields($business),
            ]);
            $form = $this->forms->activate($business, $form);
            $deployment = $this->forms->setDeployment($business, $form, $location, true, FormDeploymentSource::DirectLink)
                ?? throw new SiteLeadUnavailableException('deployment_failed');

            SiteLeadForm::query()->updateOrCreate(['site_key' => $site->key], ['business_id' => $business->id, 'form_id' => $form->id]);

            return $deployment;
        });
    }

    /**
     * A form created before the standard questions carried their contact field mappings (or before a question was
     * added to the catalog) is brought up to date in place, as a new version of the SAME form, before this lead is
     * recorded against it — so the lead's answers are already saved to the contact when its automations run. An
     * up-to-date form is left untouched (no version is written). A repair that cannot be made never blocks the lead:
     * it is logged, and the answers are still kept on the submission.
     */
    private function repair(SiteLeadSite $site, Business $business, Form $form): void
    {
        try {
            $result = $this->repairer->apply($business, $form);

            if ($result['version_written']) {
                Log::info('site_leads.form_repaired', ['site' => $site->key, 'form_id' => $form->id, 'changes' => count($result['changes'])]);
            }
        } catch (\Throwable $e) {
            report($e);
            Log::warning('site_leads.form_repair_failed', ['site' => $site->key, 'form_id' => $form->id]);
        }
    }

    /**
     * The lead always lands at the location the resolver picked (the primary one). A link the owner switched off there
     * is respected even if another location's link is on; a location that never had a link (say, a new primary) gets one.
     */
    private function existingDeployment(Business $business, Form $form, BusinessLocation $location): FormDeployment
    {
        if (! $form->isActive()) {
            throw new SiteLeadUnavailableException('form_switched_off');
        }

        $deployment = FormDeployment::query()
            ->where('form_id', $form->id)
            ->where('business_location_id', $location->id)
            ->where('source', FormDeploymentSource::DirectLink->value)
            ->first();

        if ($deployment !== null) {
            return $deployment->is_enabled ? $deployment : throw new SiteLeadUnavailableException('form_switched_off');
        }

        return $this->forms->setDeployment($business, $form, $location, true, FormDeploymentSource::DirectLink)
            ?? throw new SiteLeadUnavailableException('deployment_failed');
    }
}
