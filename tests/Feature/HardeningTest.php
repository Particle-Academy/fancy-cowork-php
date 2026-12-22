<?php

declare(strict_types=1);

use FancyCowork\Broadcasting\PusherBroadcaster;
use FancyCowork\Broadcasting\PusherHttpClient;
use FancyCowork\CoworkManager;
use FancyCowork\Engine\Config;
use FancyCowork\Engine\Engine;
use FancyCowork\Engine\EngineHost;
use FancyCowork\Engine\Glob;
use FancyCowork\Engine\Pipeline;
use FancyCowork\Engine\PipelineContext;
use FancyCowork\Engine\SessionState;
use FancyCowork\PusherSignature;
use FancyCowork\Store\SessionStore;
use FancyCowork\Tests\Support\CaptureBroadcaster;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/*
 * What a hostile or careless caller can send. Each fix here has a test that failed on
 * 0.5.0; the rest hold what had to stay the same.
 */

/** One request whose body is exactly `$json`, as a browser sends it. */
function httpRaw(string $uri, string $json, string $who): array
{
    $request = Request::create($uri, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WHO' => $who], $json);
    app()->instance('request', $request);
    $response = app('router')->dispatch($request);
    cowork()->flushBroadcasts();

    return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true) ?? []];
}

/** @param  array<string, mixed>  $config */
function hardHost(array $config = [], ?Closure $authorize = null): EngineHost
{
    return new EngineHost(
        identity: true,
        config: Config::resolve(['consent' => 'none', 'control' => ['mode' => 'free'], ...$config]),
        members: static fn (): bool => true,
        authorize: $authorize ?? static fn (): bool => true,
    );
}

/** @return array<string, mixed> */
function hardState(string $state = 'live'): array
{
    return SessionState::create('s1', $state, 'a', [['ref' => 'a'], ['ref' => 'b']], 0);
}

const IN_USE = ['reason' => 'cowork.denied.ref-in-use'];
const OTHER_B = ['X-Acting-For' => 'account:9'];

beforeEach(function (): void {
    coworkApp();
});

// ---------------------------------------------------------------------
// One ref, one identity
// ---------------------------------------------------------------------

it('refuses a second identity that leaves, ends, follows or asks for the channel in the name of a participant', function (): void {
    bindHost();
    $id = liveSession();
    $before = app(SessionStore::class)->read($id);
    CaptureBroadcaster::$sent = [];

    foreach ([['leave', []], ['end', []], ['follow', ['target' => 'a']], ['follow', ['target' => null]]] as [$operation, $body]) {
        $answer = http('POST', "/cowork/sessions/{$id}/{$operation}", $body, 'b', OTHER_B);
        expect([$operation, $answer['status'], $answer['body']])->toBe([$operation, 409, IN_USE]);
    }
    $channel = ['socket_id' => '1.2', 'channel_name' => "presence-cowork.session.{$id}"];
    $answer = http('POST', '/cowork/auth', $channel, 'b', OTHER_B);
    expect([$answer['status'], $answer['body']])->toBe([409, IN_USE]);
    expect(app(SessionStore::class)->read($id))->toBe($before);
    expect(CaptureBroadcaster::$sent)->toBe([]);

    // The person themself still can.
    expect(http('POST', '/cowork/auth', $channel, 'b')['status'])->toBe(200);
    expect(http('POST', "/cowork/sessions/{$id}/follow", ['target' => 'a'], 'b')['status'])->toBe(200);
    expect(http('POST', "/cowork/sessions/{$id}/leave", [], 'b')['status'])->toBe(200);
});

it('gives a second identity no member info through /broadcasting/auth either', function (): void {
    bindHost();
    $id = liveSession();
    $request = Request::create('/broadcasting/auth', 'POST', [], [], [], ['HTTP_X_WHO' => 'b', 'HTTP_X_ACTING_FOR' => 'account:9']);
    expect(cowork()->channelMember($request, "presence-cowork.session.{$id}"))->toBeFalse();
    $request->headers->remove('X-Acting-For');
    expect(cowork()->channelMember($request, "presence-cowork.session.{$id}"))->toBeArray();
});

