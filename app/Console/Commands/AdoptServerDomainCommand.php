<?php

namespace App\Console\Commands;

use App\Library\Website\Domains\ServerDomainAdoption;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Platform Owner only: activate a domain already set up on this server, without any DNS change. See
 * App\Library\Website\Domains\ServerDomainAdoption for what is proven and what is never touched.
 */
class AdoptServerDomainCommand extends Command
{
    protected $signature = 'website-domains:adopt
        {domain : The root domain, e.g. example.com}
        {--business= : The owning Business uid}
        {--website= : The Website uid (or public id)}
        {--actor= : Email of the Platform Owner authorising this}
        {--reason= : Why; stored in the audit trail}
        {--apply : Write the change (default: dry run)}
        {--confirm= : With --apply, repeat the domain}
        {--rollback : Undo an earlier adoption of this domain}';

    protected $description = 'Activate an existing, verified server domain for a website (dry run unless --apply).';

    public function handle(ServerDomainAdoption $adoption): int
    {
        $domain = (string) $this->argument('domain');
        $apply = (bool) $this->option('apply');
        $reason = trim((string) $this->option('reason'));
        $actor = $adoption->platformOwner((string) $this->option('actor'));

        if ($actor === null) {
            $this->error('--actor must be the email of an active Platform Owner. Nothing was changed.');

            return self::FAILURE;
        }

        if ($apply && ($reason === '' || strtolower((string) $this->option('confirm')) !== strtolower($domain))) {
            $this->error("--apply needs --reason and --confirm={$domain}. Nothing was changed.");

            return self::FAILURE;
        }

        try {
            if ($this->option('rollback')) {
                $summary = $adoption->rollback($domain, $actor, $reason, $apply);
                $this->info(($apply ? 'Done: ' : 'Dry run, nothing changed. Would: ').$summary.'.');

                return self::SUCCESS;
            }

            $plan = $adoption->inspect($domain, (string) $this->option('business'), (string) $this->option('website'));
            $this->table(['Check', 'Result', 'Detail'], array_map(fn ($c) => [$c[0], $c[1] ? 'PASS' : 'FAIL', $c[2]], $plan['checks']));

            if (! $plan['ok']) {
                $this->error('Not adoptable. Nothing was changed.');

                return self::FAILURE;
            }

            if ($plan['already_active']) {
                $this->info($plan['domain'].' is already active for this website. Nothing to do.');

                return self::SUCCESS;
            }

            $this->line(($plan['row'] === null ? 'Would create the record for ' : 'Would activate the existing record for ').$plan['domain'].' and its www.');
            $this->line('Untouched: DNS, Forge domains and certificates, website content, every other domain.');

            if (! $apply) {
                $this->info('Dry run: nothing written to the database. Re-run with --apply --reason="..." --confirm='.$plan['domain']);

                return self::SUCCESS;
            }

            $row = $adoption->adopt($plan, $actor, $reason);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($row->domain.' is Active'.($row->is_primary ? ' and primary' : ' (another domain stays primary)').'.');
        $this->line('Check it: php artisan website-domains:check-live '.$row->domain);

        return self::SUCCESS;
    }
}
