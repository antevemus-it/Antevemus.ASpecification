<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Unit;

use Antevemus\ASpecification\Resolution\CurlMultiTransport;
use Antevemus\ASpecification\Resolution\DataRequest;
use Antevemus\ASpecification\Resolution\HttpCall;
use Antevemus\ASpecification\Resolution\HttpDataSource;
use Antevemus\ASpecification\Tests\Support\KeepAliveHttpServer;
use Antevemus\ASpecification\Tests\Support\ReadmeBlocks;
use Antevemus\ASpecification\Tests\TestCase;
use Closure;
use InvalidArgumentException;
use ReflectionClassConstant;
use RuntimeException;

/**
 * Module56_PersistentConnectionsTest - Forward 071 (2.21.0): the persistent connections of HttpDataSource.
 *
 * - D-01/D-06: `persistentConnectionLifetime` on HttpCall and HttpDataSource accepts null or a whole number of
 *   seconds from 1 up, is refused otherwise (by the source already at construction) and reaches the call;
 * - D-03: supportsPersistentConnections() is the presence of curl_share_init_persistent() (PHP 8.5 on);
 * - D3 / criterion 4: the share handle is created with exactly DNS, TLS session and connection, never a cookie;
 * - criterion 1 / D1: without the option, every call opens its own connection, as before;
 * - from PHP 8.5 on, against a keep-alive server that numbers its connections (tests/Support/KeepAliveHttpServer.php):
 *   the second batch reuses the connection of the first (criterion 2), two sources share the one handle of the
 *   process (D-02), a batch mixing calls with and without the option decides per call, and once the maximum
 *   age has passed the next batch opens a new connection (D6, criterion 7);
 * - below PHP 8.5 (criterion 3): with the option on, the calls go out the same, nothing is reused and no
 *   warning nor error is raised;
 * - D-10: example 16.3 of the documentation (identical in EN and pt-BR, except comments) runs as written.
 *
 * The share handle is the process's: connections made by the earlier tests of the same process stay in it.
 * Every assertion compares connection numbers of the server started here, so they never interfere.
 *
 * @version    2.21.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\Unit
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class Module56_PersistentConnectionsTest extends TestCase
{
    private KeepAliveHttpServer $server;

    public function run(): void
    {
        $this->testCallAcceptsOnlyNullOrPositiveSeconds();
        $this->testSourceValidatesAtConstructionAndHandsTheOptionToTheCall();
        $this->testAvailabilityAndDefaultLifetime();
        $this->testShareOptionsAreFixedAndNeverCookies();
        $this->testExample16_3BlocksAreTheSameInBothLanguages();

        $this->server = new KeepAliveHttpServer();
        $this->server->start();

        try {
            $this->testWithoutTheOptionEveryCallOpensItsOwnConnection();
            if (HttpDataSource::supportsPersistentConnections()) {
                $this->testSecondBatchReusesTheConnection();
                $this->testTwoSourcesShareTheOneHandleOfTheProcess();
                $this->testBatchMixingCallsDecidesPerCall();
                $this->testMaximumAgeOpensANewConnection();
            } else {
                $this->testBelowPhp85TheOptionChangesNothing();
            }
            $this->testExample16_3RunsAsWritten();
        } finally {
            $this->server->stop();
        }
    }

    // ==========================================
    // Fixture
    // ==========================================

    /**
     * A source on the keep-alive server whose value is the number of the connection the call went through.
     */
    private function source(?int $lifetime): HttpDataSource
    {
        return new HttpDataSource(
            baseUrl: $this->server->baseUrl(),
            path: '/n/{id}',
            parse: static fn(int $status, array $headers, string $body): int => (int) json_decode($body, true)['connection'],
            timeout: 5.0,
            persistentConnectionLifetime: $lifetime,
        );
    }

    private function connectionOf(HttpDataSource $source, string $id = '1'): int
    {
        return (int) $source->fetch(new DataRequest('keepalive', ['id' => $id]));
    }

    /**
     * Runs $fn and fails on any warning, notice or deprecation raised while it runs.
     */
    private function withoutDiagnostics(string $label, Closure $fn): mixed
    {
        $raised = [];
        set_error_handler(static function (int $level, string $message) use (&$raised): bool {
            $raised[] = $message;

            return true;
        });
        try {
            $result = $fn();
        } finally {
            restore_error_handler();
        }
        $this->assertEquals([], $raised, "{$label}: no warning, notice nor deprecation");

        return $result;
    }

    // ==========================================
    // D-01, D-03, D-06, D3: the contract
    // ==========================================

    private function testCallAcceptsOnlyNullOrPositiveSeconds(): void
    {
        $this->assertEquals(null, (new HttpCall('GET', 'http://127.0.0.1/'))->persistentConnectionLifetime, 'off by default');
        foreach ([1, 60, 3600] as $seconds) {
            $call = new HttpCall('GET', 'http://127.0.0.1/', [], null, 5.0, $seconds);
            $this->assertEquals($seconds, $call->persistentConnectionLifetime, "{$seconds} s kept");
        }
        foreach ([0, -1, PHP_INT_MIN] as $seconds) {
            $e = $this->assertThrows(
                InvalidArgumentException::class,
                static fn() => new HttpCall('GET', 'http://127.0.0.1/', [], null, 5.0, $seconds)
            );
            $this->assertTrue(str_contains($e->getMessage(), 'persistent connection'), "{$seconds} refused with a message that names the option");
        }
    }

    private function testSourceValidatesAtConstructionAndHandsTheOptionToTheCall(): void
    {
        foreach ([0, -5] as $seconds) {
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn() => new HttpDataSource('https://api.example.com', '/x', persistentConnectionLifetime: $seconds)
            );
        }
        $request = new DataRequest('api', ['id' => '7']);
        $off = new HttpDataSource('https://api.example.com', '/x/{id}');
        $this->assertEquals(null, $off->createCall($request)->persistentConnectionLifetime, 'a source without the option makes calls without it');
        $on = new HttpDataSource('https://api.example.com', '/x/{id}', persistentConnectionLifetime: 90);
        $call = $on->createCall($request);
        $this->assertEquals(90, $call->persistentConnectionLifetime, 'the source hands its lifetime to every call');
        $this->assertEquals('https://api.example.com/x/7', $call->url, 'the rest of the call is unchanged');
    }

    private function testAvailabilityAndDefaultLifetime(): void
    {
        $this->assertEquals(60, HttpDataSource::DEFAULT_CONNECTION_LIFETIME, 'default maximum age: 60 s');
        $this->assertEquals(
            function_exists('curl_share_init_persistent'),
            HttpDataSource::supportsPersistentConnections(),
            'available exactly when curl_share_init_persistent() exists'
        );
        $this->assertEquals(
            PHP_VERSION_ID >= 80500,
            HttpDataSource::supportsPersistentConnections(),
            'PHP ' . PHP_VERSION . ': the function exists from 8.5 on'
        );
    }

    private function testShareOptionsAreFixedAndNeverCookies(): void
    {
        $options = (new ReflectionClassConstant(CurlMultiTransport::class, 'PERSISTENT_SHARE_OPTIONS'))->getValue();
        $this->assertEquals(
            [CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_SSL_SESSION, CURL_LOCK_DATA_CONNECT],
            $options,
            'DNS, TLS session and connection, in this order (another order would be another persistent handle)'
        );
        $this->assertFalse(in_array(CURL_LOCK_DATA_COOKIE, $options, true), 'never cookies');
    }

    // ==========================================
    // Criterion 1: without the option
    // ==========================================

    private function testWithoutTheOptionEveryCallOpensItsOwnConnection(): void
    {
        $source = $this->source(null);
        $first = $this->connectionOf($source);
        $second = $this->connectionOf($source);
        $this->assertTrue($second !== $first, "without the option the second call opens a new connection ({$first}, {$second})");

        $results = CurlMultiTransport::execute([
            'a' => [new HttpCall('GET', $this->server->baseUrl() . '/n/a'), 'keepalive'],
            'b' => [new HttpCall('GET', $this->server->baseUrl() . '/n/b'), 'keepalive'],
        ]);
        foreach ($results as $key => $result) {
            $this->assertTrue(is_array($result) && $result['status'] === 200, "call {$key} answered");
        }
    }

    // ==========================================
    // From PHP 8.5 on: criteria 2 and 7, D-02
    // ==========================================

    private function testSecondBatchReusesTheConnection(): void
    {
        $source = $this->source(60);
        $connections = $this->withoutDiagnostics('reuse', fn(): array => [
            $this->connectionOf($source, '1'),
            $this->connectionOf($source, '2'),
            $this->connectionOf($source, '3'),
        ]);
        $this->assertEquals(
            [$connections[0], $connections[0], $connections[0]],
            $connections,
            'the second and third batches go through the connection of the first: no new TCP connection nor handshake'
        );
    }

    private function testTwoSourcesShareTheOneHandleOfTheProcess(): void
    {
        $first = $this->connectionOf($this->source(60), 'x');
        $second = $this->connectionOf($this->source(120), 'y');
        $this->assertEquals($first, $second, 'another source, built apart, reuses the same connection: one share handle per process');
    }

    private function testBatchMixingCallsDecidesPerCall(): void
    {
        $warm = $this->connectionOf($this->source(60), 'warm');
        $results = CurlMultiTransport::execute([
            'with' => [new HttpCall('GET', $this->server->baseUrl() . '/n/with', [], null, 5.0, 60), 'keepalive'],
            'without' => [new HttpCall('GET', $this->server->baseUrl() . '/n/without'), 'keepalive'],
        ]);
        $with = is_array($results['with']) ? (int) json_decode($results['with']['body'], true)['connection'] : 0;
        $without = is_array($results['without']) ? (int) json_decode($results['without']['body'], true)['connection'] : 0;
        $this->assertEquals($warm, $with, 'the call with the option reuses the shared connection');
        $this->assertTrue($without !== $warm && $without > 0, "the call without it, in the same batch, opens its own ({$without})");
    }

    private function testMaximumAgeOpensANewConnection(): void
    {
        $source = $this->source(1);
        $first = $this->connectionOf($source, 'age1');
        $soon = $this->connectionOf($source, 'age2');
        $this->assertEquals($first, $soon, 'within the maximum age the connection is reused');
        sleep(2);
        $later = $this->connectionOf($source, 'age3');
        $this->assertTrue($later !== $first, "past the maximum age (1 s) the next batch opens a new connection ({$first}, {$later})");
        $again = $this->connectionOf($source, 'age4');
        $this->assertEquals($later, $again, 'and that new connection is the one reused next');
    }

    // ==========================================
    // Below PHP 8.5: criterion 3
    // ==========================================

    private function testBelowPhp85TheOptionChangesNothing(): void
    {
        $source = $this->source(HttpDataSource::DEFAULT_CONNECTION_LIFETIME);
        [$first, $second] = $this->withoutDiagnostics('PHP ' . PHP_VERSION, fn(): array => [
            $this->connectionOf($source, '1'),
            $this->connectionOf($source, '2'),
        ]);
        $this->assertTrue($first > 0 && $second > 0, 'both calls answered');
        $this->assertTrue($first !== $second, 'nothing is reused below PHP 8.5: the calls go out as without the option');
    }

    // ==========================================
    // D-10: example 16.3
    // ==========================================

    private function testExample16_3BlocksAreTheSameInBothLanguages(): void
    {
        $root = dirname(__DIR__, 2);
        $english = ReadmeBlocks::of($root . '/docs/en/resolution/concurrent.md', '16.3');
        $portuguese = ReadmeBlocks::of($root . '/docs/pt-BR/resolution/concurrent.md', '16.3');
        $this->assertCount(1, $english, 'one PHP block in example 16.3 (EN)');
        $this->assertCount(1, $portuguese, 'one PHP block in example 16.3 (pt-BR)');
        $this->assertEquals(ReadmeBlocks::codeTokens($english[0]), ReadmeBlocks::codeTokens($portuguese[0]), 'identical except comments');
    }

    private function testExample16_3RunsAsWritten(): void
    {
        $ratesUrl = $this->server->baseUrl();   // docs: 'https://rates.example.com'

        $rates = new HttpDataSource(
            baseUrl: $ratesUrl,
            path: '/v1/rates/{currency}',
            timeout: 2.0,
            persistentConnectionLifetime: HttpDataSource::DEFAULT_CONNECTION_LIFETIME,
        );

        HttpDataSource::supportsPersistentConnections();

        $first = $rates->fetch(new DataRequest('rates', ['currency' => 'EUR']));
        $second = $rates->fetch(new DataRequest('rates', ['currency' => 'USD']));

        if (!is_array($first) || !is_array($second)) {
            throw new RuntimeException('example 16.3: the server did not answer JSON');
        }
        $this->assertEquals(
            HttpDataSource::supportsPersistentConnections(),
            $first['connection'] === $second['connection'],
            'example 16.3: the second call reuses the connection exactly when the runtime supports it'
        );
    }
}
