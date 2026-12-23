<?php

namespace App\Library\AgencySeo\Content;

/** What the calendar can contain, and how each kind is reviewed and published. */
final class ContentTypes
{
    /** type => [label, rule, permission] */
    public const ALL = [
        'gbp_post' => ['Google post', 'CONT-GBPCAL', 'gbp_post'],
        'article' => ['Website article', 'CONT-ARTICLE', 'article_publish'],
        'service_page' => ['New service page', 'CONT-SERVICE', 'website_publish'],
        'location_page' => ['Location page', 'CONT-LOCATION', 'website_publish'],
        'page_section' => ['Service page improvement', 'CONT-IMPROVE', 'website_publish'],
        'faq' => ['FAQ section', 'CONT-FAQ', 'website_publish'],
        'internal_link' => ['Internal links', 'CONT-LINKS', 'website_publish'],
    ];

    public static function label(string $type): string
    {
        return self::ALL[$type][0] ?? $type;
    }

    public static function limit(string $type): int
    {
        return $type === 'gbp_post' ? 1500 : 20000;
    }
}
