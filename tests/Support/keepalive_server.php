<?php

declare(strict_types=1);

/**
 * keepalive_server.php - The process behind KeepAliveHttpServer (forward 071, 2.21.0).
 *
 * A plain HTTP/1.1 server on 127.0.0.1:<argv[1]> that keeps every connection open (keep-alive) and serves
 * several at once through stream_select(). Every response is `{"connection": <n>, "accepted": <m>}`: the
 * number of the TCP connection the request came through (1 for the first one accepted) and how many were
 * accepted so far, so a test sees whether a request reused a connection or opened a new one. The readiness
 * probe of KeepAliveHttpServer::start() is a connection too; the numbers are labels, compared with each other.
 *
 * @version    2.21.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\Support
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */

$port = (int) ($argv[1] ?? 0);
$server = stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $error);
if ($server === false) {
    exit(1);
}
stream_set_blocking($server, false);

/** @var array<int, resource> $clients */
$clients = [];
/** @var array<int, string> $buffers */
$buffers = [];
/** @var array<int, int> $numbers */
$numbers = [];
$accepted = 0;

while (true) {
    $read = array_values($clients);
    $read[] = $server;
    $write = null;
    $except = null;
    if (@stream_select($read, $write, $except, null) === false) {
        continue;
    }
    foreach ($read as $socket) {
        if ($socket === $server) {
            $client = @stream_socket_accept($server, 0);
            if ($client === false) {
                continue;
            }
            stream_set_blocking($client, false);
            $accepted++;
            $id = get_resource_id($client);
            $clients[$id] = $client;
            $buffers[$id] = '';
            $numbers[$id] = $accepted;
            continue;
        }

        $id = get_resource_id($socket);
        $chunk = @fread($socket, 65536);
        if ($chunk === false || ($chunk === '' && feof($socket))) {
            @fclose($socket);
            unset($clients[$id], $buffers[$id], $numbers[$id]);
            continue;
        }
        $buffers[$id] .= $chunk;
        while (($end = strpos($buffers[$id], "\r\n\r\n")) !== false) {
            $head = substr($buffers[$id], 0, $end);
            $length = preg_match('/^content-length:\s*(\d+)/im', $head, $match) === 1 ? (int) $match[1] : 0;
            if (strlen($buffers[$id]) < $end + 4 + $length) {
                break;
            }
            $buffers[$id] = (string) substr($buffers[$id], $end + 4 + $length);
            $body = json_encode(['connection' => $numbers[$id], 'accepted' => $accepted]);
            @fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen((string) $body)
                . "\r\nConnection: keep-alive\r\n\r\n" . $body);
        }
    }
}
