<?php

namespace App\Library\Snippets;

use App\Enums\Documents\DocumentStatus;
use App\Enums\Documents\PaymentScheduleItemKind;
use App\Enums\Documents\PaymentScheduleItemStatus;
use App\Library\Merge\MergeContext;
use App\Library\Merge\MergeFieldResolver;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\BusinessDocument;
use Illuminate\Support\Facades\DB;

/**
 * THE one resolution engine for snippet text — previews, insertion, the
 * automation executors and the delivery guard all use it, so a value can never
 * resolve differently in two places.
 *
 * It reads values through the canonical MergeFieldResolver wherever that
 * already knows them (contact, business, appointment date/time, location) and
 * adds only the facts the snippet catalog promises beyond it (the booking's
 * type and the deposit / balance of that booking's document).
 *
 * RULES
 *   - One pass. A substituted value is never re-scanned, so a contact whose
 *     name contains "{{x}}" cannot inject a token.
 *   - A known variable with no value (null / empty string) is MISSING. A value
 *     of "0" is a value: a $0 deposit is a real amount.
 *   - A variable that needs a booking while the contact has several and nobody
 *     chose is AMBIGUOUS — never guessed. Payments only ever come from the
 *     selected booking's own documents.
 *   - A token neither the catalog nor the resolver knows is UNKNOWN.
 *   - The first-name fallback applies to {{contact_first_name}} only, and only
 *     when the caller passes one.
 *   - Unresolved tokens stay in the text verbatim, so the delivery guard (and
 *     the Send button) see exactly what an operator sees.
 */
class SnippetRenderer
{
    public const TOKEN_PATTERN = '/\{\{\s*([^{}]{1,80}?)\s*\}\}/';

    private const CANONICAL = '/^[a-z]+\.[a-z][a-z0-9_]{0,39}$/';

    public function __construct(private readonly MergeFieldResolver $merge)
    {
    }

