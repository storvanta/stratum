<?php

namespace App\Services\Alerts;

use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\AlertDismissal;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\StorageDiscovery\ApplicationIdentityMatcher;
use App\Services\StorageDiscovery\ContainerMountParser;
use App\Support\ShellQuote;
use App\Support\StratumOwnedContainer;

class RemoteInventoryDriftCheck
{
    /** Stratum owns the whole /var/tmp/stratum tree on every host. */
    private const SCRATCH_ROOT = '/var/tmp/stratum/';

    public function __construct(
        protected ServerExecutor $executor,
    ) {}

    /**
     * Compare a server's remote container inventory against its known mount
     * sources and create the NEW_MOUNTS coverage-gap alert when drift exists.
     * Also flags workload containers that match no known Application as NEW_APPS.
     *
     * Returns the mount-drift count (0 when none).
     */
    public function check(Server $server): int
    {
        $ps = $this->executor->execute($server, 'docker ps -q');

        if ($ps->failed() || trim($ps->stdout) === '') {
            return 0;
        }

        $ids = preg_split('/\s+/', trim($ps->stdout)) ?: [];

        $inspect = $this->executor->execute(
            $server,
            "docker inspect --format '{{json .}}' ".ShellQuote::paths($ids),
        );

        if ($inspect->failed()) {
            return 0;
        }

        $containers = ContainerMountParser::parse($inspect->stdout);

        $nonOwned = StratumOwnedContainer::partition($containers)['workloads'];

        $remote = [];

        foreach ($nonOwned as $container) {
            foreach ($container['mounts'] as $mount) {
                $type = strtolower($mount['type']);

                if ($type === 'bind') {
                    $source = $mount['source'];
                    if ($source !== '' && ! str_starts_with($source, self::SCRATCH_ROOT)) {
                        $remote[] = $source;
                    }
                } elseif ($type === 'volume') {
                    $name = $mount['name'];
                    if ($name !== '' && ! str_starts_with($name, self::SCRATCH_ROOT)) {
                        $remote[] = $name;
                    }
                }
            }
        }

        $remote = array_values(array_unique($remote));

        $known = [];

        foreach ($server->storageItems()->get() as $item) {
            /** @var StorageItem $item */
            if (is_string($item->host_path) && $item->host_path !== '') {
                $known[] = $item->host_path;
            }
            if (is_string($item->docker_volume_name) && $item->docker_volume_name !== '') {
                $known[] = $item->docker_volume_name;
            }
        }

        $known = array_values(array_unique($known));

        $drift = [];

        foreach ($remote as $source) {
            if (! in_array($source, $known, true)) {
                $drift[] = $source;
            }
        }

        $drift = array_values(array_unique($drift));
        sort($drift);

        $newApps = [];

        foreach ($nonOwned as $container) {
            $mountCount = count($container['mounts']);

            // Mount-bearing unknown containers are already surfaced by NEW_MOUNTS.
            // NEW_APPS targets mountless apps (e.g. PairDrop) that NEW_MOUNTS can never see.
            if ($mountCount > 0) {
                continue;
            }

            $match = ApplicationIdentityMatcher::match(
                $server,
                $container['labels'],
                $container['container_name'],
                $container['image'],
                $container['mounts'],
            );

            // Ambiguous candidates count as known (discovery resolves them).
            if ($match['application'] === null && $match['candidates']->isEmpty()) {
                $newApps[] = $container['container_name'];
            }
        }

        $newApps = array_values(array_unique($newApps));
        sort($newApps);

        // Self-heal: the hourly check clears the alert family it finds no drift
        // for, purging the per-key dismissal too so a future gap can re-nag.
        // Families are independent: an empty mounts set purges only NEW_MOUNTS
        // even when new apps exist, and vice versa.
        if ($newApps === []) {
            Alert::query()
                ->where('server_id', $server->id)
                ->where('alert_type', AlertType::NEW_APPS)
                ->delete();

            AlertDismissal::query()
                ->where('server_id', $server->id)
                ->where('dedup_key', 'new_apps:'.$server->getKey())
                ->delete();
        }

        if ($drift === []) {
            Alert::query()
                ->where('server_id', $server->id)
                ->where('alert_type', AlertType::NEW_MOUNTS)
                ->delete();

            AlertDismissal::query()
                ->where('server_id', $server->id)
                ->where('dedup_key', 'new_mounts:'.$server->getKey())
                ->delete();
        }

        if ($newApps !== []) {
            $appCount = count($newApps);
            $appDedupKey = sprintf('new_apps:%d', $server->getKey());
            $appHours = (int) config('alerts.new_apps.dedup_hours', 24);

            $appSilenced = app(AlertDedup::class)->silenced($server, $appDedupKey, $appHours);

            if (! $appSilenced) {
                Alert::create([
                    'server_id' => $server->id,
                    'alert_type' => AlertType::NEW_APPS,
                    'storage_item_id' => null,
                    'message' => sprintf('%d new app(s) detected — re-scan to classify.', $appCount),
                    'context' => [
                        'apps' => array_slice($newApps, 0, 5),
                        'total' => $appCount,
                    ],
                    'dedup_key' => $appDedupKey,
                ]);
            }
        }

        if ($drift === []) {
            return 0;
        }

        $count = count($drift);

        $dedupKey = sprintf('new_mounts:%d', $server->getKey());

        $hours = (int) config('alerts.new_mounts.dedup_hours', 24);

        // Shared guard: window dedup + per-key dismissal (coverage-gap family).
        // Volume growth / disk usage stay delete-only (no resolve event, 6h window).
        $isSilenced = app(AlertDedup::class)->silenced($server, $dedupKey, $hours);

        if (! $isSilenced) {
            Alert::create([
                'server_id' => $server->id,
                'alert_type' => AlertType::NEW_MOUNTS,
                'storage_item_id' => null,
                'message' => sprintf('%d new app mount(s) are not in the backup plan — re-scan to classify and re-plan.', $count),
                'context' => [
                    'mounts' => array_slice($drift, 0, 5),
                    'total' => $count,
                ],
                'dedup_key' => $dedupKey,
            ]);
        }

        // Return the mounts-drift count (not apps) so existing callers/tests
        // keep their int contract. New-app alerting is a side effect here.
        return $count;
    }
}