it('refuses a second identity that activates or consents as a participant', function (): void {
    $refused = ['allow' => false, 'reason' => 'cowork.denied.ref-in-use', 'status' => 409];
    $other = ['from' => 'a', 'actingFor' => 'account:9', 'now' => 1];

    $requested = hardState('requested');
    $answer = Engine::evaluateActivate(hardHost(), $requested, $other);
    expect($answer->decision)->toBe($refused)->and($answer->state)->toBe($requested);
    expect(Engine::evaluateActivate(hardHost(), $requested, ['from' => 'a', 'now' => 1])->allowed())->toBeTrue();

    $live = hardState();
    $answer = Engine::evaluateConsent(hardHost(['consent' => 'accept']), $live, $other);
    expect($answer->decision)->toBe($refused)->and($answer->state)->toBe($live);
    expect(Engine::evaluateConsent(hardHost(['consent' => 'accept']), $live, ['from' => 'a', 'now' => 1])->allowed())->toBeTrue();
});

it('refuses a second identity before the policy of the host is asked', function (): void {
    $asked = [];
    $host = hardHost([], function (string $ref, string $ability) use (&$asked): bool {
        $asked[] = $ability;

        return true;
    });
    $other = ['from' => 'b', 'actingFor' => 'account:9', 'now' => 1];
    Engine::evaluateEnd($host, hardState(), $other);
    Engine::evaluateFollow($host, hardState(), [...$other, 'target' => 'a']);
    expect($asked)->toBe([]);
});

// ---------------------------------------------------------------------
// Globs
// ---------------------------------------------------------------------

it('still applies a deny rule when the url is long', function (): void {
    bindHost(config: ['consent' => 'none', 'control' => ['mode' => 'free'], 'limits' => ['deny' => [['routes' => ['/*admin*report*']]]]]);
    $id = liveSession();
    $visit = fn (string $url): array => http('POST', "/cowork/sessions/{$id}/intents", ['intent' => ['kind' => 'visit', 'url' => $url], 'view' => 'b', 'revision' => 0], 'b');

    $limit = ini_set('pcre.backtrack_limit', '1000');
    try {
        foreach (['/admin/reports', '/admin/reports/'.str_repeat('admin', 380)] as $url) {
            expect($visit($url)['body'])->toBe(['reason' => 'cowork.denied.limit']);
        }
    } finally {
        ini_set('pcre.backtrack_limit', (string) $limit);
    }
});

it('matches a long value against several stars with the limits PHP ships with', function (): void {
    expect(Glob::matches('/*a*a*a*b', '/'.str_repeat('a', 1500).'b'.str_repeat('a', 500)))->toBeFalse();
    // The old matcher gave up here and answered "no match", so a deny rule did not deny.
    expect(Glob::matches('/*a*a*a*b*', '/'.str_repeat('a', 1500).'b'.str_repeat('a', 500)))->toBeTrue();
    expect(Glob::matches('*a*a*a*c*', str_repeat('a', 1900).'c'.str_repeat('a', 100)))->toBeTrue();
    expect(Glob::matches('/x*q*q*z*', '/x'.str_repeat('q', 1900).'z'))->toBeTrue();
});

it('keeps the meaning of a glob', function (string $pattern, string $value, bool $expected): void {
    expect(Glob::matches($pattern, $value))->toBe($expected);
})->with([
    ['card.*', 'card.number', true],
    ['card.*', 'card.', true],
    ['card.*', 'cardXnumber', false],
    ['*', '', true],
    ['', '', true],
    ['', 'a', false],
    ['a', "a\n", false],
    ['a*', "a\nb", true],
    ['*b*', 'abc', true],
    ['*b*c', 'abcbc', true],
    ['ab*bc', 'abc', false],
    ['*b*b*', 'abc', false],
    ['a*a', 'a', false],
    ['a**c', 'abc', true],
    ['*.x.*.y', '1.x.2.y', true],
    ['*.x.*.y', '1.x.y', false],
    ['a$|b#', 'a$|b#', true],
    ['é*', 'éa', true],
]);

