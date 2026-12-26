<?php

namespace App\Library\Assistant\Agency;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\Capability\InputSchema;
use App\Library\Assistant\Rollout\Rollout;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Library\Opportunity\CanonicalJson;
use App\Models\Business;
use App\Models\GroveAgencyProposal;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Operations across an agency's linked client Businesses. Authority over the agency is re-read at every step, the client
 * list always comes from the agency's active relationships (never from the request), every client is checked again at
 * the moment it is acted on, and one client's failure is recorded without undoing the others.
 */
final class AgencyAssistant
{
    private const TTL_MINUTES = 15;

    /** After this long a run that never finished (a crashed request) may be picked up again; finished clients are skipped. */
    private const LEASE_MINUTES = 10;

    /** @var array<string, AgencyOperation> */
    private array $operations = [];

    /** @param iterable<AgencyOperation> $operations */
    public function __construct(
        iterable $operations,
        private readonly AgencySeoContext $context,
        private readonly AgencySeoBoard $board,
        private readonly Rollout $rollout,
    ) {
        foreach ($operations as $operation) {
            $this->operations[$operation->key()] = $operation;
        }
    }

    /** May this person use the agency assistant for this Workspace at all? */
    public function authorized(Workspace $agency, User $actor): bool
    {
        return $this->context->hasAuthority((int) $actor->id, $agency);
    }

    /** @return array<string, AgencyOperation> only what is switched on, for this agency, right now */
    public function operations(Workspace $agency, User $actor): array
    {
        if (! $this->authorized($agency, $actor)) {
            return [];
        }

        $rows = $this->rollout->rows((int) $agency->id);

        return array_filter($this->operations, fn (AgencyOperation $o): bool => $o->available($agency)
            && $this->rollout->allows($o->key(), 'agency', $o->writes(), (int) $agency->id, $rows)
            && ($o->module() === 'agency' || $this->rollout->allows($o->key(), $o->module(), $o->writes(), (int) $agency->id, $rows)));
    }

    /** @return list<array<string, mixed>> */
    public function describe(Workspace $agency, User $actor): array
    {
        return array_values(array_map(fn (AgencyOperation $o): array => [
            'key' => $o->key(),
            'title' => $o->title(),
            'description' => $o->description(),
            'kind' => $o->writes() ? 'action' : 'read',
            'input_schema' => InputSchema::fromRules($this->rules($o)),
        ], $this->operations($agency, $actor)));
    }

    /** @return array<string, mixed> */
    public function read(Workspace $agency, User $actor, string $key, mixed $args): array
    {
        $operation = $this->operation($agency, $actor, $key, false);
        $args = $this->arguments($operation, $args);
        $result = $operation->read($agency, $actor, $this->clients($agency, $args), $args);
        $columns = $result['columns'] ?? $this->columnsFrom($result['clients']);
        $blocks = Blocks::list(Blocks::table(
            array_values($columns),
            array_map(fn (array $row): array => array_map(fn (string $k) => is_scalar($row[$k] ?? null) ? $row[$k] : null, array_keys($columns)), $result['clients']),
            $operation->title(),
        ));

        return ['operation' => $key, 'message' => $result['message'], 'clients' => $result['clients'], 'blocks' => $blocks];
    }

