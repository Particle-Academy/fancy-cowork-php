<?php

declare(strict_types=1);

namespace FancyCowork\Console;

use FancyCowork\CoworkManager;
use FancyCowork\Engine\Config;
use FancyCowork\Store\SessionStore;
use Illuminate\Console\Command;
use Throwable;

/**
 * Lists every host contract, bound or not, the tables, the config, the broadcaster
 * and the middleware stack. Exits non-zero while anything is unbound, because an
 * unbound contract refuses everything and a fresh install should say why, and while a
 * table is missing or the config is not valid, because every request then answers 500.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'cowork:doctor';

    protected $description = 'Show which fancy-cowork host contracts are bound; fail while any is unbound, a table is missing or the config is not valid.';

    public function handle(CoworkManager $cowork, SessionStore $store): int
    {
        $unbound = 0;
        foreach ($cowork->contracts() as $contract => $bound) {
            $this->line(sprintf('  %-10s %s', $contract, $bound ? 'bound' : 'UNBOUND -- every request refuses with cowork.unconfigured.'.($contract === 'identify' ? 'identity' : $contract)));
            $unbound += $bound ? 0 : 1;
        }
        $broken = $this->tables($store) + $this->config($cowork);
        $driver = (string) config('broadcasting.default', 'null');
        $this->line(sprintf('  %-10s %s', 'broadcast', $driver.($driver === 'null' || $driver === 'log' ? ' (nothing reaches a browser; server routing needs a Pusher-protocol server, e.g. driver fancy-pusher)' : '')));
        $this->line(sprintf('  %-10s %s', 'stack', implode(', ', $cowork->stackNames())));
        $this->line('  Direct routing also needs client events enabled on the socket server.');

        if ($unbound > 0) {
            $this->error("{$unbound} contract(s) unbound. Bind them on the Cowork facade; see the README.");

            return self::FAILURE;
        }
        if ($broken > 0) {
            $this->error('Fix what is marked above: until then requests can answer 500.');

            return self::FAILURE;
        }
        $this->info('All host contracts are bound.');

        return self::SUCCESS;
    }

    /** 1 while a table is missing or the database cannot be asked. */
    private function tables(SessionStore $store): int
    {
        try {
            $missing = $store->missingTables();
        } catch (Throwable $e) {
            $this->line(sprintf('  %-10s %s', 'tables', 'FAILED -- the database did not answer ('.$e::class.')'));

            return 1;
        }
        $this->line(sprintf('  %-10s %s', 'tables', $missing === [] ? 'present' : 'MISSING -- '.implode(', ', $missing).'; run php artisan migrate'));

        return $missing === [] ? 0 : 1;
    }

    /** 1 when a package setting is not a number, or the config resolver's answer for a sample session is not valid. */
    private function config(CoworkManager $cowork): int
    {
        $problems = $cowork->settingProblems();
        foreach ($problems as $problem) {
            $this->line(sprintf('  %-10s %s', 'settings', 'NOT VALID -- '.$problem));
        }
        if ($problems !== []) {
            return 1;
        }
        if (! $cowork->contracts()['config']) {
            return 0;
        }
        $config = $cowork->sampleConfig();
        if (is_string($config)) {
            $this->line(sprintf('  %-10s %s', 'settings', 'NOT VALID -- '.$config));

            return 1;
        }
        if ($config instanceof Throwable) {
            $this->line(sprintf('  %-10s %s', 'settings', 'NOT CHECKED -- your config resolver threw '.$config::class.' for a sample session'));
            $config = Config::resolve();
        } else {
            $this->line(sprintf('  %-10s %s', 'settings', 'valid for a sample session'));
        }
        $needed = $config['size']['appBytes'] + $config['size']['intentBytes'];
        if ($needed > $cowork->maxBodyBytes()) {
            $this->warn("  `size` allows {$needed} bytes, but fancy-cowork.max_body_bytes refuses a body over {$cowork->maxBodyBytes()}.");
        }

        return 0;
    }
}
