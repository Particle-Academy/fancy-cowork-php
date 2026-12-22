<?php

declare(strict_types=1);

namespace FancyCowork\Store;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use RuntimeException;

/**
 * Engine session state <-> `cowork_sessions` + `cowork_participants`, through
 * the query builder. No Eloquent model and no foreign key to any host table:
 * every ref is a string the host chose.
 *
 * A participant who leaves keeps their row with `left_at` set; joining again
 * writes a new row, so the table is also a record of who was in the session.
 */
final class SessionStore
{
    public function __construct(
        private readonly ConnectionResolverInterface $resolver,
        private readonly ?string $connection = null,
    ) {}

    private function db(): ConnectionInterface
    {
        return $this->resolver->connection($this->connection);
    }

    /**
     * Run `$work` with the session row locked, so two intents for one session
     * never read the same state and both commit. It begins with an UPDATE that changes
     * nothing: SQLite ignores `for update`, and a transaction that read first cannot write
     * once another has written, so it fails at once instead of waiting its turn.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function locked(string $id, Closure $work): mixed
    {
        return $this->db()->transaction(function () use ($id, $work): mixed {
            $row = $this->db()->table('cowork_sessions')->where('id', $id);
            (clone $row)->update(['id' => $id]);
            $row->lockForUpdate()->value('id');

            return $work();
        });
    }

    /**
     * Run `$work` with one starter's row locked, so two starts by the same ref never
     * count the same sessions and both go in. The row is made first, outside the
     * transaction, and locked by an UPDATE: SQLite ignores `for update`, and an insert
     * inside would let two starters' transactions deadlock on MySQL. A row pruned in
     * between is made again.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function lockedStarter(string $ref, int $now, Closure $work): mixed
    {
        $id = hash('sha256', $ref);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->db()->table('cowork_starters')->insertOrIgnore(['id' => $id, 'last_start_ms' => $now]);
            $done = $this->db()->transaction(function () use ($id, $now, $work): ?array {
                $row = $this->db()->table('cowork_starters')->where('id', $id);
                (clone $row)->update(['last_start_ms' => $now]);

                return $row->lockForUpdate()->exists() ? [$work()] : null;
            });
            if ($done !== null) {
                return $done[0];
            }
        }
        throw new RuntimeException('fancy-cowork: could not lock the row of a starter.');
    }

    /** Forget the starters whose last start was before `$before` (ms). */
    public function pruneStarters(int $before): int
    {
        return $this->db()->table('cowork_starters')->where('last_start_ms', '<', $before)->delete();
    }

    /** @return list<string> the tables this package needs and the database does not have */
    public function missingTables(): array
    {
        $schema = $this->db()->getSchemaBuilder();

        return array_values(array_filter(['cowork_sessions', 'cowork_participants', 'cowork_starters'], static fn (string $table): bool => ! $schema->hasTable($table)));
    }

    /** @return array<string, mixed>|null */
    public function read(string $id): ?array
    {
        $row = $this->db()->table('cowork_sessions')->where('id', $id)->first();
        if ($row === null) {
            return null;
        }
        $participants = [];
        $rows = $this->db()->table('cowork_participants')->where('session_id', $id)->whereNull('left_at')->orderBy('id')->get();
        foreach ($rows as $p) {
            $participant = ['ref' => (string) $p->ref];
            if ($p->label !== null) {
                $participant['label'] = (string) $p->label;
            }
            if ($p->attributes !== null) {
                $participant['attributes'] = json_decode((string) $p->attributes, true);
            }
            if ($p->acting_for !== null) {
                $participant['actingFor'] = (string) $p->acting_for;
            }
            $participant['route'] = (string) $p->view_route;
            $participant['revision'] = (int) $p->view_revision;
            $participant['follows'] = $p->follows === null ? null : (string) $p->follows;
            $participant['joinedAt'] = (int) $p->joined_at;
            $participant['lastSeen'] = $p->last_seen_ms === null ? (int) $p->joined_at : (int) $p->last_seen_ms;
            $participants[(string) $p->ref] = $participant;
        }

        return [
            'id' => (string) $row->id,
            'state' => (string) $row->state,
            'starter' => (string) $row->starter,
            'consented' => (bool) $row->consented,
            'revision' => (int) $row->revision,
            'createdAt' => (int) $row->created_ms,
            'endedAt' => $row->ended_ms === null ? null : (int) $row->ended_ms,
            // A session that ended before the column existed reads as an explicit end.
            'endReason' => isset($row->end_reason) ? (string) $row->end_reason : ((string) $row->state === 'ended' ? 'ended' : null),
            'participants' => $participants,
            'control' => self::decodeMap($row->control),
            'last' => self::decodeMap($row->last),
            'rate' => self::decodeMap($row->rate),
        ];
    }

