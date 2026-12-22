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
     * Throws on a setting that is not what it must be, because the quiet reading of one is a
     * weaker rule.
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
        if (isset($control['idleMs'])) {
            $config['control']['idleMs'] = self::number('control.idleMs', $control['idleMs'], 0);
        } else {
            unset($config['control']['idleMs']);
        }
        if (self::subject($input) === null) {
            unset($config['subject']);
        }
        $config['consent'] = self::consent($input);
        $config['routing'] = self::choice('routing', $input['routing'] ?? self::DEFAULT['routing']);
        $config['limits'] = self::limits($input['limits'] ?? []);
        foreach (['rate', 'size'] as $group) {
            $given = self::settings($group, $input[$group] ?? [], array_keys(self::DEFAULT[$group]));
            foreach (self::DEFAULT[$group] as $name => $default) {
                $config[$group][$name] = self::number("{$group}.{$name}", $given[$name] ?? null, $default);
            }
        }
        $config['maxParticipants'] = self::number('maxParticipants', $input['maxParticipants'] ?? null, self::DEFAULT['maxParticipants']);

        return $config;
    }

    /**
     * One numeric setting, checked. Null is the default, never "no limit". The numeric strings
     * `env()` gives are cast; other text throws, because a comparison with it would be wrong.
     */
    public static function number(string $name, mixed $value, int|float $default): int|float
    {
        if ($value === null) {
            return $default;
        }
        $number = is_string($value) && is_numeric($value) ? $value + 0 : $value;
        if ((! is_int($number) && ! is_float($number)) || ! is_finite($number) || $number < 0) {
            throw new InvalidArgumentException("cowork config: `{$name}` must be a number, 0 or more.");
        }

        return $number;
    }

    /** @param  array<string, mixed>  $config  whose consent `accept` waits for; null is the starter */
    public static function subject(array $config): ?string
    {
        $subject = $config['subject'] ?? null;
        if ($subject !== null && (! is_string($subject) || $subject === '')) {
            throw new InvalidArgumentException('cowork config: `subject` must be a ref: text that is not empty.');
        }

        return $subject;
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

    /** @return array{allow: list<array<string, mixed>>, deny: list<array<string, mixed>>, mask: list<string>, viewOnly: list<string>} */
    private static function limits(mixed $value): array
    {
        $given = self::settings('limits', $value, array_keys(self::DEFAULT['limits']));

        return [
            'allow' => self::rules('limits.allow', $given['allow'] ?? []),
            'deny' => self::rules('limits.deny', $given['deny'] ?? []),
            'mask' => self::texts('limits.mask', $given['mask'] ?? []),
            'viewOnly' => self::texts('limits.viewOnly', $given['viewOnly'] ?? []),
        ];
    }

    /**
     * A group of named settings. A name nobody knows throws: it is a limit that would not apply.
     *
     * @param  list<string>  $known
     * @return array<string, mixed>
     */
    private static function settings(string $name, mixed $value, array $known): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new InvalidArgumentException("cowork config: `{$name}` must hold named settings.");
        }
        foreach (array_keys($value) as $key) {
            if (! in_array($key, $known, true)) {
                throw new InvalidArgumentException("cowork config: `{$name}` has no setting `{$key}`; it takes ".implode(', ', $known).'.');
            }
        }

        return $value;
    }

    /** @return list<string> */
    private static function texts(string $name, mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || ! array_all($value, static fn (mixed $item): bool => is_string($item))) {
            throw new InvalidArgumentException("cowork config: `{$name}` must be a list of text.");
        }

        return $value;
    }

    /** @return list<array<string, mixed>> */
    private static function rules(string $name, mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("cowork config: `{$name}` must be a list of rules.");
        }
        foreach ($value as $index => $given) {
            $at = "{$name}[{$index}]";
            $rule = self::settings($at, $given, ['kinds', 'handles', 'routes', 'when']);
            foreach (['kinds', 'handles', 'routes'] as $key) {
                if (array_key_exists($key, $rule)) {
                    self::texts("{$at}.{$key}", $rule[$key]);
                }
            }
            foreach ($rule['kinds'] ?? [] as $kind) {
                if (! in_array($kind, Wire::INTENT_KINDS, true)) {
                    throw new InvalidArgumentException("cowork config: `{$at}.kinds` has no kind `{$kind}`; the kinds are ".implode(', ', Wire::INTENT_KINDS).'.');
                }
            }
            if (array_key_exists('when', $rule) && ! is_string($rule['when'])) {
                throw new InvalidArgumentException("cowork config: `{$at}.when` must be the name of a predicate.");
            }
        }

        return $value;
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
