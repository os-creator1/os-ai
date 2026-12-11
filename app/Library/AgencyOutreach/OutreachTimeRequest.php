<?php

namespace App\Library\AgencyOutreach;

/**
 * What a prospect asked for, as a plain value: one exact time, a range ("Monday after 5"),
 * a vague window ("tomorrow morning"), a bare day, or nothing at all. Times are minutes since
 * the prospect's local midnight; `date` is the prospect-local calendar date (Y-m-d) the words
 * resolved to, or null when no day was named. Nothing here knows a clock or a calendar.
 */
final class OutreachTimeRequest
{
    public const EXACT = 'exact';

    public const RANGE = 'range';

    public const WINDOW = 'window';

    public const DAY = 'day';

    public const NONE = 'none';

    public function __construct(
        public readonly string $kind = self::NONE,
        public readonly ?string $date = null,
        public readonly ?int $from = null,
        public readonly ?int $to = null,
        /** "today" | "tomorrow" when the date came from one of those words (the midnight ambiguity), else null. */
        public readonly ?string $relative = null,
        /** An IANA zone the prospect themselves named ("9:30 Eastern"), else null. */
        public readonly ?string $timezone = null,
    ) {
    }

    public function hasTime(): bool
    {
        return in_array($this->kind, [self::EXACT, self::RANGE, self::WINDOW, self::DAY], true);
    }

    /** True when the reply names a day or a time of day (not merely "sure"). */
    public function isProposal(): bool
    {
        return $this->kind !== self::NONE;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'date' => $this->date, 'from' => $this->from, 'to' => $this->to, 'relative' => $this->relative, 'timezone' => $this->timezone];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['kind'] ?? self::NONE),
            isset($data['date']) ? (string) $data['date'] : null,
            isset($data['from']) ? (int) $data['from'] : null,
            isset($data['to']) ? (int) $data['to'] : null,
            isset($data['relative']) ? (string) $data['relative'] : null,
            isset($data['timezone']) ? (string) $data['timezone'] : null,
        );
    }

    public function withDate(?string $date, ?string $relative = null): self
    {
        return new self($this->kind === self::NONE && $date !== null ? self::DAY : $this->kind, $date, $this->from, $this->to, $relative, $this->timezone);
    }

    public function withTimezone(?string $timezone): self
    {
        return new self($this->kind, $this->date, $this->from, $this->to, $this->relative, $timezone);
    }
}
