<?php

declare(strict_types=1);

use FancyCowork\Console\PruneCommand;
use FancyCowork\CoworkManager;
use FancyCowork\PusherSignature;
use FancyCowork\Store\SessionStore;
use FancyCowork\Tests\Support\CaptureBroadcaster;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * What a host sees when its own config or tables are wrong, what an oversized body
 * costs, and the channel names clients are given.
 */

/** Everything reported to the host's exception handler, as messages. */
final class Reported implements ExceptionHandler
{
    /** @var list<string> */
    public array $messages = [];

    public bool $broken = false;

    public function report(Throwable $e): void
    {
        $this->messages[] = $e->getMessage();
        if ($this->broken) {
            throw new RuntimeException('the handler fails too');
        }
    }

    public function shouldReport(Throwable $e): bool
    {
        return true;
    }

    public function render($request, Throwable $e): never
    {
        throw $e;
    }

    public function renderForConsole($output, Throwable $e): void {}
}

function reported(): Reported
{
    app()->instance(ExceptionHandler::class, $handler = new Reported);

    return $handler;
}

/** @return array{status: int, body: array<string, mixed>} */
function postRaw(string $uri, string $json, ?string $who): array
{
    $request = Request::create($uri, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', ...($who === null ? [] : ['HTTP_X_WHO' => $who])], $json);
    app()->instance('request', $request);
    $response = app('router')->dispatch($request);

    return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true) ?? []];
}

beforeEach(function (): void {
    coworkApp();
});

// ---------------------------------------------------------------------
// The size of a body
// ---------------------------------------------------------------------

it('refuses an oversized body by its length, before reading it and before asking who sends it', function (): void {
    $asked = 0;
    bindHost()->identify(function () use (&$asked): null {
        $asked++;

        return null;
    });
    $body = '{"intent":{"kind":"app","topic":"t","payload":['.rtrim(str_repeat('{},', 500_000), ',').']}}';
    memory_reset_peak_usage();
    $before = memory_get_usage();
    foreach (['sessions/x/intents', 'sessions', 'sessions/x/activate', 'sessions/x/join', 'sessions/x/follow', 'auth'] as $route) {
        $answer = postRaw("/cowork/{$route}", $body, null);
        expect([$route, $answer['status'], $answer['body']])->toBe([$route, 413, ['reason' => 'cowork.denied.size']]);
    }
    // Decoding this body takes about a hundred megabytes.
    expect(memory_get_peak_usage() - $before)->toBeLessThan(20_000_000);
    expect($asked)->toBe(0);
});

it('takes a body of exactly the configured length', function (): void {
    bindHost();
    $id = liveSession();
    $body = '{"intent":{"kind":"app","topic":"t","payload":1}}';
    app('config')->set('fancy-cowork.max_body_bytes', strlen($body));
    expect(postRaw("/cowork/sessions/{$id}/intents", $body, 'b')['status'])->toBe(202);
    expect(postRaw("/cowork/sessions/{$id}/intents", $body.' ', 'b')['status'])->toBe(413);
});

it('builds what is relayed once, and only for a member who may send it', function (): void {
    bindHost();
    $id = liveSession();
    CaptureBroadcaster::$sent = [];
    $built = 0;
    $received = function () use (&$built): array {
        $built++;

        return ['kind' => 'app', 'topic' => 't', 'payload' => new stdClass];
    };
    $body = ['intent' => ['kind' => 'app', 'topic' => 't', 'payload' => []]];
    $send = fn (string $who): int => cowork()->intent(Request::create('/', 'POST', [], [], [], $who === '' ? [] : ['HTTP_X_WHO' => $who]), $id, $body, $received)->status;

    expect([$send(''), $send('c'), $send('stranger')])->toBe([401, 403, 403]);
    expect($built)->toBe(0);
    expect($send('b'))->toBe(202);
    expect($built)->toBe(1);
    cowork()->flushBroadcasts();
    expect(json_encode(CaptureBroadcaster::$sent[0]['payload']['intent']))->toBe('{"kind":"app","topic":"t","payload":{}}');
});

