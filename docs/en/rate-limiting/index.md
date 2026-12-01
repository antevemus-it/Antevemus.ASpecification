# Rate Limiting: Limits per Operation, Counted Atomically

Since v2.19.0 the library has the common base of a rate limit (namespace `RateLimiting\`, Module 54): named rules of "at most N operations per window, per value of a partition", applied together by a policy; counters kept in the database and incremented atomically, so the limit holds with any number of processes and servers; keys under an HMAC, so no address, login or phone number is ever stored in clear; and a verifier that answers a decision with the figures an HTTP answer needs (`Retry-After`). It came from a real consumer that had written the same limiter by hand in many modules, each with a table of its own, different definitions of "an hour", default values in the code and, in some of them, a race between the read of the counter and its write.

## Limiting the request, limiting the operation

Two layers use the same base, for different goals:

- **The HTTP request** (ASP.NET Core's rate limiting middleware is the well known example): a guard of the host, before the page of a route runs, protects each entry point of the application by the address of the visitor or by the user, and answers `429 Too Many Requests` with `Retry-After`. That adapter depends on the framework of the host, so it belongs to the application; example 28.3 shows one in a dozen lines.
- **The operation** (the operation rate limiting of ABP is the model): the code of a business function (a login, the sending of a code by SMS, an invitation, a paid lookup) checks its policy wherever the call comes from: a screen, an API, a job, an MCP tool. The limit follows the operation, not the route.

Both build a `RateLimitContext` (the address of the visitor, the login, the phone), call a `RateLimiter` with a `RateLimitPolicy`, and read a `RateLimitDecision`.

## The pieces

- **`RateLimitRule(name, limit, windowSeconds, partition)`**: at most `limit` operations per window of `windowSeconds`, counted per value of the partition (`ip`, `user`, `login`, `phone`, ...). The `name` is stable: it is part of the key of the counter, so changing the limit or the window never empties a counter. `limit` 0 is a ban.
- **`RateLimitPolicy(name, rules, onStoreFailure, inactiveRules = [])`**: the rules applied together (AND) and what to answer when the store fails, `RateLimitStoreFailure::Deny` or `::Allow`, required and without a default (a login denies; a public read page may allow). The names of rules switched off are listed apart: they do not limit, and every decision says so.
- **`RateLimitContext`**: the values of the partitions of one call. A rule whose partition is not in the context is a `RateLimitConfigurationException`, before anything is read or written, never a rule skipped in silence. The values are never shown (`var_dump()` lists the partition names only).
- **`RateLimiter(store, hasher, reporter, clock)`**: `check()`, `checkOrThrow()`, `status()`, `consume()` and `reset()`.
- **`RateLimitDecision`**: `allowed`, `policy`, and the figures of one rule (`rule`, `limit`, `windowSeconds`, `current`, `remaining`): the rule that refused, or, when allowed, the one with the fewest operations left; `retryAfterSeconds` on a denial (null on a ban); `inactiveRules`; `storeFailed`.
- **`IRateLimitStore`**, with `InMemoryRateLimitStore` (tests, one long-running process) and `PdoRateLimitStore` over the table of `resources/sql/rate_limit.ansi.sql` (PostgreSQL, MySQL, MariaDB and SQLite); the retention apart, `IRateLimitStoreRetention`.
- **`CatalogRateLimitPolicyProvider`**: the policy whose limits and windows live in the rule catalog (example 28.2).

## The fixed window, and the double at its turn

The window is fixed and aligned to the clock: the window of an instant starts at `floor(now / windowSeconds) * windowSeconds` (Unix seconds), so every node and every process counts in the same window, and a new window is a new counter. A fixed window admits up to **twice the limit around its turn**: the limit in the last second of one window and the limit again in the first second of the next one. When that matters, add a longer rule over the same partition (3 per minute AND 20 per hour): the second rule caps what the turns of the first one let through. A sliding window, a token bucket and a concurrency limit are not part of this version.

## Two phases, and the race between rules

`check()` works in two phases. First it reads the counter of every rule and, when one is at its limit, refuses **without counting anything**: a rule already exhausted never spends the quota of the others. Otherwise it counts each rule, one after the other, with an atomic conditional increment (`tryIncrement()`: counts only below the limit, in one step). Within one rule the limit is exact under any concurrency. Across rules the check is not atomic: when another caller takes the last operation of the second rule between the two phases, the second phase refuses and the decision is a denial, but the first rule was already counted and stays counted. The cost is at most one operation of quota of the other rules per lost race, the same trade ABP documents.

The rule a denial names is the one the caller must wait for: a ban first, otherwise the rule whose window turns last (the longest `Retry-After`), ties to the first of the policy.

`status()` reads without counting, and `consume()` counts without refusing: a login reads `status()` before checking the password and calls `consume()` on a failure only, so an attempt refused during the wait counts nothing and **does not make the wait longer**. A wait that grows after each burst of failures needs no algorithm of its own: three rules over the login do it (example 28.1).

## The key and the secret of the HMAC

`HmacRateLimitKeyHasher($secret, $normalizers)` makes each key: the value of the partition, normalized when the partition has a normalizer (lower case for a login or an e-mail, digits and `+` for a phone), goes through HMAC-SHA-256 under the secret, and the key is the SHA-256 (64 hexadecimal characters, a fixed length that fits an index everywhere) of the policy, the rule, the partition and that HMAC. The value never reaches the store, an exception or a message, and cannot be recovered from the store without the secret.

Keep the secret with the other secrets of the application (at least 16 bytes; 32 random bytes is a good choice), the same on every node that shares the store. **Changing the secret starts every counter at zero**: the old keys are no longer found, and the retention removes them once their windows end.

## The store, under concurrency

`PdoRateLimitStore` keeps one row per key and window and counts with a conditional `UPDATE ... SET hits = hits + 1 WHERE ... AND hits < :limit`, which the database serializes on the row; the first operation of a window inserts the row, and when two callers insert it at once the primary key refuses the second one, which then runs the `UPDATE`. It works inside a transaction of the caller (the `INSERT` runs in a savepoint of its own), but count outside a long transaction: on MySQL and MariaDB the `UPDATE` holds the row until the commit. Module 54 proves it with six PHP processes calling `tryIncrement()` on one counter at the same time, on a SQLite file in WAL mode, PostgreSQL 17, MySQL 8.4 and MariaDB 11.4: together they never count more than the limit; the same proof rejects a store that reads the counter and then writes it.

When the store fails, the decision is the `onStoreFailure` of the policy, `storeFailed` is true, and the failure always goes to the `IRateLimitErrorReporter` (plug a logger): a failure is never silent, and never a denial by mistake under `Allow`.

## Retention

Every window is a new row, so the table only grows. `purgeBefore($before, $limit)` (`IRateLimitStoreRetention`, in the shape of the retention of the outboxes) removes the counters whose window ended before the instant, in batches, the earliest end first; a job that runs every few minutes with `new DateTimeImmutable()` keeps the table at the size of the current windows (example 28.4).

## Examples

### 28. A Policy, a Limiter, a Decision (Module 54)

Three checks of a certificate per minute and twenty per hour, per address of the visitor, counted in the database. The store fails open (`Allow`): this is a public read page.

```php
use Antevemus\ASpecification\RateLimiting\HmacRateLimitKeyHasher;
use Antevemus\ASpecification\RateLimiting\IRateLimitErrorReporter;
use Antevemus\ASpecification\RateLimiting\PdoRateLimitStore;
use Antevemus\ASpecification\RateLimiting\RateLimitContext;
use Antevemus\ASpecification\RateLimiting\RateLimiter;
use Antevemus\ASpecification\RateLimiting\RateLimitPolicy;
use Antevemus\ASpecification\RateLimiting\RateLimitRule;
use Antevemus\ASpecification\RateLimiting\RateLimitStoreFailure;

// $pdo: the table of resources/sql/rate_limit.ansi.sql; $secret: kept with the other secrets of the application
$reporter = new class implements IRateLimitErrorReporter {
    public function report(string $policy, \Throwable $error): void
    {
        error_log("rate limit {$policy}: " . $error->getMessage());
    }
};
$limiter = new RateLimiter(new PdoRateLimitStore($pdo), new HmacRateLimitKeyHasher($secret), $reporter);

$verify = new RateLimitPolicy('certificate.verify', [
    new RateLimitRule('per_minute', 3, 60, 'ip'),
    new RateLimitRule('per_hour', 20, 3600, 'ip'),
], RateLimitStoreFailure::Allow);

$visitor = new RateLimitContext(['ip' => '203.0.113.7']);
$first = $limiter->check($verify, $visitor);
$limiter->check($verify, $visitor);
$limiter->check($verify, $visitor);
$fourth = $limiter->check($verify, $visitor);

$allowed = [$first->allowed, $first->rule, $first->remaining];                              // [true, 'per_minute', 2]
$refused = [$fourth->allowed, $fourth->rule, $fourth->current, $fourth->retryAfterSeconds];  // [false, 'per_minute', 3, seconds to the next minute]
$other = $limiter->check($verify, new RateLimitContext(['ip' => '198.51.100.20']))->allowed;  // true: another address, other counters
```

The fourth check was refused without being counted: the counters hold 3 per minute and 3 per hour for that address.

### 28.1. A Login That Waits Longer After Each Burst of Failures

Three rules over the login: 5 failures in 5 minutes, 10 in an hour, 20 in a day. `status()` before the password, `consume()` on a failure only. The login is normalized (lower case, trimmed), so `Alice` and `alice ` share a counter. The clock is injected here to show the time passing; in production leave it out.

```php
$now = strtotime('2026-12-01 09:00:00 UTC');
$limiter = new RateLimiter(
    new PdoRateLimitStore($pdo),
    new HmacRateLimitKeyHasher($secret, ['login' => fn(string $login): string => mb_strtolower(trim($login))]),
    $reporter,
    function () use (&$now): int {
        return $now;
    }
);
$login = new RateLimitPolicy('auth.login', [
    new RateLimitRule('five_in_5_minutes', 5, 300, 'login'),
    new RateLimitRule('ten_in_an_hour', 10, 3600, 'login'),
    new RateLimitRule('twenty_in_a_day', 20, 86400, 'login'),
], RateLimitStoreFailure::Deny);

$attempt = function (string $user, bool $rightPassword) use ($limiter, $login): string {
    $context = new RateLimitContext(['login' => $user]);
    $status = $limiter->status($login, $context);
    if (!$status->allowed) {
        return 'wait ' . $status->retryAfterSeconds . ' s';
    }
    if ($rightPassword) {
        return 'welcome';
    }
    $limiter->consume($login, $context);

    return 'wrong password';
};

$log = [];
for ($i = 0; $i < 6; $i++) {
    $log[] = $attempt('Alice', false);   // 5 x 'wrong password', then 'wait 300 s'
}
$now += 200;
$log[] = $attempt('alice ', true);       // 'wait 100 s': even the right password waits, and the wait did not grow
$now += 100;
for ($i = 0; $i < 6; $i++) {
    $log[] = $attempt('alice', false);  // 5 x 'wrong password', then 'wait 3300 s': ten in the hour, until 10:00
}
```

After twenty failures in the day the wait goes to the end of the day. The policy denies when the store fails (`Deny`): a login never goes unprotected.

### 28.2. Limits From the Rule Catalog

The code names the rules and their partitions; the numbers live in the rule catalog: the limit is the integer value of the rule of each type, the window its parameter `window_seconds`. The state of each rule (`RulePrecedence::findRuleState()`, so a plan, a product or a scenario may have a limit of its own) decides:

| State | Effect |
|---|---|
| `Active` | the limit and the window of the rule; a rule switched on without either one is a `RateLimitConfigurationException`, never a default |
| `Inactive` | the rule does not limit, and the policy and every decision list it in `inactiveRules` |
| `Missing` | `RateLimitPolicyMissingException`: the caller refuses the operation and logs it |

```php
use Antevemus\ASpecification\Engine\InMemoryRuleCatalog;
use Antevemus\ASpecification\Engine\RuleDefinition;
use Antevemus\ASpecification\RateLimiting\CatalogRateLimitPolicyProvider;
use Antevemus\ASpecification\RateLimiting\CatalogRateLimitRule;
use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitPolicyMissingException;

$catalog = new InMemoryRuleCatalog([
    new RuleDefinition('VERIFY_PER_MINUTE', 'Certificate checks per minute', 'rate_limit.verify_per_minute', intValue: 3, scope: 'public_site', parameters: ['window_seconds' => 60]),
    new RuleDefinition('VERIFY_PER_HOUR', 'Certificate checks per hour', 'rate_limit.verify_per_hour', intValue: 20, scope: 'public_site', parameters: ['window_seconds' => 3600], active: false),
]);
$policies = new CatalogRateLimitPolicyProvider($catalog);

$verify = $policies->policy('certificate.verify', 'public_site', [
    new CatalogRateLimitRule('per_minute', 'rate_limit.verify_per_minute', 'ip'),
    new CatalogRateLimitRule('per_hour', 'rate_limit.verify_per_hour', 'ip'),
], RateLimitStoreFailure::Allow);
$numbers = [$verify->rules[0]->limit, $verify->rules[0]->windowSeconds, $verify->inactiveRules];  // [3, 60, ['per_hour']]
$decision = $limiter->check($verify, new RateLimitContext(['ip' => '203.0.113.8']));               // allowed, inactiveRules ['per_hour']

try {
    $policies->policy('certificate.download', 'public_site', [
        new CatalogRateLimitRule('per_minute', 'rate_limit.download_per_minute', 'ip'),
    ], RateLimitStoreFailure::Deny);
    $missing = null;
} catch (RateLimitPolicyMissingException $e) {
    $missing = $e->getRuleType();   // 'rate_limit.download_per_minute': refuse the operation and log it
}
```

Changing a limit in the catalog keeps the counter (its key is the name of the rule). The provider reads the catalog on every call: in production give it `CachedRuleCatalog::decorate()` over the catalog, with a `MemoizedCatalogVersion`, so that a request does not read the catalog once per rule ([caching](../caching/index.md), example 23.2).

### 28.3. An HTTP Adapter of the Host, and the Operation Layer

The guard below is not part of the library: it is the shape of the adapter a host writes for its router (the framework gives the request and the response). It answers 429 with `Retry-After` before the page runs. The same policy may also guard the operation itself with `checkOrThrow()`, whoever calls it.

```php
use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitExceededException;

// A guard of the host, run before the page of a public route (illustrative: it belongs to the application)
$guard = function (array $server, callable $page) use ($limiter, $verify): array {
    $decision = $limiter->check($verify, new RateLimitContext(['ip' => $server['REMOTE_ADDR']]));
    if (!$decision->allowed) {
        $headers = $decision->retryAfterSeconds === null ? [] : ['Retry-After' => (string) $decision->retryAfterSeconds];

        return [429, $headers, 'Too many requests'];
    }

    return $page();
};
$page = fn(): array => [200, [], 'Certificate 2026-0042 is valid'];

$statuses = [];
for ($i = 0; $i < 4; $i++) {
    $statuses[] = $guard(['REMOTE_ADDR' => '192.0.2.10'], $page)[0];   // 200, 200, 200, 429
}
$tooMany = $guard(['REMOTE_ADDR' => '192.0.2.10'], $page);             // [429, ['Retry-After' => '60'], 'Too many requests']

// The same policy around the operation itself, whoever calls it (a screen, an API, a job)
try {
    $limiter->checkOrThrow($verify, new RateLimitContext(['ip' => '192.0.2.10']));
    $refusal = null;
} catch (RateLimitExceededException $e) {
    $refusal = $e->getMessage();   // names the policy and the rule, never the address
}
```

Behind a proxy, the address of the visitor is the one the web server resolved from the trusted proxies (Apache `mod_remoteip`, nginx `real_ip`), never a header read as it came.

### 28.4. Retention of the Counters

```php
use Antevemus\ASpecification\RateLimiting\IRateLimitStoreRetention;

$purge = function (IRateLimitStoreRetention $store, DateTimeImmutable $before): int {
    $total = 0;
    do {
        $purged = $store->purgeBefore($before, 1000);
        $total += $purged;
    } while ($purged === 1000);

    return $total;
};

// In a job that runs every few minutes, $before is new DateTimeImmutable()
$purged = $purge(new PdoRateLimitStore($pdo), new DateTimeImmutable('@' . ($now + 3600)));  // 5: the windows that ended
$left = count((new PdoRateLimitStore($pdo))->counters());                                    // 1: the day of the login
```

A counter is removed only once its window has ended, so the retention never changes a decision.