// ---------------------------------------------------------------------
// Sizes
// ---------------------------------------------------------------------

it('measures what sits beside an app payload against the intent limit', function (): void {
    bindHost();
    $id = liveSession();
    $send = fn (array $intent): array => http('POST', "/cowork/sessions/{$id}/intents", ['intent' => $intent], 'b');
    $big = str_repeat('x', 9000);

    $answer = $send(['kind' => 'app', 'topic' => 't', 'payload' => 1, 'extra' => $big]);
    expect([$answer['status'], $answer['body']])->toBe([413, ['reason' => 'cowork.denied.size']]);
    // The payload itself keeps its own, larger limit.
    expect($send(['kind' => 'app', 'topic' => 't', 'payload' => $big])['status'])->toBe(202);
});

it('takes only a whole number as revision, on every kind', function (): void {
    bindHost();
    $id = liveSession();
    CaptureBroadcaster::$sent = [];
    $app = ['kind' => 'app', 'topic' => 't', 'payload' => 1];
    $send = fn (array $intent, mixed $revision): array => http('POST', "/cowork/sessions/{$id}/intents", ['intent' => $intent, 'view' => 'a', 'revision' => $revision], 'b');

    foreach ([$app, ['kind' => 'cursor', 'route' => '/', 'x' => 1, 'y' => 1], ['kind' => 'activity', 'handle' => 'h', 'active' => true], ['kind' => 'control', 'op' => 'request']] as $intent) {
        foreach ([str_repeat('x', 9000), -1, 1.5, ['a' => 1], [1], true] as $revision) {
            $answer = $send($intent, $revision);
            expect([$intent['kind'], $answer['status'], $answer['body']])->toBe([$intent['kind'], 422, ['reason' => 'cowork.invalid.intent']]);
        }
    }
    expect(CaptureBroadcaster::$sent)->toBe([]);
    expect($send($app, 3)['status'])->toBe(202);
    expect($send($app, null)['status'])->toBe(202);
});

it('stores a route of at most 2048 characters, else /', function (): void {
    bindHost();
    $route = fn (string $route): string => http('POST', '/cowork/sessions', ['mode' => 'start', 'route' => $route], 'a')['body']['session']['participants'][0]['route'];
    $longest = '/'.str_repeat('é', 2047);
    expect($route($longest))->toBe($longest);
    expect($route($longest.'r'))->toBe('/');
    expect($route('/a?'.str_repeat('q', 5000)))->toBe('/');
});

// ---------------------------------------------------------------------
// JSON objects
// ---------------------------------------------------------------------

it('relays an empty object as an object, and numbered keys as keys', function (): void {
    bindHost();
    $id = liveSession();
    CaptureBroadcaster::$sent = [];
    foreach ([
        '{"kind":"app","topic":"t","payload":{}}',
        '{"kind":"app","topic":"t","payload":[]}',
        '{"kind":"app","topic":"t","payload":{"a":{},"b":[],"c":[{},{"0":"x","1":"y"}],"d":{"1":"z"}}}',
        '{"kind":"app","topic":"t","payload":{"0":"x","1":"y"},"extra":{}}',
    ] as $i => $json) {
        expect(httpRaw("/cowork/sessions/{$id}/intents", '{"intent":'.$json.'}', 'b')['status'])->toBe(202);
        expect(json_encode(CaptureBroadcaster::$sent[$i]['payload']['intent']))->toBe($json);
    }
    $field = '{"kind":"field","handle":"h","value":{}}';
    expect(httpRaw("/cowork/sessions/{$id}/intents", '{"intent":'.$field.',"view":"b","revision":0}', 'b')['status'])->toBe(202);
    expect(json_encode(CaptureBroadcaster::$sent[4]['payload']['intent']))->toBe($field);
});

