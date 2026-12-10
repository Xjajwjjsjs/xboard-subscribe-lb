<?php

namespace Plugin\SubscribeLb\Services;

use Illuminate\Support\Facades\DB;

/** Classifies the public ingress separately from the node that terminates the protocol. */
final class RelayRoutePolicy
{
    private static array $inventories = [];
    private array $machines = [];
    private array $addresses = [];
    private array $rules;

    public function __construct(private array $destination, array $inventory)
    {
        $this->rules = is_array($inventory['rules'] ?? null) ? $inventory['rules'] : [];
        foreach ($inventory['machines'] ?? [] as $id => $machine) {
            if (!is_array($machine) || (int) $id <= 0) {
                continue;
            }
            $id = (int) $id;
            $this->machines[$id] = $machine;
            foreach ($machine['addresses'] ?? [] as $address) {
                $host = self::host((string) $address);
                if ($host !== '') {
                    // An ambiguous address cannot identify an ingress or fall back to its carrier.
                    $this->addresses[$host] = isset($this->addresses[$host]) && $this->addresses[$host] !== $id
                        ? 0 : $id;
                }
            }
        }
    }

    public static function forGroup(array $group): ?self
    {
        $options = json_decode((string) ($group['strategy_options'] ?? ''), true);
        $destination = $options['relay_destination'] ?? null;
        if (!is_array($destination)) {
            return null;
        }

        $path = getenv('XBOARD_LB_RELAY_INVENTORY');
        if ($path === false || $path === '') {
            $db = DB::connection();
            $database = $db->getDatabaseName();
            $directory = $db->getDriverName() === 'sqlite' && str_starts_with($database, '/')
                ? dirname($database) : storage_path('app');
            $path = $directory . '/lb-relay-inventory.json';
        }
        $now = time();
        if (!isset(self::$inventories[$path]) || $now >= self::$inventories[$path]['until']) {
            $json = @file_get_contents($path, false, null, 0, 262144);
            $inventory = $json === false ? null : json_decode($json, true);
            self::$inventories[$path] = ['until' => $now + 5, 'inventory' => is_array($inventory) ? $inventory : []];
        }
        return new self($destination, self::$inventories[$path]['inventory']);
    }

    private static function host(string $address): string
    {
        return strtolower(rtrim(trim($address, " \t\r\n[]"), '.'));
    }

    /** Zero means this is not a recognised path in the enabled fleet. */
    public function ingress(array $server, ?array $parent = null): int
    {
        $host = self::host((string) ($server['host'] ?? ''));
        $machine = $this->addresses[$host] ?? null;
        if ($machine === null) {
            $machine = (int) ($server['machine_id'] ?? 0);
            if ($machine === 0 && $parent !== null
                && $host !== '' && $host === self::host((string) ($parent['host'] ?? ''))) {
                $machine = (int) ($parent['machine_id'] ?? 0);
            }
        }
        if (!$this->allowed($machine)) {
            return 0;
        }
        // A relay cannot reintroduce a blocked fleet machine through an alternate address.
        $carrier = (int) (($server['machine_id'] ?? 0) ?: ($parent['machine_id'] ?? 0));
        if ($carrier !== 0 && isset($this->machines[$carrier]) && !$this->allowed($carrier)) {
            return 0;
        }
        return $machine;
    }

    private function allowed(int $id): bool
    {
        $machine = $this->machines[$id] ?? null;
        $country = $this->destination['country'] ?? null;
        $area = $this->destination['area'] ?? null;
        if ($machine === null || ($machine['state'] ?? '') !== 'active'
            || !is_string($country) || !preg_match('/^[A-Z]{2}$/D', $country)
            || !in_array($area, ['asia', 'europe', 'americas', 'oceania', 'africa'], true)) {
            return false;
        }
        $region = $machine['country'] ?? null;
        if (!is_string($region) || !preg_match('/^[A-Z]{2}$/D', $region)) {
            return false;
        }
        $localOnly = (array) ($this->rules['local_only_destinations'] ?? []);
        $denials = (array) ($this->rules['ingress_area_denials'][$region] ?? []);
        return (!in_array($country, $localOnly, true) || $region === $country)
            && !in_array($area, $denials, true);
    }

    public function capacities(): array
    {
        $capacities = [];
        foreach ($this->machines as $id => $machine) {
            $mbps = $machine['capacity_mbps'] ?? 0;
            $mode = $machine['bandwidth_mode'] ?? null;
            if ($this->allowed($id) && is_int($mbps) && $mbps > 0
                && in_array($mode, ['duplex', 'combined'], true)) {
                $capacities[$id] = ['mbps' => $mbps, 'mode' => $mode];
            }
        }
        return $capacities;
    }

    public function preference(int $id): float
    {
        $local = ($this->machines[$id]['country'] ?? null) === ($this->destination['country'] ?? null);
        $checked = $this->destination['path_rtt_checked_at'] ?? null;
        $samples = (array) ($this->destination['path_rtt_ms'] ?? []);
        if (is_int($checked) && ($checked > time() || $checked < time() - 21600)) {
            $samples = [];
        }
        $valid = array_filter($samples, fn ($rtt) => is_numeric($rtt) && $rtt > 0 && $rtt < 60000);
        // A newly registered address cannot win solely because its RTT has not been measured yet.
        $rtt = $valid[$id] ?? ($valid ? max($valid) : null);
        $latency = $rtt === null ? 1.0 : 100 / (100 + $rtt);
        $localWeight = $this->rules['local_weight'] ?? 1.5;
        $localWeight = is_numeric($localWeight) ? min(4.0, max(1.0, (float) $localWeight)) : 1.5;
        return ($local ? $localWeight : 1.0) * $latency;
    }
}
