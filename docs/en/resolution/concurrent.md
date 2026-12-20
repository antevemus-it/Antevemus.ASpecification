# Concurrent Data Resolution for I/O-Bound Specifications

### 16. Concurrent Data Resolution for I/O-Bound Specifications (Module 21)

A rule that depends on data held elsewhere (a credit bureau score, a fraud check, the balance in the core banking) does not call the service. `Spec::external()` **declares** the data it needs: a source name, parameters read from the candidate (dot paths), and an ordinary specification that decides on the value, with its own `because()`/`withCode()`. A `DataResolver` collects the declarations of the whole tree, fetches the data concurrently (`curl_multi`, no package dependency, works under PHP-FPM) and only then evaluates the tree, synchronously, as every specification is evaluated. Sources are registered by name: `HttpDataSource` (fixed base URL, a path template with `{placeholders}`, headers, its own time limit, a cost and a cache TTL) and `CallableDataSource` (any synchronous callable: a repository, an SDK, a gRPC client).

```php
use Antevemus\ASpecification\Resolution\DataResolver;
use Antevemus\ASpecification\Resolution\DataSourceRegistry;
use Antevemus\ASpecification\Resolution\HttpDataSource;
use Antevemus\ASpecification\Resolution\ResolutionPolicy;
use Antevemus\ASpecification\Spec;

$serasaUrl = 'https://bureau.example.com';         // owned by the source, never by the candidate
$fraudUrl  = 'https://fraud.example.com';
$bankUrl   = 'https://core-banking.example.com';

$registry = DataSourceRegistry::default()
    ->register('serasa.score', new HttpDataSource(
        baseUrl: $serasaUrl,
        path: '/serasa/score/{document}',
        parse: fn(int $status, array $headers, string $body): int => json_decode($body, true)['score'],
        headers: ['Authorization' => 'Bearer bureau-token'],
        timeout: 2.0,
        cost: 10,                                 // a paid bureau query
    ))
    ->register('fraud.flag', new HttpDataSource(
        baseUrl: $fraudUrl,
        path: '/fraud/check/{document}',
        parse: fn(int $status, array $headers, string $body): bool => json_decode($body, true)['flagged'],
        cost: 5,
    ))
    ->register('bank.balance', new HttpDataSource(
        baseUrl: $bankUrl,
        path: '/bank/balance/{account}',
        parse: fn(int $status, array $headers, string $body): float => json_decode($body, true)['balance'],
        cost: 1,                                  // our own core banking: cheap
    ));

// The rule declares the data it needs; it calls nothing
$credit = Spec::external('bank.balance', ['account' => 'account.number'],
        Spec::greaterThanOrEqualTo(1000)->because('Balance below 1,000.')->withCode('LOW_BALANCE'))
    ->and(Spec::external('fraud.flag', ['document' => 'cpf'], Spec::isFalse())->withCode('FRAUD_SUSPECTED'))
    ->and(Spec::external('serasa.score', ['document' => 'cpf'], Spec::greaterThanOrEqualTo(700))
        ->because('Credit score below 700.')->withCode('SCORE_LOW'));

$customer = (object) ['cpf' => '111.444.777-35', 'account' => (object) ['number' => 'A-1']];
$resolver = new DataResolver($registry);

// concurrent() (the default): the three calls at once, about the time of the slowest one
$resolver->evaluate($credit, $customer, ResolutionPolicy::concurrent())->isSatisfied;      // true

// tiered() (an explicit choice): cheapest first, stopping as soon as the verdict is decided
$poor = (object) ['cpf' => '222.333.444-05', 'account' => (object) ['number' => 'A-2']];
$data = $resolver->resolve($credit, $poor, ResolutionPolicy::tiered()); // balance 10: the AND is already false
count($data->getSkippedRequests());                   // 2: the fraud check and the bureau were not called
$data->evaluate($credit, $poor)->getCodes();          // ['LOW_BALANCE']

// Same verdict under every policy; concurrent() paid every source and reports every failure
$resolver->evaluate($credit, $poor, ResolutionPolicy::concurrent())->getCodes();          // ['LOW_BALANCE', 'SCORE_LOW']
$resolver->evaluate($credit, $poor, ResolutionPolicy::sequential())->isSatisfied;         // false
```

The policies: `concurrent()` (the default) fetches every request of the tree in one stage and reports every failure, as an evaluation outside the resolver does; `tiered()` (an explicit choice, when calls cost money) fetches by cost, cheapest first, and after each stage evaluates the tree in three-valued logic (true, false, unknown): once the verdict can no longer change (an `and` with a false operand, an `or` whose left operand is true) the more expensive sources are not called; `sequential()` fetches nothing beforehand and each leaf fetches when the evaluation reaches it. The verdict is the same under every policy and outside the resolver; under `tiered()`, a branch that was not fetched because it could not change the verdict reports no failure, so the list of failures can be shorter than with `concurrent()`. An `or` stops early only on its left operand: in the core an error on the left operand aborts the disjunction, so an unknown left operand cannot be skipped. Two leaves asking the same data (same source, same parameters) cause one call. A failed fetch is unknown, never a decision on its own.

