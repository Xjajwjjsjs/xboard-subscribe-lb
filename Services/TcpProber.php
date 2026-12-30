<?php

namespace Plugin\SubscribeLb\Services;

/**
 * 限制在途连接数。每个连接单独计时，完成后立即补位。
 * TCP 建连或可选的 TLS 校验只代表面板到入口的可达性。
 */
final class TcpProber
{
    private const CONCURRENCY = 128;

    /**
     * @param array<int|string, array{host: string, port: int, tls_peer_name?: string}> $targets
     * @return array<int|string, array{ok: bool, ms: ?int, error: ?string}>
     * @throws \RuntimeException 本地资源或等待机制异常，本轮结果不可用于判定成员离线。
     */
    public static function probe(array $targets, float $timeout = 4.0, ?array &$stats = null): array
    {
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException('Invalid probe timeout');
        }
        $begin = hrtime(true);
        $seen = $owners = $resolved = $queue = $results = [];
        foreach ($targets as $key => $target) {
            $host = trim((string) $target['host']);
            $port = (int) $target['port'];
            $peer = $target['tls_peer_name'] ?? null;
            // 只复用本轮完全相同的检查，明文 TCP、不同 TLS 身份各自独立。
            $identity = serialize([$host, $port, $peer]);
            $owners[$key] = $seen[$identity] ??= $key;
            if ($owners[$key] !== $key) {
                continue;
            }
            if ($port < 1 || $port > 65535) {
                $results[$key] = self::failure('port');
                continue;
            }
            // 先做同步解析，避免 DNS 等待占用在途连接的超时预算。
            $ip = $resolved[$host] ??= filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                $results[$key] = self::failure('dns');
                continue;
            }
            $addr = (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':' . $port;
            $queue[] = [$key, $addr, $peer];
        }
        $unique = count($seen);
        unset($seen, $resolved);
        $peak = self::run($queue, $timeout, $results);
        $stats = ['targets' => count($targets), 'unique' => $unique, 'peak' => $peak,
            'ms' => (int) round((hrtime(true) - $begin) / 1e6)];
        $out = [];
        foreach ($owners as $key => $owner) {
            $out[$key] = $results[$owner];
        }
        return $out;
    }

    private static function run(array $queue, float $timeout, array &$results): int
    {
        $sockets = $started = $tls = $handshaking = [];
        $i = $peak = $selectFailures = 0;
        $budget = max(1, (int) round($timeout * 1e9));
        try {
            while (isset($queue[$i]) || $sockets) {
                while (isset($queue[$i]) && count($sockets) < self::CONCURRENCY) {
                    [$key, $addr, $peer] = $queue[$i++];
                    $context = $peer === null ? null : stream_context_create(['ssl' => [
                        'peer_name' => $peer,
                        'verify_peer' => true,
                        'verify_peer_name' => true,
                    ]]);
                    $errno = 0;
                    $errstr = '';
                    $at = hrtime(true);
                    $socket = @stream_socket_client('tcp://' . $addr, $errno, $errstr, $timeout,
                        STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $context);
                    if ($socket === false) {
                        self::checkLocalError($errno);
                        $results[$key] = self::failure('connect: ' . ($errstr ?: $errno));
                        continue;
                    }
                    $sockets[$key] = $socket;
                    if (!stream_set_blocking($socket, false)) {
                        throw new \RuntimeException('TCP probe: nonblocking mode unavailable');
                    }
                    $started[$key] = $at;
                    if ($peer !== null) {
                        $tls[$key] = true;
                    }
                }
                if (!$sockets) {
                    break;
                }
                $peak = max($peak, count($sockets));
                // 插入顺序就是到期顺序。握手与 TCP 共用该连接的预算。
                $remaining = max(0, reset($started) + $budget - hrtime(true));
                $usec = (int) ceil($remaining / 1000);
                $read = array_intersect_key($sockets, $handshaking);
                $write = array_diff_key($sockets, $handshaking);
                $except = null;
                $n = @stream_select($read, $write, $except, intdiv($usec, 1000000), $usec % 1000000);
                if ($n === false) {
                    // 信号可能打断等待。持续失败时丢弃整轮，不能把本机故障算成远端超时。
                    if (++$selectFailures > 1) {
                        throw new \RuntimeException('TCP probe: stream_select failed twice; check local file descriptors');
                    }
                    continue;
                }
                $selectFailures = 0;
                $now = hrtime(true);
                foreach ($sockets as $key => $socket) {
                    if ($now - $started[$key] >= $budget) {
                        $error = isset($handshaking[$key]) ? 'tls: timeout' : 'timeout';
                    } elseif (!isset($write[$key]) && !isset($read[$key])) {
                        continue;
                    } else {
                        $error = isset($handshaking[$key]) ? null : self::socketError($socket);
                        if ($error === null && isset($tls[$key])) {
                            $handshaking[$key] = true;
                            $ok = @stream_socket_enable_crypto($socket, true,
                                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
                            if ($ok === 0) {
                                continue;
                            }
                            if ($ok === false) {
                                $error = 'tls: handshake or verification failed';
                            }
                        }
                    }
                    $results[$key] = $error === null
                        ? ['ok' => true, 'ms' => (int) round((hrtime(true) - $started[$key]) / 1e6), 'error' => null]
                        : self::failure($error);
                    @fclose($socket);
                    unset($sockets[$key], $started[$key], $tls[$key], $handshaking[$key]);
                }
            }
        } finally {
            foreach ($sockets as $socket) {
                @fclose($socket);
            }
        }
        return $peak;
    }

    private static function failure(string $error): array
    {
        return ['ok' => false, 'ms' => null, 'error' => $error];
    }

    private static function checkLocalError(int $errno): void
    {
        // PHP 可能在创建套接字前失败并返回 0。未装 sockets 时按 Linux errno 处理。
        static $local = null;
        $local ??= [
            0, defined('SOCKET_ENOMEM') ? SOCKET_ENOMEM : 12,
            defined('SOCKET_ENFILE') ? SOCKET_ENFILE : 23,
            defined('SOCKET_EMFILE') ? SOCKET_EMFILE : 24,
            defined('SOCKET_ENOBUFS') ? SOCKET_ENOBUFS : 105,
            defined('SOCKET_EADDRNOTAVAIL') ? SOCKET_EADDRNOTAVAIL : 99,
            defined('SOCKET_EADDRINUSE') ? SOCKET_EADDRINUSE : 98,
        ];
        if (in_array($errno, $local, true)) {
            throw new \RuntimeException('TCP probe: local socket resource error ' . $errno);
        }
    }

    /** 非阻塞 connect 完成后取 SO_ERROR；没有 sockets 扩展时退回 getpeername 判断 */
    private static function socketError($stream): ?string
    {
        if (function_exists('socket_import_stream')) {
            $sock = @socket_import_stream($stream);
            if ($sock !== false && $sock !== null) {
                $err = @socket_get_option($sock, SOL_SOCKET, SO_ERROR);
                if ($err === 0) {
                    return null;
                }
                if (is_int($err)) {
                    self::checkLocalError($err);
                    return 'connect: ' . socket_strerror($err);
                }
            }
        }
        return @stream_socket_get_name($stream, true) === false ? 'connect: refused' : null;
    }
}