    public function prepare(Workspace $agency, User $actor, string $key, mixed $args, string $clientRequestId): GroveAgencyProposal
    {
        $operation = $this->operation($agency, $actor, $key, true);
        $existing = GroveAgencyProposal::query()->where('user_id', $actor->id)->where('agency_workspace_id', $agency->id)->where('client_request_id', $clientRequestId)->first();

        if ($existing !== null) {
            return $existing;
        }

        $args = $this->arguments($operation, $args);
        $included = [];
        $excluded = [];
        $targets = [];
        $cost = 0;

        foreach ($this->clients($agency, $args) as $business) {
            $link = $this->context->relationship((int) $agency->id, $business);
            $reason = $link === null ? 'No longer linked' : $operation->ineligible($agency, $actor, $business, $link, $args);

            if ($reason !== null) {
                $excluded[] = ['client' => $business->uid, 'name' => (string) $business->name, 'reason' => $reason];

                continue;
            }

            $plan = $operation->plan($agency, $business, $link, $args);
            $cost += $plan['cost_micros'];
            $included[] = ['client' => $business->uid, 'name' => (string) $business->name, 'line' => $plan['line']];
            $targets[] = ['business_id' => (int) $business->id, 'state' => $plan['state']];
        }

        if ($targets === []) {
            $why = collect($excluded)->countBy('reason')->map(fn (int $n, string $r): string => $r . ' (' . $n . ')')->implode(', ');

            throw new AssistantActionRefused('no_eligible_clients', 'No client is eligible for that right now' . ($why === '' ? '.' : ': ' . $why . '.'));
        }

        $preview = [
            'title' => $operation->title() . ' for ' . count($targets) . ' ' . (count($targets) === 1 ? 'client' : 'clients'),
            'effects' => array_values(array_filter([$operation->effect()])),
            'clients' => $included,
            'excluded' => $excluded,
            'cost' => $cost === 0 ? null : 'Up to $' . number_format($cost / 1_000_000, 2) . ' of the agency AI allowance already authorised',
        ];

        return GroveAgencyProposal::query()->create([
            'uid' => (string) Str::uuid(),
            'agency_workspace_id' => $agency->id,
            'user_id' => $actor->id,
            'operation' => $key,
            'params' => $args,
            'preview' => $preview,
            'targets' => $targets,
            'params_hash' => $this->hash($key, $args, $preview, $targets, (int) $agency->id, (int) $actor->id),
            'status' => 'pending',
            'results' => [],
            'client_request_id' => $clientRequestId,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);
    }

    public function token(GroveAgencyProposal $p): string
    {
        return hash_hmac('sha256', 'agency|' . $p->uid . '|' . $p->params_hash, (string) config('app.key'));
    }

    public function find(Workspace $agency, User $actor, string $uid): GroveAgencyProposal
    {
        return GroveAgencyProposal::query()->where('uid', $uid)->where('user_id', $actor->id)->where('agency_workspace_id', $agency->id)->first()
            ?? throw new AssistantActionRefused('not_found', 'That action was not found.');
    }

    public function confirm(Workspace $agency, User $actor, string $uid, string $token): GroveAgencyProposal
    {
        $claimed = false;
        $p = DB::transaction(function () use ($agency, $actor, $uid, $token, &$claimed): GroveAgencyProposal {
            $p = GroveAgencyProposal::query()->whereKey($this->find($agency, $actor, $uid)->id)->lockForUpdate()->firstOrFail();

            if (! hash_equals($this->token($p), $token) || ! hash_equals($p->params_hash, $this->hash($p->operation, $p->params, $p->preview, $p->targets, (int) $p->agency_workspace_id, (int) $p->user_id))) {
                throw new AssistantActionRefused('token_mismatch', 'The confirmation does not match what was shown.');
            }

            $resume = $p->status === 'running' && $p->claimed_at?->lt(now()->subMinutes(self::LEASE_MINUTES));

            if ($p->status !== 'pending' && ! $resume) {
                return $p;
            }

            if ($p->status === 'pending' && $p->expires_at->isPast()) {
                $p->update(['status' => 'expired']);

                return $p;
            }

            $p->update(['status' => 'running', 'claimed_at' => now()]);
            $claimed = true;

            return $p;
        });

        return $claimed ? $this->apply($agency, $actor, $p) : $p;
    }

    public function cancel(Workspace $agency, User $actor, string $uid): GroveAgencyProposal
    {
        $p = $this->find($agency, $actor, $uid);
        GroveAgencyProposal::query()->whereKey($p->id)->where('status', 'pending')->update(['status' => 'declined']);

        return $p->fresh();
    }

    /** Client by client, outside any surrounding transaction: an action may call a provider, and each stands alone. */
    private function apply(Workspace $agency, User $actor, GroveAgencyProposal $p): GroveAgencyProposal
    {
        $results = $p->results ?? [];
        $done = array_flip(array_column($results, 'business_id'));

        foreach ($p->targets as $target) {
            if (isset($done[$target['business_id']])) {
                continue;
            }

            $business = Business::query()->find($target['business_id']);
            [$status, $note] = $this->applyOne($agency->fresh() ?? $agency, $actor, $p, $business, $target['state']);
            $results[] = ['business_id' => $target['business_id'], 'client' => $business?->uid, 'name' => (string) $business?->name, 'status' => $status, 'note' => $note];
            $p->update(['results' => $results, 'claimed_at' => now()]);
        }

        $done = count(array_filter($results, fn (array $r): bool => $r['status'] === 'done'));
        $p->update(['status' => $done === count($results) ? 'completed' : ($done === 0 ? 'failed' : 'partial')]);

        return $p;
    }

    /** @return array{0: string, 1: string} */
    private function applyOne(Workspace $agency, User $actor, GroveAgencyProposal $p, ?Business $business, string $state): array
    {
        // Everything is asked again now: authority, rollout, the link to this client, eligibility and the previewed state.
        $operation = $this->operations($agency, $actor)[$p->operation] ?? null;

        if ($operation === null) {
            return ['skipped', 'This is no longer available to you'];
        }

        $link = $business === null || $this->board->business($agency, (string) $business->uid) === null ? null : $this->context->relationship((int) $agency->id, $business);

        if ($link === null) {
            return ['skipped', 'No longer your client'];
        }

        try {
            if (($reason = $operation->ineligible($agency, $actor, $business, $link, $p->params)) !== null) {
                return ['skipped', $reason];
            }

            if (! hash_equals($state, $operation->plan($agency, $business, $link, $p->params)['state'])) {
                return ['skipped', 'Changed since the preview'];
            }

            $outcome = $operation->apply($agency, $actor, $business, $link, $p->params);

            return [$outcome['ok'] ? 'done' : 'not_done', $outcome['note']];
        } catch (AssistantActionRefused $e) {
            return ['not_done', $e->getMessage()];
        } catch (\Throwable $e) {
            report($e);

            return ['failed', 'That did not go through for this client'];
        }
    }

    private function operation(Workspace $agency, User $actor, string $key, bool $writes): AgencyOperation
    {
        $operation = $this->operations($agency, $actor)[$key] ?? null;

        if ($operation === null || $operation->writes() !== $writes) {
            throw new AssistantActionRefused('unknown_operation', 'That is not something you can do here.');
        }

        return $operation;
    }

    /** @return array<string, mixed> */
    private function rules(AgencyOperation $operation): array
    {
        return $operation->rules() + ['client' => ['nullable', 'string', 'max:64']];
    }

    /** @return array<string, mixed> */
    private function arguments(AgencyOperation $operation, mixed $args): array
    {
        $rules = $this->rules($operation);

        return Validator::make(is_array($args) ? array_intersect_key($args, $rules) : [], $rules)->validate();
    }

    /** @return list<Business> */
    private function clients(Workspace $agency, array $args): array
    {
        if (($args['client'] ?? '') === '') {
            return $this->board->businesses($agency);
        }

        return [$this->board->business($agency, (string) $args['client'])
            ?? throw new AssistantActionRefused('not_your_client', 'That client is not managed by your agency.')];
    }

    /** @return array<string, string> */
    private function columnsFrom(array $rows): array
    {
        $columns = [];

        foreach (array_keys($rows[0] ?? []) as $key) {
            if ($key !== 'client') {
                $columns[$key] = Str::headline((string) $key);
            }
        }

        return $columns === [] ? ['name' => 'Client'] : $columns;
    }

    private function hash(string $key, array $params, array $preview, array $targets, int $agencyId, int $userId): string
    {
        return hash('sha256', CanonicalJson::encode(['op' => $key, 'params' => $params, 'preview' => $preview, 'targets' => $targets, 'agency' => $agencyId, 'user' => $userId]));
    }
}