    /**
     * Insert a new session, or bring an existing one in line with `$state`.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>|null  $config  a JSON-safe snapshot, kept for re-sync and audit; null keeps the stored one
     */
    public function write(array $state, ?array $config, int $now): void
    {
        $db = $this->db();
        $values = [
            'state' => $state['state'],
            'starter' => $state['starter'],
            'consented' => $state['consented'],
            'revision' => $state['revision'],
            ...($config === null ? [] : ['config' => json_encode($config, JSON_THROW_ON_ERROR)]),
            'control' => self::encodeMap($state['control']),
            'last' => self::encodeMap($state['last']),
            'rate' => self::encodeMap($state['rate']),
            'created_ms' => $state['createdAt'],
            'ended_ms' => $state['endedAt'],
            'end_reason' => $state['endReason'] ?? null,
            'updated_at' => gmdate('Y-m-d H:i:s', intdiv($now, 1000)),
        ];
        if ($db->table('cowork_sessions')->where('id', $state['id'])->exists()) {
            $db->table('cowork_sessions')->where('id', $state['id'])->update($values);
        } else {
            $db->table('cowork_sessions')->insert(['id' => $state['id'], ...$values, 'created_at' => $values['updated_at']]);
        }

        $active = $db->table('cowork_participants')->where('session_id', $state['id'])->whereNull('left_at')->get()->keyBy(fn (object $row): string => (string) $row->ref);
        foreach ($active as $ref => $row) {
            if (! isset($state['participants'][$ref])) {
                $db->table('cowork_participants')->where('id', $row->id)->update(['left_at' => $now]);
            }
        }
        foreach ($state['participants'] as $p) {
            $columns = [
                'acting_for' => $p['actingFor'] ?? null,
                'label' => $p['label'] ?? null,
                'attributes' => isset($p['attributes']) ? json_encode($p['attributes'], JSON_THROW_ON_ERROR) : null,
                'view_route' => $p['route'],
                'view_revision' => $p['revision'],
                'follows' => $p['follows'],
                'last_seen_ms' => $p['lastSeen'] ?? $p['joinedAt'],
            ];
            $existing = $active->get((string) $p['ref']);
            if ($existing !== null) {
                $db->table('cowork_participants')->where('id', $existing->id)->update($columns);
            } else {
                $db->table('cowork_participants')->insert([
                    'session_id' => $state['id'],
                    'ref' => (string) $p['ref'],
                    ...$columns,
                    'joined_at' => $p['joinedAt'],
                ]);
            }
        }
    }

    /** Sessions this ref started since `$since` (ms), for the starts-per-minute limit. */
    /**
     * Every session that has not ended, for `cowork:prune`.
     *
     * @return list<string>
     */
    public function openSessionIds(): array
    {
        return $this->db()->table('cowork_sessions')->where('state', '!=', 'ended')->orderBy('id')->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
    }

    /** When the session's last participant left; null when nobody has. */
    public function lastLeftAt(string $id): ?int
    {
        $at = $this->db()->table('cowork_participants')->where('session_id', $id)->max('left_at');

        return $at === null ? null : (int) $at;
    }

    public function countStarts(string $ref, int $since): int
    {
        return $this->db()->table('cowork_sessions')->where('starter', $ref)->where('created_ms', '>', $since)->count();
    }

    /** @param  array<array-key, mixed>  $map */
    private static function encodeMap(array $map): string
    {
        return $map === [] ? '{}' : json_encode($map, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private static function decodeMap(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
