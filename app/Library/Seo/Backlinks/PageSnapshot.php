<?php

namespace App\Library\Seo\Backlinks;

/** What one bounded public-page check saw. Immutable. A non-`ok` snapshot carries no content and proves nothing. */
final class PageSnapshot
{
    public const OK = 'ok';
    public const TRANSIENT = 'transient';
    public const MISSING = 'missing';
    public const BLOCKED = 'blocked';

    /**
     * @param  list<string>  $headings
     * @param  list<array{url: string, text: string, rel: string}>  $links  absolute http(s) links only
     */
    public function __construct(
        public readonly string $state,
        public readonly string $url,
        public readonly int $httpStatus = 0,
        public readonly ?string $error = null,
        public readonly string $title = '',
        public readonly array $headings = [],
        public readonly string $text = '',
        public readonly array $links = [],
    ) {
    }

    public function ok(): bool
    {
        return $this->state === self::OK;
    }
}