it('refuses what cannot be relayed as it came also without the size check', function (): void {
    bindHost()->middleware(['membership', 'authorize']);
    $id = liveSession();
    $body = ['intent' => ['kind' => 'app', 'topic' => 't', 'payload' => []]];
    $answer = cowork()->intent(Request::create('/', 'POST', [], [], [], ['HTTP_X_WHO' => 'b']), $id, $body, static fn (): bool => false);
    expect([$answer->status, $answer->body])->toBe([422, ['reason' => 'cowork.invalid.intent']]);
});

// ---------------------------------------------------------------------
// Errors
// ---------------------------------------------------------------------

it('reports what went wrong to the host, and still answers when reporting fails', function (): void {
    $handler = reported();
    bindHost(config: ['consent' => 'Accept']);
    $answer = http('POST', '/cowork/sessions', ['mode' => 'start'], 'a');
    expect([$answer['status'], $answer['body']])->toBe([500, ['reason' => 'cowork.host.error']]);
    expect($handler->messages)->toHaveCount(1)->and($handler->messages[0])->toContain('`consent`');

    $handler->broken = true;
    expect(http('POST', '/cowork/sessions', ['mode' => 'start'], 'a')['status'])->toBe(500);
});

it('reports a missing table, and a failure behind /broadcasting/auth', function (): void {
    $handler = reported();
    bindHost();
    $id = liveSession();
    cowork()->members(fn (): bool => throw new RuntimeException('no such booking'));
    $request = Request::create('/broadcasting/auth', 'POST', [], [], [], ['HTTP_X_WHO' => 'b']);
    expect(cowork()->channelMember($request, "presence-cowork.session.{$id}"))->toBeFalse();
    expect($handler->messages)->toBe(['no such booking']);

    bindHost();
    app('db')->getSchemaBuilder()->drop('cowork_starters');
    expect(http('POST', '/cowork/sessions', ['mode' => 'start'], 'a')['status'])->toBe(500);
    expect($handler->messages[1])->toContain('cowork_starters');
});

it('lets a person leave, and hears heartbeats, without a valid config', function (): void {
    $handler = reported();
    bindHost();
    $id = liveSession();
    $kept = app('db')->table('cowork_sessions')->value('config');
    cowork()->config(fn (): array => ['control' => ['mode' => 'Free']]);

    expect(http('POST', "/cowork/sessions/{$id}/heartbeat", [], 'b')['status'])->toBe(204);
    tick(1000);
    expect(http('POST', "/cowork/sessions/{$id}/leave", [], 'b')['status'])->toBe(200);
    expect(array_keys(app(SessionStore::class)->read($id)['participants']))->toBe(['a']);
    expect($handler->messages)->not->toBeEmpty()->each->toContain('`control.mode`');
    // The stored copy of the config stays what it last was.
    expect(app('db')->table('cowork_sessions')->value('config'))->toBe($kept);
    expect(http('POST', "/cowork/sessions/{$id}/join", [], 'b')['status'])->toBe(500);
});

it('fails the doctor for a missing table', function (string $table): void {
    bindHost();
    app('db')->getSchemaBuilder()->disableForeignKeyConstraints();
    app('db')->getSchemaBuilder()->drop($table);
    [$code, $text] = runDoctor();
    expect($code)->toBe(1)->and($text)->toContain($table)->toContain('php artisan migrate');
})->with(['cowork_sessions', 'cowork_participants', 'cowork_starters']);

it('fails the doctor for a config that is not valid, but not for one that needs a real session', function (): void {
    bindHost(config: ['consent' => 'Accept']);
    [$code, $text] = runDoctor();
    expect($code)->toBe(1)->and($text)->toContain('`consent`');

    cowork()->config(fn (): string => 'accept');
    expect(runDoctor()[0])->toBe(1);

    cowork()->config(fn (): array => throw new RuntimeException('no such booking'));
    [$code, $text] = runDoctor();
    expect($code)->toBe(0)->and($text)->toContain('NOT CHECKED')->toContain('RuntimeException');
});

it('warns in the doctor when the body limit is below the sizes the config allows', function (): void {
    bindHost(config: ['size' => ['appBytes' => 200_000]]);
    [$code, $text] = runDoctor();
    expect($code)->toBe(0)->and($text)->toContain('max_body_bytes');
    bindHost();
    expect(runDoctor()[1])->not->toContain('max_body_bytes');
});

