<?php

namespace Tests\Unit\Appearance;

use PHPUnit\Framework\TestCase;

/**
 * The Mocha stylesheets can only ever apply to Mocha, stay in step with the dark
 * rules they are generated from, and keep body text readable.
 */
class MochaThemeStylesTest extends TestCase
{
    private const ROOT = __DIR__.'/../../../';

    private function css(string $file): string
    {
        return (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(self::ROOT.'public/css/'.$file));
    }

    public function test_no_mocha_rule_can_apply_to_light_or_dark(): void
    {
        foreach (['mocha.css', 'mocha-surfaces.css'] as $file) {
            preg_match_all('/([^{}]+)\{/', $this->css($file), $matches);
            $this->assertNotEmpty($matches[1], $file);

            foreach ($matches[1] as $prelude) {
                $prelude = trim($prelude);
                if ($prelude === '' || $prelude[0] === '@') {
                    continue;
                }
                foreach (preg_split('/,(?![^()]*\))/', $prelude) as $selector) {
                    $this->assertStringContainsString('.mocha-layout', $selector, $file);
                }
            }
        }
    }

    public function test_the_generated_surfaces_are_up_to_date(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the generator.');
        }

        exec('cd '.escapeshellarg(self::ROOT).' && '.escapeshellarg($node).' scripts/generate-mocha-theme.mjs --check 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
    }

    public function test_the_brand_colour_is_never_overridden_so_agency_branding_survives(): void
    {
        $css = $this->css('mocha.css');

        foreach (['--color-primary:', '--color-button-primary-bg:', '--color-button-text:', '--color-chat-bubble-out:'] as $token) {
            $this->assertStringNotContainsString($token, $css);
        }
    }

    public function test_text_colours_meet_wcag_aa_on_the_page_and_card_backgrounds(): void
    {
        $css = $this->css('mocha.css');
        preg_match_all('/--mg-([a-z0-9]+):\s*(#[0-9A-Fa-f]{6})/', $css, $m);
        $palette = array_combine($m[1], $m[2]);

        foreach (['ink', 'ink2', 'mute', 'redd', 'grn', 'amb', 'blu', 'danger'] as $text) {
            foreach (['bg', 'card', 'card2'] as $surface) {
                $this->assertGreaterThanOrEqual(4.5, $this->contrast($palette[$text], $palette[$surface]), "{$text} on {$surface}");
            }
        }
    }

    private function contrast(string $a, string $b): float
    {
        $luminance = static function (string $hex): float {
            $channels = array_map(static function (string $pair): float {
                $v = hexdec($pair) / 255;

                return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            }, str_split(ltrim($hex, '#'), 2));

            return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
        };
        [$hi, $lo] = [max($luminance($a), $luminance($b)), min($luminance($a), $luminance($b))];

        return ($hi + 0.05) / ($lo + 0.05);
    }

    public function test_customer_facing_output_never_loads_the_app_theme(): void
    {
        $root = dirname(__DIR__, 3);
        $checked = 0;

        foreach (['resources/views/public', 'resources/views/emails', 'resources/views/documents', 'app/Library/Newsletters', 'app/Library/Website', 'app/Library/Documents'] as $directory) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                // Blade comments are prose (one of them names the dashboard layouts to say it never uses them).
                $source = preg_replace('~\{\{--.*?--\}\}~s', '', file_get_contents($file->getPathname()));
                $checked++;

                $this->assertDoesNotMatchRegularExpression(
                    '~panels[./](styles|appearance-boot)|layouts[./](content|full|detached)LayoutMaster|mocha-layout|mocha(-surfaces)?\.css|\\bAppearance::(forUser|htmlClass|themeAttribute)~',
                    $source,
                    $file->getPathname(),
                );
            }
        }

        $this->assertGreaterThan(30, $checked);
    }
}
