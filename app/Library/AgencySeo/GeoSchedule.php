<?php

namespace App\Library\AgencySeo;

use App\Models\AgencySeoAuthorization;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * Weekly or monthly map-grid scans the agency owner has authorized for one client, up to a monthly maximum. One scan
 * per keyword per period, whatever the scheduler does.
 */
final class GeoSchedule
{
    public const FREQUENCIES = ['weekly' => 4.35, 'monthly' => 1.0];

    public const MAX_KEYWORDS = 5;

    public function __construct(private readonly GeoScanner $scanner, private readonly SpendGate $spend, private readonly AgencySeoContext $context) {}

    /** List-price cost per month, micro-USD. */
    public function monthlyCost(int $keywords, int $size, string $frequency): int
    {
        return (int) ceil($keywords * $this->scanner->cost($size) * (self::FREQUENCIES[$frequency] ?? 1.0));
    }

    /** @param  list<string>  $keywords */
    public function authorize(User $owner, Workspace $agency, Business $business, array $keywords, int $size, int $radiusKm, string $frequency): AgencySeoAuthorization
    {
        $keywords = array_slice(array_values(array_unique(array_filter(array_map(fn ($k) => mb_substr(trim((string) $k), 0, 100), $keywords)))), 0, self::MAX_KEYWORDS);
        if ($keywords === [] || ! in_array($size, GeoScanner::SIZES, true) || ! in_array($radiusKm, GeoScanner::RADII_KM, true) || ! isset(self::FREQUENCIES[$frequency])) {
            throw new ExecutionRefused('Choose searches, a grid size, a radius and how often.');
        }
        if (! $this->scanner->available()) {
            throw new ExecutionRefused('Map-grid scans are switched off on this server. Nothing was scheduled.');
        }
        $monthly = $this->monthlyCost(count($keywords), $size, $frequency);

        return $this->spend->authorize($owner, $agency, $business, SpendGate::GEO_SCHEDULE,
            ['keywords' => $keywords, 'size' => $size, 'radius' => $radiusKm, 'frequency' => $frequency], $monthly);
    }

    /** @return int scans bought */
    public function runDue(int $limit = 20): int
    {
        if (! $this->scanner->available()) {
            return 0;
        }
        $bought = 0;
        $due = AgencySeoAuthorization::query()->where('kind', SpendGate::GEO_SCHEDULE)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('next_run_at')->orWhere('next_run_at', '<=', now()))->orderBy('next_run_at')->limit($limit)->get();

        foreach ($due as $auth) {
            $weekly = $auth->terms['frequency'] === 'weekly';
            $auth->update(['next_run_at' => $weekly ? now()->addWeek() : now()->addMonthNoOverflow(), 'last_run_at' => now(), 'last_error' => null]);
            $business = Business::query()->find($auth->business_id);
            $link = $business ? $this->context->relationship((int) $auth->agency_workspace_id, $business) : null;
            $location = $business?->locations()->orderByDesc('is_primary')->orderBy('id')->get()->first(fn ($l) => $l->isActive() && $l->latitude !== null);
            if ($link === null || $location === null) {
                $auth->update(['last_error' => 'The client is unlinked or has no map position.']);

                continue;
            }
            foreach ($auth->terms['keywords'] as $keyword) {
                $size = (int) $auth->terms['size'];
                $cost = $this->scanner->cost($size);
                $period = $weekly ? now()->format('o-W') : now()->format('Y-m');
                try {
                    [$answered] = $this->scanner->buy((int) $auth->agency_workspace_id, $business, (int) $link->id,
                        ['keyword' => $keyword, 'size' => $size, 'radius' => (int) $auth->terms['radius'], 'lat' => (float) $location->latitude, 'lng' => (float) $location->longitude],
                        $cost, 'sched:'.$auth->agency_workspace_id.':'.$business->id.':'.sha1($keyword).':'.$period,
                        fn (): ?string => $this->spend->refusal((int) $auth->agency_workspace_id, $business, SpendGate::GEO_SCHEDULE, $cost));
                    $bought++;
                    ActivityLog::record((int) $auth->agency_workspace_id, (int) $business->id, 'scanned', 'Scheduled map scan for "'.$keyword.'" read '.$answered.' points.');
                } catch (UniqueConstraintViolationException) {
                    continue; // already bought this period
                } catch (ExecutionRefused $e) {
                    // Tried again tomorrow (a daily platform ceiling clears overnight); a scan already bought is never repeated.
                    $auth->update(['last_error' => mb_substr($e->getMessage(), 0, 250), 'next_run_at' => now()->addDay()->startOfDay()]);
                    break;
                } catch (\Throwable $e) {
                    Log::warning('Scheduled map scan failed.', ['authorization' => $auth->id, 'exception' => $e::class]);
                    $auth->update(['last_error' => 'The last scan failed.']);
                }
            }
        }

        return $bought;
    }
}
