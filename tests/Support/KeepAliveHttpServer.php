<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Support;

use RuntimeException;

/**
 * Local keep-alive HTTP server of Module 56 (forward 071, 2.21.0): tests/Support/keepalive_server.php on
 * 127.0.0.1:<free port>, one process that keeps every connection open and numbers them, so a test sees whether
 * a call reused a connection or opened a new one.
 *
 * Why not the server of Module 21: `php -S` answers `Connection: close` and closes the connection after each
 * request, so nothing can ever be reused through it (measured in the plan of forward 071, probe-s.php).
 *
 * The server's standard streams are redirected by `/bin/sh` (which then `exec`s PHP, so the pid is the
 * server's), as in LocalHttpServer: inside a mutant process of Infection, proc_open() with `file` descriptors
 * fails. stop() terminates the process (SIGTERM, then SIGKILL); the tests call it in a `finally`.
 *
 * @version    2.21.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\Support
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class KeepAliveHttpServer
{
    /** @var resource|null */
    private $process = null;
    private int $port = 0;

    /**
     * Starts the server on a free port and waits until it accepts connections.
     */
    public function start(): void
    {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('proc_open() is required to start the local keep-alive HTTP server.');
        }
        $this->port = self::freePort();
        $command = [
            '/bin/sh', '-c', 'exec "$0" "$@" </dev/null >/dev/null 2>&1',
            PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'display_errors=0',
            __DIR__ . '/keepalive_server.php', (string) $this->port,
        ];
        $process = proc_open($command, [], $pipes, null, ['XDEBUG_MODE' => 'off', 'PATH' => (string) getenv('PATH')]);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start the local keep-alive HTTP server.');
        }
        $this->process = $process;

        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $error, 0.2);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            if (!proc_get_status($process)['running']) {
                break;
            }
            usleep(20000);
        }
        $this->stop();

        throw new RuntimeException('The local keep-alive HTTP server did not start.');
    }

    /**
     * Terminates the server. Idempotent.
     */
    public function stop(): void
    {
        if ($this->process === null) {
            return;
        }
        @proc_terminate($this->process, 15);
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline && proc_get_status($this->process)['running']) {
            usleep(10000);
        }
        if (proc_get_status($this->process)['running']) {
            @proc_terminate($this->process, 9);
        }
        @proc_close($this->process);
        $this->process = null;
    }

    /** Base URL of the server (`http://127.0.0.1:<port>`). */
    public function baseUrl(): string
    {
        return 'http://127.0.0.1:' . $this->port;
    }

    private static function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($server === false) {
            throw new RuntimeException("Unable to find a free port: {$error}");
        }
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
