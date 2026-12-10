<?php

namespace Illuminate\Support\Facades {
    class DB
    {
        public static array $samples = [];

        public static function table(string $name): object
        {
            if ($name !== 'v2_server_machine_load_history') {
                throw new \RuntimeException('Unexpected telemetry source');
            }
            return new class {
                private array $machines;
                private array $window;

                public function whereIn(string $field, array $machines): self
                {
                    $this->machines = $machines;
                    return $this;
                }

                public function whereBetween(string $field, array $window): self
                {
                    $this->window = $window;
                    return $this;
                }

                public function orderBy(string $field): self
                {
                    return $this;
                }

                public function get(array $columns): array
                {
                    return array_filter(DB::$samples, fn ($r) => in_array($r->machine_id, $this->machines, true)
                        && $r->recorded_at >= $this->window[0] && $r->recorded_at <= $this->window[1]);
                }
            };
        }
    }
}

namespace {
    use Illuminate\Support\Facades\DB;
    use Plugin\SubscribeLb\Services\MachineLoadPreference;
    use Plugin\SubscribeLb\Services\MemberPool;

    foreach (['HealthEvaluator', 'MemberPool', 'WeightedChoice', 'MachineLoadPreference'] as $class) {
        require dirname(__DIR__) . "/Services/$class.php";
    }

    function expect(bool $result, string $message): void
    {
        if (!$result) {
            throw new RuntimeException($message);
        }
    }

    function band(int $now, int $machine, float $mbps, array $ages = [241, 181, 121, 61, 1]): void
    {
        foreach ($ages as $age) {
            DB::$samples[] = (object) ['machine_id' => $machine, 'recorded_at' => $now - $age,
                'net_in_speed' => $mbps * 125000, 'net_out_speed' => 0.0];
        }
    }

    function draw(MemberPool $pool, array $servers, array $limits, int $now, int $iterations): array
    {
        $preference = new MachineLoadPreference();
        $selection = [1 => 0, 2 => 0, 3 => 0];
        for ($i = 0; $i < $iterations; $i++) {
            $choice = $preference->choose($pool, $pool->candidates, $servers, $limits, $now);
            expect(count($choice) === 1, 'One ingress machine must be chosen');
            $selection[$choice[0]]++;
        }
        return $selection;
    }

    $now = 1800000030;
    $limits = MachineLoadPreference::parseCapacityLines("101=1000\r\n\n202 = 1000");
    expect($limits === [101 => 1000, 202 => 1000], 'Capacity input');
    expect(MachineLoadPreference::parseCapacityLines('') === [], 'Opt-out');
    foreach (["101=1000\n101=2000", '101=1000', "101=1000\n202=0"] as $invalid) {
        try {
            MachineLoadPreference::parseCapacityLines($invalid);
            throw new RuntimeException('Invalid capacity accepted');
        } catch (InvalidArgumentException) {
        }
    }

    $servers = [1 => ['id' => 1, 'machine_id' => 101],
        2 => ['id' => 2, 'parent_id' => 22], 22 => ['id' => 22, 'machine_id' => 202],
        3 => ['id' => 3, 'machine_id' => 303]];
    $members = array_map(fn ($id) => ['server_id' => $id, 'status' => 'active', 'weight' => 1], [1, 2, 3]);
    $group = ['health_mode' => 'none'];
    $pool = MemberPool::build($group, $members, $servers, $now);
    $sampleFile = tempnam(sys_get_temp_dir(), 'lb-load-test-');
    putenv('XBOARD_LB_CONNECTION_SAMPLES=' . $sampleFile);

    try {
        expect((new MachineLoadPreference())->choose($pool, $pool->candidates, $servers, $limits, $now) === [], 'No telemetry fallback');
        band($now, 101, 930);
        band($now, 202, 310);
        $bw = draw($pool, $servers, $limits, $now, 2400);
        expect($bw[2] > $bw[1] * 1.8, 'Bandwidth favors the lower load machine');
        expect($bw[3] > 690 && $bw[3] < 910, 'Entries outside policy retain their original share');

        DB::$samples = [];
        band($now, 101, 300);
        band($now, 202, 300, [241, 181, 121, 61]);
        band($now, 202, 999, [1]);
        expect((new MachineLoadPreference())->choose($pool, $pool->candidates, $servers, $limits, $now) === [], 'One-minute spike is ignored');

        $samples = [];
        foreach ([101 => 90000, 202 => 1000] as $machine => $established) {
            $samples[$machine] = array_map(fn ($age) => ['at' => $now - $age, 'established' => $established], [121, 61, 1]);
        }
        file_put_contents($sampleFile, json_encode($samples, JSON_THROW_ON_ERROR));
        $conn = draw($pool, $servers, $limits, $now, 5000);
        expect($conn[2] > $conn[1] * 1.13, 'Live established connections contribute independently');

        DB::$samples = [];
        band($now, 101, 920);
        band($now, 202, 310);
        $combined = draw($pool, $servers, $limits, $now, 2500);
        expect($combined[2] > $combined[1] * 2.4, 'Both signals favor the quieter machine');

        $interfaceSamples = $samples;
        foreach ([101 => 290, 202 => 930] as $machine => $rate) {
            foreach ($interfaceSamples[$machine] as &$row) {
                $row['rx_mbps'] = $rate;
                $row['tx_mbps'] = $rate - 12;
            }
            unset($row);
        }
        file_put_contents($sampleFile, json_encode($interfaceSamples, JSON_THROW_ON_ERROR));
        $wan = draw($pool, $servers, $limits, $now, 2200);
        expect($wan[1] > $wan[2] * 1.5, 'Verified WAN measurements override panel counters');

        $members[1]['health_override'] = 'down';
        $blocked = MemberPool::build($group, $members, $servers, $now);
        expect($blocked->candidates === [1, 3], 'Health exclusion');
        expect((new MachineLoadPreference())->choose($blocked, $blocked->candidates, $servers, $limits, $now) === [], 'Health gate takes priority');

        DB::$samples = [];
        band($now, 101, 920, [299, 239, 179]);
        band($now, 202, 310);
        foreach ($samples[101] as &$row) {
            $row['at'] -= 180;
        }
        unset($row);
        file_put_contents($sampleFile, json_encode($samples, JSON_THROW_ON_ERROR));
        expect((new MachineLoadPreference())->choose($pool, $pool->candidates, $servers, $limits, $now) === [], 'Stale samples fall back to configured weights');
        echo json_encode(['bandwidth' => $bw, 'connections' => $conn, 'combined' => $combined, 'wan' => $wan], JSON_THROW_ON_ERROR), "\n";
    } finally {
        unlink($sampleFile);
    }
}
