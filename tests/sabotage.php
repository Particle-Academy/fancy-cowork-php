<?php

declare(strict_types=1);

/*
 * Break one clause at a time; the suite must notice every one. A suite written
 * alongside its implementation passes on its first run, and a check never seen
 * to fail cannot be told apart from one that cannot. Each file is restored in a
 * `finally`. Exits 1 if any mutation survives, 2 if a mutation's target text is
 * missing (the mutation list has drifted from the code).
 *
 *     php tests/sabotage.php
 */

$root = dirname(__DIR__);

/** @var list<array{0: string, 1: string, 2: string, 3: string}> [name, file, search, replace] */
$mutations = [
    ['identity prelude skipped', 'src/Engine/Engine.php', 'if (! $host->identity) {', 'if (false) {'],
    ['membership never refuses', 'src/Engine/Pipeline.php', "if (! isset(\$ctx->session['participants'][\$ref]) || ! self::askMembers(\$host, (string) \$ref)) {", 'if (false) {'],
    ['members truthy accepted', 'src/Engine/Pipeline.php', 'return ($host->members)($ref) === true;', 'return (bool) ($host->members)($ref);'],
    ['authorize truthy accepted', 'src/Engine/Pipeline.php', "if (\$answer === true || (is_array(\$answer) && (\$answer['allow'] ?? null) === true)) {", 'if ($answer) {'],
    ['view ability not asked', 'src/Engine/Pipeline.php', "\$abilities[] = 'view:'.\$ctx->view;", ';'],
    ['drive not asked', 'src/Engine/Pipeline.php', 'if ($ctx->view !== $ctx->from) {', 'if (false) {'],
    ['intent size off by one', 'src/Engine/Pipeline.php', "if (Wire::jsonBytes(\$relayed) > \$size['intentBytes']) {", "if (Wire::jsonBytes(\$relayed) > \$size['intentBytes'] + 1) {"],
    ['app size unchecked', 'src/Engine/Pipeline.php', "if (Wire::jsonBytes(\$relayed['payload']) > \$size['appBytes']) {", 'if (false) {'],
    ['same origin unchecked', 'src/Engine/Pipeline.php', "if (\$intent['kind'] === 'visit' && ! Wire::isSameOriginPath(\$intent['url'])) {", 'if (false) {'],
    ['backslash path allowed', 'src/Engine/Wire.php', "|| str_contains(\$url, '\\\\')", ''],
    ['mask unchecked', 'src/Engine/Pipeline.php', "if (\$intent['kind'] === 'field' && Glob::any(\$limits['mask'], \$intent['handle'])) {", 'if (false) {'],
    ['view-only unchecked', 'src/Engine/Pipeline.php', "in_array(\$intent['kind'], ['field', 'click', 'submit'], true) && Glob::any(\$limits['viewOnly'], \$intent['handle'])", 'false'],
    ['deny rules ignored', 'src/Engine/Pipeline.php', 'if (self::ruleMatches((array) $rule, $ctx, $intent, true) === true) {', 'if (false) {'],
    ['allow rules not required', 'src/Engine/Pipeline.php', 'return $applicable ? Reasons::refuse(Reasons::LIMIT, 403) : $next();', 'return $next();'],
    ['undefined when fails open', 'src/Engine/Pipeline.php', 'return $isDeny;', 'return ! $isDeny;'],
    ['revision unchecked', 'src/Engine/Pipeline.php', "if (\$view !== null && (\$ctx->envelope['revision'] ?? -1) < \$view['revision']) {", 'if (false) {'],
    ['baton holder unchecked', 'src/Engine/Pipeline.php', "if (\$mode === 'baton' && SessionState::holderOf(\$ctx->session, \$ctx->view)['holder'] !== \$ctx->from) {", 'if (false) {'],
    ['grant by a non-holder', 'src/Engine/Pipeline.php', "if (in_array(\$intent['op'], ['grant', 'release'], true) && \$ctx->from !== \$state['holder']) {", 'if (false) {'],
    ['revoke by a non-owner', 'src/Engine/Pipeline.php', "if (\$intent['op'] === 'revoke' && \$ctx->from !== \$ctx->view) {", 'if (false) {'],
    ['control intents outside baton', 'src/Engine/Pipeline.php', "if (\$mode !== 'baton') {", 'if (false) {'],
    ['ranked hand-back late', 'src/Engine/Pipeline.php', '$ctx->now - $at >= $idleMs', '$ctx->now - $at > $idleMs'],
    ['intent rate unchecked', 'src/Engine/Pipeline.php', "if (self::within(\$mine['all'], \$ctx->now, 1000) >= \$rate['intentsPerSecond']) {", 'if (false) {'],
    ['visit rate unchecked', 'src/Engine/Pipeline.php', "self::within(\$mine['visit'], \$ctx->now, 1000) >= \$rate['visitsPerSecond']", 'false'],
    ['app rate unchecked', 'src/Engine/Pipeline.php', "self::within(\$mine['app'], \$ctx->now, 60000) >= \$rate['appPerMinute']", 'false'],
    ['field without a value accepted', 'src/Engine/Wire.php', "&& array_key_exists('value', \$intent)", ''],
    ['consent never pending', 'src/Engine/Engine.php', "if (Config::consent(\$config) === 'accept' && ! \$state['consented'] && \$input['from'] !== self::subjectOf(\$state, \$config)) {", 'if (false) {'],
    ['no participant cap', 'src/Engine/Engine.php', "if (count(\$state['participants']) >= \$config['maxParticipants']) {", 'if (false) {'],
    ['anyone consents', 'src/Engine/Engine.php', "if (\$input['from'] !== self::subjectOf(\$state, \$host->config)) {", 'if (false) {'],
    ['end without the ability', 'src/Engine/Engine.php', "if (\$ability = self::abilityGate(\$host, \$input['from'], 'end')) {", 'if (false) {'],
    ['leaver keeps the baton', 'src/Engine/Engine.php', "\$next['control'][\$view] = ['holder' => \$view, 'requests' => \$requests];", "\$next['control'][\$view] = ['holder' => \$ref, 'requests' => \$requests];"],
    ['no start rate limit', 'src/CoworkManager.php', "\$this->store->countStarts(\$who->ref, \$at - 60_000) >= \$config['rate']['startsPerMinute']", 'false'],
    ['sender taken from the body', 'src/CoworkManager.php', "'session' => \$state['id'],\n                'from' => \$who->ref,", "'session' => \$state['id'],\n                'from' => \$body['from'] ?? \$who->ref,"],
    ['channel ignores members()', 'src/CoworkManager.php', 'if ($joined === null || ($this->members)(Session::fromState($state), $who) !== true) {', 'if ($joined === null) {'],
    ['any private participant channel', 'src/CoworkManager.php', 'if ($channel === $mine) {', 'if (str_starts_with($channel, self::PARTICIPANT_PREFIX)) {'],
    ['ended session channel admitted', 'src/CoworkManager.php', "if (\$state['state'] === 'ended') {\n            return CoworkResponse::refuse(410, Reasons::ENDED);", "if (false) {\n            return CoworkResponse::refuse(410, Reasons::ENDED);"],
    ['sender socket not excluded', 'src/CoworkManager.php', "'socket' => \$exceptSocket]", "'socket' => null]"],
    ['host error leaks as success', 'src/CoworkManager.php', "return \$work();\n        } catch (Throwable \$e) {\n            \$this->report(\$e);\n\n            return CoworkResponse::refuse(500, Reasons::HOST_ERROR);", "return \$work();\n        } catch (Throwable \$e) {\n            \$this->report(\$e);\n\n            return new CoworkResponse(200, []);"],
    ['guest signature unchecked', 'src/GuestTokens.php', 'if (! hash_equals($expected, $signature)) {', 'if (false) {'],
    ['guest token expiry late', 'src/GuestTokens.php', "(\$now ?? time()) >= \$claims['exp']", "(\$now ?? time()) > \$claims['exp']"],
    ['audit row loses actingFor', 'src/Audit/AuditRecorder.php', "'acting_for' => \$event->actingFor,", "'acting_for' => null,"],
    ['relayed event names the wrong sender', 'src/Engine/Pipeline.php', "\$event = ['type' => 'IntentRelayed', 'session' => \$ctx->session['id'], 'ref' => \$ctx->from];", "\$event = ['type' => 'IntentRelayed', 'session' => \$ctx->session['id'], 'ref' => (string) \$ctx->view];"],
    ['a host model appears', 'src/Session.php', 'final readonly class Session', '/* App\\Models\\User */ final readonly class Session'],
    ['pusher: parameters unsorted', 'src/Broadcasting/PusherProtocol.php', 'ksort($pairs, SORT_STRING);', ';'],
    ['pusher: method not uppercased', 'src/Broadcasting/PusherProtocol.php', 'hash_hmac(\'sha256\', strtoupper($method)."\n{$path}\n{$query}", $secret)', 'hash_hmac(\'sha256\', $method."\n{$path}\n{$query}", $secret)'],
    ['pusher: signs over its own signature', 'src/Broadcasting/PusherProtocol.php', "if (\$name === 'auth_signature') {\n                continue;\n            }", "if (false) {\n                continue;\n            }"],
    ['pusher: body md5 of the wrong bytes', 'src/Broadcasting/PusherProtocol.php', "'body_md5' => md5(\$body),", "'body_md5' => md5(trim(\$body, '{}')),"],
    ['pusher: no size limit', 'src/Broadcasting/PusherHttpClient.php', 'if (strlen($data) > self::MAX_DATA_BYTES) {', 'if (false) {'],
    ['pusher: socket id unchecked', 'src/Broadcasting/PusherHttpClient.php', '$socket = PusherSignature::isSocketId($socketId) ? $socketId : null;', '$socket = $socketId;'],
    ['pusher: no channel chunking', 'src/Broadcasting/PusherHttpClient.php', 'array_chunk(array_values($channels), self::MAX_CHANNELS)', '[array_values($channels)]'],
    ['pusher: refusal ignored', 'src/Broadcasting/PusherHttpClient.php', 'if ($response !== null && $response->successful()) {', 'if (true) {'],
    ['pusher: socket not excluded', 'src/Broadcasting/PusherBroadcaster.php', "\$this->client->trigger(\$this->formatChannels(\$channels), (string) \$event, \$payload, is_string(\$socket) ? \$socket : null);", "\$this->client->trigger(\$this->formatChannels(\$channels), (string) \$event, \$payload, null);"],
    ['pusher: presence id from the user only', 'src/Broadcasting/PusherBroadcaster.php', "\$userId = is_array(\$result) ? (\$result['id'] ?? \$result['ref'] ?? null) : null;", '$userId = null;'],
    ['pusher: driver never registered', 'src/CoworkServiceProvider.php', "        \$this->registerPusherDriver();\n", ''],
    ['presence: kinds unknown', 'src/Engine/Wire.php', "'control', 'app', 'cursor', 'activity'];", "'control', 'app'];"],
    ['presence: cursor route unchecked', 'src/Engine/Wire.php', "if (! self::isRoute(\$intent['route'] ?? null)) {\n            return false;\n        }\n        if (array_key_exists('anchor', \$intent)) {", "if (array_key_exists('anchor', \$intent)) {"],
    ['presence: route need not be a path', 'src/Engine/Wire.php', "|| ! str_starts_with(\$value, '/')) {", ') {'],
    ['presence: cursor fraction unbounded', 'src/Engine/Wire.php', "if (! self::isFinite(\$v) || \$v < 0 || \$v > 1) {", "if (! self::isFinite(\$v) || \$v < 0) {"],
    ['presence: negative coordinates accepted', 'src/Engine/Wire.php', "if (! self::isFinite(\$v) || \$v < 0) {\n                return false;\n            }\n        }\n\n        return true;", "if (! self::isFinite(\$v)) {\n                return false;\n            }\n        }\n\n        return true;"],
    ['presence: activity needs no boolean', 'src/Engine/Wire.php', "'activity' => self::isHandle(\$intent['handle'] ?? null) && is_bool(\$intent['active'] ?? null),", "'activity' => self::isHandle(\$intent['handle'] ?? null),"],
    ['presence: cursor rate unchecked', 'src/Engine/Pipeline.php', "if (self::within(\$mine['cursor'] ?? [], \$ctx->now, 1000) >= \$rate['cursorsPerSecond']) {", 'if (false) {'],
    ['presence: cursor spends the intent budget', 'src/Engine/Pipeline.php', "                return Reasons::refuse(Reasons::RATE, 429);\n            }\n\n            return \$next();\n        }\n", "                return Reasons::refuse(Reasons::RATE, 429);\n            }\n        }\n"],
    ['presence: cursor committed to the intent bucket', 'src/Engine/Engine.php', "            \$rate['cursor'] = \$keep(\$rate['cursor'] ?? [], 1000);\n        } else {\n            \$rate['all'] = \$keep(\$rate['all'], 1000);\n        }", "            \$rate['cursor'] = \$keep(\$rate['cursor'] ?? [], 1000);\n        }\n        \$rate['all'] = \$keep(\$rate['all'], 1000);"],
    ['presence: default cursor rate changed', 'src/Engine/Config.php', "'cursorsPerSecond' => 10],", "'cursorsPerSecond' => 100],"],
    ['keep-alive: handler rebuilt per publish', 'src/Broadcasting/PusherHttpClient.php', '$this->handler ??= ', '$this->handler = '],
    ['keep-alive: handler never set', 'src/Broadcasting/PusherHttpClient.php', "                    ->setHandler(\$this->handler)\n", ''],
    ['ranked: session scope ignored', 'src/Engine/Pipeline.php', "\$views = Config::controlScope(\$ctx->config['control']) === 'session'", "\$views = false"],
    ['ranked: every scope is session', 'src/Engine/Pipeline.php', "\$views = Config::controlScope(\$ctx->config['control']) === 'session'", "\$views = true"],
    ['ranked: session blocker not the latest', 'src/Engine/Pipeline.php', "\$blockedUntil = max(\$blockedUntil ?? 0, \$at + \$idleMs);\n                }", "\$blockedUntil = \$blockedUntil ?? \$at + \$idleMs;\n                }"],
    ['identity: a second identity joins', 'src/Engine/Engine.php', "        if (\$taken = self::identityGate(\$state, \$input)) {\n            return self::refused(\$state, \$taken);\n        }\n        if (isset(\$state['participants'][\$input['from']])) {", "        if (isset(\$state['participants'][\$input['from']])) {"],
    ['identity: a second identity sends', 'src/Engine/Pipeline.php', "        if (! SessionState::sameIdentity(\$ctx->session['participants'][\$ctx->from], \$ctx->actingFor)) {\n            return Reasons::refuse(Reasons::REF_IN_USE, 409);\n        }\n", ''],
    ['identity: activate unchecked', 'src/Engine/Engine.php', " ?? self::abilityGate(\$host, \$input['from'], 'activate') ?? self::identityGate(\$state, \$input)) {", " ?? self::abilityGate(\$host, \$input['from'], 'activate')) {"],
    ['identity: consent unchecked', 'src/Engine/Engine.php', "Reasons::refuse(Reasons::NOT_SUBJECT, 403));\n        }\n        if (\$taken = self::identityGate(\$state, \$input)) {", "Reasons::refuse(Reasons::NOT_SUBJECT, 403));\n        }\n        if (\$taken = null) {"],
    ['identity: end unchecked', 'src/Engine/Engine.php', "        if (\$taken = self::identityGate(\$state, \$input)) {\n            return self::refused(\$state, \$taken);\n        }\n        if (\$ability = self::abilityGate(\$host, \$input['from'], 'end')) {", "        if (\$ability = self::abilityGate(\$host, \$input['from'], 'end')) {"],
    ['identity: leave unchecked', 'src/Engine/Engine.php', "        if (\$taken = self::identityGate(\$state, \$input)) {\n            return self::refused(\$state, \$taken);\n        }\n        \$next = \$state;\n        \$events = [self::event('PeerLeft'", "        \$next = \$state;\n        \$events = [self::event('PeerLeft'"],
    ['identity: follow unchecked', 'src/Engine/Engine.php', "        if (\$taken = self::identityGate(\$state, \$input)) {\n            return self::refused(\$state, \$taken);\n        }\n        if (\$target !== null && ", "        if (\$target !== null && "],
    ['identity: channel unchecked', 'src/CoworkManager.php', 'if (! SessionState::sameIdentity($joined, $who->actingFor)) {', 'if (false) {'],
    ['glob: last part may overlap the first', 'src/Engine/Glob.php', 'if ($end < $at || ', 'if ('],
    ['glob: middle may overlap the last', 'src/Engine/Glob.php', '$found === false || $found + strlen($part) > $end', '$found === false'],
    ['glob: place never moves on', 'src/Engine/Glob.php', "            \$at = \$found + strlen(\$part);\n", ''],
    ['size: beside the payload unmeasured', 'src/Engine/Pipeline.php', "            unset(\$relayed['payload']);\n", "            return \$next();\n"],
    ['size: measured on the arrays, not what is relayed', 'src/Engine/Pipeline.php', '$relayed = $ctx->received() ?? $intent;', '$relayed = $intent;'],
    ['revision relayed unchecked', 'src/Engine/Wire.php', "if (\$revision !== null && (! self::isInteger(\$revision) || \$revision < 0)) {", 'if (false) {'],
    ['view kind without a revision', 'src/Engine/Wire.php', 'if (self::isViewKind($kind) && $revision === null) {', 'if (false) {'],
    ['route length unlimited', 'src/Engine/SessionState.php', "mb_strlen(\$route, 'UTF-8') <= self::MAX_ROUTE && ", ''],
    ['json: objects relayed as lists', 'src/CoworkManager.php', "'intent' => (\$relayed === null ? null : \$relayed()) ?? \$body['intent']", "'intent' => \$body['intent']"],
    ['json: numbered keys become a list', 'src/Http/CoworkController.php', 'return array_is_list($fields) ? (object) $fields : $fields;', 'return $fields === [] ? (object) $fields : $fields;'],
    ['json: a body that cannot be kept is relayed changed', 'src/Http/CoworkController.php', 'if (json_last_error() === JSON_ERROR_INVALID_PROPERTY_NAME) {', 'if (false) {'],
    ['any socket id signed', 'src/PusherSignature.php', 'if (! self::isSocketId($socketId)) {', 'if (false) {'],
    ['socket id with a newline signed', 'src/PusherSignature.php', '\\.\\d+$/D\'', '\\.\\d+$/\''],
    ['malformed socket id answers 500', 'src/Broadcasting/PusherBroadcaster.php', '! PusherSignature::isSocketId($socket) || ', ''],
    ['malformed channel answers 500', 'src/Broadcasting/PusherBroadcaster.php', ' || ! PusherSignature::isChannel($channel)', ''],
    ['control mode unchecked', 'src/Engine/Config.php', "return self::choice('control.mode', \$control['mode'] ?? self::DEFAULT['control']['mode']);", "return (string) (\$control['mode'] ?? self::DEFAULT['control']['mode']);"],
    ['control scope unchecked', 'src/Engine/Config.php', "        self::controlScope(\$control);\n", ''],
    ['consent unchecked', 'src/Engine/Config.php', "\$config['consent'] = self::consent(\$input);", "\$config['consent'] = \$input['consent'] ?? self::DEFAULT['consent'];"],
    ['routing unchecked', 'src/Engine/Config.php', "self::choice('routing', \$input['routing'] ?? self::DEFAULT['routing'])", "\$input['routing'] ?? self::DEFAULT['routing']"],
    ['engine trusts an unresolved consent', 'src/Engine/Engine.php', "Config::consent(\$config) === 'accept'", "\$config['consent'] === 'accept'"],
    ['engine trusts an unresolved scope', 'src/Engine/Pipeline.php', "Config::controlScope(\$ctx->config['control']) ===", "(\$ctx->config['control']['scope'] ?? 'view') ==="],
    ['missing control mode is free', 'src/Engine/Config.php', "\$control['mode'] ?? self::DEFAULT['control']['mode']", "\$control['mode'] ?? 'free'"],
    ['channel name with a colon signed', 'src/PusherSignature.php', '[A-Za-z0-9_=@,.;-]+|', '[A-Za-z0-9_=@,.;:-]+|'],
    ['channel name unchecked', 'src/PusherSignature.php', 'if (! self::isChannel($channel)) {', 'if (false) {'],
    ['channel names collide', 'src/CoworkManager.php', "'/[^A-Za-z0-9_@,.;-]/'", "'/[^A-Za-z0-9_=@,.;-]/'"],
    ['old channel name not explained', 'src/CoworkManager.php', ", ['channel' => \$mine]", ''],
    ['body length unchecked', 'src/CoworkManager.php', 'return $bytes > $this->maxBodyBytes() ?', 'return false ?'],
    ['body length off by one', 'src/CoworkManager.php', 'return $bytes > $this->maxBodyBytes()', 'return $bytes >= $this->maxBodyBytes()'],
    ['subject unchecked', 'src/Engine/Config.php', 'if ($subject !== null && (! is_string($subject) || $subject === \'\')) {', 'if (false) {'],
    ['empty subject passes', 'src/Engine/Config.php', '(! is_string($subject) || $subject === \'\')', '! is_string($subject)'],
    ['a number may be anything', 'src/Engine/Config.php', 'if ((! is_int($number) && ! is_float($number)) || ! is_finite($number) || $number < 0) {', 'if (false) {'],
    ['an endless number passes', 'src/Engine/Config.php', ' || ! is_finite($number)', ''],
    ['a negative number passes', 'src/Engine/Config.php', ' || $number < 0', ''],
    ['numeric strings refused', 'src/Engine/Config.php', 'is_string($value) && is_numeric($value) ? $value + 0 : $value', '$value'],
    ['maxParticipants unchecked', 'src/Engine/Config.php', 'self::number(\'maxParticipants\', $input[\'maxParticipants\'] ?? null, self::DEFAULT[\'maxParticipants\'])', '$input[\'maxParticipants\'] ?? self::DEFAULT[\'maxParticipants\']'],
    ['idleMs unchecked', 'src/Engine/Config.php', 'self::number(\'control.idleMs\', $control[\'idleMs\'], 0)', '$control[\'idleMs\']'],
    ['an unknown name is ignored', 'src/Engine/Config.php', 'if (! in_array($key, $known, true)) {', 'if (false) {'],
    ['an unknown kind is ignored', 'src/Engine/Config.php', 'if (! in_array($kind, Wire::INTENT_KINDS, true)) {', 'if (false) {'],
    ['rule text unchecked', 'src/Engine/Config.php', 'self::texts("{$at}.{$key}", $rule[$key]);', ';'],
    ['a predicate name unchecked', 'src/Engine/Config.php', 'if (array_key_exists(\'when\', $rule) && ! is_string($rule[\'when\'])) {', 'if (false) {'],
    ['bad body limit unreported', 'src/CoworkManager.php', "            \$this->report(\$e);\n\n            return CoworkResponse::refuse(500, Reasons::HOST_ERROR);\n        }\n    }\n\n    /** @return list<string> the numeric", "            return CoworkResponse::refuse(500, Reasons::HOST_ERROR);\n        }\n    }\n\n    /** @return list<string> the numeric"],
    ['presence idle unchecked', 'src/Presence.php', 'Config::number(\'presence.idle_ms\', $settings[\'idle_ms\'] ?? null, 120_000)', '($settings[\'idle_ms\'] ?? 120_000)'],
    ['presence empty unchecked', 'src/Presence.php', 'Config::number(\'presence.empty_ms\', $settings[\'empty_ms\'] ?? null, 600_000)', '($settings[\'empty_ms\'] ?? 600_000)'],
    ['leave needs valid presence settings', 'src/CoworkManager.php', "            if (\$needed) {\n                throw \$e;\n            }\n            \$this->report(\$e);", '            throw $e;'],
    ['guest lifetime unchecked', 'src/CoworkServiceProvider.php', 'Config::number(\'guest.ttl\', $app[\'config\']->get(\'fancy-cowork.guest.ttl\'), 7200)', '$app[\'config\']->get(\'fancy-cowork.guest.ttl\', 7200)'],
    ['doctor ignores the package settings', 'src/Console/DoctorCommand.php', "if (\$problems !== []) {\n            return 1;", "if (false) {\n            return 1;"],
    ['a session is read before it is written', 'src/Store/SessionStore.php', "            (clone \$row)->update(['id' => \$id]);\n", ''],
    ['body built twice', 'src/CoworkManager.php', '$built ??= [$received()];', '$built = [$received()];'],
    ['body built before membership', 'src/CoworkManager.php', '        $relayed = $received === null ? null : static function ()', '        $received === null || $received();
        $relayed = $received === null ? null : static function ()'],
    ['json: unrelayable accepted without the size check', 'src/Engine/Engine.php', 'if ($ctx->received() === false) {', 'if (false) {'],
    ['dot segments opened', 'src/Engine/Wire.php', ' || self::hasDotSegment($url)) {', ') {'],
    ['encoded dots missed', 'src/Engine/Wire.php', "['%2e', '%2f', '%5c', '\\\\'], ['.', '/', '/', '/']", "['%2f', '%5c', '\\\\'], ['/', '/', '/']"],
    ['encoded separators missed', 'src/Engine/Wire.php', "['%2e', '%2f', '%5c', '\\\\'], ['.', '/', '/', '/']", "['%2e', '\\\\'], ['.', '/']"],
    ['path parameters hide a dot segment', 'src/Engine/Wire.php', "substr(\$part, 0, strcspn(\$part, ';'))", '$part'],
    ['rule compares the raw route', 'src/Engine/Pipeline.php', 'Wire::canonicalRoute($route)', '$route'],
    ['rule compares its raw glob', 'src/Engine/Pipeline.php', 'Wire::canonicalRoute($glob, true)', '$glob'],
    ['double slashes tell routes apart', 'src/Engine/Wire.php', "(string) preg_replace('#/{2,}#', '/', \$canonical)", '$canonical'],
    ['unreadable route misses a deny rule', 'src/Engine/Pipeline.php', 'if (Wire::hasDotSegment($route)) {', 'if (false) {'],
    ['rules never cover a kind without a view', 'src/Engine/Pipeline.php', "\n            || in_array(\$intent['kind'], (array) (((array) \$rule)['kinds'] ?? []), true);", ';'],
    ['rules cover every kind', 'src/Engine/Pipeline.php', "static fn (mixed \$rule): bool => Wire::isViewKind(\$intent['kind'])", 'static fn (mixed $rule): bool => true'],
    ['cursor rule reads the route of the sender', 'src/Engine/Pipeline.php', "            'cursor' => Wire::routeOf(\$intent['route']),\n", ''],
    ['host error unreported', 'src/CoworkManager.php', "return \$work();\n        } catch (Throwable \$e) {\n            \$this->report(\$e);\n", "return \$work();\n        } catch (Throwable \$e) {\n"],
    ['channel error unreported', 'src/CoworkManager.php', "            \$this->report(\$e);\n\n            return false;", '            return false;'],
    ['leave needs a valid config', 'src/CoworkManager.php', '$needsConfig ? $this->resolveConfig($session)', 'true ? $this->resolveConfig($session)'],
    ['bad config while leaving unreported', 'src/CoworkManager.php', 'report: true', 'report: false'],
    ['bad config overwrites the stored copy', 'src/CoworkManager.php', '$snapshot = self::snapshot($host->config);', '$snapshot = self::snapshot($config);'],
    ['doctor ignores the tables', 'src/Console/DoctorCommand.php', 'return $missing === [] ? 0 : 1;', 'return 0;'],
    ['doctor ignores the config', 'src/Console/DoctorCommand.php', '$this->tables($store) + $this->config($cowork)', '$this->tables($store) + 0 * $this->config($cowork)'],
    ['starters never pruned', 'src/Console/PruneCommand.php', '        $cowork->pruneStarters();', ''],
    ['starters pruned too early', 'src/CoworkManager.php', 'STARTER_MS = 3_600_000', 'STARTER_MS = 3_599_999'],
    ['pruned starter not made again', 'src/Store/SessionStore.php', '$row->lockForUpdate()->exists() ? [$work()] : null', '[$work()]'],
    ['starter never locked', 'src/Store/SessionStore.php', "                (clone \$row)->update(['last_start_ms' => \$now]);\n", ''],
    ['start counted outside the lock', 'src/CoworkManager.php', '$this->store->lockedStarter($who->ref, $at, function ()', '(static fn (string $ref, int $now, \\Closure $work): bool => $work())($who->ref, $at, function ()'],
    ['one lock for every starter', 'src/Store/SessionStore.php', "hash('sha256', \$ref)", "hash('sha256', '')"],
    ['identity: null and a value are the same', 'src/Engine/SessionState.php', "return (\$participant['actingFor'] ?? null) === (\$actingFor ?? null);", 'return true;'],
    ['presence: nobody expires', 'src/Presence.php', "            if (\$this->online(\$participant, \$now)) {\n                continue;\n            }", "            continue;"],
    ['presence: expiry off by one', 'src/Presence.php', "return \$now - self::lastSeen(\$participant) < \$this->settings['idle_ms'];", "return \$now - self::lastSeen(\$participant) <= \$this->settings['idle_ms'];"],
    ['presence: expiry has no reason', 'src/Presence.php', "\$event['type'] === 'PeerLeft' ? [...\$event, 'reason' => 'expired'] : \$event;", '$event;'],
    ['presence: starter leaving ends nothing', 'src/Presence.php', "if (\$this->settings['end_when_starter_leaves'] && ! isset(\$state['participants'][\$state['starter']])) {", 'if (false) {'],
    ['presence: the host cannot keep a starterless session', 'src/Presence.php', "if (\$this->settings['end_when_starter_leaves'] && ! isset(\$state['participants'][\$state['starter']])) {", "if (! isset(\$state['participants'][\$state['starter']])) {"],
    ['presence: empty sessions live forever', 'src/Presence.php', "} elseif (\$state['participants'] === [] && \$now - (\$emptySince ?? (int) \$state['createdAt']) >= \$this->settings['empty_ms']) {", '} elseif (false) {'],
    ['presence: a heartbeat does not count', 'src/Presence.php', "        \$state['participants'][\$ref]['lastSeen'] = \$now;\n", ''],
    ['presence: another identity keeps a ref alive', 'src/Presence.php', "if (\$participant === null || ! SessionState::sameIdentity(\$participant, \$actingFor)) {\n            return \$state;", "if (\$participant === null) {\n            return \$state;"],
    ['presence: lastSeen never stored', 'src/Store/SessionStore.php', "                'last_seen_ms' => \$p['lastSeen'] ?? \$p['joinedAt'],\n", ''],
    ['presence: sweep refused away', 'src/CoworkManager.php', "                    if (\$kept['state'] !== \$original) {\n                        \$this->store->write(\$kept['state'], \$snapshot, \$now);\n                    }\n", ''],
    ['presence: a refused request counts', 'src/CoworkManager.php', '$kept = $presence->expire($original, $now, $this->store->lastLeftAt($id));', '$kept = $swept;'],
    ['presence: heartbeat for strangers', 'src/CoworkManager.php', "            if (\$participant === null || (\$host->members !== null && (\$host->members)(\$who->ref) !== true)) {", 'if (false) {'],
    ['presence: prune does nothing', 'src/Console/PruneCommand.php', "            \$counts = \$cowork->prune(\$id);\n", "            \$counts = ['expired' => 0, 'ended' => false];\n"],
    ['presence: idle default weakened', 'config/fancy-cowork.php', "'idle_ms' => 120_000,", "'idle_ms' => 86_400_000,"],
    ['end reason not set by end', 'src/Engine/Engine.php', "\$next['endReason'] = 'ended';", ''],
    ['end reason not set by presence', 'src/Presence.php', "\$state['endReason'] = \$reason;", ''],
    ['re-sync drops the end reason', 'src/CoworkManager.php', "'endReason' => \$state['state'] === 'ended' ? (string) (\$state['endReason'] ?? 'ended') : null,", "'endReason' => null,"],
    ['end reason not stored', 'src/Store/SessionStore.php', "'end_reason' => \$state['endReason'] ?? null,", ''],
    ['429 not retried', 'src/Broadcasting/PusherHttpClient.php', 'if ($retryable && $attempt < $this->retries) {', 'if (false) {'],
    ['5xx not retried', 'src/Broadcasting/PusherHttpClient.php', 'private const array RETRYABLE = [429, 500, 502, 503, 504];', 'private const array RETRYABLE = [429];'],
    ['failed connection not retried', 'src/Broadcasting/PusherHttpClient.php', '$retryable = $response === null ? $unsent : in_array(', '$retryable = $response === null ? false : in_array('],
    ['publish resent after it was sent', 'src/Broadcasting/PusherHttpClient.php', '$retryable = $response === null ? $unsent : in_array(', '$retryable = $response === null ? true : in_array('],
    ['non-connect failure taken as unsent', 'src/Broadcasting/PusherHttpClient.php', "        if (! \$cause instanceof ConnectException) {\n            return false;", "        if (! \$cause instanceof ConnectException) {\n            return true;"],
    ['Guzzle 7 bytes-sent ignored', 'src/Broadcasting/PusherHttpClient.php', "return ! is_numeric(\$sent) || (int) \$sent === 0;", 'return true;'],
    ['publish settings ignored', 'src/Broadcasting/PusherHttpClient.php', "            \$setting('retries'),\n            \$setting('retry_budget_ms'),", "            null,\n            null,"],
    ['undelivered broadcast dropped silently', 'src/CoworkManager.php', '            $this->reportUndelivered($channel, $event, $e);', ''],
    ['retries unbounded', 'src/Broadcasting/PusherHttpClient.php', 'public const int MAX_RETRIES = 2;', 'public const int MAX_RETRIES = 5;'],
    ['wait budget ignored', 'src/Broadcasting/PusherHttpClient.php', 'if ($waited + $wait <= $this->retryBudgetMs) {', 'if (true) {'],
    ['Retry-After ignored', 'src/Broadcasting/PusherHttpClient.php', 'return (int) $header * 1000;', 'return 0;'],
    ['body not ASCII', 'src/Broadcasting/PusherHttpClient.php', "                JSON_UNESCAPED_SLASHES,\n            );", "                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,\n            );"],
    ['reserved refs accepted', 'src/Engine/Wire.php', "return self::isHandle(\$value) && ! in_array(\$value, self::RESERVED_REFS, true);", 'return self::isHandle($value);'],
    ['sender ref unchecked', 'src/Engine/Engine.php', "if (! Wire::isRef(\$from)) {\n            return Reasons::refuse(Reasons::UNIDENTIFIED, 401);", "if (false) {\n            return Reasons::refuse(Reasons::UNIDENTIFIED, 401);"],
];

$pest = escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/vendor/pestphp/pest/bin/pest').' --bail';
$survivors = [];
$missing = [];
foreach ($mutations as [$name, $file, $search, $replace]) {
    $path = $root.'/'.$file;
    $original = (string) file_get_contents($path);
    // Compare on LF so a CRLF checkout does not hide a target.
    $text = str_replace("\r\n", "\n", $original);
    $at = strpos($text, $search);
    if ($at === false) {
        $missing[] = "{$name} ({$file})";

        continue;
    }
    try {
        file_put_contents($path, substr_replace($text, $replace, $at, strlen($search)));
        exec($pest.' 2>&1', $output, $code);
        $output = [];
        if ($code === 0) {
            $survivors[] = $name;
        }
        echo ($code === 0 ? 'SURVIVED ' : 'killed   ').$name.PHP_EOL;
    } finally {
        file_put_contents($path, $original);
    }
}

echo sprintf('%d mutations, %d killed, %d survived, %d missing', count($mutations), count($mutations) - count($survivors) - count($missing), count($survivors), count($missing)).PHP_EOL;
foreach ($missing as $name) {
    echo 'MISSING TARGET: '.$name.PHP_EOL;
}
exit($missing !== [] ? 2 : ($survivors === [] ? 0 : 1));
