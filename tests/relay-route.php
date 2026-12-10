<?php

use Plugin\SubscribeLb\Services\{HealthEvaluator, MachineLoadPreference, MemberPool, RelayRoutePolicy, WeightedChoice};

foreach (['HealthEvaluator', 'RelayRoutePolicy', 'MemberPool', 'WeightedChoice', 'MachineLoadPreference'] as $class) {
    require dirname(__DIR__) . "/Services/$class.php";
}

function ensure(bool $condition, string $name): void
{
    if (!$condition) {
        throw new RuntimeException($name);
    }
}

function fleet(string $country, array $addresses, string $status = 'active'): array
{
    return [
        'country' => $country,
        'addresses' => $addresses,
        'state' => $status,
        'capacity_mbps' => 1000,
        'bandwidth_mode' => $country === 'US' ? 'duplex' : 'combined',
    ];
}

$config = [
    'rules' => [
        'local_only_destinations' => ['JP'],
        'ingress_area_denials' => ['SG' => ['americas', 'europe']],
    ],
    'machines' => [
        10 => fleet('JP', ['192.0.2.10', '192.0.2.11']),
        20 => fleet('SG', ['192.0.2.20']),
        30 => fleet('US', ['192.0.2.30']),
        40 => fleet('JP', ['192.0.2.40'], 'retiring'),
        50 => fleet('JP', ['192.0.2.50']),
    ],
];
$render = static fn ($id, $host, $parent = null, $machine = null) =>
    ['id' => $id, 'host' => $host, 'parent_id' => $parent, 'machine_id' => $machine, 'enabled' => true, 'sort' => 1];
$servers = [
    1 => $render(1, '192.0.2.10', 91),
    2 => $render(2, '192.0.2.20', 91),
    3 => $render(3, '192.0.2.30', 91),
    4 => $render(4, '192.0.2.40', 91),
    5 => $render(5, '192.0.2.11', 92),
    6 => $render(6, '192.0.2.50', 91),
    7 => $render(7, 'unregistered.example.test', 91),
    91 => $render(91, '198.51.100.1', null, 70),
    92 => $render(92, '192.0.2.20', null, 20),
];
$membership = array_map(fn ($i) => [
    'server_id' => $i, 'status' => 'active', 'health_override' => $i === 2 ? 'up' : null, 'weight' => 1,
], range(1, 7));
$fixture = tempnam(sys_get_temp_dir(), 'relay-policy-');
file_put_contents($fixture, json_encode($config, JSON_THROW_ON_ERROR));
putenv('XBOARD_LB_RELAY_INVENTORY='.$fixture);
$group = static fn ($country, $area) => [
    'health_mode' => 'none',
    'strategy_options' => json_encode(['relay_destination' => ['country' => $country, 'area' => $area]], JSON_THROW_ON_ERROR),
];
try {
    $now = time();
    foreach (['FR'=>'europe','US'=>'americas'] as $country => $area) {
        $pool = MemberPool::build($group($country,$area), $membership, $servers, $now);
        ensure($pool->candidates === [1,3,6], 'Western candidate routing');
        ensure(!$pool->keepable(2) && !$pool->keepable(5), 'Prohibited ingress or intermediate carrier');
        ensure(!$pool->keepable(4) && !$pool->keepable(7), 'Retired or unregistered ingress');
    }
    $jp = MemberPool::build($group('JP','asia'), $membership, $servers, $now);
    ensure($jp->candidates === [1,6], 'Japan only uses Japanese ingress');
    $ph = MemberPool::build($group('PH','asia'), $membership, $servers, $now);
    ensure($ph->candidates === [1,2,3,5,6], 'Any active relay may serve other eligible regions');
    $members = $membership;
    $members[0]['health_override'] = 'down';
    $jp = MemberPool::build($group('JP','asia'), $members, $servers, $now);
    ensure($jp->candidates === [6] && !$jp->keepable(1), 'External IP block remains a hard exclusion');
    $sg = new RelayRoutePolicy(['country'=>'SG','area'=>'asia'], $config);
    ensure($sg->preference(20) > $sg->preference(10), 'Local preference');
    $timed = new RelayRoutePolicy(['country'=>'GB','area'=>'europe','path_rtt_ms'=>[10=>380,30=>800]], $config);
    ensure($timed->preference(10) > $timed->preference(30), 'Measured end-to-end RTT preference');
    ensure($timed->preference(50) === $timed->preference(30), 'Unmeasured relay does not outrank measured paths');
    $stale = new RelayRoutePolicy(['country'=>'GB','area'=>'europe','path_rtt_ms'=>[10=>380,30=>800],
        'path_rtt_checked_at'=>time()-22000],$config);
    ensure($stale->preference(10) === $stale->preference(30), 'Expired route samples are ignored');
    $legacy = MemberPool::build(['health_mode'=>'none'], $membership, $servers, $now);
    ensure(count($legacy->candidates) === count($membership), 'Optional inventory does not change legacy selection');
    echo "Relay route tests passed\n";
} finally {
    unlink($fixture);
    putenv('XBOARD_LB_RELAY_INVENTORY');
}
