<?php

declare(strict_types=1);

namespace FancyCowork\Http;

use Closure;
use FancyCowork\CoworkManager;
use FancyCowork\CoworkResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;

/**
 * The HTTP face of {@see CoworkManager}. Thin on purpose: every decision is the
 * manager's, so the routes and a host driving the manager directly behave the
 * same. Bodies are JSON; every response is `Cache-Control: no-store`.
 */
final class CoworkController
{
    public function __construct(private readonly CoworkManager $cowork) {}

    public function create(Request $request): JsonResponse
    {
        return $this->withBody($request, fn (array $body): CoworkResponse => $this->cowork->create($request, $body));
    }

    public function show(Request $request, string $session): JsonResponse
    {
        return $this->cowork->sync($request, $session)->toResponse();
    }

    public function activate(Request $request, string $session): JsonResponse
    {
        return $this->withBody($request, fn (array $body): CoworkResponse => $this->cowork->activate($request, $session, $body));
    }

    public function join(Request $request, string $session): JsonResponse
    {
        return $this->withBody($request, fn (array $body): CoworkResponse => $this->cowork->join($request, $session, $body));
    }

    public function consent(Request $request, string $session): JsonResponse
    {
        return $this->cowork->consent($request, $session)->toResponse();
    }

    public function leave(Request $request, string $session): JsonResponse
    {
        return $this->cowork->leave($request, $session)->toResponse();
    }

    public function heartbeat(Request $request, string $session): JsonResponse
    {
        return $this->cowork->heartbeat($request, $session)->toResponse();
    }

    public function end(Request $request, string $session): JsonResponse
    {
        return $this->cowork->end($request, $session)->toResponse();
    }

    public function follow(Request $request, string $session): JsonResponse
    {
        return $this->withBody($request, fn (array $body): CoworkResponse => $this->cowork->follow($request, $session, $body));
    }

    public function intent(Request $request, string $session): JsonResponse
    {
        return $this->withBody($request, fn (array $body): CoworkResponse => $this->cowork->intent($request, $session, $body, fn (): array|false|null => self::received($request)));
    }

    public function auth(Request $request): JsonResponse
    {
        return $this->withBody($request, fn (array $body): CoworkResponse => $this->cowork->authorizeChannel($request, $body['socket_id'] ?? null, $body['channel_name'] ?? null));
    }

    /**
     * Read the body, unless it is over `fancy-cowork.max_body_bytes`: decoding takes many
     * times its length in memory, and nobody has been identified yet. Laravel may have decoded
     * it once already, before any route runs; only the web server can prevent that.
     *
     * @param  Closure(array<string, mixed>): CoworkResponse  $handle
     */
    private function withBody(Request $request, Closure $handle): JsonResponse
    {
        $refusal = $this->cowork->refuseBody(strlen((string) $request->getContent()));

        return ($refusal ?? $handle(self::body($request)))->toResponse();
    }

    /**
     * The intent as it must be relayed. PHP reads `{}` and `{"0":"x"}` as lists, and would
     * send them on as `[]` and `["x"]`; here those stay objects. Null for a form post,
     * false for a body PHP cannot hold without changing it.
     *
     * @return array<string, mixed>|null|false
     */
    private static function received(Request $request): array|null|false
    {
        $raw = (string) $request->getContent();
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, false, 64);
        if (json_last_error() === JSON_ERROR_INVALID_PROPERTY_NAME) {
            return false;
        }
        $intent = $decoded instanceof stdClass ? self::keepObjects($decoded->intent ?? null) : null;

        return is_array($intent) ? $intent : null;
    }

    /** Arrays throughout, but for the objects an array would turn into a list. */
    private static function keepObjects(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::keepObjects(...), $value);
        }
        if (! $value instanceof stdClass) {
            return $value;
        }
        $fields = array_map(self::keepObjects(...), (array) $value);

        return array_is_list($fields) ? (object) $fields : $fields;
    }

    /**
     * The decoded JSON body, keys in the order received (the size limit is
     * measured on the intent as received). Form posts fall back to the input bag.
     *
     * @return array<string, mixed>
     */
    private static function body(Request $request): array
    {
        $raw = (string) $request->getContent();
        if ($raw !== '') {
            $decoded = json_decode($raw, true, 64);

            return is_array($decoded) ? $decoded : [];
        }

        return $request->request->all();
    }
}