```php
use Antevemus\ASpecification\Resolution\HttpDataSource;
use Antevemus\ASpecification\Spec;
use Antevemus\ASpecification\Sql\Exceptions\NonTranslatableSpecificationException;

// Outside the resolver the same rule still works: each leaf fetches its own data through the
// default registry, synchronously (one call after the other, no deduplication)
$credit->evaluate($customer)->isSatisfied;                          // true

// A source that fails is an evaluation error of its leaf, never a silent "false"
$limitsUrl = 'https://limits.example.com';
$registry->register('credit.limit', new HttpDataSource(baseUrl: $limitsUrl, path: '/limits/{document}', cost: 2));
$limit = Spec::external('credit.limit', ['document' => 'cpf'], Spec::greaterThan(0));

$result = $resolver->evaluate($limit, $customer);                   // the service answers 503
$result->isError;                                                   // true
$result->failures[0]->message;                                      // 'The rule could not be evaluated.'
$result->exception->getStatusCode();                                // 503, for the log (the body is never kept)

// The visitors refuse the leaf: the data only exists when the tree is evaluated in PHP
try {
    $credit->toSql('pgsql');
} catch (NonTranslatableSpecificationException $e) {
    // filter in SQL with the other rules, evaluate the external part in PHP
}
```

Errors follow the 1.8.0 rule: a fetch that fails (an HTTP status outside 2xx, a transport error, the time limit of the source or of the whole resolution with `ResolutionPolicy::tiered(timeout: 3.0)`, a parser that throws, an unknown source) is an evaluation error of the leaf: a failure with the generic message, `evaluation_error = true`, and a `DataFetchException` in `$result->exception` with the status code, never the response body (since v2.12.0 also the delay the provider asked for and, with an error classifier, a reason: example 16.2 below). There is no retry. A parameter value is percent-encoded into the URL template, so `/`, `?`, `#`, `..` or a whole URL in a document number cannot change the host or the path of the call; redirects are not followed. A cache between resolutions is optional (`new DataResolver($registry, new InMemoryDataCache())`, with the TTL of each source; failures are never cached). `ext-curl` is a `suggest`: without it an `HttpDataSource` is refused when registered and a `CallableDataSource` keeps working. The SQL, TCriteria and ALinq visitors refuse the leaf with their "non translatable" exception. State machine guards stay pure: a use case resolves the data before sending the event. Since v2.6.0 non-HTTP sources can be fetched concurrently too, through the hook of [example 16.1](deferred.md) (`IDeferredDataSource` and `IStageTransport`); the satellite package `antevemus/aspecification-revolt` (Fibers/Revolt) is the planned implementation.

Since v2.5.0 a source that submits a request and reads its result later (`AsyncDataSource`, with a store of tickets) answers a datum not ready yet as a typed evaluation error (`DataPendingException`, `isPending()`): never approved nor refused, submitted at most once per request, nothing waits; see example 22.2.

### 16.2. Reason and retry delay of a failed HTTP call (Module 46)

Since v2.12.0 a failed HTTP call says why and for how long the provider asked to wait, without exposing the body of the response. `DataFetchException::getRetryAfter()` is the delay in seconds, read from `retry-after-ms` (OpenAI, Azure) or from `Retry-After` (seconds, or an HTTP-date measured from the `date` of the response), with or without anything configured. `getReason()` is a short code given by the source's `classifyError(int $status, array $headers, string $body)`: called only for a status outside 2xx, it answers a code (`/^[a-z0-9_.-]{1,64}$/`), an `HttpErrorClassification` (a code and/or a delay read from the body, which wins over the header, for a provider that puts it there) or null. This is what an LLM gateway needs to decide between waiting, retrying and switching provider: the same 429 is "slow down" or "out of quota" depending on the body.

