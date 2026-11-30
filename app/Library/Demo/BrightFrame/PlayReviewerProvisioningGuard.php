<?php

namespace App\Library\Demo\BrightFrame;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Decides whether the app-store reviewer account may be written. Unlike the sales demo (staging only), this one is
 * MEANT for production: Google Play and App Store reviewers sign in to the store build of the mobile app, and the
 * store build talks to production. So the production database is not refused here; instead the operator must say,
 * twice and exactly, which site and which database they mean:
 *
 *   1. PLAY_REVIEWER_PROVISIONING_ENABLED=true as a real process variable for this one command
 *      (a value in .env does not count once config is cached)
 *   2. the configured APP_URL host is on the allow-list (default: getmotiongrove.com)
 *   3. --confirm-host equals that host exactly
 *   4. --confirm-database equals the connected database name exactly
 *
 * What makes it safe to run on production is what it writes: one new Workspace + Business with fictional people,
 * 555-01xx numbers and no messaging number, sender, email account, token or Stripe charge path (DemoSafetyAudit
 * proves that afterwards), and it never adopts an existing user. Nothing here creates or changes data.
 */
final class PlayReviewerProvisioningGuard
{
    public const OPT_IN_ENV = 'PLAY_REVIEWER_PROVISIONING_ENABLED';

    public const ALLOWED_HOSTS_ENV = 'PLAY_REVIEWER_ALLOWED_HOSTS';

    public const DEFAULT_ALLOWED_HOSTS = ['getmotiongrove.com'];

    /**
     * What this process is really pointed at — safe to print, holds no secret.
     *
     * @return array{app_env: string, app_url: string, app_host: string, db_connection: string, db_host: string, db_name: string, allowed_hosts: array<int, string>, opted_in: bool}
     */
    public function inspect(): array
    {
        $connection = (string) config('database.default');
        $dbConfig = (array) config("database.connections.{$connection}", []);
        $url = (string) config('app.url');

        return [
            'app_env' => (string) config('app.env'),
            'app_url' => $url,
            'app_host' => strtolower((string) (parse_url($url, PHP_URL_HOST) ?: '')),
            'db_connection' => $connection,
            'db_host' => (string) ($dbConfig['host'] ?? ''),
            'db_name' => (string) DB::connection()->getDatabaseName(),
            'allowed_hosts' => $this->allowedHosts(),
            'opted_in' => filter_var(env(self::OPT_IN_ENV, false), FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * @throws RuntimeException naming the first failed check
     */
    public function assertMayProvision(?string $confirmedHost, ?string $confirmedDatabase): array
    {
        $state = $this->inspect();

        if (! $state['opted_in']) {
            throw new RuntimeException('Refusing: set ' . self::OPT_IN_ENV . '=true for this one command to opt in.');
        }

        if ($state['app_host'] === '' || ! in_array($state['app_host'], $state['allowed_hosts'], true)) {
            throw new RuntimeException(sprintf(
                'Refusing: this site\'s APP_URL host is [%s], not one of [%s].',
                $state['app_host'] ?: '(empty)',
                implode(', ', $state['allowed_hosts'])
            ));
        }

        if ($confirmedHost === null || ! hash_equals($state['app_host'], strtolower(trim($confirmedHost)))) {
            throw new RuntimeException(sprintf(
                'Refusing: --confirm-host must equal this site\'s host exactly (this site: [%s]). Run with --inspect to see it.',
                $state['app_host']
            ));
        }

        if ($state['db_name'] === '') {
            throw new RuntimeException('Refusing: no database is connected.');
        }

        if ($confirmedDatabase === null || $confirmedDatabase === '' || ! hash_equals($state['db_name'], $confirmedDatabase)) {
            throw new RuntimeException(sprintf(
                'Refusing: --confirm-database must equal the connected database exactly (connected: [%s]). Run with --inspect to see it.',
                $state['db_name']
            ));
        }

        return $state;
    }

    /** @return array<int, string> */
    private function allowedHosts(): array
    {
        $extra = array_filter(array_map('trim', explode(',', strtolower((string) env(self::ALLOWED_HOSTS_ENV, '')))));

        return array_values(array_unique($extra === [] ? self::DEFAULT_ALLOWED_HOSTS : $extra));
    }
}
