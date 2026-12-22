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
        ->toBe('1d203e618c2412cf99319f26532fac68ca1a71762f192b74ed6bc8ccc174710d');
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
