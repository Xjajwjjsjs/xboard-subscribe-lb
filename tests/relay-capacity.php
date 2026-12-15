<?php

use Plugin\SubscribeLb\Services\{MachineLoadPreference, MemberPool};

foreach (['HealthEvaluator', 'RelayRoutePolicy', 'MemberPool', 'WeightedChoice', 'MachineLoadPreference'] as $class) {
    require dirname(__DIR__) . "/Services/$class.php";
}

// One origin per machine. More aliases of an origin must not add capacity.
$now = time();
$inventory = $members = $servers = [];
$rates = [10 => 1000, 20 => 1000, 30 => 3000];
foreach ($rates as $mid => $rate) {
    $addresses = [];
    $parent = 1000 + $mid;
    $servers[$parent] = ['id' => $parent, 'machine_id' => $mid, 'enabled' => true];
    $addressCount = $mid === 30 ? 30 : 10;
    for ($i = 0; $i < $addressCount; $i++) {
        $id = count($members) + 1;
        $addresses[] = $host = "192.0.2.$id";
        $servers[$id] = ['id' => $id, 'parent_id' => $parent, 'host' => $host, 'enabled' => true];
        $members[] = ['server_id' => $id, 'status' => 'active', 'weight' => 1];
    }
    $inventory['machines'][$mid] = ['country' => 'JP', 'state' => 'active', 'addresses' => $addresses,
        'capacity_mbps' => $rate, 'bandwidth_mode' => 'combined'];
}

$file = tempnam(sys_get_temp_dir(), 'relay-capacity-');
$samples = tempnam(sys_get_temp_dir(), 'relay-load-');
putenv('XBOARD_LB_RELAY_INVENTORY=' . $file);
putenv('XBOARD_LB_CONNECTION_SAMPLES=' . $samples);
try {
    file_put_contents($file, json_encode($inventory, JSON_THROW_ON_ERROR));
    $group = ['health_mode' => 'none', 'strategy_options' => json_encode([
        'relay_destination' => ['country' => 'JP', 'area' => 'asia'],
    ], JSON_THROW_ON_ERROR)];
    $pool = MemberPool::build($group, $members, $servers, $now);
    $capacity = $pool->relayPolicy->capacities();
    $draw = static function (string $label, array $limits, array $traffic, array $expected)
        use ($pool, $servers, $now, $samples): void {
        $rows = [];
        foreach ($traffic as $mid => [$rx, $tx, $tcp]) {
            foreach ([121, 61, 1] as $age) {
                $rows[$mid][] = ['at' => $now - $age, 'rx_mbps' => $rx, 'tx_mbps' => $tx, 'established' => $tcp];
            }
        }
        file_put_contents($samples, json_encode($rows, JSON_THROW_ON_ERROR));
        $policy = new MachineLoadPreference();
        $counts = array_fill_keys(array_keys($expected), 0);
        $trials = 16000;
        for ($i = 0; $i < $trials; $i++) {
            $ids = $policy->choose($pool, $pool->candidates, $servers, $limits, $now);
            $counts[$pool->entries[$ids[0]]['ingress_machine_id']]++;
        }
        foreach ($expected as $mid => $share) {
            if (abs($counts[$mid] / $trials - $share) > 0.02) {
                throw new RuntimeException($label . ' ' . json_encode($counts));
            }
        }
        echo $label, ' ', json_encode($counts), "\n";
    };
    $balanced = [10 => [125, 125, 1000], 20 => [125, 125, 1000], 30 => [375, 375, 3000]];
    $shares = [10 => 0.2, 20 => 0.2, 30 => 0.6];
    $draw('Equal load per Mbps', $capacity, $balanced, $shares);
    $draw('No telemetry', $capacity, [], $shares);
    $busy = $balanced;
    $busy[30] = [1350, 1350, 3000];
    $draw('Busy combined link', $capacity, $busy, [10 => 0.3125, 20 => 0.3125, 30 => 0.375]);
    $draw('Partial inventory', array_diff_key($capacity, [20 => true]), [], array_fill_keys(array_keys($rates), 1 / 3));
    $capacity[30]['mbps'] = 1000;
    $draw('Equal capacity despite extra IPs', $capacity, [], array_fill_keys(array_keys($rates), 1 / 3));
} finally {
    unlink($file);
    unlink($samples);
    putenv('XBOARD_LB_RELAY_INVENTORY');
    putenv('XBOARD_LB_CONNECTION_SAMPLES');
}
