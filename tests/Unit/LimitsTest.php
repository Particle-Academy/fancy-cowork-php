<?php

declare(strict_types=1);

use FancyCowork\CoworkManager;
use FancyCowork\Engine\Config;
use FancyCowork\Engine\Engine;
use FancyCowork\Engine\EngineHost;
use FancyCowork\Engine\SessionState;
use FancyCowork\Engine\Wire;

/*
 * What a visit may carry, how route rules read a route, and which intents a rule covers:
 * one list of cases in the PHP, Node, browser and Python engines, pinned in each.
 */

/** @return array<string, mixed> */
function limitCases(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/conformance/cowork-limits-v1.json'), true, 64, JSON_THROW_ON_ERROR);
}

/**
 * @param  array<string, mixed>  $limits
 * @param  array<string, mixed>  $intent
 * @return array<string, mixed>
 */
function limitDecision(string $route, array $limits, array $intent): array
{
    $config = Config::resolve(['limits' => $limits, 'control' => ['mode' => $intent['kind'] === 'control' ? 'baton' : 'free']]);
    $host = new EngineHost(true, $config, static fn (): bool => true, static fn (): bool => true);
    $state = SessionState::create('s', 'live', 'a', [['ref' => 'a', 'route' => $route], ['ref' => 'b', 'route' => $route]], 0);
    $viewless = in_array($intent['kind'], ['app', 'cursor', 'activity'], true);

    return Engine::evaluateIntent($host, $state, ['from' => 'b', 'envelope' => $viewless ? [] : ['view' => 'b', 'revision' => 0], 'intent' => $intent, 'now' => 1])->decision;
}

it('runs the pinned limits cases, byte for byte', function (): void {
    expect(hash_file('sha256', dirname(__DIR__, 2).'/conformance/cowork-limits-v1.json'))
        ->toBe('81ee61fc2e838de314628113e5d169795b7e932e4984a5c7d117fc8c50675328');
});

foreach (limitCases()['urls'] as $i => $case) {
    it("url {$i}: {$case['url']}", function () use ($case): void {
        expect(Wire::isSameOriginPath($case['url']))->toBe($case['accepted']);
        expect(limitDecision('/', [], ['kind' => 'visit', 'url' => $case['url']]))
            ->toBe($case['accepted'] ? ['allow' => true] : ['allow' => false, 'reason' => 'cowork.denied.origin', 'status' => 422]);
    });
}

foreach (limitCases()['rules'] as $i => $case) {
    it("rule {$i}: {$case['glob']} on {$case['route']}", function () use ($case): void {
        $visit = ['kind' => 'visit', 'url' => $case['route']];
        $rule = [['routes' => [$case['glob']]]];
        expect(limitDecision('/', ['deny' => $rule], $visit)['allow'])->toBe(! $case['matches']);
        expect(limitDecision('/', ['allow' => $rule], $visit)['allow'])->toBe($case['matches']);
        expect(limitDecision($case['route'], ['deny' => $rule], ['kind' => 'scroll', 'y' => 1])['allow'])->toBe(! $case['matches']);
    });
}

foreach (limitCases()['limits'] as $case) {
    it($case['name'], function () use ($case): void {
        expect(limitDecision($case['route'], $case['limits'], $case['intent']))
            ->toBe($case['allowed'] ? ['allow' => true] : ['allow' => false, 'reason' => 'cowork.denied.limit', 'status' => 403]);
    });
}

it('gives every ref a channel name of its own, in the characters of the protocol', function (): void {
    $names = [];
    foreach (limitCases()['channels'] as $case) {
        $names[] = CoworkManager::participantChannel($case['ref']);
        expect(end($names))->toBe($case['channel']);
    }
    expect(array_unique($names))->toBe($names);
    expect(fn () => CoworkManager::participantChannel("a\nb"))->toThrow(InvalidArgumentException::class);
});

foreach (limitCases()['config'] as $i => $case) {
    it("config {$i}", function () use ($case): void {
        if (isset($case['error'])) {
            expect(fn () => Config::resolve($case['config']))->toThrow(InvalidArgumentException::class, $case['error']);
        } else {
            $config = Config::resolve($case['config']);
            expect(array_replace_recursive($config, $case['resolved']))->toBe($config);
        }
    });
}

it('casts the numeric strings that env() gives, and takes no other text or endless number', function (): void {
    $config = Config::resolve(['rate' => ['intentsPerSecond' => '10'], 'size' => ['appBytes' => '1.5'], 'maxParticipants' => '3', 'control' => ['mode' => 'ranked', 'idleMs' => '500']]);
    expect([$config['rate']['intentsPerSecond'], $config['size']['appBytes'], $config['maxParticipants'], $config['control']['idleMs']])->toBe([10, 1.5, 3, 500]);
    foreach ([NAN, INF, '1e999', '-1', '10 per second'] as $value) {
        expect(fn () => Config::resolve(['maxParticipants' => $value]))->toThrow(InvalidArgumentException::class, '`maxParticipants` must be a number, 0 or more.');
    }
});
