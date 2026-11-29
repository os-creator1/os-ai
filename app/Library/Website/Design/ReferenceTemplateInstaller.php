<?php

namespace App\Library\Website\Design;

use App\Models\WebsiteTemplate;
use Database\Seeders\WebsiteTemplateSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Additive installation of ONLY the three reference Photo Booth templates.
 *
 * Why this exists: WebsiteTemplateSeeder::run() upserts every template row, which would overwrite existing definitions and
 * any operator edits when run against an existing installation. This installer
 *  - creates a reference row only when its key is missing (definitions come from WebsiteTemplateSeeder, never duplicated);
 *  - never updates, deactivates or deletes ANY row: not the canonical designs, Emerald Gold, Dog Boarding, Tutoring, nor an
 *    already-installed reference row;
 *  - reports (without changing) an existing reference row whose configuration differs from the shipped definition, calling out the
 *    differences that would break rendering as `incompatible`;
 *  - is idempotent: a second run creates nothing and reports every row as present.
 *
 * Only these three keys are ever considered; any other key is invisible to it.
 */
final class ReferenceTemplateInstaller
{
    /** Differences that make an existing row unusable for the design it claims to be (reported as incompatible). */
    private const BREAKING = ['niche_key', 'theme.header_variant', 'theme.footer_variant', 'is_active'];

    /**
     * @return array{created: array<int, string>, present: array<int, string>, differs: array<string, array<int, string>>, incompatible: array<string, array<int, string>>}
     */
    public function install(bool $dryRun = false): array
    {
        $report = ['created' => [], 'present' => [], 'differs' => [], 'incompatible' => []];

        foreach (WebsiteTemplateSeeder::referenceTemplates() as $definition) {
            $key = (string) $definition['key'];
            if (! in_array($key, WebsiteTemplateSeeder::REFERENCE_KEYS, true)) {
                continue;
            }

            $existing = WebsiteTemplate::where('key', $key)->first();

            if ($existing === null) {
                if (! $dryRun) {
                    // firstOrCreate inside a transaction: a concurrent run converges on the one row (key is unique) and never updates.
                    DB::transaction(fn () => WebsiteTemplate::firstOrCreate(['key' => $key], $definition));
                }
                $report['created'][] = $key;

                continue;
            }

            $report['present'][] = $key;
            $diff = $this->differences($existing, $definition);

            if ($diff !== []) {
                $report['differs'][$key] = $diff;
                $breaking = array_values(array_intersect($diff, self::BREAKING));
                if ($breaking !== []) {
                    $report['incompatible'][$key] = $breaking;
                }
            }
        }

        return $report;
    }

    /** @return array<int, string> names of the fields that differ from the shipped definition (existing row is never touched). */
    private function differences(WebsiteTemplate $row, array $definition): array
    {
        $diff = [];

        foreach (['niche_key', 'display_name', 'description', 'manifest_version', 'is_active'] as $field) {
            if ($row->{$field} != $definition[$field]) {
                $diff[] = $field;
            }
        }

        foreach ((array) $definition['theme'] as $themeKey => $value) {
            if (($row->theme[$themeKey] ?? null) !== $value) {
                $diff[] = 'theme.' . $themeKey;
            }
        }

        if (self::canonical($row->page_manifest) !== self::canonical($definition['page_manifest'])) {
            $diff[] = 'page_manifest';
        }

        return $diff;
    }

    private static function canonical(mixed $value): string
    {
        $sort = function (mixed $v) use (&$sort) {
            if (! is_array($v)) {
                return $v;
            }
            $v = array_map($sort, $v);
            if (array_is_list($v)) {
                return $v;
            }
            ksort($v);

            return $v;
        };

        return json_encode($sort($value));
    }
}
