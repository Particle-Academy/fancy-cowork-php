# Changelog

Notable changes to `particle-academy/fancy-cowork`.

**Pre-1.0: breaking changes land in MINOR releases.** Read those entries before upgrading.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

---

## [Unreleased]

## [0.6.2] - 2026-12-24

### Security

- **Guzzle's minimum is now 7.19.1, or 8.8.1 on Guzzle 8.** Older Guzzle releases have published
  advisories; the most serious (high,
  [GHSA-jxpx-53gf-mvvw](https://github.com/guzzle/guzzle/security/advisories/GHSA-jxpx-53gf-mvvw))
  lets a request's `Proxy` header set the outgoing HTTP proxy on CLI application
  servers. This package only named 7.8.2 and 8.0 as its minimum, so an app could stay on an
  affected version. Upgrade: `composer update particle-academy/fancy-cowork -W`. Nothing else changes.

## [0.6.1] - 2026-12-23

### Fixed

- **A refused request no longer counts as being seen.** Someone `members` stops admitting is
  removed after `presence.idle_ms`, as in the Node package, even if their browser keeps
  asking; they were already refused everything, and now they also leave the list. Nothing to
  do, if your client sends heartbeats: an accepted heartbeat keeps a participant as before.

## [0.6.0] - 2026-12-22

**Run `php artisan migrate`:** this version adds the table `cowork_starters`. Without it,
starting a session answers `500 cowork.host.error`.

### Security

- **BREAKING: a second identity on a live participant's `ref` can no longer act as that
  person.** `leave`, `end`, `follow`, `activate`, `consent` and the session's channel now
  answer `409 cowork.denied.ref-in-use`, as `join`, intents and `heartbeat` already did.
  What to do: nothing, if `identify` gives each person the same `ref` and `actingFor` on
  every request. If yours sets `actingFor` on some routes only, set it on all of them.
- **A deny rule, mask or view-only glob always applies.** On a long value PHP's regular
  expressions could give up, and the rule was skipped. The same patterns match the same
  values. Nothing to do.
- **BREAKING: the size limits cover everything that is relayed or stored.**
  - What sits beside an `app` payload counts against `size.intentBytes` (413). What to do:
    put your data in `payload`, which has its own limit, `size.appBytes`.
  - `revision` is a whole number, 0 or more, or absent, on every kind of intent (else
    422). What to do: leave it out where you have none.
  - A `route` over 2048 characters is stored as `/`. What to do: nothing, unless your
    paths are that long.
- **BREAKING: a route rule covers every spelling of a path.** A visit whose path has a `.`
  or `..` part, escaped or not, is refused (`cowork.denied.origin`, 422), and a `route` like
  that is stored as `/`. `routes` globs treat an escaped character and the character itself,
  and `//` and `/`, as the same. What to do: send the path the browser shows
  (`location.pathname`); check any `routes` glob that relied on an escaped spelling being
  different.
- **BREAKING: a rule that names `app`, `cursor`, `activity` or `control` in `kinds` now
  applies.** It was ignored. A rule without `kinds` covers what it did: the kinds that act on
  a view. What to do: read your `limits` rules that name one of the four. An `allow` rule
  naming one now limits that kind to what your allow rules match.
- **BREAKING: a participant's own channel has a new name when its ref has other characters
  than letters, digits and `_@,.;-`.** `user:1` is now
  `private-cowork.participant.user=3A1`, so the signature for one person's channel can never
  serve for another's. What to do: subscribe to the `channel` that a start or request now answers with. An old client asking for the old
  name gets 403 with the new name in `channel`, and until it uses that it misses
  `cowork.activated`; everything on the session's own channel keeps working. Refs without
  other characters keep their name.
- **BREAKING: only channel names the Pusher protocol allows are signed**: ASCII letters,
  digits and `_ - = @ , . ;`, at most 164 characters (a participant's own channel may be
  longer). 0.5.0 signed any name, so this can reach **your own channels** too: for one with a
  colon, a space, `+`, `/`, `#` or a letter outside ASCII, `/broadcasting/auth` through the
  `fancy-pusher` driver now answers 403, and `PusherSignature::sign` throws. What to do:
  rename such a channel. Pusher itself refuses those names; Reverb takes them, but a colon
  makes its signature ambiguous.
- **BREAKING: a request body over 128 KB is refused** (413 `cowork.denied.size`) before the
  package decodes it or identifies the caller. What to do: if your config allows larger
  intents, raise `fancy-cowork.max_body_bytes`; `cowork:doctor` says when it is too low.
  Limit bodies at your web server as well, because Laravel decodes a JSON body before any
  package can look at its length.
- **BREAKING: a `subject` that is not text throws** instead of being ignored, which left the
  consent to the starter. What to do: return a ref, `(string) $user->id` for an integer id.
  Absent or `null` still means the starter.
- **BREAKING: a limit that is not a number throws** instead of being no limit at all. This
  covers every number in `rate` and `size`, `maxParticipants` and `control.idleMs`: each must
  be finite and 0 or more. `limits`, `rate` and `size` must hold the names they know, `mask`
  and `viewOnly` lists of text, and `allow` and `deny` lists of rules with known `kinds`. An
  absent or `null` value is the default, and `env()`'s numeric strings are cast. The same
  goes for `max_body_bytes`, `presence.idle_ms`, `presence.empty_ms` and `guest.ttl` in
  `config/fancy-cowork.php`. What to do: run `cowork:doctor`, which names what is wrong. For
  a limit you want out of the way, write a large number.
- **BREAKING: a malformed socket id is never signed.** `PusherSignature::sign` throws
  `InvalidArgumentException`, and `/broadcasting/auth` through the `fancy-pusher` driver
  answers 403. `POST {prefix}/auth` already answered 422. What to do: nothing for
  browsers; if you call `sign` yourself, pass the socket id the client was given.
- **BREAKING: an unknown `control.mode` throws** instead of meaning free control; the
  routes answer `500 cowork.host.error` and nothing is saved. So does a `control` that is
  not an array. What to do: check the spelling in your `Cowork::config`: `free`, `ranked`
  or `baton`, in lower case. No `mode` is still `baton`.
- **BREAKING: an unknown `consent`, `routing` or `control.scope` throws too.** A misspelt
  `consent` of `accept` admitted people without the subject's consent, and a misspelt
  `scope` of `session` meant `view`. An absent or `null` value takes the default:
  `notify`, `server`, `view`. What to do: check the spelling in your `Cowork::config`:
  `consent` is `none`, `notify` or `accept`; `routing` is `server` or `direct`; `scope` is
  `view` or `session`.

### Fixed

- **Several requests for one session at the same time no longer answer 500 ("database is
  locked") on SQLite.** They take turns, up to the connection's `busy_timeout`. Nothing to do.
- **BREAKING: the start limit holds when starts arrive together.** The sessions were
  counted before the new one was written, so simultaneous requests all passed. They now
  take turns on a row of `cowork_starters` (one per starter, holding a hash of the ref).
  What to do: run `php artisan migrate`, or publish and run the new migration if you
  publish them.
- **`{}` is relayed as `{}`**, not `[]`, and an object with the keys `0`, `1`, ... stays an
  object, anywhere in an intent. Middleware, policies and audit events get arrays as
  before. What to do: nothing, unless a receiver of yours expects `[]` where `{}` was
  sent. An intent with a key that starts with a NUL character, which PHP cannot keep in
  an object, is now refused with 422.
- A participant is admitted to its own channel however many bytes its ref takes. The limit
  is 256 characters, as for every ref.
- **A `500 cowork.host.error` is reported** to your application's exception handler. Before,
  nothing said why. Nothing to do.
- **`leave` and `heartbeat` work without a valid config**: a typo no longer keeps people in a
  session or expires everyone.
- **`cowork:doctor` fails** when a table is missing or the config is not valid for a sample
  session, or a number in `config/fancy-cowork.php` is none. A config that needs a real
  session is reported as not checked.

### Added

- `CoworkManager::intent()` takes an optional fourth argument, a function that gives the
  intent as it is to be relayed, and `PipelineContext` has it as `received()`.
  `PusherSignature::isSocketId()` and `isChannel()`.
- `CoworkManager::participantChannel()`, and `channel` in the answer to `POST sessions`.
- `cowork:prune` also deletes the `cowork_starters` rows of people whose last start was
  more than an hour ago.

### Changed

- **Docs:** a ref with a dot in it must use `POST {prefix}/auth`; Laravel's
  `/broadcasting/auth` never matched one. What to do: point Echo's authorizer there if your
  refs can have a dot, such as an email address.
- **Docs:** the README and `AGENTS.md` say this package is on the Fancy MCP catalog server, which it is. No code changed; nothing to do.

## [0.5.0] - 2026-11-24

### Added

- **`fancy-cowork.publish`: how hard the `fancy-pusher` driver tries.** `retries`
  (default `2`), `retry_budget_ms` (default `3000`, the most it waits in total) and
  `backoff_ms` (default `250`, the first wait when the service names none, doubled per
  retry). The defaults keep the old bounds. Nothing to do; raise them only if your
  socket service rate-limits for longer, and remember the wait holds a PHP worker after
  the response.
- **`FancyCowork\Broadcasting\BroadcastFailed`**, dispatched for a broadcast that could
  not be delivered: `channel`, `event`, `session`, `reason`, never the payload. Listen for
  it to count, alert or re-queue. It is not one of the eight audit events.

### Fixed

- **An undelivered broadcast was dropped with no trace.** Broadcasts go out after the
  response (0.4.2), and the manager caught every failure there and said nothing, so a
  cursor or session change the socket service refused simply vanished while the caller
  had its `202`. When lab test 87 lost one cursor move in 20, nothing on the server
  could say whether the publish had failed. Now a failure is logged as a warning
  and dispatched as `BroadcastFailed`. Nothing to do; add a listener if you want more
  than the log line.
- **Only a `429` was retried.** A `500`, `502`, `503`, `504` or a failed connection
  (the service restarting, a dropped keep-alive) lost the event on the first attempt.
  They are now retried within the same budget. When the service names no
  `Retry-After`, the first wait is 250 ms (was 1 s), doubled per retry. Nothing to do.
- **A publish that may already have arrived is never sent again.** Only a connection
  that failed before the request went out (refused, unresolved, a connect timeout) is
  retried. A read timeout, or a transfer that broke after the request was written,
  is reported as `may have been delivered` and not resent: the Pusher protocol has no
  idempotency key, so a resend delivers the event twice. (Laravel wraps every Guzzle
  transfer failure in one `ConnectionException`, so the first cut of this release
  retried them all. Against a service slower than the timeout it delivered one event
  three times and held the worker for three timeouts plus the back-off, then
  reported it undelivered.) Nothing to do.

### Changed

- **Docs:** `AGENTS.md` is now the guide to using this package (install, how to find it on the Fancy MCP catalog server once it is listed, API essentials, traps). The contributor notes it held moved to `CONTRIBUTING.md`, and `CLAUDE.md` is now a symlink to it. The README points to the MCP server and to `AGENTS.md`. No code changed; nothing to do.
- CI: re-pin org third-party allowlist to 2614224

## [0.4.2] - 2026-11-16

### Changed

- **Broadcasts go out after the response.** A consumer's `/follow` and `/join` POSTs hung
  for over 10 and 20 seconds: their broadcaster is synchronous and their socket server
  was answering 429, so each request waited on its broadcast while holding one of four
  PHP workers, and the browser's co-work queue waited on the follow. The row lock was
  never held across a broadcast (it runs after the transaction commits), but the
  broadcast still ran inside the request. Now `fancy-cowork.broadcast_after_response`
  (default true) queues them and sends them on the kernel's terminate.
  **Nothing to do for HTTP traffic.** A long-running process that is not a request (a
  queue worker calling the manager) calls `Cowork::flushBroadcasts()`, or sets the
  option to false.
- **A change that changes nothing broadcasts nothing.** A join by someone already joined
  (the same person in a second tab) was already allowed without a state change; it no
  longer broadcasts `cowork.session` either.

### Fixed

- **README: Laravel's `/broadcasting/auth` is not equivalent to `POST {prefix}/auth`** for
  the presence channel. Laravel keys a presence member by the authenticated account, so
  two people on one account ("View As") merged into one member and presence described
  the wrong person. The README now says to authorize co-work channels with
  `POST {prefix}/auth`, which keys each member by its co-work ref. Documentation only;
  no code changed. **If your Echo authorizes `cowork.*` channels through
  `/broadcasting/auth` and people can share an account, point it at `/cowork/auth`.**

## [0.4.1] - 2026-11-15

### Added

- **The re-sync publishes ranked control.** Under `control.mode: 'ranked'`,
  `GET /cowork/sessions/{id}` now carries each participant's effective `rank` (0 for a ref
  the config does not rank) and `control.scope` (`view` or `session`) and
  `control.idleMs`. The server is the authority, so a browser no longer needs to know
  other people's roles to hold its person; agent-integrations 0.65.0 uses them, falling
  back to the page's own rank function only where the server sent nothing.
  `Pipeline::rankedSummary($state, $config)` returns the same thing. Nothing changes for
  any other mode. Shared fixtures re-pinned (`d036861f`, two `expectRanked` cases).
  **Nothing to do**: the fields are additive and an older client ignores them.

## [0.4.0] - 2026-11-15

### Added

- **Live presence and abandoned sessions.** `POST {prefix}/sessions/{id}/heartbeat`
  (a live participant; 204), and every request a participant makes, refresh its
  `lastSeen`. A participant not seen for `presence.idle_ms` (default 120000) is removed
  (`PeerLeft`, `reason: expired`); when the starter is gone the session ends
  (`SessionEnded`, `reason: starter-left`) unless `presence.end_when_starter_leaves` is
  false; a session empty for `presence.empty_ms` (default 600000) ends (`reason: empty`).
  The sweep runs on every read and write of a session, so nothing needs scheduling, and
  `cowork:prune` is the backstop for sessions nobody touches. `GET sessions/{id}` gives
  each participant `lastSeen` and `online`. **Run the new migration**
  (`2026_11_15_000000_add_last_seen_to_cowork_participants`, one nullable column).
  Before this, a closed browser left its participant, and the session, live forever.

- **`session.endReason` on the re-sync** (`GET sessions/{id}`): `ended` (an explicit end),
  `starter-left` or `empty`, and `null` while live, so a client can tell why a session
  ended without reading the audit events. Stored in a new nullable `end_reason` column
  (migration `2026_11_15_000100_add_end_reason_to_cowork_sessions`; run it). A session
  that ended before the column existed reads as `ended`.
- **The publisher retries a 429** from the socket server's events API after its
  `Retry-After` (seconds or an HTTP date), at most 2 retries and never more than 3 s of
  waiting in total, then `BroadcastException` as before. Genie's WebSockets service
  rate-limits event publishing. Other refusals are not retried.

### Changed

- **One ref, one identity.** A `join`, intent or heartbeat that presents a live
  participant's `ref` with a DIFFERENT `actingFor` is refused `409
  cowork.denied.ref-in-use`. Before this the two were silently merged into one
  participant: one person shown, the other browser's edits skipped as the receiver's own,
  and nobody ranked above anybody. **Nothing to do unless your `identify` returned the same
  `ref` for two different people**, typically an admin viewing as a user returning the
  user's ref: return the ADMIN's ref there, with the user's as `actingFor` (README, "ref is
  the person at the keyboard"). The same person in a second tab (the same `actingFor`) is
  still allowed.
- **The publish body is ASCII-only JSON** (non-ASCII escaped as `\uXXXX`), with
  `body_md5` over exactly those bytes. Some Pusher-protocol servers, Genie's WebSockets
  service among them, read the body as Latin-1, so raw UTF-8 arrived garbled. Nothing to
  do: receivers decode the same text.

## [0.3.0] - 2026-11-15

### Added

- **Ranked control can span the session**: `control: { mode: 'ranked', scope: 'session' }`.
  A higher rank's committed intent on ANY view then blocks every lower rank's view
  intents on every view, until `idleMs` after the latest such intent (`blockedUntil`).
  It is the mode for mirrored co-work (mutual follow plus shared fields), where each
  person writes only their own view, so per-view ranking would never block anyone.
  Presence intents stay exempt. **Nothing to do:** the default scope is `view`, exactly
  the previous behaviour. Shared fixtures re-pinned at `bcf40fb6...7106`.

## [0.2.0] - 2026-11-14

**The first version on Packagist.** `v0.1.0` was tagged but never submitted to Packagist,
and it never will be: it reached browsers only through Laravel's own pusher/reverb
broadcaster, which needs `pusher/pusher-php-server`, and the owner refused that and
`laravel/reverb` (q_63a8ab0c). Its lab certificate was signed against a Reverb host. 0.2.0
publishes with its own client instead, and its lab benchmark runs on Genie's WebSockets service.
**Nothing to do** unless you installed `v0.1.0` from git: then switch your broadcasting
connection to the driver below.

### Added

- **`fancy-pusher` broadcast driver**: publishes to any Pusher-protocol server (Genie's
  WebSockets service, Sockudo, Reverb, Pusher) with an HMAC-signed `POST
  /apps/{app_id}/events` over Laravel's HTTP client, and signs `/broadcasting/auth`.
  Our own code, pinned to the Pusher protocol's documented HTTP API and private-channel
  signature examples. It refuses a payload over the protocol's 10 KB limit before
  sending, sends at most 100 channels per request, excludes the sender's socket, and
  raises `BroadcastException` (never carrying the secret) on a non-2xx answer. Point a
  Pusher- or Reverb-shaped connection at it (`'driver' => 'fancy-pusher'`, with `key`,
  `secret`, `app_id` and `options.host` / `port` / `scheme`). A host already running
  Reverb keeps working: it is the same protocol.
- **The driver reuses its connection.** One Guzzle handler for the client's lifetime
  (set through Laravel's `PendingRequest::setHandler`, so `Http::fake` still
  intercepts), so a publish after the first in a process skips the TLS handshake.
  Against Genie's WebSockets service: p50 1402 to 1463 ms per publish with a fresh
  handler, 2.0 to 2.5 ms reused (p95 2.8 to 3.4 ms). The first publish in a process
  still pays the handshake; plain PHP-FPM starts every request fresh.
- **Presence intents for server-routed presence.** `cursor` (`route` plus `anchor`,
  `fx`, `fy` in [0, 1], or `x`, `y` >= 0) and `activity` (`handle`, `active`), posted
  to the intent endpoint and broadcast with the sender stamped from `identify`. For
  socket servers that do not stamp a client event's sender: **Sockudo, and so Genie's
  WebSockets service, needs them**. `authorize` asks `intent:cursor` /
  `intent:activity`; no view, revision, limits, masking or control; no state. A cursor
  spends only `rate.cursorsPerSecond` (new, default 10); an activity spends the
  ordinary intent budget. The shared fixtures gain three cases, re-pinned at
  `e2bcca74...d6b5`.

### Changed

- `cowork:doctor` names `fancy-pusher` when the broadcast driver cannot reach a browser,
  and no longer suggests Reverb. `composer.json` no longer suggests `laravel/reverb`.

### Dependencies

- **Still no third-party code**, and now explicitly **no `laravel/reverb` and no
  `pusher/pusher-php-server`**. `guzzlehttp/guzzle` (`^7.8.2 || ^8.0`) is now declared
  directly, because the driver names its handler: it is the same constraint
  `illuminate/http` already requires, so nothing new is installed.

## [0.1.0] - 2026-11-14

Council change **CC-fancy-0037** (owner approved 2026-11-13): generic co-working
sessions. The first release. Generic co-working, not any one consumer's spec; no chat; no
assumptions about the host's models.

### Added

- **Host contracts, default deny.** `Cowork::identify`, `members`, `authorize`, `config`,
  `middleware`, `predicates`. Every one starts unbound, and an unbound contract refuses
  with a named reason (`cowork.unconfigured.identity`, `.config`, `.members`,
  `.authorize`). **Installing this changes nothing until you bind them**; `php artisan
  cowork:doctor` lists what is unbound and exits non-zero until everything is.
  Only a literal `true` or `['allow' => true]` from a resolver allows.
- **The intent pipeline**, contract v1: validation, the session gate, and ten default
  middleware in a pinned order (`membership`, `authorize`, `payloadSize`, `sameOrigin`,
  `masking`, `limits`, `revision`, `control`, `rateLimit`, `audit`), each removable; host
  middleware anywhere, as a closure or an `IntentMiddleware` class. Control modes `free`,
  `ranked` and `baton`; consent `none`, `notify` and `accept`; routing `server` or
  `direct`, all chosen by the host per session.
- **Sessions and views.** `cowork_sessions` and `cowork_participants`, opaque refs only and
  no foreign key to any host table. Per-participant views with follow and drive; a
  requested session goes live on an authorised activate.
- **Routes** under `cowork/`: start or request, re-sync, activate, join, consent, leave,
  end, follow, intents, and channel auth. Relayed intents are broadcast on
  `presence-cowork.session.{id}` to everyone but the sender's socket.
- **Channel auth** for `presence-cowork.session.{id}` and
  `private-cowork.participant.{ref}`, through `POST cowork/auth` (signed, works for
  anonymous participants) and registered with Laravel's `/broadcasting/auth`.
- **Audit events**: `SessionRequested`, `SessionActivated`, `PeerJoined`, `PeerLeft`,
  `ConsentGiven`, `ControlChanged`, `IntentRelayed`, `SessionEnded`, each carrying `ref` and
  `actingFor`, never an intent's value. An **optional** `cowork_audit` table behind
  `fancy-cowork.audit.table` (off by default).
- **Optional signed guest tokens** (`GuestTokens`): an `identify` resolver for anonymous
  visitors, which a host may bind or ignore.
- **Parity fixtures**: `conformance/cowork-v1.json`, byte-identical with
  `@particle-academy/fancy-cowork` and agent-integrations, pinned by SHA-256 and run in
  full by the suite. `tests/sabotage.php` breaks 42 clauses one at a time and the suite
  catches every one.

### Dependencies

- **No third-party code.** Runtime requires only `illuminate/*` 13 components.
  `laravel/framework` is a **test** dependency under the framework carve-out (it is the
  framework this package integrates with); `pestphp/pest` ^5 runs the suite. Reverb is
  suggested, not required: any Pusher-protocol server works.

### Changed

- **`__proto__`, `constructor` and `prototype` are never a ref**, matching the JS legs,
  which fixed a prototype-polluting assignment (fancy-cowork-js code scanning alert 1).
  PHP arrays have no prototype, so this leg was never exploitable; it refuses the same
  names (`cowork.invalid.intent` in `view` / `to` / `target`, `cowork.unidentified` for
  the sender) so the three legs agree on the re-pinned fixtures.

