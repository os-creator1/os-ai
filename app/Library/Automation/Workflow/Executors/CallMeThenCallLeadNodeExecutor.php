<?php

namespace App\Library\Automation\Workflow\Executors;

use App\Enums\Automation\Workflow\WorkflowNodeType;
use App\Library\Automation\Calling\AutomationCallCoordinator;
use App\Library\Automation\Workflow\Contracts\NodeExecutionOutcome;
use App\Library\Automation\Workflow\Contracts\NodeExecutor;
use App\Models\AutomationEnrollment;
use App\Models\AutomationWorkflowNode;
use App\Models\Business;
use App\Models\Contacts;

/**
 * "Call me, then call the lead". The step only INVITES: it records one attempt, sends a privacy-safe push and schedules the invitation's
 * expiry, then lets the journey continue. The lead is dialled later, by the coordinator, only after the staff member explicitly accepts
 * in the app and their app audio connects. Side-effect class External: recovery never re-runs an interrupted step (the attempt row is the
 * idempotency anyway).
 */
class CallMeThenCallLeadNodeExecutor implements NodeExecutor
{
    public function __construct(private readonly AutomationCallCoordinator $coordinator)
    {
    }

    public function handles(): WorkflowNodeType
    {
        return WorkflowNodeType::CallMeThenCallLead;
    }

    public function execute(AutomationWorkflowNode $node, AutomationEnrollment $enrollment, Business $business, Contacts $contact): NodeExecutionOutcome
    {
        return $this->coordinator->start($node, $enrollment, $business, $contact);
    }
}