it('measures an object with numbered keys as it is relayed', function (): void {
    bindHost(config: ['consent' => 'none', 'control' => ['mode' => 'free'], 'size' => ['appBytes' => 40, 'intentBytes' => 60]]);
    $id = liveSession();
    $app = fn (string $payload): array => httpRaw("/cowork/sessions/{$id}/intents", '{"intent":{"kind":"app","topic":"t","payload":'.$payload.'}}', 'b');
    expect($app('{"0":1,"1":1,"2":1,"3":1,"4":1,"5":1,"6":1}')['status'])->toBe(413);
    expect($app('[1,1,1,1,1,1,1]')['status'])->toBe(202);
    $field = '{"kind":"field","handle":"h","value":{"0":1,"1":1,"2":1,"3":1}}';
    expect(httpRaw("/cowork/sessions/{$id}/intents", '{"intent":'.$field.',"view":"b","revision":0}', 'b')['status'])->toBe(413);
});

it('still hands middleware and policies plain arrays', function (): void {
    $seen = [];
    bindHost()
        ->middleware(function (array $defaults) use (&$seen): array {
            return [...$defaults, function (PipelineContext $ctx, array $intent, Closure $next) use (&$seen): array {
                $seen[] = $intent['payload'];

                return $next();
            }];
        });
    $id = liveSession();
    httpRaw("/cowork/sessions/{$id}/intents", '{"intent":{"kind":"app","topic":"t","payload":{}}}', 'b');
    httpRaw("/cowork/sessions/{$id}/intents", '{"intent":{"kind":"app","topic":"t","payload":{"a":{"b":1}}}}', 'b');
    expect($seen)->toBe([[], ['a' => ['b' => 1]]]);
});

it('refuses a body it cannot relay as it came', function (): void {
    bindHost();
    $id = liveSession();
    // PHP cannot hold a key that starts with a NUL in an object.
    $body = '{"intent":{"kind":"app","topic":"t","payload":{"'.'\\'.'u0000a":1}}}';
    expect(httpRaw("/cowork/sessions/{$id}/intents", $body, 'b')['status'])->toBe(422);
});

it('relays what a host passes to the manager itself', function (): void {
    bindHost();
    $id = liveSession();
    CaptureBroadcaster::$sent = [];
    $request = Request::create('/', 'POST', [], [], [], ['HTTP_X_WHO' => 'b']);
    $intent = ['kind' => 'app', 'topic' => 't', 'payload' => ['a' => 1]];
    expect(cowork()->intent($request, $id, ['intent' => $intent])->status)->toBe(202);
    cowork()->flushBroadcasts();
    expect(CaptureBroadcaster::$sent[0]['payload']['intent'])->toBe($intent);
});

// ---------------------------------------------------------------------
// Channels
// ---------------------------------------------------------------------

it('never signs a malformed socket id', function (string $socket): void {
    expect(fn () => PusherSignature::sign('k', 's', $socket, 'private-x'))->toThrow(InvalidArgumentException::class);
    $request = Request::create('/broadcasting/auth', 'POST', ['socket_id' => $socket, 'channel_name' => 'private-x']);
    $broadcaster = new PusherBroadcaster(new PusherHttpClient(fn (): HttpFactory => new HttpFactory, 'k', 's', '1', 'http://127.0.0.1'));
    expect(fn () => $broadcaster->validAuthenticationResponse($request, true))->toThrow(AccessDeniedHttpException::class);
    $request->merge(['channel_name' => 'presence-x']);
    expect(fn () => $broadcaster->validAuthenticationResponse($request, ['ref' => 'a']))->toThrow(AccessDeniedHttpException::class);
})->with(['', '1', '1.2:x', "1.2\n", 'a.b', '1.2.3', ' 1.2']);

it('admits a participant to its own channel however many bytes its ref takes', function (): void {
    $ref = str_repeat('é', 256);
    bindHost([$ref]);
    $request = Request::create('/', 'POST');
    cowork()->identify(fn (): array => ['ref' => $ref]);
    expect(cowork()->authorizeChannel($request, '1.2', CoworkManager::participantChannel($ref))->status)->toBe(200);
    expect(cowork()->authorizeChannel($request, '1.2', CoworkManager::participantChannel($ref).'x')->status)->toBe(403);
    expect(cowork()->authorizeChannel($request, '1.2', 'private-cowork.participant.')->status)->toBe(403);
});

