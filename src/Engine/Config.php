<?php

declare(strict_types=1);

namespace FancyCowork\Engine;

use InvalidArgumentException;

/**
 * A session's configuration: consent, control, routing, limits. Plain arrays,
 * the same shape as fancy-cowork-js's `SessionConfig`. Whatever a host's config
 * resolver omits takes the secure default; every limit stays configurable.
 */
final class Config
{
    public const array DEFAULT = [
        'consent' => 'notify',
        'control' => ['mode' => 'baton'],
        'routing' => 'server',
        'limits' => ['allow' => [], 'deny' => [], 'mask' => [], 'viewOnly' => []],
        'rate' => ['intentsPerSecond' => 10, 'visitsPerSecond' => 1, 'appPerMinute' => 30, 'startsPerMinute' => 5, 'cursorsPerSecond' => 10],
        'size' => ['intentBytes' => 8192, 'appBytes' => 16384],
        'maxParticipants' => 16,
    ];

    private const array CHOICES = [
        'consent' => ['none', 'notify', 'accept'],
        'routing' => ['server', 'direct'],
        'control.mode' => ['free', 'ranked', 'baton'],
        'control.scope' => ['view', 'session'],
    ];

    /**
     * Throws on an unknown consent, routing, control mode or scope.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function resolve(array $input = []): array
    {
        $config = [...self::DEFAULT, ...$input];
        $control = $input['control'] ?? [];
        if (! is_array($control)) {
            throw new InvalidArgumentException('cowork config: `control` must be an array.');
        }
        self::controlScope($control);
        $config['control'] = [...$control, 'mode' => self::controlMode($control)];
        $config['consent'] = self::consent($input);
        $config['routing'] = self::choice('routing', $input['routing'] ?? self::DEFAULT['routing']);
        foreach (['limits', 'rate', 'size'] as $group) {
            $config[$group] = [...self::DEFAULT[$group], ...(isset($input[$group]) && is_array($input[$group]) ? $input[$group] : [])];
        }

        return $config;
    }

    /** @param  array<string, mixed>  $config */
    public static function consent(array $config): string
    {
        return self::choice('consent', $config['consent'] ?? self::DEFAULT['consent']);
    }

    /** @param  array<string, mixed>  $control  none given is baton, the default */
    public static function controlMode(array $control): string
    {
        return self::choice('control.mode', $control['mode'] ?? self::DEFAULT['control']['mode']);
    }

    /** @param  array<string, mixed>  $control  none given is view, the default */
    public static function controlScope(array $control): string
    {
        return self::choice('control.scope', $control['scope'] ?? 'view');
    }

    /** One setting, checked: a value nobody knows throws, because a misspelt rule must never read as a weaker one. */
    private static function choice(string $name, mixed $value): string
    {
        if (! in_array($value, self::CHOICES[$name], true)) {
            throw new InvalidArgumentException("cowork config: `{$name}` must be one of ".implode(', ', self::CHOICES[$name]).'.');
        }

        return $value;
    }
}