    public function render(string $text, SnippetContext $context, ?string $firstNameFallback = null): SnippetRender
    {
        if (! str_contains($text, '{{')) {
            return new SnippetRender($text, $text === '' ? [] : [['t' => 'text', 'v' => $text]]);
        }

        $facts = new class {
            public array $cache = [];

            public ?array $payments = null;
        };

        $out = '';
        $segments = [];
        $filled = [];
        $missing = [];
        $ambiguous = [];
        $unknown = [];
        $cursor = 0;

        preg_match_all(self::TOKEN_PATTERN, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($matches as $match) {
            [$raw, $offset] = $match[0];
            $name = $match[1][0];

            if ($offset > $cursor) {
                $plain = substr($text, $cursor, $offset - $cursor);
                $out .= $plain;
                $segments[] = ['t' => 'text', 'v' => $plain];
            }

            $cursor = $offset + strlen($raw);
            $facts->cache[$name] ??= $this->resolveOne($name, $context, $firstNameFallback, $facts);
            [$status, $value, $isFallback] = $facts->cache[$name];

            if ($status === 'filled') {
                $out .= $value;
                $filled[$name] = $value;
                $segments[] = ['t' => 'value', 'v' => $value, 'token' => $name] + ($isFallback ? ['fallback' => true] : []);

                continue;
            }

            $literal = preg_match('/^[a-z][a-z0-9_.]*$/', $name) === 1 ? '{{' . $name . '}}' : $raw;
            $out .= $literal;
            $segments[] = ['t' => 'missing', 'v' => $literal, 'token' => $name];

            match ($status) {
                'ambiguous' => $ambiguous[] = $name,
                'unknown' => $unknown[] = $name,
                default => $missing[] = $name,
            };
        }

        if ($cursor < strlen($text)) {
            $tail = substr($text, $cursor);
            $out .= $tail;
            $segments[] = ['t' => 'text', 'v' => $tail];
        }

        return new SnippetRender(
            $out,
            $segments,
            $filled,
            array_values(array_unique($missing)),
            array_values(array_unique($ambiguous)),
            array_values(array_unique($unknown)),
        );
    }

    /**
     * Tokens in `$text` that name nothing this Business can resolve — for editors,
     * which refuse to save them.
     *
     * @return list<string>
     */
    public function unknownTokens(string $text, Business $business): array
    {
        if (! str_contains($text, '{{')) {
            return [];
        }

        $unknown = [];
        preg_match_all(self::TOKEN_PATTERN, $text, $matches);

        foreach ($matches[1] as $name) {
            if (SnippetCatalog::has($name)) {
                continue;
            }

            if (preg_match(self::CANONICAL, $name) === 1 && $this->merge->unknownTokens('{{' . $name . '}}', $business) === []) {
                continue;
            }

            $unknown[] = $name;
        }

        return array_values(array_unique($unknown));
    }

    /** Plain text -> safe HTML: the text AND every resolved value are escaped, line breaks kept. */
    public static function toHtml(string $renderedText): string
    {
        return nl2br(e($renderedText), false);
    }

    /** @return array{0: string, 1: ?string, 2: bool} [status filled|missing|ambiguous|unknown, value, usedFallback] */
    private function resolveOne(string $name, SnippetContext $context, ?string $fallback, object $facts): array
    {
        if (! SnippetCatalog::has($name)) {
            if (preg_match(self::CANONICAL, $name) !== 1) {
                return ['unknown', null, false];
            }

            return $this->canonical($name, $context);
        }

        if (SnippetCatalog::needsBooking($name)) {
            $selection = $context->booking();

            if ($selection->status === BookingSelection::AMBIGUOUS) {
                return ['ambiguous', null, false];
            }

            if ($selection->appointment === null) {
                return ['missing', null, false];
            }

            return $this->bookingValue($name, $selection->appointment, $context, $facts);
        }

        [$status, $value] = $this->mergeValue(SnippetCatalog::mergeToken($name), $context);

        if ($status === 'missing' && $name === 'contact_first_name' && $fallback !== null && trim($fallback) !== '') {
            return ['filled', trim($fallback), true];
        }

        return [$status, $value, false];
    }

    /** @return array{0: string, 1: ?string, 2: bool} */
    private function canonical(string $name, SnippetContext $context): array
    {
        [$status, $value] = $this->mergeValue($name, $context);

        return [$status, $value, false];
    }

    /** @return array{0: string, 1: ?string} */
    private function mergeValue(string $token, SnippetContext $context, ?MergeContext $override = null): array
    {
        $mergeContext = $override ?? new MergeContext($context->business, $context->safeContact(), $context->safeContact()?->location_id === null ? null : $context->safeContact()->location);
        $result = $this->merge->resolve('{{' . $token . '}}', $mergeContext);

        if ($result->unknown !== []) {
            return ['unknown', null];
        }

        if ($result->missing !== [] || $result->text === '') {
            return ['missing', null];
        }

        return ['filled', $result->text];
    }

    /** @return array{0: string, 1: ?string, 2: bool} */
    private function bookingValue(string $name, Appointment $appointment, SnippetContext $context, object $facts): array
    {
        $merge = new MergeContext($context->business, $context->safeContact(), $appointment->location, null, $appointment);

        $pair = match ($name) {
            'event_date' => $this->mergeValue('appointment.start_date', $context, $merge),
            'event_time' => $this->mergeValue('appointment.start_time', $context, $merge),
            'event_type' => $this->plain($appointment->bookingType?->name),
            'event_location' => $this->location($context, $merge),
            'deposit_amount', 'balance_due' => $this->payment($name, $appointment, $context, $facts),
            default => ['missing', null],
        };

        return [$pair[0], $pair[1], false];
    }

    /** @return array{0: string, 1: ?string} */
    private function location(SnippetContext $context, MergeContext $merge): array
    {
        $address = $this->mergeValue('location.address', $context, $merge);

        return $address[0] === 'filled' ? $address : $this->mergeValue('location.name', $context, $merge);
    }

    /** @return array{0: string, 1: ?string} */
    private function plain(?string $value): array
    {
        $value = trim((string) $value);

        return $value === '' ? ['missing', null] : ['filled', $value];
    }

    /** @return array{0: string, 1: ?string} */
    private function payment(string $name, Appointment $appointment, SnippetContext $context, object $facts): array
    {
        $facts->payments ??= $this->paymentFacts($appointment, $context);
        $p = $facts->payments;

        if ($p['state'] === 'ambiguous') {
            return ['ambiguous', null];
        }

        $minor = $name === 'deposit_amount' ? $p['deposit'] : $p['balance'];

        return $minor === null ? ['missing', null] : ['filled', self::money($minor, $p['currency'])];
    }

    /**
     * The deposit and balance of THE selected booking's own document — found
     * only through the booking's opportunity. A booking without one, or a contact
     * whose other bookings have documents, yields nothing rather than borrowing.
     *
     * @return array{state: string, deposit: ?int, balance: ?int, currency: ?string}
     */
    private function paymentFacts(Appointment $appointment, SnippetContext $context): array
    {
        $none = ['state' => 'none', 'deposit' => null, 'balance' => null, 'currency' => null];
        $contact = $context->safeContact();

        if ($contact === null || $appointment->crm_opportunity_id === null) {
            return $none;
        }

        $documents = BusinessDocument::query()
            ->where('business_id', (int) $context->business->id)
            ->where('contact_id', (int) $contact->id)
            ->where('crm_opportunity_id', (int) $appointment->crm_opportunity_id)
            ->whereIn('status', [DocumentStatus::Sent->value, DocumentStatus::Signed->value, DocumentStatus::Paid->value])
            ->whereNotNull('current_version_id')
            ->get();

        $withTerms = [];

        foreach ($documents as $document) {
            $items = DB::table('business_document_payment_schedule_items')
                ->where('business_document_version_id', (int) $document->current_version_id)
                ->whereNotIn('status', [PaymentScheduleItemStatus::Void->value, PaymentScheduleItemStatus::Refunded->value])
                ->orderBy('sequence')
                ->get();

            if ($items->contains(fn ($i) => in_array($i->kind, [PaymentScheduleItemKind::Deposit->value, PaymentScheduleItemKind::Balance->value], true))) {
                $withTerms[] = [$document, $items];
            }
        }

        if (count($withTerms) > 1) {
            return ['state' => 'ambiguous'] + $none;
        }

        if ($withTerms === []) {
            return $none;
        }

        [$document, $items] = $withTerms[0];

        $deposit = $items->firstWhere('kind', PaymentScheduleItemKind::Deposit->value);
        $balances = $items->where('kind', PaymentScheduleItemKind::Balance->value);

        return [
            'state' => 'ok',
            'deposit' => $deposit === null ? null : (int) $deposit->amount_minor,
            'balance' => $balances->isEmpty() ? null : (int) $balances->where('status', PaymentScheduleItemStatus::Pending->value)->sum('amount_minor'),
            'currency' => (string) $document->currency_code,
        ];
    }

    /** 15000 USD -> "$150"; 15050 -> "$150.50"; 0 -> "$0"; other currencies -> "EUR 150". */
    public static function money(int $minor, ?string $currency): string
    {
        $amount = number_format($minor / 100, $minor % 100 === 0 ? 0 : 2);
        $currency = strtoupper((string) $currency);

        return match ($currency) {
            'USD' => '$' . $amount,
            '' => $amount,
            default => $currency . ' ' . $amount,
        };
    }
}