// ---------------------------------------------------------------------
// Control mode
// ---------------------------------------------------------------------

it('refuses a control mode nobody knows instead of leaving control free', function (mixed $control): void {
    expect(fn () => Config::resolve(['control' => $control]))->toThrow(InvalidArgumentException::class);
    bindHost(config: ['consent' => 'none', 'control' => $control]);
    $answer = http('POST', '/cowork/sessions', ['mode' => 'start'], 'a');
    expect([$answer['status'], $answer['body']])->toBe([500, ['reason' => 'cowork.host.error']]);
    expect(app('db')->table('cowork_sessions')->count())->toBe(0);
})->with([[['mode' => 'Baton']], [['mode' => '']], [['mode' => 1]], [['mode' => true]], ['ranked']]);

it('takes baton when no mode is given', function (): void {
    foreach ([[], ['control' => null], ['control' => []], ['control' => ['mode' => null]]] as $config) {
        expect(Config::resolve($config)['control'])->toBe(['mode' => 'baton']);
    }
    foreach (['free', 'ranked', 'baton'] as $mode) {
        expect(Config::resolve(['control' => ['mode' => $mode]])['control'])->toBe(['mode' => $mode]);
    }
});

it('refuses an unknown mode in the engine too, for a config that was never resolved', function (): void {
    $host = new EngineHost(true, [...Config::resolve(), 'control' => ['mode' => 'Baton']], static fn (): bool => true, static fn (): bool => true);
    $input = ['from' => 'b', 'now' => 1, 'envelope' => ['view' => 'a', 'revision' => 0], 'intent' => ['kind' => 'scroll', 'y' => 1]];
    expect(fn () => Engine::evaluateIntent($host, hardState(), $input))->toThrow(InvalidArgumentException::class);
});

it('refuses a consent, routing or scope nobody knows', function (string $name, array $config): void {
    expect(fn () => Config::resolve($config))->toThrow(InvalidArgumentException::class, "`{$name}`");
    bindHost(config: $config);
    $answer = http('POST', '/cowork/sessions', ['mode' => 'start'], 'a');
    expect([$answer['status'], $answer['body']])->toBe([500, ['reason' => 'cowork.host.error']]);
    expect(app('db')->table('cowork_sessions')->count())->toBe(0);
})->with([
    ['consent', ['consent' => 'Accept']],
    ['consent', ['consent' => '']],
    ['consent', ['consent' => true]],
    ['consent', ['consent' => ['accept']]],
    ['routing', ['routing' => 'Server']],
    ['routing', ['routing' => 1]],
    ['control.scope', ['control' => ['mode' => 'ranked', 'scope' => 'Session']]],
    ['control.scope', ['control' => ['mode' => 'ranked', 'scope' => '']]],
    ['control.scope', ['control' => ['mode' => 'baton', 'scope' => 'all']]],
]);

it('keeps the default of a consent, routing or scope that is absent or null', function (): void {
    foreach ([[], ['consent' => null, 'routing' => null]] as $config) {
        expect(Config::resolve($config))->toMatchArray(['consent' => 'notify', 'routing' => 'server']);
    }
    foreach ([['mode' => 'ranked'], ['mode' => 'ranked', 'scope' => null]] as $control) {
        expect(Pipeline::rankedSummary(hardState(), Config::resolve(['control' => $control]))['scope'])->toBe('view');
    }
    foreach (['none', 'notify', 'accept'] as $consent) {
        expect(Config::resolve(['consent' => $consent])['consent'])->toBe($consent);
    }
    foreach (['server', 'direct'] as $routing) {
        expect(Config::resolve(['routing' => $routing])['routing'])->toBe($routing);
    }
    foreach (['view', 'session'] as $scope) {
        expect(Config::resolve(['control' => ['mode' => 'ranked', 'scope' => $scope]])['control'])->toBe(['mode' => 'ranked', 'scope' => $scope]);
    }
});

