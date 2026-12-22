<?php

declare(strict_types=1);

namespace FancyCowork;

use InvalidArgumentException;

/**
 * The Pusher-protocol channel signature Reverb and Pusher both check:
 * `key:HMAC-SHA256(secret, "socket_id:channel[:channel_data]")`. Used by
 * `POST {prefix}/auth`, which works for signed-in and anonymous participants
 * alike because it asks the host's `identify`, never a Laravel guard. A malformed
 * socket id or channel throws rather than being signed: a colon separates the signed
 * parts, and a client may send `channel_data` for a private channel too, so a name with
 * a colon would let it choose what the signature covers.
 */
final class PusherSignature
{
    /** The protocol's characters, at most 164; a participant's own channel holds a whole ref and may be longer. */
    public static function isChannel(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(private-cowork\.participant\.[A-Za-z0-9_=@,.;-]+|[A-Za-z0-9_=@,.;-]{1,164})$/D', $value) === 1;
    }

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
        if (! self::isChannel($channel)) {
            throw new InvalidArgumentException('Invalid channel name.');
        }
        $subject = $channelData === null ? "{$socketId}:{$channel}" : "{$socketId}:{$channel}:{$channelData}";
        $signed = ['auth' => $key.':'.hash_hmac('sha256', $subject, $secret)];
        if ($channelData !== null) {
            $signed['channel_data'] = $channelData;
        }

        return $signed;
    }
}
