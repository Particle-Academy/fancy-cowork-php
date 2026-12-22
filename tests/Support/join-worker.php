<?php

declare(strict_types=1);

/*
 * One process of the concurrency test: `join-worker.php <sqlite file> <ref> <start at> [session]`.
 * Without a session it makes the tables, starts one and prints its id; with one it joins ten
 * times and prints the statuses.
 */

use FancyCowork\CoworkManager;
use FancyCowork\Participant;
use FancyCowork\Tests\Support\TestApp;
use Illuminate\Http\Request;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[, $file, $ref, $go] = $argv;
$session = $argv[4] ?? null;
$app = TestApp::boot(['database.connections.disk' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'busy_timeout' => 20_000, 'journal_mode' => 'wal']]);
$app['config']->set('fancy-cowork.connection', 'disk');
$cowork = $app->make(CoworkManager::class)
    ->identify(static fn (): Participant => new Participant($ref))
    ->members(static fn (): bool => true)
    ->authorize(static fn (): bool => true)
    ->config(static fn (): array => ['consent' => 'none']);

if ($session === null) {
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') ?: [] as $migration) {
        (require $migration)->up();
    }
    echo $cowork->create(Request::create('/', 'POST'), [])->body['session']['id'];

    return;
}
while (microtime(true) < (float) $go) {
    usleep(200);
}
for ($i = 0; $i < 10; $i++) {
    echo $cowork->join(Request::create('/', 'POST'), $session)->status, ' ';
}
