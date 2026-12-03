<?php

namespace App\Library\Newsletters;

/**
 * Switching between Simple and Designed editing without losing the owner's words.
 *
 * simple → designed is lossless: the message becomes one text block (which understands
 * the same bold/italic/link markup).
 *
 * designed → simple can drop formatting. toSimple() reports exactly what would be lost;
 * the controller refuses (409) until the owner confirms, so nothing is discarded silently.
 */
final class ModeConverter
{
    /** @return array<string, mixed> */
    public static function toDesigned(array $content): array
    {
        $content = EmailContent::normalize($content);

        if ($content['mode'] === EmailContent::MODE_DESIGNED) {
            return $content;
        }

        return EmailContent::normalize([
            'mode' => EmailContent::MODE_DESIGNED,
            'theme' => [],
            'blocks' => trim($content['body']) === '' ? [] : [[
                'id' => 'text-1',
                'type' => 'text',
                'props' => ['text' => $content['body'], 'align' => 'left'],
            ]],
        ]);
    }

    /** @return array{content: array<string, mixed>, lossy: bool, losses: list<string>} */
    public static function toSimple(array $content): array
    {
        $content = EmailContent::normalize($content);

        if ($content['mode'] === EmailContent::MODE_SIMPLE) {
            return ['content' => $content, 'lossy' => false, 'losses' => []];
        }

        $losses = [];
        $parts = [];
        $walk = function (array $blocks) use (&$walk, &$losses, &$parts): void {
            foreach ($blocks as $block) {
                $p = $block['props'];

                switch ($block['type']) {
                    case 'text':
                    case 'heading':
                        $parts[] = (string) ($p['text'] ?? '');
                        foreach (['color', 'align', 'background', 'size'] as $style) {
                            if (! empty($p[$style]) && ! ($style === 'align' && $p[$style] === 'left')) {
                                $losses['Text colours, sizes and alignment'] = true;
                            }
                        }
                        if ($block['type'] === 'heading') {
                            $losses['Heading styling'] = true;
                        }
                        break;
                    case 'button':
                        $label = trim((string) ($p['label'] ?? ''));
                        $url = trim((string) ($p['url'] ?? ''));
                        if ($label !== '' && $url !== '') {
                            $parts[] = '[' . $label . '](' . $url . ')';
                        }
                        $losses['Button styling'] = true;
                        break;
                    case 'image':
                        $losses['Images'] = true;
                        break;
                    case 'divider':
                    case 'spacer':
                        $losses['Dividers and spacers'] = true;
                        break;
                    case 'columns':
                        $losses['Two-column layout'] = true;
                        foreach ($block['columns'] as $column) {
                            $walk($column);
                        }
                        break;
                }
            }
        };
        $walk($content['blocks']);

        if ($content['theme'] !== EmailContent::DEFAULT_THEME) {
            $losses['Brand colours and fonts'] = true;
        }

        $body = trim(implode("\n\n", array_filter($parts, static fn ($s) => trim($s) !== '')));

        // normalize() caps a simple body; never let that cut the owner's words without saying so.
        if (mb_strlen($body) > EmailContent::MAX_TEXT) {
            $losses['Text beyond the ' . number_format(EmailContent::MAX_TEXT) . '-character limit of a simple email'] = true;
        }

        return [
            'content' => EmailContent::normalize([
                'mode' => EmailContent::MODE_SIMPLE,
                'body' => $body,
            ]),
            'lossy' => $losses !== [],
            'losses' => array_keys($losses),
        ];
    }
}
