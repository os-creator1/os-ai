<?php

namespace App\Enums\Crm;

/** One kind of entry in a deal's history (crm_opportunity_history.event). */
enum CrmOpportunityHistoryEvent: string
{
    case Created = 'created';
    case StageChanged = 'stage_changed';
    case Won = 'won';
    case Lost = 'lost';
    case Reopened = 'reopened';
    case ContactStatusChanged = 'contact_status_changed';

    /**
     * An administrative move of the whole pipeline (Manage pipelines → Delete → move). A
     * history row only: no occurrence is raised for it, so it can never start an
     * automation, email or text.
     */
    case PipelineChanged = 'pipeline_changed';
}
