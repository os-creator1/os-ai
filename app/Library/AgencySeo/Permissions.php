<?php

namespace App\Library\AgencySeo;

/**
 * The permissions matrix: task type => automatic | approve | disabled. Anything public, anything that messages a
 * customer and anything that spends money can NEVER be automatic: Google's API policy requires prior, specific consent
 * for publishing, and spending needs the agency owner's explicit approval.
 */
final class Permissions
{
    public const AUTOMATIC = 'automatic';

    public const APPROVE = 'approve';

    public const DISABLED = 'disabled';

    /** key => [label, type] where type is internal | public | messaging | spend */
    public const TASKS = [
        'website_audit' => ['Website auditing', 'internal'],
        'gbp_audit' => ['Google profile auditing', 'internal'],
        'keyword_research' => ['Keyword research', 'internal'],
        'competitor_monitoring' => ['Competitor monitoring', 'internal'],
        'content_preparation' => ['Content preparation', 'internal'],
        'post_preparation' => ['Google post preparation', 'internal'],
        'reply_preparation' => ['Review reply preparation', 'internal'],
        'reports' => ['Monthly report generation', 'internal'],
        'notifications' => ['Internal notifications', 'internal'],
        'website_publish' => ['Publish website changes', 'public'],
        'gbp_update' => ['Update Google profile information', 'public'],
        'gbp_post' => ['Publish Google posts and photos', 'public'],
        'review_reply' => ['Publish review replies', 'public'],
        'article_publish' => ['Publish website articles', 'public'],
        'citation_submit' => ['External directory submissions', 'public'],
        'customer_messaging' => ['Enable customer review requests', 'messaging'],
        'rank_tracking' => ['Start paid rank tracking', 'spend'],
        'geo_scan' => ['Buy map grid scans', 'spend'],
    ];

    /** @return list<string> the values this task may take */
    public static function allowed(string $key): array
    {
        return (self::TASKS[$key][1] ?? 'public') === 'internal'
            ? [self::AUTOMATIC, self::DISABLED]
            : [self::APPROVE, self::DISABLED];
    }

    public static function default(string $key): string
    {
        return self::allowed($key)[0];
    }

    /** @param  array<string, string>  ...$layers agency then client overrides */
    public static function decide(string $key, ?array ...$layers): string
    {
        $value = self::default($key);

        foreach ($layers as $layer) {
            if (isset($layer[$key]) && in_array($layer[$key], self::allowed($key), true)) {
                $value = $layer[$key];
            }
        }

        return $value;
    }
}