it('never lets the starter consent for a subject that is not a ref', function (): void {
    $handler = reported();
    bindHost(config: ['consent' => 'accept']);
    $id = http('POST', '/cowork/sessions', ['mode' => 'start'], 'a')['body']['session']['id'];
    cowork()->config(fn (): array => ['consent' => 'accept', 'subject' => 42]);
    expect(http('POST', "/cowork/sessions/{$id}/consent", [], 'a'))->toMatchArray(['status' => 500, 'body' => ['reason' => 'cowork.host.error']]);
    expect($handler->messages)->toBe(['cowork config: `subject` must be a ref: text that is not empty.']);
    expect(app(SessionStore::class)->read($id)['consented'])->toBeFalse();
    expect(runDoctor()[1])->toContain('`subject` must be a ref');
});

it('reports a package setting that is not a number, and says so in the doctor', function (string $setting, string $name): void {
    $handler = reported();
    bindHost();
    $id = liveSession();
    app('config')->set($setting, 'abc');
    expect(http('POST', "/cowork/sessions/{$id}/join", [], 'b'))->toMatchArray(['status' => 500, 'body' => ['reason' => 'cowork.host.error']]);
    expect($handler->messages)->toBe(["cowork config: `{$name}` must be a number, 0 or more."]);
    [$code, $text] = runDoctor();
    expect($code)->toBe(1)->and($text)->toContain("`{$name}` must be a number");
    // Staying in, and getting out, never depends on it.
    expect(http('POST', "/cowork/sessions/{$id}/heartbeat", null, 'b')['status'])->toBe(204);
    expect(http('POST', "/cowork/sessions/{$id}/leave", null, 'b')['status'])->toBe(200);
})->with([
    ['fancy-cowork.max_body_bytes', 'fancy-cowork.max_body_bytes'],
    ['fancy-cowork.presence.idle_ms', 'presence.idle_ms'],
    ['fancy-cowork.presence.empty_ms', 'presence.empty_ms'],
]);

it('takes package settings as the numeric strings env() gives', function (): void {
    bindHost();
    app('config')->set('fancy-cowork.max_body_bytes', '20');
    app('config')->set('fancy-cowork.presence.idle_ms', '1000');
    expect(cowork()->maxBodyBytes())->toBe(20);
    expect(runDoctor()[0])->toBe(0);
    app('config')->set('fancy-cowork.max_body_bytes', null);
    expect(cowork()->maxBodyBytes())->toBe(131_072);
});

it('checks the lifetime of guest tokens and the retry settings', function (): void {
    bindHost();
    app('config')->set('fancy-cowork.guest.ttl', 'abc');
    expect(fn () => app(FancyCowork\GuestTokens::class))->toThrow(InvalidArgumentException::class, '`guest.ttl` must be a number, 0 or more.');
    [$code, $text] = runDoctor();
    expect($code)->toBe(1)->and($text)->toContain('`guest.ttl` must be a number');

    app('config')->set('fancy-cowork.guest.ttl', '60');
    app('config')->set('fancy-cowork.publish.retries', 'abc');
    [$code, $text] = runDoctor();
    expect($code)->toBe(1)->and($text)->toContain('`publish.retries` must be a number');
});

// ---------------------------------------------------------------------
// Several requests at once
// ---------------------------------------------------------------------

it('lets processes work on one session at the same time on a SQLite file', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'cowork');
    $worker = dirname(__DIR__).'/Support/join-worker.php';
    try {
        $id = trim((string) shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($worker).' '.escapeshellarg($file).' starter 0'));
        expect($id)->toMatch('/^[A-Za-z0-9]+$/');
        $go = (string) (microtime(true) + 2);
        $running = [];
        foreach (range(1, 6) as $n) {
            $running[] = [proc_open([PHP_BINARY, $worker, $file, "p{$n}", $go, $id], [1 => ['pipe', 'w']], $pipes), $pipes[1]];
        }
        $answers = [];
        foreach ($running as [$process, $out]) {
            $answers = [...$answers, ...explode(' ', trim((string) stream_get_contents($out)))];
            proc_close($process);
        }
        expect(array_count_values($answers))->toBe(['200' => 60]);
    } finally {
        array_map(unlink(...), glob($file.'*') ?: []);
    }
});

// ---------------------------------------------------------------------
// Starters
// ---------------------------------------------------------------------

