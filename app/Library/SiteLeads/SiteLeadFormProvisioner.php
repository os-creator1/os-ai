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

/**
 * The Forms V1 form a registered static site's leads are filed through.
 *
 * On a site's first lead (or after its form row is gone, or the registry points the site at another Business) this
 * creates, through FormManager like the owner's own builder would, one ACTIVE form "Website quote request (<key>)"
 * with the site's standard fields, creating a Contact and an Opportunity per response, offered at the resolved
 * Location. After that it only reads: an owner who switches that form or its link off is respected, and the site's
 * page falls back to email.
 *
 * The Business row is locked first, so two first leads arriving together create one form; the unique site_key index
 * is the backstop.
 */
final class SiteLeadFormProvisioner
{
    /** The posted field names, which are also the form's field keys. */
    public const FIELDS = [
        ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'contact_name' => true],
        ['key' => 'phone', 'label' => 'Phone', 'type' => 'phone', 'required' => true],
        ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => false],
        ['key' => 'event_date', 'label' => 'Event date', 'type' => 'date', 'required' => false],
        ['key' => 'venue', 'label' => 'Venue or city', 'type' => 'text', 'required' => false],
        ['key' => 'guests', 'label' => 'Guest count', 'type' => 'text', 'required' => false],
        ['key' => 'service', 'label' => 'Service', 'type' => 'text', 'required' => false],
        ['key' => 'message', 'label' => 'Message', 'type' => 'textarea', 'required' => false],
        ['key' => 'source_page', 'label' => 'Sent from page', 'type' => 'text', 'required' => false],
    ];

    public function __construct(private readonly FormManager $forms)
    {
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
                return $this->existingDeployment($business, $form, $location);
            }

            $form = $this->forms->create($business, [
                'name' => 'Website quote request ('.$site->key.')',
                'intro' => 'Quote requests sent from the '.$site->key.' website.',
                'submit_label' => 'Request my quote',
                'create_opportunity' => true,
                'fields' => self::FIELDS,
            ]);
            $form = $this->forms->activate($business, $form);
            $deployment = $this->forms->setDeployment($business, $form, $location, true, FormDeploymentSource::DirectLink)
                ?? throw new SiteLeadUnavailableException('deployment_failed');

            SiteLeadForm::query()->updateOrCreate(['site_key' => $site->key], ['business_id' => $business->id, 'form_id' => $form->id]);

            return $deployment;
        });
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