it('refuses an unknown consent or scope in the engine too, for a config that was never resolved', function (): void {
    $host = static fn (array $config): EngineHost => new EngineHost(true, [...Config::resolve(), ...$config], static fn (): bool => true, static fn (): bool => true);
    $joining = ['from' => 'c', 'now' => 1];
    expect(fn () => Engine::evaluateJoin($host(['consent' => 'Accept']), hardState(), $joining))->toThrow(InvalidArgumentException::class);
    expect(fn () => Engine::evaluateActivate($host(['consent' => 'Accept']), hardState('requested'), $joining))->toThrow(InvalidArgumentException::class);
    $scroll = ['from' => 'b', 'now' => 1, 'envelope' => ['view' => 'a', 'revision' => 0], 'intent' => ['kind' => 'scroll', 'y' => 1]];
    expect(fn () => Engine::evaluateIntent($host(['control' => ['mode' => 'ranked', 'scope' => 'Session']]), hardState(), $scroll))->toThrow(InvalidArgumentException::class);
});

// ---------------------------------------------------------------------
// The start limit
// ---------------------------------------------------------------------

it('holds the start limit when a second process starts between the count and the write', function (): void {
    // Two connections to one in-memory database stand in for two processes.
    $shared = 'file:cowork-'.bin2hex(random_bytes(6)).'?mode=memory&cache=shared';
    $connection = ['driver' => 'sqlite', 'database' => $shared, 'prefix' => ''];
    coworkApp(['database.connections.sqlite' => $connection, 'database.connections.second' => $connection]);
    $config = ['consent' => 'none', 'control' => ['mode' => 'free'], 'rate' => ['startsPerMinute' => 1]];
    bindHost(config: $config);
    $second = (new CoworkManager(app(), new SessionStore(app('db'), 'second'), app('events'), app('config')))
        ->clock(fn (): int => TestClock::$now)
        ->identify(fn (): array => ['ref' => 'a'])
        ->members(fn (): bool => true)
        ->authorize(fn (): bool => true)
        ->config(fn (): array => $config);

    $between = null;
    app('db')->connection()->listen(function (QueryExecuted $query) use (&$between, $second): void {
        if ($between === null && $query->connectionName === 'sqlite' && str_contains($query->sql, 'count(*)')) {
            $between = 0;
            $between = $second->create(Request::create('/', 'POST'), ['mode' => 'start'])->status;
        }
    });
    $first = http('POST', '/cowork/sessions', ['mode' => 'start'], 'a');

    expect($between)->not->toBeNull()->not->toBe(201);
    expect($first['status'])->toBe(201);
    expect(app('db')->table('cowork_sessions')->count())->toBe(1);
    // Once the first is in, the second simply meets the limit.
    expect($second->create(Request::create('/', 'POST'), ['mode' => 'start'])->status)->toBe(429);
});

it('takes the lock of a starter before counting, and keeps no ref in it', function (): void {
    bindHost();
    app('db')->enableQueryLog();
    http('POST', '/cowork/sessions', ['mode' => 'start'], 'a');
    $log = array_column(app('db')->getQueryLog(), 'query');
    $at = static fn (string $start): int => (int) array_key_first(array_filter($log, static fn (string $sql): bool => str_starts_with($sql, $start)) ?: [-1 => '']);

    // An UPDATE locks the row on every engine, SQLite included; a SELECT does not.
    expect($at('update "cowork_starters"'))->toBeGreaterThan(-1)
        ->toBeLessThan($at('select count('));
    http('POST', '/cowork/sessions', ['mode' => 'start'], 'a');
    http('POST', '/cowork/sessions', ['mode' => 'start'], 'b');
    expect(app('db')->table('cowork_starters')->pluck('id')->sort()->values()->all())
        ->toBe(collect(['a', 'b'])->map(fn (string $ref): string => hash('sha256', $ref))->sort()->values()->all());
});
