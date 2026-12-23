<?php

namespace App\Library\AgencySeo;

/**
 * What one paid operation has cost so far, call by call. A call that fails without saying what it charged stays
 * counted at its estimate: money that may have left the account is never written off.
 */
final class SpendMeter
{
    private int $charged = 0;

    private int $pending = 0;

    private bool $used = false;

    /**
     * @param  \Closure(): array{cost?: ?int}  $request  one provider request
     * @return array<string, mixed>
     */
    public function call(int $estimateMicros, \Closure $request): array
    {
        $this->used = true;
        $this->pending = $estimateMicros;
        try {
            $result = $request();
        } catch (ProviderCallFailed $e) {
            if ($e->chargedMicros !== null) {
                $this->charge($e->chargedMicros);
            }
            throw $e;
        }
        $this->charge($result['cost'] ?? $estimateMicros);

        return $result;
    }

    /** A charge whose amount is known. */
    public function charge(int $micros): void
    {
        $this->used = true;
        $this->charged += $micros;
        $this->pending = 0;
    }

    public function used(): bool
    {
        return $this->used;
    }

    /** True while a request's charge is unknown. */
    public function uncertain(): bool
    {
        return $this->pending > 0;
    }

    public function owed(): int
    {
        return $this->charged + $this->pending;
    }
}
