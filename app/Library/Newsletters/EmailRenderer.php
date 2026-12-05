<?php

namespace App\Library\Newsletters;

use App\Library\BusinessEmail\SafeEmailMarkup;
use App\Library\Merge\MergeContext;
use App\Library\Merge\MergeFieldResolver;

/**
 * THE one email renderer. Preview, test send, real send and automation steps all call
 * render(); nothing else turns saved email content into a subject, an HTML body and a
 * plain-text alternative, so what the owner previews is what is delivered.
 *
 * Content shapes (see EmailContent):
 *   simple    {mode:'simple', body:'text with **bold**, _italic_ and [link](https://…)'}
 *   designed  {mode:'designed', theme:{…}, blocks:[{id,type,props,columns?}]}
 *
 * EMAIL-SAFE BY CONSTRUCTION: table layout, inline styles, no script, no external CSS,
 * every user string escaped, every colour/number validated, every URL restricted to
 * http(s)/mailto/tel. The only <style> is a mobile media query that stacks two-column
 * rows; clients that ignore it still get a readable two-column table.
 *
 * MERGE FIELDS go through the canonical resolver. The only addition is the fallback
 * form `{{contact.first_name|there}}`, used when the value is absent.
 */
final class EmailRenderer
{
    /** Preview-only: wrap each designed block in a <div data-nl-block> so the editor can outline it. Never set while sending. */
    private bool $markBlocks = false;

    public function __construct(private readonly MergeFieldResolver $merge)
    {
    }

    /**
     * @param array<string, mixed> $content
     * @return array{subject: string, preview_text: string, html: string, text: string}
     */
    public function render(
        array $content,
        string $subject,
        ?string $previewText,
        ?MergeContext $context,
        ?string $unsubscribeUrl = null,
        ?string $businessName = null,
        bool $markBlocks = false,
    ): array {
        $this->markBlocks = $markBlocks;

        try {
            return $this->renderContent($content, $subject, $previewText, $context, $unsubscribeUrl, $businessName);
        } finally {
            $this->markBlocks = false;
        }
    }

