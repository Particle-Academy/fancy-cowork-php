# Contributing to particle-academy/fancy-cowork

Notes for anyone, human or agent, working ON this package's code. How to USE the
package is in [AGENTS.md](./AGENTS.md); what it is, is in [README.md](./README.md).
`CLAUDE.md` is a symlink to this file, so Claude Code reads these notes when it
works in this repo.

`particle-academy/fancy-cowork` (namespace `FancyCowork\`) is the PHP 8.4 / Laravel 13
leg of fancy-cowork (CC-fancy-0037): generic co-working sessions. The Node twin is
`@particle-academy/fancy-cowork` (repo `fancy-cowork-js`); the browser side is in
`@particle-academy/agent-integrations`. Only `illuminate/*` at runtime.

## Where things are

- `src/Engine/`: the pure pipeline, a line-for-line twin of fancy-cowork-js's
  `src/engine.ts`. `Engine::evaluateIntent` / `Join` / `Activate` / `Consent` / `End` /
  `Leave` / `Follow` return a `Result` (decision, state, events). `Pipeline` holds the ten
  defaults (`DEFAULT_MIDDLEWARE` order) and `resolve` / `run`; `Wire` validation, sizes and
  same-origin; `Config::resolve` the defaults; `SessionState` the array shape; `Reasons`
  every named refusal; `Glob` the `*` matcher.
- `src/CoworkManager.php` (singleton, facade `Cowork`): the host contracts (`identify`,
  `members`, `authorize`, `config`, `middleware`, `predicates`, `clock`) and the handlers
  (`create`, `sync`, `activate`, `join`, `consent`, `leave`, `end`, `follow`, `intent`,
  `authorizeChannel`, `channelMember`), mirroring fancy-cowork-js's `src/server.ts`.
- `src/Store/SessionStore.php`: state <-> `cowork_sessions` + `cowork_participants`, query
  builder only, row lock per session. `lockedStarter` locks a starter's `cowork_starters`
  row while starts are counted and the session is written. Both locks begin with an UPDATE
  because SQLite ignores `for update`, and a transaction that read first fails at once when
  another has written.
- `src/Http/CoworkController.php` + `routes/cowork.php`: thin HTTP face. `received` keeps
  the JSON objects an array would turn into a list (`{}`), so what is relayed, and measured
  (`PipelineContext::received()`), is what came in. Hosts still get arrays. It is a second
  decoding, so it runs only once a member may send the intent. A body over
  `max_body_bytes` is refused by its length, before the package decodes it (Laravel may have
  decoded it once already).
- `src/Events/*` + `src/Contracts/CoworkEvent.php`: the eight audit events.
  `src/Audit/AuditRecorder.php`: the optional `cowork_audit` writer.
- `src/GuestTokens.php`: optional signed guest-token `identify` resolver.
- `src/PusherSignature.php`: Pusher-protocol channel signature. Never sign a name with a
  colon: a client may send `channel_data` for a private channel.
- `src/Broadcasting/`: the `fancy-pusher` broadcast driver. `PusherProtocol` (HTTP API
  request signature), `PusherHttpClient` (`POST /apps/{id}/events` over Laravel's HTTP
  client: 10 KB limit, 100-channel chunks, sender socket excluded), `PusherBroadcaster`
  (Laravel's Pusher conventions). Registered in `CoworkServiceProvider` before the channel
  callbacks resolve. The client retries 429 / 5xx / failed connections within
  `fancy-cowork.publish`; it still THROWS when it gives up (Laravel's queued
  `BroadcastEvent` relies on that). `CoworkManager::publish` is the one place that
  catches it, and it must report (`reportUndelivered`: a log warning plus
  `BroadcastFailed`), never swallow: it runs after the response, so nothing else would. The client keeps ONE Guzzle handler for its lifetime (keep-alive;
  `PendingRequest::setHandler`, so `Http::fake` still intercepts).
  **laravel/reverb and pusher/pusher-php-server are refused** (owner,
  q_63a8ab0c); never add them, any Pusher-protocol server works through this driver.
- Presence intents `cursor` / `activity` (`Wire::PRESENCE_KINDS`): server-routed
  presence for socket servers that do not stamp senders (Sockudo). Validated in
  `Wire::validIntent`; a cursor spends only `rate.cursorsPerSecond` (`Pipeline::rateLimit`,
  committed in `Engine::evaluateIntent`), never the intent budget.
- Ranked `scope` (`Pipeline::control`): `view` (default) blocks only intents into the view a
  higher rank acted on; `session`, the mode for mirrored co-work, blocks a lower rank on
  every view after a higher rank's commit on any view. None given is `view`; anything else throws (`Config`).
- `src/Console/DoctorCommand.php`: `cowork:doctor`. `src/Console/PruneCommand.php`:
  `cowork:prune`, the presence sweep over every open session.
- One ref, one identity: `SessionState::sameIdentity`; `Reasons::REF_IN_USE`
  (`cowork.denied.ref-in-use` 409) in `Engine::identityGate`, asked by `join` and
  `activate` (after the ability), `consent` (after the subject), `end`, `leave` and `follow`
  (after membership, before the policy), and in `Pipeline::membership`,
  `CoworkManager::heartbeat` and `channelDecision`. `ref` is
  the person at the keyboard, `actingFor` the account; a second identity on a live ref is
  refused, never merged.
- `src/Presence.php`: live presence and expiry, pure. `touch` (the caller is alive),
  `expire` (idle participants removed as `PeerLeft` reason `expired`), `endIfAbandoned`
  (`SessionEnded` reason `starter-left` or `empty`). `CoworkManager::onSession` runs it
  inside the row lock on every operation and commits the sweep even when the operation is
  refused; `sync` and `prune` run it too. `lastSeen` is `cowork_participants.last_seen_ms`
  (an additive migration; null counts from `joined_at`).
- `conformance/cowork-v1.json`: the shared fixtures, byte-identical with fancy-cowork-js
  and agent-integrations, pinned by SHA-256 in `tests/Support/Fixtures.php`.
- `conformance/cowork-limits-v1.json`: urls, route rules, which kinds a rule covers,
  channel names, and what a config becomes or why it is refused. Byte-identical in the PHP, Node, browser and Python packages.
- `tests/sabotage.php`: breaks one clause at a time; every mutation must be caught.

## Invariants a change must keep

- **Every unbound contract denies**, with its named reason. The `authorize` middleware can
  be removed but never configured to allow.
- **No host model.** Participants are opaque refs. Nothing reads a user, org or role;
  `tests/Unit/NoHostModelTest.php` fails on any reference to one.
- **Only `true` or `['allow' => true]` allows** from a resolver or middleware.
- **Committed state changes only on a whole-pipeline allow**; events and broadcasts happen
  only after the session row's transaction commits.
- **The server stamps the sender** from `identify`; no body field sets `from`.
- **A limit or a deny rule never rests on a regular expression a peer's text can exhaust**:
  PCRE answers "no match" when it gives up. `Glob` matches by hand.
- **No event or audit row carries an intent's value or an app payload.**
- **The fixtures decide.** A behaviour change is a fixture change made in all three repos
  at once, the SHA-256 re-pinned in each. The contract is section 11 of
  `.ai/plans/human-cobrowse-and-chat.md` in the envelope.
- **Known divergences from the JS leg:** string lengths are counted in code points here
  and in UTF-16 units there (they differ only above U+FFFF); the PHP leg signs channel auth itself (`POST
  {prefix}/auth`), where the JS leg returns the member payload for the host to sign; a url
  with U+0085 or U+180E is refused here and allowed there, because PHP's `\s` covers them; a
  refused request counts as being seen here and not there (there, someone `members` no longer
  admits expires while their browser keeps asking); numeric strings are cast here, for
  `env()`, and refused there.

## Commands

```bash
composer install
vendor/bin/pest
php tests/sabotage.php
php tests/lint.php
composer validate --strict
```
