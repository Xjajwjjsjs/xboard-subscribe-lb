<?php

use Plugin\SubscribeLb\Services\{EgressQuota as Quota, MemberPool, WeightedChoice};

foreach (['MemberPool','WeightedChoice','EgressQuota'] as $name) {
    require dirname(__DIR__) . "/Services/$name.php";
}
function expect($value, $label) {
    if (!$value) throw new RuntimeException($label);
}

$now = 1800000000;
$unit = 1000000000;
$meters = [101 => 'east', 102 => 'west', 103 => 'east'];
$pool = new MemberPool;
foreach ([1 => 101, 2 => 101, 3 => 103, 102 => null] as $id => $parent) {
    $pool->candidates[] = $id;
    $pool->entries[$id] = ['server' => ['id' => $id, 'parent_id' => $parent]];
}
$base = ['start'=>$now - 864000, 'end'=>$now + 1728000, 'used'=>500*$unit, 'at'=>$now, 'ok'=>true];
$plan = function ($east = [], $west = [], $gb = 1000) use ($base,$meters,$pool,$now) {
    return Quota::plan($meters, $pool, ['east'=>$east+$base, 'west'=>$west+$base],
        ['east'=>$gb, 'west'=>1000], $now);
};
$equal = $plan();
expect($equal['weights'] === ['east'=>10000,'west'=>10000], 'multiple paths and origins count once');
expect(Quota::choose($equal,9999) === [1,2,3] && Quota::choose($equal,10000) === [102], 'ticket boundaries');
expect($plan(['used'=>750*$unit])['weights']['east'] === 5000, 'less remaining');
expect($plan([], [], 750)['weights']['east'] === 5000, 'shared capacity change');
expect($plan(['daily'=>50*$unit])['weights']['east'] === 5000, 'burn penalty');
expect($plan(['end'=>$now+864000])['weights']['west'] < 10000, 'billing horizon');
expect($plan(['at'=>$now-3600,'ok'=>false])['weights'] === $equal['weights'], 'last valid snapshot');
expect($plan(['at'=>$now-3601])['weights'] === ['west'=>10000], 'stale meter');
expect($plan(['used'=>-1])['weights'] === ['west'=>10000], 'negative counter');
expect($plan(['end'=>$now])['weights'] === ['west'=>10000], 'old billing cycle');
expect($plan(['used'=>980*$unit])['drop'] === ['east'=>true], 'protect last two percent');
$low = ['used'=>990*$unit];
expect($plan($low,$low)['weights'] === $equal['weights'], 'only reserves left');
$full = ['used'=>1000*$unit];
expect(!$plan($full,$full)['fallback'], 'no known capacity');
$stale = ['at'=>$now-7200];
expect(Quota::choose($plan($stale+$full,$stale)) === [102], 'do not revive exhausted stale meter');
$pool->candidates = [1,102,3,2];
expect(Quota::choose($plan($stale,$stale)) === $pool->candidates, 'no readings, preserve original order');
expect(Quota::choose($plan($stale,$stale+$full)) === [1,3,2], 'retain order after excluding exhausted paths');
$pool->candidates = [102];
expect(Quota::choose($plan()) === [102], 'only eligible paths');
echo "Egress quota tests passed\n";