```php
use Antevemus\ASpecification\Resolution\DataRequest;
use Antevemus\ASpecification\Resolution\Exceptions\DataFetchException;
use Antevemus\ASpecification\Resolution\HttpDataSource;

$llmUrl = 'https://llm.example.com';               // owned by the source, never by the candidate

$completion = new HttpDataSource(
    baseUrl: $llmUrl,
    path: '/v1/chat/completions',
    method: 'POST',
    headers: ['Authorization' => 'Bearer llm-key', 'Content-Type' => 'application/json'],
    body: fn(array $p): string => $p['payload'],
    timeout: 60.0,
    // Answer from a closed list: the code reaches the logs, the body never does
    classifyError: function (int $status, array $headers, string $body): ?string {
        $code = (string) (json_decode($body, true)['error']['code'] ?? '');

        return match (true) {
            $code === 'insufficient_quota' => 'insufficient_quota',   // a 429 that waiting does not fix
            $status === 429 => 'rate_limit',
            $status >= 500 => 'server',
            default => null,
        };
    },
);

try {
    $completion->fetch(new DataRequest('llm.chat', ['payload' => '{"model":"m","messages":[]}']));
} catch (DataFetchException $e) {                  // the provider answers 429 with Retry-After: 2
    $e->getStatusCode();                           // 429
    $e->getReason();                               // 'rate_limit'
    $e->getRetryAfter();                           // 2.0
    $e->getMessage();                              // 'Data source "llm.chat" answered with HTTP status 429 (reason: rate_limit, retry after 2.000 s).'
}
```

Only validated values reach the exception and its message: the code and the number. Without a reason and a delay the message is the one of 2.11. A classifier that throws or answers anything else does not change the failure: it stays the HTTP status, without a reason, and the cause goes as the previous exception (the value answered is never repeated). The core still never retries: what to do with the delay (wait, retry with backoff, move to a fallback provider) is the caller's decision. A source of its own (`IHttpDataSource`) can reuse the pieces: `RetryAfter::fromHeaders($headers)` and `DataFetchException::httpStatus($source, $status, $reason, $retryAfter)`.

### 16.3. Persistent connections between requests (Module 56)

Since v2.21.0 an HTTP source can keep its connection from one request to the next. Without it, every batch of a resolution (and every `fetch()`) pays the DNS lookup, the TCP connection and the TLS handshake again, because PHP closes every curl handle at the end of the request. With `persistentConnectionLifetime`, from PHP 8.5 on, the calls of the source go through the one persistent share handle of the process (`curl_share_init_persistent()`), and the next calls of the same worker, in this request or a later one, reuse the DNS answer, the TLS session and the open connection. It is off by default and turned on per source.

```php
use Antevemus\ASpecification\Resolution\DataRequest;
use Antevemus\ASpecification\Resolution\HttpDataSource;

$ratesUrl = 'https://rates.example.com';           // owned by the source, never by the candidate

$rates = new HttpDataSource(
    baseUrl: $ratesUrl,
    path: '/v1/rates/{currency}',
    timeout: 2.0,
    // From PHP 8.5 on: DNS, TLS session and connection kept by the worker, reused for up to 60 s
    persistentConnectionLifetime: HttpDataSource::DEFAULT_CONNECTION_LIFETIME,
);

HttpDataSource::supportsPersistentConnections();   // false below PHP 8.5: the source works the same, without reuse

$rates->fetch(new DataRequest('rates', ['currency' => 'EUR']));   // first call of the worker: DNS, TCP and TLS
$rates->fetch(new DataRequest('rates', ['currency' => 'USD']));   // from PHP 8.5 on, through the same connection
```

- **When to turn it on:** a source called often, by a long-running worker (PHP-FPM, a queue consumer), whose latency is mostly the connection and the handshake: a scoring or pricing API called on every request. A source called once in a while gains nothing.
- **What is shared:** only DNS answers, TLS sessions and connections. Never cookies (PHP refuses them in a persistent handle) nor anything else that carries a user's data. Headers, body and authentication are sent by each call, as before, so a connection reused by another request never carries the previous request's credentials. The library uses no authentication bound to the connection (NTLM, Negotiate); whoever extends the transport must not add it to a call with this option.
- **The maximum age:** the value is how many seconds a connection may be reused (`CURLOPT_MAXLIFETIME_CONN`); past it, the next call opens a new one. Without an age a connection could stay forever on the old address of a service whose DNS changed. `HttpDataSource::DEFAULT_CONNECTION_LIFETIME` (60 s) is a sensible start; libcurl still closes a connection idle for longer than its own limit.
- **In a long-running worker:** the handle lives as long as the process, one per FPM worker. Each worker keeps its few connections open between requests, within the connection cache of libcurl and the maximum age; the servers called see those idle connections.
- **Below PHP 8.5** the function does not exist: the option has no effect and raises nothing, the calls go out as without it. `supportsPersistentConnections()` tells which case runs, to log it or to check it at startup.

The option lives in the call (`HttpCall::$persistentConnectionLifetime`), so a batch can mix sources with and without it, each call deciding for itself, and a source of its own (`IHttpDataSource`) turns it on by passing the number to the `HttpCall` it builds. Every other option of the transport is unchanged: redirects are not followed, only `http` and `https`, the path as built, the time limit per transfer.
