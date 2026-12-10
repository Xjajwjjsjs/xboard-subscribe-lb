<?php

namespace Plugin\SubscribeLb\Services;

use Illuminate\Support\Facades\DB;

/** For opted-in groups, the member's local carrier also serves the published ingress. */
final class MachineLoadPreference
{
    private const SAMPLE_WINDOW = 300;
    private const MAX_SAMPLE_AGE = 150;
    private const MIN_SAMPLES = 3;
    private const MIN_UTILIZATION_GAP = 0.08;
    private const MIN_HEADROOM_FACTOR = 0.30;
    private const MAX_CONNECTION_PENALTY = 0.25;

    /** @var array<int, float|null> Median traffic in Mbit/s, cached for one subscription. */
    private array $rates = [];
    private ?array $externalLoad = null;

    public static function parseCapacityLines(string $input): array
    {
        $capacities = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($input)) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (!preg_match('/^\s*([1-9][0-9]*)\s*=\s*([1-9][0-9]*)\s*$/D', $line, $parts)) {
                throw new \InvalidArgumentException('每行填写机器 ID=Mbps，使用正整数');
            }
            $machine = filter_var($parts[1], FILTER_VALIDATE_INT);
            $capacity = filter_var($parts[2], FILTER_VALIDATE_INT);
            if ($machine === false || $capacity === false || isset($capacities[$machine])) {
                throw new \InvalidArgumentException('机器 ID 须唯一，带宽须为有效正整数');
            }
            $capacities[$machine] = $capacity;
        }
        if (count($capacities) === 1) {
            throw new \InvalidArgumentException('按负载分配至少需要两台机器');
        }
        return $capacities;
    }

    public static function capacityLines(array $group): string
    {
        $options = json_decode($group['strategy_options'] ?? '{}', true);
        $limits = $options['bandwidth_capacity_mbps'] ?? [];
        return is_array($limits) ? implode("\n", array_map(
            fn ($machine, $capacity) => (int) $machine . '=' . (int) $capacity,
            array_keys($limits),
            array_values($limits)
        )) : '';
    }

    /** Return eligible members of a selected machine, or [] for ordinary allocation. */
    public function choose(MemberPool $pool, array $eligible, array $servers, array $capacity, int $now): array
    {
        $members = [];
        $weights = [];
        foreach ($eligible as $id) {
            $entry = $pool->entries[$id];
            $server = $entry['server'];
            $parentId = (int) ($server['parent_id'] ?? 0);
            $machine = (int) (($server['machine_id'] ?? null) ?: ($servers[$parentId]['machine_id'] ?? 0));

            if (!isset($capacity[$machine])) {
                $machine = 0;
            }
            $members[$machine][] = $id;
            $weights[$machine] = ($weights[$machine] ?? 0) + WeightedChoice::weight($entry['member']);
        }

        $machines = array_diff(array_keys($members), [0]);
        if (count($machines) < 2) {
            return [];
        }

        $external = $this->externalMedians($now);
        $machineKeys = array_fill_keys($machines, true);
        $rates = array_intersect_key($external['bandwidth'], $machineKeys);
        if (count($rates) !== count($machines)) {
            $this->loadRates($machines, $now);
            $rates = $this->rates;
        }
        $utilization = [];
        foreach ($machines as $machine) {
            $lineRate = filter_var($capacity[$machine], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($lineRate === false) {
                return [];
            }
            if ($rates[$machine] === null) {
                $utilization = [];
                break;
            }
            $utilization[$machine] = min(1.0, $rates[$machine] / $lineRate);
        }
        if ($utilization && max($utilization) - min($utilization) < self::MIN_UTILIZATION_GAP) {
            $utilization = [];
        }
        $connections = array_intersect_key($external['connections'], $machineKeys);
        $peakConnections = count($connections) === count($machines) ? max($connections) : 0;
        if (!$utilization && ($peakConnections <= 0 || $peakConnections === min($connections))) {
            return [];
        }

        $scores = [];
        foreach ($machines as $machine) {
            $bandwidthFactor = max(self::MIN_HEADROOM_FACTOR, 1 - ($utilization[$machine] ?? 0.0));
            $connectionFactor = $peakConnections > 0
                ? 1 - self::MAX_CONNECTION_PENALTY * $connections[$machine] / $peakConnections
                : 1;
            $scores[$machine] = $weights[$machine] * $bandwidthFactor * $connectionFactor;
        }
        if (isset($weights[0])) {
            // Retain the share of entries outside the policy, even when tracked machines are busy.
            $scores[0] = $weights[0] * array_sum($scores) / (array_sum($weights) - $weights[0]);
        }

        $peak = max($scores);
        $choices = [];
        foreach ($scores as $machine => $score) {
            $weight = max(1, (int) round($score / $peak * WeightedChoice::MAX_WEIGHT));
            $choices[] = ['server_id' => $machine, 'member' => ['weight' => $weight]];
        }
        return $members[WeightedChoice::choose($choices)];
    }

    private function loadRates(array $machines, int $now): void
    {
        $missing = array_diff($machines, array_keys($this->rates));
        if (!$missing) {
            return;
        }
        foreach ($missing as $machine) {
            $this->rates[$machine] = null;
        }
        try {
            $rows = DB::table('v2_server_machine_load_history')
                ->whereIn('machine_id', $missing)
                ->whereBetween('recorded_at', [$now - self::SAMPLE_WINDOW, $now])
                ->orderBy('recorded_at')
                ->get(['machine_id', 'recorded_at', 'net_in_speed', 'net_out_speed']);
        } catch (\Throwable) {
            return;
        }

        $samples = [];
        $latest = [];
        foreach ($rows as $row) {
            if (!is_numeric($row->net_in_speed) || !is_numeric($row->net_out_speed)
                || $row->net_in_speed < 0 || $row->net_out_speed < 0) {
                continue;
            }
            $at = (int) $row->recorded_at;
            $rate = max((float) $row->net_in_speed, (float) $row->net_out_speed) * 8 / 1_000_000;
            if (is_finite($rate)) {
                $samples[$row->machine_id][intdiv($at, 60)] = $rate;
                $latest[$row->machine_id] = $at;
            }
        }
        foreach ($samples as $machine => $values) {
            $this->rates[$machine] = $this->median($values, $latest[$machine], $now);
        }
    }

    private function externalMedians(int $now): array
    {
        if ($this->externalLoad !== null) {
            return $this->externalLoad;
        }
        $this->externalLoad = ['connections' => [], 'bandwidth' => []];
        $path = getenv('XBOARD_LB_CONNECTION_SAMPLES');
        if ($path === false || $path === '') {
            $db = DB::connection();
            $database = $db->getDatabaseName();
            $directory = $db->getDriverName() === 'sqlite' && str_starts_with($database, '/')
                ? dirname($database) : storage_path('app');
            $path = $directory . '/lb-machine-connections.json';
        }
        $contents = @file_get_contents($path, false, null, 0, 65536);
        $data = $contents === false ? null : json_decode($contents, true);
        if (!is_array($data)) {
            return $this->externalLoad;
        }
        foreach ($data as $machine => $series) {
            if ((int) $machine < 1 || !is_array($series)) {
                continue;
            }
            $connections = $bandwidth = [];
            $latestConnections = $latestBandwidth = 0;
            foreach ($series as $sample) {
                $at = $sample['at'] ?? null;
                if (!is_int($at) || $at < $now - self::SAMPLE_WINDOW || $at > $now) {
                    continue;
                }
                $minute = intdiv($at, 60);
                $number = $sample['established'] ?? null;
                if (is_int($number) && $number >= 0) {
                    $connections[$minute] = $number;
                    $latestConnections = max($latestConnections, $at);
                }
                $rx = $sample['rx_mbps'] ?? null;
                $tx = $sample['tx_mbps'] ?? null;
                if (is_numeric($rx) && is_numeric($tx) && $rx >= 0 && $tx >= 0 && is_finite(max($rx, $tx))) {
                    $bandwidth[$minute] = max($rx, $tx);
                    $latestBandwidth = max($latestBandwidth, $at);
                }
            }
            foreach (['connections' => [$connections, $latestConnections], 'bandwidth' => [$bandwidth, $latestBandwidth]] as $metric => [$values, $latest]) {
                $median = $this->median($values, $latest, $now);
                if ($median !== null) {
                    $this->externalLoad[$metric][(int) $machine] = $median;
                }
            }
        }
        return $this->externalLoad;
    }

    private function median(array $values, int $latest, int $now): ?float
    {
        $count = count($values);
        if ($count < self::MIN_SAMPLES || $latest < $now - self::MAX_SAMPLE_AGE) {
            return null;
        }
        sort($values, SORT_NUMERIC);
        return ($values[intdiv($count - 1, 2)] + $values[intdiv($count, 2)]) / 2;
    }
}
