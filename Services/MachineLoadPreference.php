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
    private const DUPLEX = 'duplex';
    private const COMBINED = 'combined';

    /** @var array<int, array<string, float>|null> Bandwidth medians in Mbit/s by machine and mode. */
    private array $rates = [];
    private ?array $externalLoad = null;

    public static function parseCapacityLines(string $input): array
    {
        $capacities = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($input)) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (!preg_match('/^\s*([1-9][0-9]*)\s*=\s*([1-9][0-9]*)(?:\s*\/\s*(合计|combined))?\s*$/Du', $line, $parts)) {
                throw new \InvalidArgumentException('每行填写机器 ID=Mbps 或机器 ID=Mbps/合计，使用正整数');
            }
            $machine = filter_var($parts[1], FILTER_VALIDATE_INT);
            $capacity = filter_var($parts[2], FILTER_VALIDATE_INT);
            if ($machine === false || $capacity === false || isset($capacities[$machine])) {
                throw new \InvalidArgumentException('机器 ID 须唯一，带宽须为有效正整数');
            }
            $capacities[$machine] = isset($parts[3])
                ? ['mbps' => $capacity, 'mode' => self::COMBINED]
                : $capacity;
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
        if (!is_array($limits)) {
            return '';
        }
        $lines = [];
        foreach ($limits as $machine => $limit) {
            $capacity = is_array($limit) ? ($limit['mbps'] ?? 0) : $limit;
            $combined = is_array($limit) && ($limit['mode'] ?? null) === self::COMBINED;
            $lines[] = (int) $machine . '=' . (int) $capacity . ($combined ? '/合计' : '');
        }
        return implode("\n", $lines);
    }

    /** Return eligible members of a selected machine, or [] for ordinary allocation. */
    public function choose(MemberPool $pool, array $eligible, array $servers, array $capacity, int $now): array
    {
        $members = [];
        $weights = [];
        $routePolicy = $pool->relayPolicy;
        $origins = [];
        foreach ($eligible as $id) {
            $entry = $pool->entries[$id];
            $server = $entry['server'];
            $parentId = (int) ($server['parent_id'] ?? 0);
            $machine = $entry['ingress_machine_id']
                ?? (int) (($server['machine_id'] ?? null) ?: ($servers[$parentId]['machine_id'] ?? 0));

            if ($routePolicy === null && !isset($capacity[$machine])) {
                $machine = 0;
            }
            $members[$machine][] = $id;
            $weight = WeightedChoice::weight($entry['member']);
            $weights[$machine] = ($weights[$machine] ?? 0) + $weight;
            if ($routePolicy !== null) {
                $origin = $parentId > 0 ? $parentId : $id;
                $origins[$machine][$origin] = true;
            }
        }

        if ($routePolicy !== null) {
            // Multiple addresses for a single egress must not multiply a machine's capacity.
            $weights = array_map('count', $origins);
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
        $lineRates = [];
        foreach ($machines as $machine) {
            $limit = $capacity[$machine] ?? null;
            if ($routePolicy !== null && $limit === null) {
                continue;
            }
            $mode = is_array($limit) ? ($limit['mode'] ?? null) : self::DUPLEX;
            $lineRate = filter_var(is_array($limit) ? ($limit['mbps'] ?? null) : $limit,
                FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($lineRate === false || !in_array($mode, [self::DUPLEX, self::COMBINED], true)) {
                return [];
            }
            $lineRates[$machine] = $lineRate;
            $used = $rates[$machine][$mode] ?? null;
            if ($used === null) {
                if ($routePolicy !== null) {
                    continue;
                }
                $utilization = [];
                break;
            }
            $utilization[$machine] = min(1.0, $used / $lineRate);
        }
        if ($utilization && ($routePolicy === null || count($utilization) === count($machines))
            && max($utilization) - min($utilization) < self::MIN_UTILIZATION_GAP) {
            $utilization = [];
        }
        $connections = array_intersect_key($external['connections'], $machineKeys);
        // Scale relay shares and TCP load in opposite directions. Keep legacy member
        // weights and the original fallback for inventories with missing limits.
        if ($routePolicy !== null && count($lineRates) === count($machines)) {
            $baseRate = min($lineRates);
            foreach ($lineRates as $machine => $lineRate) {
                $relativeCapacity = $lineRate / $baseRate;
                $weights[$machine] *= $relativeCapacity;
                if (isset($connections[$machine])) {
                    $connections[$machine] /= $relativeCapacity;
                }
            }
        }
        $peakConnections = $connections && ($routePolicy !== null || count($connections) === count($machines))
            ? max($connections) : 0;
        if ($routePolicy === null && !$utilization && ($peakConnections <= 0 || $peakConnections === min($connections))) {
            return [];
        }

        $scores = [];
        foreach ($machines as $machine) {
            $bandwidthFactor = max(self::MIN_HEADROOM_FACTOR, 1 - ($utilization[$machine] ?? 0.0));
            $connectionFactor = $peakConnections > 0 && isset($connections[$machine])
                ? 1 - self::MAX_CONNECTION_PENALTY * $connections[$machine] / $peakConnections
                : 1;
            $scores[$machine] = $weights[$machine] * $bandwidthFactor * $connectionFactor
                * ($routePolicy?->preference($machine) ?? 1.0);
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
            $rx = (float) $row->net_in_speed * 8 / 1_000_000;
            $tx = (float) $row->net_out_speed * 8 / 1_000_000;
            if (is_finite($rx + $tx)) {
                $samples[$row->machine_id][intdiv($at, 60)] = [$rx, $tx];
                $latest[$row->machine_id] = $at;
            }
        }
        foreach ($samples as $machine => $values) {
            $this->rates[$machine] = $this->bandwidthMedians($values, $latest[$machine], $now);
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
                if (is_numeric($rx) && is_numeric($tx) && $rx >= 0 && $tx >= 0 && is_finite((float) $rx + (float) $tx)) {
                    $bandwidth[$minute] = [(float) $rx, (float) $tx];
                    $latestBandwidth = max($latestBandwidth, $at);
                }
            }
            $medianConnections = $this->median($connections, $latestConnections, $now);
            if ($medianConnections !== null) {
                $this->externalLoad['connections'][(int) $machine] = $medianConnections;
            }
            $medianBandwidth = $this->bandwidthMedians($bandwidth, $latestBandwidth, $now);
            if ($medianBandwidth !== null) {
                $this->externalLoad['bandwidth'][(int) $machine] = $medianBandwidth;
            }
        }
        return $this->externalLoad;
    }

    private function bandwidthMedians(array $samples, int $latest, int $now): ?array
    {
        $duplex = $combined = [];
        foreach ($samples as [$rx, $tx]) {
            $duplex[] = max($rx, $tx);
            $combined[] = $rx + $tx;
        }
        $median = $this->median($duplex, $latest, $now);
        return $median === null ? null : [self::DUPLEX => $median, self::COMBINED => $this->median($combined, $latest, $now)];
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
