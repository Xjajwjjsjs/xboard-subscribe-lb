<?php

namespace Plugin\SubscribeLb\Controllers;

use Plugin\SubscribeLb\Services\EgressQuota;
use Plugin\SubscribeLb\Services\MemberPool;
use Plugin\SubscribeLb\Services\Tables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class EgressSettings
{
    private static function origins(int $id): array
    {
        $origins = [];
        $columns = ['s.id', 's.port'];
        if (Schema::hasColumn('v2_server', 'parent_id')) {
            $columns[] = 's.parent_id';
        }
        $items = DB::table(Tables::MEMBERS . ' as m')->join('v2_server as s', 'm.server_id', '=', 's.id')
            ->where('m.group_id', $id)->where('m.status', '!=', MemberPool::STATUS_DISABLED)
            ->orderBy('s.id')->get($columns);
        foreach ($items as $item) {
            $origin = EgressQuota::origin((array) $item, $item->id);
            $origins[$origin] ??= ['id' => $origin, 'paths' => 0, 'ports' => []];
            $origins[$origin]['paths']++;
            $origins[$origin]['ports'][(string) $item->port] = true;
        }
        foreach ($origins as $key => $row) {
            $origins[$key]['ports'] = implode(' / ', array_keys($row['ports']));
        }
        return $origins;
    }

    private static function revision(array $mapping, array $origins, array $caps): string
    {
        ksort($caps);
        return hash('sha256', json_encode([$mapping, $origins, $caps], JSON_THROW_ON_ERROR));
    }

    public static function describe(array $group, MemberPool $pool, int $now): array
    {
        $mapping = json_decode($group['strategy_options'] ?? '{}', true)['egress_meters'] ?? [];
        $origins = self::origins($group['id']);
        $samples = EgressQuota::samples();
        $caps = EgressQuota::capacities();
        $plan = EgressQuota::plan($mapping, $pool, $samples, $caps, $now);
        $meters = [];
        foreach (array_unique(array_merge(array_keys($samples), array_values($mapping))) as $key) {
            $meters[$key] = ['capacity_gb' => $caps[$key] ?? null, 'name' => $samples[$key]['name'] ?? $key,
                'registered' => isset($samples[$key])] + ($samples[$key] ?? []);
        }
        return ['origins' => array_values($origins), 'mapping' => $mapping, 'meters' => $meters,
            'revision' => self::revision($mapping, $origins, $caps), 'mode' => $plan['mode'],
            'rows' => array_values($plan['rows']), 'unmapped' => count($plan['unknown'])];
    }

    /** Narrow group/save operation. Capacity is global, bindings belong to this group only. */
    public static function save(int $id, array $input): array
    {
        return DB::transaction(function () use ($id, $input) {
            $group = DB::table(Tables::GROUPS)->where('id', $id)->lockForUpdate()->first();
            if (!$group) {
                throw new \InvalidArgumentException('组不存在');
            }
            $options = json_decode($group->strategy_options ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            $old = $options['egress_meters'] ?? [];
            $origins = self::origins($id);
            $caps = EgressQuota::capacities(true);
            if (self::revision($old, $origins, $caps) !== $input['revision']) {
                throw new \InvalidArgumentException('成员或共享容量已更改，请刷新后重试');
            }
            $mapping = $input['mapping'];
            $limits = $input['capacity_gb'];
            $samples = EgressQuota::samples();
            if ($mapping && (array_diff_key($origins, $mapping) || array_diff_key($mapping, $origins))) {
                throw new \InvalidArgumentException('请为本组每个在用节点或父节点选择落地机');
            }
            $keys = array_fill_keys(array_values($mapping), true);
            if (array_diff_key($keys, $limits) || array_diff_key($limits, $keys)) {
                throw new \InvalidArgumentException('请填写所选落地机的总容量');
            }
            if ($mapping && count($keys) < 2) {
                throw new \InvalidArgumentException('分流需要至少两台不同的落地机');
            }
            $now = time();
            foreach ($limits as $key => $gb) {
                if (!isset($samples[$key]) || !is_int($gb) || $gb < 1 || $gb > EgressQuota::MAX_GB) {
                    throw new \InvalidArgumentException('请选择已登记的计量通道并填写有效的整数 GB 容量');
                }
                if (($caps[$key] ?? null) !== $gb) {
                    DB::table(EgressQuota::TABLE)->updateOrInsert(['meter' => $key],
                        ['capacity_gb' => $gb, 'updated_at' => $now]);
                }
            }
            if ($mapping) {
                $options['egress_meters'] = $mapping;
            } else {
                unset($options['egress_meters']);
            }
            $encoded = $options ? json_encode($options, JSON_THROW_ON_ERROR) : null;
            if (strlen((string) $encoded) > 65535) {
                throw new \InvalidArgumentException('组配置过长，请减少绑定数量');
            }
            DB::table(Tables::GROUPS)->where('id', $id)->update([
                'strategy_options' => $encoded,
                'updated_at' => $now,
            ]);
            return ['mapping' => $mapping, 'capacity_gb' => $limits];
        });
    }
}
