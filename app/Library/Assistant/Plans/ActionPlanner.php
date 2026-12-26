<?php

namespace App\Library\Assistant\Plans;

use App\Library\Assistant\AssistantActionService;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantProposals;
use App\Library\Assistant\AssistantToolRegistry;
use App\Library\Assistant\AssistantTurn;
use App\Models\AssistantActionPlan;
use App\Models\AssistantActionProposal;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use Illuminate\Support\Str;

/**
 * A request that needs several changes. Each step is prepared, previewed and confirmed on its own, one at a time: a
 * plan grants no authority of its own, and a later step is prepared from the data as it then stands. Progress is stored,
 * so an interrupted plan can be resumed.
 */
final class ActionPlanner
{
    public const MAX_STEPS = 5;

    public function __construct(private readonly AssistantProposals $proposals)
    {
    }

    /** @param array<int, mixed> $steps */
    public function start(AssistantContext $context, ?AssistantConversation $conversation, ?AssistantMessage $userMessage, array $steps, string $intro): AssistantTurn
    {
        $registry = app(AssistantToolRegistry::class);
        $available = $registry->availableActions($context);
        $clean = [];

        foreach ($steps as $step) {
            $tool = is_array($step) && is_string($step['tool'] ?? null) ? $step['tool'] : '';

            if (! isset($available[$tool])) {
                return new AssistantTurn(AssistantTurn::UNSUPPORTED, "Part of that isn't something I can do for you from here, so I have not started any of it.", ['links' => []]);
            }

            $clean[] = ['tool' => $tool, 'args' => is_array($step['args'] ?? null) ? $step['args'] : [], 'title' => $available[$tool]->definition()->title, 'status' => 'waiting', 'proposal_uid' => null];
        }

        if (count($clean) < 2 || count($clean) > self::MAX_STEPS) {
            return new AssistantTurn(AssistantTurn::CLARIFY, 'Let\'s do that in smaller pieces. What should I do first?');
        }

        $plan = AssistantActionPlan::query()->create([
            'uid' => (string) Str::uuid(),
            'business_id' => $context->business->id,
            'user_id' => $context->user->id,
            'conversation_id' => $conversation?->id,
            'status' => AssistantActionPlan::ACTIVE,
            'steps' => $clean,
            'current_step' => 0,
        ]);

        return $this->prepareCurrent($context, $plan, $conversation, $userMessage, $intro);
    }

    /** Prepare the step the plan is on. Also how a plan is resumed after an interruption or an expired preview. */
    public function prepareCurrent(AssistantContext $context, AssistantActionPlan $plan, ?AssistantConversation $conversation, ?AssistantMessage $userMessage, string $intro = ''): AssistantTurn
    {
        // Serialized per plan, so two resumes cannot each prepare their own copy of the same step.
        return \Illuminate\Support\Facades\Cache::lock('grove:plan:' . $plan->id, 30)->block(5, fn (): AssistantTurn => $this->prepareLocked($context, $plan->refresh(), $conversation, $userMessage, $intro));
    }

    private function prepareLocked(AssistantContext $context, AssistantActionPlan $plan, ?AssistantConversation $conversation, ?AssistantMessage $userMessage, string $intro): AssistantTurn
    {
        $current = $this->currentProposal($context, $plan);

        if ($current?->status === AssistantActionProposal::FAILED && ! $current->mayRetry()) {
            $this->cancel($plan);

            return new AssistantTurn(AssistantTurn::UNSUPPORTED, 'This step failed. Check the result before starting again.', ['plan' => $this->view($plan)]);
        }

        // A step that already ran (even if nobody recorded it, e.g. its conversation was deleted) is never prepared again.
        if ($current !== null && in_array($current->status, [AssistantActionProposal::COMPLETED, AssistantActionProposal::HANDED_OFF], true)) {
            $plan = $this->record($context, $current) ?? $plan;

            if ($plan->status !== AssistantActionPlan::ACTIVE) {
                return new AssistantTurn(AssistantTurn::ANSWER, 'All the steps are done.', ['links' => [], 'plan' => $this->view($plan)]);
            }

            $current = $this->currentProposal($context, $plan);
        }

        // A step whose proposal could still run is handed back as it is: a second copy would run alongside it. That is an
        // open preview, one that is executing, or a failed one that may be retried.
        if ($current !== null && $this->canStillRun($current)) {
            return new AssistantTurn(AssistantTurn::PROPOSAL, 'Here is the step waiting for your confirmation.', ['plan' => $this->view($plan)], $current);
        }

        $steps = $plan->steps;
        $index = $plan->current_step;
        $step = $steps[$index] ?? null;
        $tool = $step === null ? null : app(AssistantToolRegistry::class)->action($step['tool']);

        if ($plan->status !== AssistantActionPlan::ACTIVE || $tool === null || ! isset(app(AssistantToolRegistry::class)->availableActions($context)[$step['tool']])) {
            return new AssistantTurn(AssistantTurn::UNSUPPORTED, "That step isn't available any more, so nothing was done.", ['links' => [], 'plan' => $this->view($plan)]);
        }

        $position = 'Step ' . ($index + 1) . ' of ' . count($steps) . '. ';
        $turn = $this->proposals->prepare($context, $conversation, $userMessage, $tool, $step['args'], $position . ($intro !== '' ? $intro : $step['title'] . '.'));

        if (($turn->payload['already_satisfied'] ?? false) === true) {
            $steps[$index]['status'] = 'skipped';
            $steps[$index]['proposal_uid'] = null;
            $finished = ++$index >= count($steps);
            $plan->update(['steps' => $steps, 'current_step' => $index,
                'status' => $finished ? AssistantActionPlan::COMPLETED : AssistantActionPlan::ACTIVE]);
            if ($finished) {
                return new AssistantTurn(AssistantTurn::ANSWER, $position . $turn->body . ' The plan is complete.', ['plan' => $this->view($plan)]);
            }

            return $this->prepareLocked($context, $plan, $conversation, $userMessage, $turn->body);
        }

        if ($turn->proposal !== null) {
            $steps[$index]['status'] = 'proposed';
            $steps[$index]['proposal_uid'] = $turn->proposal->uid;
            $plan->update(['steps' => $steps]);
        }

        return new AssistantTurn($turn->kind, $turn->body, $turn->payload + ['plan' => $this->view($plan->refresh())], $turn->proposal);
    }

