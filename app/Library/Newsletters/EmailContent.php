<?php

namespace App\Library\Newsletters;

/**
 * Canonical shape and validation of saved email content, shared by Newsletters, saved
 * designs and the Automations Send email action. Everything stored passes through
 * normalize(); the renderer only ever sees the normalized form, so a hand-crafted
 * payload cannot reach it with an unknown block type, a hostile colour or unbounded size.
 */
final class EmailContent
{
    public const MODE_SIMPLE = 'simple';
    public const MODE_DESIGNED = 'designed';

    public const BLOCK_TYPES = ['text', 'heading', 'image', 'button', 'divider', 'spacer', 'columns'];

    public const MAX_BLOCKS = 80;
    public const MAX_TEXT = 20000;

    public const DEFAULT_THEME = [
        'background' => '#f4f4f5',
        'content_background' => '#ffffff',
        'text_color' => '#1f2937',
        'heading_color' => '#111827',
        'muted_color' => '#6b7280',
        'accent' => '#2563eb',
        'font' => 'Arial, Helvetica, sans-serif',
        'width' => 600,
    ];

    private const FONTS = [
        'Arial, Helvetica, sans-serif',
        'Georgia, "Times New Roman", serif',
        'Verdana, Geneva, sans-serif',
        '"Trebuchet MS", Helvetica, sans-serif',
    ];

    /** @return array<string, mixed> */
    public static function normalize(?array $content): array
    {
        $content ??= [];

        if (($content['mode'] ?? null) === self::MODE_DESIGNED) {
            return [
                'mode' => self::MODE_DESIGNED,
                'theme' => self::theme(is_array($content['theme'] ?? null) ? $content['theme'] : []),
                'blocks' => self::blocks(is_array($content['blocks'] ?? null) ? $content['blocks'] : [], true),
            ];
        }

        return [
            'mode' => self::MODE_SIMPLE,
            'body' => mb_substr(str_replace("\0", '', (string) ($content['body'] ?? '')), 0, self::MAX_TEXT),
        ];
    }

    /**
     * The rich email an Automations Send email step carries, or null for a classic plain-text
     * step. The step stores its own copy as JSON in `email_json` ({mode, body|blocks, theme,
     * unsubscribe}); a malformed value is treated as "no rich content", never as a crash.
     *
     * @return array{content: array<string, mixed>, unsubscribe: bool}|null
     */
    public static function fromStepConfig(array $config): ?array
    {
        $raw = $config['email_json'] ?? null;

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ! in_array($decoded['mode'] ?? null, [self::MODE_SIMPLE, self::MODE_DESIGNED], true)) {
            return null;
        }

        return ['content' => self::normalize($decoded), 'unsubscribe' => ($decoded['unsubscribe'] ?? true) !== false];
    }

    /**
     * Applies `$fn` to every free-text string of normalized content (message body, block text, labels,
     * alt text, links), leaving structure, ids, colours and numbers alone.
     *
     * @param array<string, mixed> $content
     * @return array<string, mixed>
     */
    public static function mapText(array $content, callable $fn): array
    {
        $content = self::normalize($content);
        $textKeys = ['text', 'label', 'url', 'alt', 'link', 'src'];

        if ($content['mode'] === self::MODE_SIMPLE) {
            $content['body'] = $fn($content['body']);

            return $content;
        }

        $walk = function (array $blocks) use (&$walk, $fn, $textKeys): array {
            foreach ($blocks as &$block) {
                foreach ($textKeys as $key) {
                    if (isset($block['props'][$key]) && is_string($block['props'][$key])) {
                        $block['props'][$key] = $fn($block['props'][$key]);
                    }
                }

                if (isset($block['columns'])) {
                    $block['columns'] = [$walk($block['columns'][0] ?? []), $walk($block['columns'][1] ?? [])];
                }
            }

            return $blocks;
        };
        $content['blocks'] = $walk($content['blocks']);

        return $content;
    }

    public static function isEmpty(array $content): bool
    {
        $content = self::normalize($content);

        return $content['mode'] === self::MODE_SIMPLE
            ? trim($content['body']) === ''
            : $content['blocks'] === [];
    }

    /** @return array<string, mixed> */
    private static function theme(array $in): array
    {
        $theme = self::DEFAULT_THEME;

        foreach (['background', 'content_background', 'text_color', 'heading_color', 'muted_color', 'accent'] as $key) {
            if (isset($in[$key]) && is_string($in[$key]) && preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', trim($in[$key])) === 1) {
                $theme[$key] = trim($in[$key]);
            }
        }

        if (isset($in['font']) && in_array($in['font'], self::FONTS, true)) {
            $theme['font'] = $in['font'];
        }

        if (isset($in['width'])) {
            $theme['width'] = max(480, min(700, (int) $in['width']));
        }

        return $theme;
    }

    /** @return list<array<string, mixed>> */
    private static function blocks(array $in, bool $allowColumns): array
    {
        $out = [];

        foreach (array_slice(array_values($in), 0, self::MAX_BLOCKS) as $block) {
            if (! is_array($block) || ! in_array($block['type'] ?? null, self::BLOCK_TYPES, true)) {
                continue;
            }

            if ($block['type'] === 'columns' && ! $allowColumns) {
                continue;
            }

            $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($block['id'] ?? ''));
            $props = [];

            foreach (is_array($block['props'] ?? null) ? $block['props'] : [] as $key => $value) {
                if (is_string($key) && preg_match('/^[a-z_]{1,24}$/', $key) === 1 && (is_scalar($value) || $value === null)) {
                    $props[$key] = is_string($value) ? mb_substr(str_replace("\0", '', $value), 0, self::MAX_TEXT) : $value;
                }
            }

            $normalized = [
                'id' => $id !== '' ? substr($id, 0, 40) : bin2hex(random_bytes(4)),
                'type' => $block['type'],
                'props' => $props,
            ];

            if ($block['type'] === 'columns') {
                $cols = is_array($block['columns'] ?? null) ? array_values($block['columns']) : [];
                $normalized['columns'] = [
                    self::blocks(is_array($cols[0] ?? null) ? $cols[0] : [], false),
                    self::blocks(is_array($cols[1] ?? null) ? $cols[1] : [], false),
                ];
            }

            $out[] = $normalized;
        }

        return $out;
    }
}
