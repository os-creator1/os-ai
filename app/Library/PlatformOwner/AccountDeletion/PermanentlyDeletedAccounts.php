<?php

namespace App\Library\PlatformOwner\AccountDeletion;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * The one place that says which retained rows belong to a permanently deleted
 * account, by STABLE ID (users.id, workspaces.id, businesses.id) — never by
 * email, name or any other value another account could later hold.
 *
 * Rows that were fully erased need no exclusion: they are simply gone. Rows
 * kept only because financial history must be retained (anonymized) are listed
 * in platform_account_exclusions, and the Platform Owner's signup, customer,
 * trial, conversion and list queries apply the helpers below. Revenue and
 * ledger totals deliberately do NOT: that history is retained.
 */
final class PermanentlyDeletedAccounts
{
    public const USER = 'user';
    public const WORKSPACE = 'workspace';
    public const BUSINESS = 'business';

    /** Cached lists the owner could otherwise keep seeing after a deletion. */
    private const CACHE_KEYS = ['all_customers'];

    /**
     * @return Closure(Builder): void a sub-select of excluded ids of one kind
     */
    public static function ids(string $type): Closure
    {
        return fn (Builder $q) => $q->select('subject_id')->from('platform_account_exclusions')->where('subject_type', $type);
    }

    /**
     * @param  Builder|EloquentBuilder  $query
     */
    public static function withoutUsers($query, string $column = 'users.id'): void
    {
        $query->whereNotIn($column, self::ids(self::USER));
    }

    /**
     * @param  Builder|EloquentBuilder  $query
     */
    public static function withoutWorkspaces($query, string $column = 'workspace_id'): void
    {
        $query->whereNotIn($column, self::ids(self::WORKSPACE));
    }

    /**
     * @param  Builder|EloquentBuilder  $query
     */
    public static function withoutBusinesses($query, string $column = 'business_id'): void
    {
        $query->whereNotIn($column, self::ids(self::BUSINESS));
    }

    /** Drop cached customer lists that were built before a deletion. */
    public static function forgetCachedTotals(): void
    {
        foreach (self::CACHE_KEYS as $key) {
            Cache::forget($key);
        }
    }
}