it('prunes the row of a starter an hour after the last start', function (): void {
    bindHost();
    http('POST', '/cowork/sessions', ['mode' => 'start'], 'a');
    tick(3_600_000);
    http('POST', '/cowork/sessions', ['mode' => 'start'], 'b');
    $prune = function (): void {
        $command = app(PruneCommand::class);
        $command->setLaravel(app());
        expect($command->run(new ArrayInput([]), new BufferedOutput))->toBe(0);
    };
    $prune();
    expect(app('db')->table('cowork_starters')->count())->toBe(2);
    tick(1);
    $prune();
    expect(app('db')->table('cowork_starters')->pluck('id')->all())->toBe([hash('sha256', 'b')]);
    expect(http('POST', '/cowork/sessions', ['mode' => 'start'], 'a')['status'])->toBe(201);
});

it('locks a row again when it was pruned in between', function (): void {
    bindHost();
    $deleted = false;
    app('db')->connection()->listen(function (QueryExecuted $query) use (&$deleted): void {
        if (! $deleted && str_starts_with($query->sql, 'insert or ignore into "cowork_starters"')) {
            $deleted = true;
            app('db')->table('cowork_starters')->delete();
        }
    });
    expect(http('POST', '/cowork/sessions', ['mode' => 'start'], 'a')['status'])->toBe(201);
    expect($deleted)->toBeTrue();
    expect(app('db')->table('cowork_starters')->count())->toBe(1);
    expect(app('db')->table('cowork_sessions')->count())->toBe(1);
});

// ---------------------------------------------------------------------
// The channel of one participant
// ---------------------------------------------------------------------

it('never signs a channel name with a colon, where a client could move what the signature covers', function (string $channel): void {
    expect(fn () => PusherSignature::sign('k', 's', '1.2', $channel))->toThrow(InvalidArgumentException::class);
    expect(fn () => PusherSignature::sign('k', 's', '1.2', $channel, '{}'))->toThrow(InvalidArgumentException::class);
})->with(['private-cowork.participant.user:1', 'private-orders:1', 'presence-x:{}', "private-x\n", '', 'private-'.str_repeat('x', 200)]);

it('answers 403, not 500, for such a name on /broadcasting/auth', function (): void {
    $broadcaster = new FancyCowork\Broadcasting\PusherBroadcaster(new FancyCowork\Broadcasting\PusherHttpClient(fn () => new Illuminate\Http\Client\Factory, 'k', 's', '1', 'http://127.0.0.1'));
    $request = Request::create('/broadcasting/auth', 'POST', ['socket_id' => '1.2', 'channel_name' => 'private-orders:1']);
    expect(fn () => $broadcaster->validAuthenticationResponse($request, true))->toThrow(Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);
});

it('names the channel in the answer to a start or request, and uses it for the activation', function (): void {
    bindHost(['user:1', 'b']);
    $channel = 'private-cowork.participant.user=3A1';
    $requested = http('POST', '/cowork/sessions', ['mode' => 'request'], 'user:1');
    expect($requested['body']['channel'])->toBe($channel);
    expect(http('POST', '/cowork/auth', ['socket_id' => '1.2', 'channel_name' => $channel], 'user:1')['body'])
        ->toBe(['auth' => 'app-key:'.hash_hmac('sha256', "1.2:{$channel}", 'app-secret')]);
    http('POST', "/cowork/sessions/{$requested['body']['session']['id']}/activate", [], 'b');
    expect(CaptureBroadcaster::$sent[0]['channels'])->toBe([$channel]);
});

it('tells a client that asks for its old name the new one, and nobody else', function (): void {
    bindHost();
    $old = ['socket_id' => '1.2', 'channel_name' => 'private-cowork.participant.user:1'];
    $mine = http('POST', '/cowork/auth', $old, 'user:1');
    expect([$mine['status'], $mine['body']])->toBe([403, ['reason' => 'cowork.denied.channel', 'channel' => 'private-cowork.participant.user=3A1']]);
    expect(http('POST', '/cowork/auth', $old, 'b')['body'])->toBe(['reason' => 'cowork.denied.channel']);
    expect(http('POST', '/cowork/auth', ['socket_id' => '1.2', 'channel_name' => CoworkManager::participantChannel('user:1')], 'user:1:2')['status'])->toBe(403);
});
