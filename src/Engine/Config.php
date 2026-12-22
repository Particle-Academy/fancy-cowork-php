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

    public const array CONTROL_MODES = ['free', 'ranked', 'baton'];

    /**
     * Throws on an unknown control mode.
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
        $config['control'] = [...$control, 'mode' => self::controlMode($control)];
        foreach (['limits', 'rate', 'size'] as $group) {
            $config[$group] = [...self::DEFAULT[$group], ...(isset($input[$group]) && is_array($input[$group]) ? $input[$group] : [])];
        }

        return $config;
    }

    /**
     * The control mode, checked; none given is baton, the default. A mode nobody knows
     * must never read as free control.
     *
     * @param  array<string, mixed>  $control
     */
    public static function controlMode(array $control): string
    {
        $mode = $control['mode'] ?? self::DEFAULT['control']['mode'];
        if (! in_array($mode, self::CONTROL_MODES, true)) {
            throw new InvalidArgumentException('cowork config: `control.mode` must be `free`, `ranked` or `baton`.');
        }

        return $mode;
    }
}
