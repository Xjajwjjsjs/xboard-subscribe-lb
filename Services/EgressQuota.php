<?php

namespace Plugin\SubscribeLb\Services;

use Illuminate\Support\Facades\DB;

/** One physical meter can serve several origins, ingress addresses and subscription groups. */
final class EgressQuota
{
    public const TABLE = 'sub_lb_egress_quotas';
    public const MAX_GB = 100000000;
    private const GB = 1000000000;
    private const MAX_AGE = 3600;

    public static function origin(array $server, int $id): int
    {
        return (int) ($server['parent_id'] ?? 0) ?: $id;
    }

    public static function samples(): array
    {
        $path = getenv('XBOARD_LB_EGRESS_SAMPLES');
        if ($path === false || $path === '') {
            $db = DB::connection();
            $database = $db->getDatabaseName();
            $dir = $db->getDriverName() === 'sqlite' && str_starts_with($database, '/')
                ? dirname($database) : storage_path('app');
            $path = $dir . '/lb-egress.json';
        }
        $json = @file_get_contents($path, false, null, 0, 1048577);
        if ($json === false || strlen($json) > 1048576) {
            return [];
        }
        $data = json_decode($json, true);
        $samples = [];
        $fields = array_flip(['name', 'start', 'end', 'at', 'used', 'daily', 'reset', 'ok', 'window']);
        foreach (is_array($data) ? $data : [] as $key => $row) {
            if (preg_match('/^[a-z][a-z0-9-]{0,47}$/D', (string) $key) && is_array($row)) {
                $samples[$key] = array_intersect_key($row, $fields);
            }
        }
        return $samples;
    }

    public static function capacities(bool $lock = false): array
    {
        $query = DB::table(self::TABLE)->orderBy('meter');
        if ($lock) {
            $query->lockForUpdate();
        }
        return $query->pluck('capacity_gb', 'meter')->map(fn($v) => (int) $v)->all();
    }

    /** Calculate once per meter, without multiplying by the number of paths to it. */
    public static function plan(array $mapping, MemberPool $pool, array $samples, array $capacities, int $now): array
    {
        $paths = $unknown = $scores = $reserve = $full = $rows = [];
        foreach ($pool->candidates as $id) {
            $origin = self::origin($pool->server($id), $id);
            $key = $mapping[$origin] ?? '';
            if (!is_string($key) || $key === '') {
                $unknown[] = $id;
                continue;
            }
            $paths[$key][] = $id;
        }
        foreach (array_unique(array_values($mapping)) as $key) {
            $sample = $samples[$key] ?? [];
            $gb = (int) ($capacities[$key] ?? 0);
            $cap = $gb * self::GB;
            $used = $sample['used'] ?? null;
            $at = $sample['at'] ?? null;
            $start = $sample['start'] ?? null;
            $end = $sample['end'] ?? null;
            $daily = $sample['daily'] ?? 0;
            $valid = $gb >= 1 && $gb <= self::MAX_GB && is_int($used) && $used >= 0
                && is_int($at) && is_int($start) && is_int($end) && $start <= $at && $at <= $now
                && $now < $end && $end - $start <= 32 * 86400 && is_int($daily) && $daily >= 0;
            $left = $valid ? max(0, $cap - $used) : null;
            $row = ['meter' => $key, 'capacity_gb' => $gb, 'left' => $left,
                'paths' => count($paths[$key] ?? []), 'weight' => 0, 'status' => '暂无有效采样'];
            if ($valid && $left === 0) {
                $full[$key] = true;
                $row['status'] = '额度用完';
            } elseif ($valid && $now - $at <= self::MAX_AGE) {
                // Limit reset-day bursts. A high measured burn further reduces the next share.
                $budget = min($left * 86400 / ($end - $now), 1.25 * $cap * 86400 / ($end - $start));
                $score = $budget * max(0.15, min(1.0, $budget / max(1, $daily)));
                $row['budget'] = (int) $budget;
                $row['status'] = empty($sample['ok']) || $now - $at > 1200 ? '沿用上次采样'
                    : ($score < $budget ? '消耗偏快，降权' : '正常');
                if (!empty($paths[$key])) {
                    if ($left <= 0.02 * $cap) {
                        $reserve[$key] = $score;
                        $row['status'] = '余量保护';
                    } else {
                        $scores[$key] = $score;
                    }
                } else {
                    $row['status'] = '无可选路径';
                }
            }
            $rows[$key] = $row;
        }
        $mode = '按余量分配';
        if (!$scores && $reserve) {
            $scores = $reserve;
            $mode = '仅剩保护余量';
        }
        $weights = [];
        if ($scores) {
            $peak = max($scores);
            foreach ($scores as $key => $score) {
                $weights[$key] = $rows[$key]['weight'] = max(1, (int) round(10000 * $score / $peak));
            }
            if ($unknown || count($scores) < count($paths)) {
                $mode .= ' · 部分落地未参与';
            }
        } else {
            $mode = '无有效采样，沿用原策略';
        }
        // A failed collector must not silently reset a known depleted meter to zero usage.
        $drop = $full + array_fill_keys(array_keys(array_diff_key($reserve, $weights)), true);
        // Preserve the original candidate order for preview and stable assignment during an outage.
        $blocked = array_merge([], ...array_values(array_intersect_key($paths, $drop)));
        $fallback = $blocked ? array_values(array_diff($pool->candidates, $blocked)) : $pool->candidates;
        if (!$fallback) {
            $mode = '没有剩余额度或可选路径';
        }
        return compact('weights', 'paths', 'fallback', 'drop', 'rows', 'mode', 'unknown');
    }

    public static function forPool(array $mapping, MemberPool $pool, int $now): ?array
    {
        if (!$mapping) {
            return null;
        }
        try {
            return self::plan($mapping, $pool, self::samples(), self::capacities(), $now);
        } catch (\Throwable $e) {
            EventLog::record('egress_unavailable', EventLog::WARNING, null, null,
                ['effect' => '落地计量不可用，沿用组策略'], 'egress_unavailable', 600);
            return null;
        }
    }

    public static function choose(array $plan, ?int $hash = null): array
    {
        if (!$plan['weights']) {
            return $plan['fallback'];
        }
        $choices = $buckets = [];
        foreach ($plan['weights'] as $key => $weight) {
            $choices[] = ['server_id' => count($buckets), 'member' => ['weight' => $weight]];
            $buckets[] = $plan['paths'][$key];
        }
        return $buckets[WeightedChoice::choose($choices, $hash)];
    }
}