    private function canStillRun(AssistantActionProposal $proposal): bool
    {
        return match ($proposal->status) {
            AssistantActionProposal::EXECUTING => true,
            AssistantActionProposal::PENDING => $proposal->expires_at->isFuture(),
            AssistantActionProposal::FAILED => $proposal->mayRetry() && $proposal->expires_at->isFuture(),
            default => false,
        };
    }

    public function currentProposal(AssistantContext $context, AssistantActionPlan $plan): ?AssistantActionProposal
    {
        $uid = $plan->steps[$plan->current_step]['proposal_uid'] ?? null;

        return $uid === null ? null : AssistantActionProposal::query()
            ->where('uid', $uid)
            ->where('workspace_id', $context->workspace->id)
            ->where('business_id', $context->business->id)
            ->where('user_id', $context->user->id)
            ->first();
    }

    /**
     * A step's proposal finished. Returns the plan when it was part of one, advanced or cancelled; the caller prepares
     * the next step (with its own message) when the plan is still active.
     */
    public function record(AssistantContext $context, AssistantActionProposal $proposal): ?AssistantActionPlan
    {
        $plan = AssistantActionPlan::query()
            ->where('business_id', $context->business->id)
            ->where('user_id', $context->user->id)
            ->where('status', AssistantActionPlan::ACTIVE)
            ->whereJsonContains('steps', [['proposal_uid' => $proposal->uid]])
            ->first();

        if ($plan === null) {
            return null;
        }

        $steps = $plan->steps;
        $index = $plan->current_step;

        if (($steps[$index]['proposal_uid'] ?? null) !== $proposal->uid) {
            return null;
        }

        // A send that happens after approval records its failure in the result; later steps must not build on it.
        // The plan stops rather than retries, since "could not confirm" may mean it did go out.
        if (($proposal->status === AssistantActionProposal::FAILED && ! $proposal->mayRetry())
            || (($proposal->fresh()?->result['ok'] ?? null) === false && $proposal->status === AssistantActionProposal::COMPLETED)) {
            $steps[$index]['status'] = 'failed';
            $plan->update(['steps' => $steps]);
            $this->cancel($plan->refresh());
        } elseif (in_array($proposal->status, [AssistantActionProposal::COMPLETED, AssistantActionProposal::HANDED_OFF], true)) {
            $steps[$index]['status'] = 'done';
            $index++;
            $plan->update(['steps' => $steps, 'current_step' => $index, 'status' => $index >= count($steps) ? AssistantActionPlan::COMPLETED : AssistantActionPlan::ACTIVE]);
        } elseif ($proposal->status === AssistantActionProposal::DECLINED) {
            $this->cancel($plan);
        } else {
            $steps[$index]['status'] = $proposal->status;
            $plan->update(['steps' => $steps]);
        }

        return $plan->refresh();
    }

    public function cancel(AssistantActionPlan $plan): void
    {
        $steps = array_map(function (array $s): array {
            if (! in_array($s['status'], ['done', 'skipped', 'failed'], true)) {
                $s['status'] = 'cancelled';
            }

            return $s;
        }, $plan->steps);
        $plan->update(['status' => AssistantActionPlan::CANCELLED, 'steps' => $steps]);
    }

    public function find(AssistantContext $context, string $uid): ?AssistantActionPlan
    {
        return AssistantActionPlan::query()->where('uid', $uid)->where('business_id', $context->business->id)->where('user_id', $context->user->id)->first();
    }

    /** @return array<string, mixed> */
    public function view(AssistantActionPlan $plan): array
    {
        return [
            'uid' => $plan->uid,
            'status' => $plan->status,
            'current_step' => $plan->current_step,
            'steps' => array_map(fn (array $s): array => ['title' => $s['title'], 'status' => $s['status'], 'proposal_uid' => $s['proposal_uid']], $plan->steps),
        ];
    }
}
