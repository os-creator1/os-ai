<?php

namespace App\Library\GuidedSetup\Finance;

use App\Library\Documents\DocumentManager;
use App\Models\Business;
use App\Models\BusinessDocument;
use App\Models\BusinessPaymentPreference;
use App\Models\User;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * The owner's confirmed payment terms. Nothing here is inferred: a value exists only because the owner submitted it.
 * A document is only changed when its owner presses "use my saved terms" on it, through the ordinary payment plan.
 */
final class PaymentPreferences
{
    public const DEPOSIT_TYPES = ['none', 'percent', 'fixed'];

    public const BALANCE_DUE = ['after_deposit', 'days_before_event'];

    public function for(Business $business): ?BusinessPaymentPreference
    {
        return BusinessPaymentPreference::query()->where('business_id', $business->id)->first();
    }

    /** @param array<string, mixed> $input */
    public function save(User $actor, Business $business, array $input): BusinessPaymentPreference
    {
        $type = (string) ($input['deposit_type'] ?? '');

        if (! in_array($type, self::DEPOSIT_TYPES, true)) {
            throw new InvalidArgumentException('Say whether you take a deposit.');
        }

        $percent = $type === 'percent' ? (int) ($input['deposit_percent'] ?? 0) : null;
        $amount = $type === 'fixed' ? (int) round(((float) ($input['deposit_amount'] ?? 0)) * 100) : null;

        if (($percent !== null && ($percent < 1 || $percent > 99)) || ($amount !== null && $amount < 1)) {
            throw new InvalidArgumentException($type === 'percent' ? 'Enter a deposit between 1 and 99 percent.' : 'Enter the deposit amount.');
        }

        $balance = $type === 'none' ? null : (string) ($input['balance_due'] ?? '');

        if ($balance !== null && ! in_array($balance, self::BALANCE_DUE, true)) {
            throw new InvalidArgumentException('Say when the balance is due.');
        }

        $days = $balance === 'days_before_event' ? (int) ($input['balance_days_before'] ?? -1) : null;

        if ($days !== null && ($days < 0 || $days > 365)) {
            throw new InvalidArgumentException('Say how many days before the event the balance is due.');
        }

        $text = fn (string $key, int $max) => trim((string) ($input[$key] ?? '')) === '' ? null : mb_substr(trim((string) $input[$key]), 0, $max);

        return BusinessPaymentPreference::query()->updateOrCreate(['business_id' => $business->id], [
            'confirmed_by_user_id' => $actor->id,
            'deposit_type' => $type,
            'deposit_percent' => $percent,
            'deposit_amount_minor' => $amount,
            'currency_code' => $business->currency_code,
            'balance_due' => $balance,
            'balance_days_before' => $days,
            'payment_terms' => $text('payment_terms', 1000),
            'invoice_notes' => $text('invoice_notes', 1000),
            'cancellation_terms' => $text('cancellation_terms', 1500),
            'tax_note' => $text('tax_note', 500),
            'confirmed_at' => now(),
        ]);
    }

    /** The deposit and balance in plain words, from the confirmed values only. */
    public function sentence(BusinessPaymentPreference $p): string
    {
        if ($p->deposit_type === 'none') {
            return 'No deposit is required.';
        }

        $deposit = $p->deposit_type === 'percent' ? $p->deposit_percent.'%' : number_format($p->deposit_amount_minor / 100, 2).' '.$p->currency_code;
        $balance = $p->balance_due === 'days_before_event'
            ? "The balance is due {$p->balance_days_before} days before the event."
            : 'The balance is due after the deposit is paid.';

        return "A deposit of {$deposit} is required to confirm the booking. {$balance}";
    }

    /**
     * Set a draft document's payment plan from the saved terms. The document's total decides a percentage deposit.
     *
     * @throws InvalidArgumentException when the terms cannot be applied to this document
     */
    public function applyToDocument(DocumentManager $documents, BusinessDocument $document, int $totalMinor, ?string $eventDate, ?int $lockVersion): void
    {
        $p = BusinessPaymentPreference::query()->where('business_id', $document->business_id)->first();

        if ($p === null) {
            throw new InvalidArgumentException('Save your payment terms first.');
        }

        if ($p->deposit_type === 'none') {
            $documents->setPaymentPlan($document, ['structure' => 'full', 'full_due' => 'on_signing'], $lockVersion);

            return;
        }

        if ($p->currency_code !== $document->currency_code) {
            throw new InvalidArgumentException("Your saved terms are in {$p->currency_code} and this document is in {$document->currency_code}.");
        }

        $plan = [
            'structure' => 'deposit',
            'deposit_minor' => $p->deposit_type === 'percent' ? (int) round($totalMinor * $p->deposit_percent / 100) : $p->deposit_amount_minor,
            'full_due' => 'on_signing',
            'balance_due' => 'after_deposit',
        ];

        if ($p->balance_due === 'days_before_event') {
            $due = $eventDate === null || $eventDate === '' ? null : Carbon::parse($eventDate)->subDays($p->balance_days_before);

            if ($due === null || $due->isBefore(today())) {
                throw new InvalidArgumentException("Enter the event date (at least {$p->balance_days_before} days away) so the balance date can be set.");
            }

            $plan['balance_due'] = 'date';
            $plan['balance_due_date'] = $due->toDateString();
        }

        $documents->setPaymentPlan($document, $plan, $lockVersion);
    }
}
