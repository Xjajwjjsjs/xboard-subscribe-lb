<?php
// Run with php tests/probe.php. No network: all sockets are local pairs.
namespace Plugin\SubscribeLb\Services;

require dirname(__DIR__) . '/Services/TcpProber.php';

function expect($value, string $message): void
{
    if (!$value) {
        throw new \RuntimeException($message);
    }
}

function stream_socket_client($uri, &$errno, &$errstr, ...$args)
{
    global $opened, $scenario, $pairs;
    ++$opened;
    if ($scenario === 'exhaust' && $opened === 4) {
        $errno = 24;
        return false;
    }
    if ($scenario === 'refused') {
        $errno = 111;
        $errstr = 'refused';
        return false;
    }
    $pair = \stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair !== false, 'could not create test pair');
    if (isset($args[2])) {
        stream_context_set_option($pair[0], stream_context_get_options($args[2]));
    }
    $pairs[] = $pair[0];
    fclose($pair[1]);
    return $pair[0];
}

function stream_select(&$read, &$write, &$except, $seconds, $microseconds)
{
    global $scenario, $calls, $opened, $max, $firstWaiting;
    ++$calls;
    $max = max($max, count($read) + count($write));
    if ($scenario === 'select' || ($scenario === 'interrupt' && $calls === 1)) {
        return false;
    }
    if ($scenario === 'slow' && isset($write['slow'])) {
        if ($opened > 128) {
            $firstWaiting = true;
        }
        unset($write['slow']);
        if (!$write) {
            usleep($seconds * 1000000 + $microseconds);
            return 0;
        }
    }
    return \stream_select($read, $write, $except, $seconds, $microseconds);
}

function stream_socket_enable_crypto($socket, $enable, $method)
{
    $name = stream_context_get_options($socket)['ssl']['peer_name'] ?? '';
    return $name === 'good.test';
}

function beginTest(string $case): void
{
    global $scenario, $opened, $calls, $max, $pairs, $firstWaiting;
    foreach ($pairs ?? [] as $pair) {
        expect(!is_resource($pair), 'leaked socket');
    }
    $pairs = [];
    $scenario = $case;
    $opened = $calls = $max = 0;
    $firstWaiting = false;
}

$target = ['host' => '8.8.8.8', 'port' => 443];
beginTest('empty');
expect(TcpProber::probe([]) === [], 'empty set');
beginTest('unique');
$targets = array_map(fn($p) => ['host' => $target['host'], 'port' => $p], range(1, 5500));
$results = TcpProber::probe($targets, 4.0, $stats);
expect(count(array_filter($results, fn($v) => $v['ok'])) === 5500, 'large set');
expect($opened === 5500 && $max === 128 && $stats['peak'] === 128, 'bound');
beginTest('identity');
$targets = ['first' => $target, 7 => $target, 0 => $target + ['tls_peer_name' => 'good.test'],
    'bad' => $target + ['tls_peer_name' => 'wrong.test'], 'third' => $target,
    800 => $target + ['tls_peer_name' => 'good.test'], 'port' => ['host' => '8.8.8.8', 'port' => 0]];
$results = TcpProber::probe($targets, 1, $stats);
expect(array_keys($targets) === array_keys($results), 'member keys/order');
expect($opened === 3 && $stats['unique'] === 4, 'TCP and TLS identities');
expect($results[7]['ok'] && $results[7] === $results['third'] && $results['first'] === $results[7], 'TCP aliases');
expect($results[0]['ok'] && $results[800] === $results[0] && !$results['bad']['ok'], 'TLS aliases');
expect($results['port']['error'] === 'port', 'invalid port');
beginTest('slow');
$targets = ['slow' => $target];
for ($i = 1; $i <= 300; ++$i) {
    $targets['member-' . $i] = ['host' => $target['host'], 'port' => $i];
}
$results = TcpProber::probe($targets, 0.25);
expect($firstWaiting && $results['slow']['error'] === 'timeout', 'rolling replacement');
expect(count(array_filter($results, fn($v) => $v['ok'])) === 300, 'independent timeouts');
beginTest('interrupt');
expect(TcpProber::probe([$target])[0]['ok'] && $calls === 2, 'interrupted select');
beginTest('refused');
expect(TcpProber::probe([$target])[0]['error'] === 'connect: refused', 'remote refusal');
foreach (['exhaust', 'select'] as $case) {
    beginTest($case);
    $aborted = false;
    try {
        TcpProber::probe($targets);
    } catch (\RuntimeException $e) {
        $aborted = str_starts_with($e->getMessage(), 'TCP probe:');
    }
    expect($aborted, 'local error must abort this round');
}
beginTest('done');
echo "TCP probe tests passed\n";
