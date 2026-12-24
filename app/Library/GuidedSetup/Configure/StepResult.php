<?php

namespace App\Library\GuidedSetup\Configure;

/** What happened to one part of the account. */
final class StepResult
{
    public const CREATED = 'created';

    public const KEPT = 'kept';

    public const SKIPPED = 'skipped';

    public const NEEDS_PLAN = 'needs_plan';

    public const NEEDS_INPUT = 'needs_input';

    public const FAILED = 'failed';

    public static function make(string $status, string $detail, int $created = 0, int $kept = 0): array
    {
        return ['status' => $status, 'detail' => $detail, 'created' => $created, 'kept' => $kept];
    }

    public static function counted(int $created, int $kept, string $noun, string $nothing): array
    {
        if ($created === 0 && $kept === 0) {
            return self::make(self::SKIPPED, $nothing);
        }

        $words = [];
        if ($created > 0) {
            $words[] = $created.' '.$noun.($created === 1 ? '' : 's').' added';
        }
        if ($kept > 0) {
            $words[] = $kept.' already there, left as '.($kept === 1 ? 'it is' : 'they are');
        }

        return self::make($created > 0 ? self::CREATED : self::KEPT, ucfirst(implode('; ', $words)).'.', $created, $kept);
    }
}
