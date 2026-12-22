<?php

declare(strict_types=1);

namespace FancyCowork;

use InvalidArgumentException;

/**
 * The Pusher-protocol channel signature Reverb and Pusher both check:
 * `key:HMAC-SHA256(secret, "socket_id:channel[:channel_data]")`. Used by
 * `POST {prefix}/auth`, which works for signed-in and anonymous participants
 * alike because it asks the host's `identify`, never a Laravel guard. A malformed
 * socket id throws rather than being signed: a colon in it would let a caller choose
 * what the signature covers.
 */
final class PusherSignature
{
    public static function isSocketId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d+\.\d+$/D', $value) === 1;
    }

    /** @return array{auth: string, channel_data?: string} */
    public static function sign(string $key, string $secret, string $socketId, string $channel, ?string $channelData = null): array
    {
        if (! self::isSocketId($socketId)) {
            throw new InvalidArgumentException('Invalid socket id.');
        }
        $subject = $channelData === null ? "{$socketId}:{$channel}" : "{$socketId}:{$channel}:{$channelData}";
        $signed = ['auth' => $key.':'.hash_hmac('sha256', $subject, $secret)];
        if ($channelData !== null) {
            $signed['channel_data'] = $channelData;
        }

        return $signed;
    }
}