    /** @return array{subject: string, preview_text: string, html: string, text: string} */
    private function renderContent(
        array $content,
        string $subject,
        ?string $previewText,
        ?MergeContext $context,
        ?string $unsubscribeUrl,
        ?string $businessName,
    ): array {
        $content = EmailContent::normalize($content);

        $subjectOut = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $this->mergeText($subject, $context)));
        $previewOut = trim($this->mergeText((string) $previewText, $context));

        $rendered = $content['mode'] === 'designed'
            ? $this->designed($content, $context, $unsubscribeUrl, $businessName)
            : $this->simple($content, $context, $unsubscribeUrl, $businessName);

        $html = $this->wrapHtml($subjectOut, $previewOut, $rendered['html'], $content, $rendered['mobile_css']);

        return [
            'subject' => $subjectOut,
            'preview_text' => $previewOut,
            'html' => $html,
            'text' => trim($rendered['text']) . "\n",
        ];
    }

    /** Merge with `{{token|fallback}}` support. Returns raw (unescaped) text. */
    public function mergeText(string $text, ?MergeContext $context): string
    {
        if (! str_contains($text, '{')) {
            return $text;
        }

        $text = (string) preg_replace_callback(
            '/\{\{\s*([a-z0-9_.]{1,80})\s*\|\s*([^{}|]{0,120}?)\s*\}\}/i',
            function (array $m) use ($context): string {
                $value = $context === null ? '' : trim($this->merge->render('{{' . $m[1] . '}}', $context));

                return $value !== '' ? $value : $m[2];
            },
            $text,
        );

        if ($context === null) {
            return (string) preg_replace('/\{\{[^{}]{1,80}\}\}/', '', $text);
        }

        return str_contains($text, '{{') ? $this->merge->render($text, $context) : $text;
    }

    /** @return array{html: string, text: string, mobile_css: string} */
    private function simple(array $content, ?MergeContext $context, ?string $unsubscribeUrl, ?string $businessName): array
    {
        $body = str_replace(["\r\n", "\r"], "\n", $this->mergeText((string) $content['body'], $context));

        $paragraphs = preg_split("/\n{2,}/", trim($body)) ?: [];
        $html = '';

        foreach ($paragraphs as $paragraph) {
            if (trim($paragraph) === '') {
                continue;
            }

            $html .= '<p style="margin:0 0 16px 0;font-size:16px;line-height:1.5;">'
                . SafeEmailMarkup::html(trim($paragraph)) . '</p>';
        }

        $text = SafeEmailMarkup::plain(trim($body));

        $footer = $this->footer($unsubscribeUrl, $businessName, '#6b7280', 'left');

        return [
            // A simple email reads like a personal note: left-aligned, no card, no banner.
            'html' => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td style="padding:24px 20px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:#1f2937;">'
                . $html . $footer['html'] . '</td></tr></table>',
            'text' => $text . $footer['text'],
            'mobile_css' => '',
            'simple' => true,
        ];
    }

    /** @return array{html: string, text: string, mobile_css: string} */
    private function designed(array $content, ?MergeContext $context, ?string $unsubscribeUrl, ?string $businessName): array
    {
        $theme = $content['theme'];
        $html = '';
        $text = [];

        foreach ($content['blocks'] as $block) {
            $out = $this->block($block, $theme, $context);
            $html .= $out['html'];

            if (trim($out['text']) !== '') {
                $text[] = trim($out['text']);
            }
        }

        $footer = $this->footer($unsubscribeUrl, $businessName, $theme['muted_color'], 'center');

        $width = (int) $theme['width'];

        $card = '<table role="presentation" class="nl-card" width="' . $width . '" align="center" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:' . $width . 'px;margin:0 auto;background-color:' . $theme['content_background'] . ';">'
            . '<tr><td style="font-family:' . $theme['font'] . ';color:' . $theme['text_color'] . ';">' . $html . $footer['html'] . '</td></tr></table>';

        return [
            'html' => $card,
            'text' => implode("\n\n", $text) . $footer['text'],
            'mobile_css' => '@media only screen and (max-width:620px){.nl-card{width:100%!important}.nl-col{display:block!important;width:100%!important;max-width:100%!important}.nl-pad{padding-left:16px!important;padding-right:16px!important}.nl-img{height:auto!important}}',
        ];
    }

    /** @return array{html: string, text: string} */
    private function block(array $block, array $theme, ?MergeContext $context, bool $inColumn = false): array
    {
        $out = $this->blockHtml($block, $theme, $context, $inColumn);

        if ($this->markBlocks && $out['html'] !== '' && isset($block['id'])) {
            $out['html'] = '<div data-nl-block="' . htmlspecialchars((string) $block['id'], ENT_QUOTES) . '" data-nl-type="' . htmlspecialchars((string) $block['type'], ENT_QUOTES) . '">' . $out['html'] . '</div>';
        }

        return $out;
    }

    /** @return array{html: string, text: string} */
    private function blockHtml(array $block, array $theme, ?MergeContext $context, bool $inColumn = false): array
    {
        $p = $block['props'];
        $align = $this->align($p['align'] ?? 'left');
        $pt = $this->px($p['padding_top'] ?? 8, 0, 120);
        $pb = $this->px($p['padding_bottom'] ?? 8, 0, 120);
        $bg = isset($p['background']) && $p['background'] !== '' ? $this->color($p['background'], '') : '';
        $bgCss = $bg !== '' ? 'background-color:' . $bg . ';' : '';
        $sidePad = $inColumn ? 12 : 24;
        $wrap = static fn (string $inner): string => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td class="nl-pad" style="padding:'
            . $pt . 'px ' . $sidePad . 'px ' . $pb . 'px ' . $sidePad . 'px;' . ($bg !== '' ? 'background-color:' . $bg . ';' : '') . '">' . $inner . '</td></tr></table>';

        switch ($block['type']) {
            case 'heading':
                $raw = $this->mergeText((string) ($p['text'] ?? ''), $context);
                $size = ['1' => 30, '2' => 24, '3' => 20][(string) ($p['level'] ?? '1')] ?? 30;
                $color = $this->color($p['color'] ?? '', $theme['heading_color']);

                return [
                    'html' => $wrap('<h' . ((int) ($p['level'] ?? 1)) . ' style="margin:0;font-size:' . $size . 'px;line-height:1.25;font-weight:700;text-align:' . $align . ';color:' . $color . ';">' . e($raw) . '</h' . ((int) ($p['level'] ?? 1)) . '>'),
                    'text' => mb_strtoupper($raw),
                ];

            case 'text':
                $raw = str_replace(["\r\n", "\r"], "\n", $this->mergeText((string) ($p['text'] ?? ''), $context));
                $color = $this->color($p['color'] ?? '', $theme['text_color']);
                $size = $this->px($p['size'] ?? 16, 12, 28);
                $paras = '';

                foreach (preg_split("/\n{2,}/", trim($raw)) ?: [] as $para) {
                    if (trim($para) !== '') {
                        $paras .= '<p style="margin:0 0 12px 0;font-size:' . $size . 'px;line-height:1.55;text-align:' . $align . ';color:' . $color . ';">' . SafeEmailMarkup::html(trim($para)) . '</p>';
                    }
                }

                return ['html' => $wrap($paras), 'text' => SafeEmailMarkup::plain(trim($raw))];

            case 'image':
                $src = $this->url($this->mergeText((string) ($p['src'] ?? ''), $context), ['http', 'https']);

                if ($src === null) {
                    return ['html' => '', 'text' => ''];
                }

                $alt = $this->mergeText((string) ($p['alt'] ?? ''), $context);
                $link = $this->url($this->mergeText((string) ($p['link'] ?? ''), $context), ['http', 'https', 'mailto', 'tel']);
                $maxW = $inColumn ? 276 : $this->px($p['width'] ?? 552, 40, 552);
                $img = '<img class="nl-img" src="' . e($src) . '" alt="' . e($alt) . '" width="' . $maxW . '" style="display:inline-block;width:100%;max-width:' . $maxW . 'px;height:auto;border:0;outline:none;text-decoration:none;">';

                if ($link !== null) {
                    $img = '<a href="' . e($link) . '" target="_blank" rel="noopener noreferrer">' . $img . '</a>';
                }

                return [
                    'html' => $wrap('<div style="text-align:' . $align . ';font-size:0;line-height:0;">' . $img . '</div>'),
                    'text' => $alt !== '' ? '[' . $alt . ']' : '',
                ];

            case 'button':
                $label = $this->mergeText((string) ($p['label'] ?? ''), $context);
                $url = $this->url($this->mergeText((string) ($p['url'] ?? ''), $context), ['http', 'https', 'mailto', 'tel']);

                if ($url === null || trim($label) === '') {
                    return ['html' => '', 'text' => ''];
                }

                $btnBg = $this->color($p['bg'] ?? '', $theme['accent']);
                $btnFg = $this->color($p['color'] ?? '', '#ffffff');
                $btn = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="' . $align . '" style="margin:0 ' . ($align === 'center' ? 'auto' : '0') . ';"><tr><td bgcolor="' . $btnBg . '" style="background-color:' . $btnBg . ';border-radius:6px;">'
                    . '<a href="' . e($url) . '" target="_blank" rel="noopener noreferrer" style="display:inline-block;padding:12px 24px;font-size:16px;font-weight:700;color:' . $btnFg . ';text-decoration:none;border-radius:6px;">' . e($label) . '</a></td></tr></table>';

                return ['html' => $wrap($btn), 'text' => $label . ': ' . $url];

            case 'divider':
                $color = $this->color($p['color'] ?? '', '#e5e7eb');
                $thick = $this->px($p['thickness'] ?? 1, 1, 8);

                return [
                    'html' => $wrap('<div style="height:0;border-top:' . $thick . 'px solid ' . $color . ';font-size:0;line-height:0;">&nbsp;</div>'),
                    'text' => '----------',
                ];

            case 'spacer':
                $h = $this->px($p['height'] ?? 24, 4, 160);

                return ['html' => '<div style="height:' . $h . 'px;line-height:' . $h . 'px;font-size:0;' . $bgCss . '">&nbsp;</div>', 'text' => ''];

            case 'columns':
                $cols = '';
                $text = [];

                foreach ([0, 1] as $i) {
                    $inner = '';

                    foreach ($block['columns'][$i] ?? [] as $child) {
                        $out = $this->block($child, $theme, $context, true);
                        $inner .= $out['html'];

                        if (trim($out['text']) !== '') {
                            $text[] = trim($out['text']);
                        }
                    }

                    $cols .= '<td class="nl-col" width="50%" valign="top" style="width:50%;vertical-align:top;">' . $inner . '</td>';
                }

                return [
                    'html' => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="' . $bgCss . '"><tr><td style="padding:' . $pt . 'px 12px ' . $pb . 'px 12px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>' . $cols . '</tr></table></td></tr></table>',
                    'text' => implode("\n\n", $text),
                ];
        }

        return ['html' => '', 'text' => ''];
    }

    /** @return array{html: string, text: string} */
    private function footer(?string $unsubscribeUrl, ?string $businessName, string $color, string $align): array
    {
        if ($unsubscribeUrl === null) {
            return ['html' => '', 'text' => ''];
        }

        $safe = $this->url($unsubscribeUrl, ['http', 'https']) ?? '#';
        $from = trim((string) $businessName) !== '' ? 'You are receiving this email from ' . e((string) $businessName) . '. ' : '';

        return [
            'html' => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td style="padding:20px 24px;font-size:12px;line-height:1.5;color:' . $color . ';text-align:' . $align . ';">'
                . $from . '<a href="' . e($safe) . '" style="color:' . $color . ';text-decoration:underline;">Unsubscribe</a></td></tr></table>',
            'text' => "\n\n--\n" . (trim((string) $businessName) !== '' ? 'You are receiving this email from ' . $businessName . ".\n" : '') . 'Unsubscribe: ' . $safe,
        ];
    }

    private function wrapHtml(string $subject, string $preview, string $inner, array $content, string $mobileCss): string
    {
        $designed = $content['mode'] === 'designed';
        $pageBg = $designed ? $content['theme']['background'] : '#ffffff';
        $hidden = $preview !== ''
            ? '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;mso-hide:all;">' . e($preview) . str_repeat('&#8199;&zwnj;', 20) . '</div>'
            : '';

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="x-apple-disable-message-reformatting"><title>' . e($subject) . '</title>'
            . ($mobileCss !== '' ? '<style>' . $mobileCss . '</style>' : '')
            . '</head><body style="margin:0;padding:0;background-color:' . $pageBg . ';">' . $hidden
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:' . $pageBg . ';"><tr><td align="center" style="padding:' . ($designed ? '24px 8px' : '0') . ';">'
            . $inner . '</td></tr></table></body></html>';
    }

    private function align(mixed $value): string
    {
        return in_array($value, ['left', 'center', 'right'], true) ? $value : 'left';
    }

    private function px(mixed $value, int $min, int $max): int
    {
        return max($min, min($max, (int) $value));
    }

    private function color(mixed $value, string $fallback): string
    {
        return is_string($value) && preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', trim($value)) === 1 ? trim($value) : $fallback;
    }

    /** @param list<string> $schemes */
    private function url(string $value, array $schemes): ?string
    {
        $value = trim($value);

        if ($value === '' || preg_match('/[\x00-\x20"\'<>\\\\]/', $value) === 1) {
            return null;
        }

        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));

        return in_array($scheme, $schemes, true) ? $value : null;
    }
}
