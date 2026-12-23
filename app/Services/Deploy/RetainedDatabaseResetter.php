<?php

namespace App\Services\Deploy;

use App\Contracts\ServerExecutor;
use App\Enums\DeploymentStatus;
use App\Models\ComposeStack;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Shared\ComposeInputResolver;
use App\Support\ShellQuote;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * User-gated reset of a retained (named/external) database volume left behind
 * by a failed deployment that tripped the empty-target guard.
 *
 * The per-volume guard-and-removal protocol lives here (not in the blade):
 *   - external:true volumes are refused, never touched;
 *   - volumes still referenced by a container are refused;
 *   - otherwise the volume is removed via `docker volume rm`.
 */
class RetainedDatabaseResetter
{
    private readonly DatabaseVolumeNameResolver $volumeNameResolver;

    public function __construct(
        private readonly ServerExecutor $executor,
        private readonly DeploymentPlanner $planner,
        private readonly ComposeInputResolver $composeInputResolver,
        ?DatabaseVolumeNameResolver $volumeNameResolver = null,
    ) {
        $this->volumeNameResolver = $volumeNameResolver ?? new DatabaseVolumeNameResolver;
    }

    /**
     * Collect the resolved database volume names for the failed project's rebuilt plan.
     *
     * @param  list<string>  $failedProjectNames  Project names (from manifest) of projects with FAILED deployments containing 'already contains tables'
     * @return list<string>
     */
    public function volumeNames(Restore $restore, array $failedProjectNames = []): array
    {
        $target = $restore->targetServer;
        if (! $target instanceof Server) {
            return [];
        }

        try {
            $plan = $this->buildPlan($restore, $target);
        } catch (\Throwable $e) {
            Log::warning('retained-database volume collection failed', ['restore_id' => $restore->id, 'error' => $e->getMessage()]);

            return [];
        }

        $names = [];
        foreach ($plan['projects'] ?? [] as $project) {
            $projectName = $project['project'] ?? '';
            // Filter to only failed projects if provided
            if ($failedProjectNames !== [] && ! in_array($projectName, $failedProjectNames, true)) {
                continue;
            }
            foreach ($project['databases'] ?? [] as $db) {
                $slug = isset($project['slug']) && is_string($project['slug']) ? $project['slug'] : (string) ($project['slug'] ?? '');
                $volumeKeys = $db['volume_keys'] ?? [];
                if (! is_array($volumeKeys)) {
                    $volumeKeys = [];
                }
                $declarations = $db['volume_declarations'] ?? [];
                if (! is_array($declarations)) {
                    $declarations = [];
                }
                $resolved = $this->volumeNameResolver->resolve($slug, $volumeKeys, $declarations);
                foreach ($resolved as $name) {
                    $names[] = $name;
                }
            }
        }

        // Append stale bind-backed volume names parsed from FAILED deployments'
        // daemon errors (deduped). Ownership boundary: only volumes named in
        // the failing daemon lines are offered.
        foreach ($this->staleBindVolumeNames($restore) as $staleName) {
            $names[] = $staleName;
        }

        return array_values(array_unique($names));
    }

    /**
     * Perform the guard-and-removal pass for every database volume of the
     * failed project's rebuilt plan.
     *
     * @param  list<string>  $failedProjectNames  Project names (from manifest) of projects with FAILED deployments containing 'already contains tables'
     * @return array{removed: int, refused: bool, message: string|null, volumes: list<string>}
     */
    public function resetRetainedDatabase(Restore $restore, array $failedProjectNames = []): array
    {
        $target = $restore->targetServer;
        if (! $target instanceof Server) {
            return ['removed' => 0, 'refused' => true, 'message' => __('Target server no longer exists'), 'volumes' => []];
        }

        try {
            $plan = $this->buildPlan($restore, $target);
        } catch (\Throwable $e) {
            Log::warning('retained-database volume collection failed', ['restore_id' => $restore->id, 'error' => $e->getMessage()]);

            $plan = [];
        }

        $removed = 0;
        $volumes = [];

        foreach ($plan['projects'] ?? [] as $project) {
            $projectName = $project['project'] ?? '';
            // Filter to only failed projects
            if ($failedProjectNames !== [] && ! in_array($projectName, $failedProjectNames, true)) {
                continue;
            }
            $slug = isset($project['slug']) && is_string($project['slug']) ? $project['slug'] : (string) ($project['slug'] ?? '');
            foreach ($project['databases'] ?? [] as $db) {
                $volumeKeys = $db['volume_keys'] ?? [];
                if (! is_array($volumeKeys)) {
                    $volumeKeys = [];
                }
                $declarations = $db['volume_declarations'] ?? [];
                if (! is_array($declarations)) {
                    $declarations = [];
                }

                foreach ($volumeKeys as $volumeKey) {
                    $volumeKey = (string) $volumeKey;
                    $declaration = $declarations[$volumeKey] ?? [];
                    if (! is_array($declaration)) {
                        $declaration = [];
                    }

                    $external = (bool) ($declaration['external'] ?? false);
                    $resolvedNames = $this->volumeNameResolver->resolve($slug, [$volumeKey], $declarations);
                    $name = $resolvedNames[0] ?? ($slug !== '' ? $slug.'_'.$volumeKey : $volumeKey);

                    $volumes[] = $name;

                    // external:true -> refuse, never touch
                    if ($external) {
                        return [
                            'removed' => $removed,
                            'refused' => true,
                            'message' => __('database volume :name is external; cannot reset retained database', ['name' => $name]),
                            'volumes' => $volumes,
                        ];
                    }

                    // container reference guard
                    $psCommand = 'docker ps -a --filter volume='.ShellQuote::quote($name)." --format '{{.Names}}'";
                    $psResult = $this->executor->execute($target, $psCommand);
                    $containers = trim($psResult->stdout);
                    if ($containers !== '') {
                        $containerNames = array_values(array_filter(array_map('trim', explode("\n", $containers))));

                        return [
                            'removed' => $removed,
                            'refused' => true,
                            'message' => __('database volume :name is in use by container(s): :containers', ['name' => $name, 'containers' => implode(', ', $containerNames)]),
                            'volumes' => $volumes,
                        ];
                    }

                    // remove
                    $rmCommand = 'docker volume rm '.ShellQuote::quote($name);
                    $this->executor->execute($target, $rmCommand);
                    $removed++;
                }
            }
        }

        // Remove stale bind-backed volumes named in FAILED deployments' daemon
        // lines, with the same container-refusal guard.
        foreach ($this->staleBindVolumeNames($restore) as $staleName) {
            if (in_array($staleName, $volumes, true)) {
                continue;
            }

            $volumes[] = $staleName;

            $psCommand = 'docker ps -a --filter volume='.ShellQuote::quote($staleName)." --format '{{.Names}}'";
            $psResult = $this->executor->execute($target, $psCommand);
            $containers = trim($psResult->stdout);
            if ($containers !== '') {
                $containerNames = array_values(array_filter(array_map('trim', explode("\n", $containers))));

                return [
                    'removed' => $removed,
                    'refused' => true,
                    'message' => __('database volume :name is in use by container(s): :containers', ['name' => $staleName, 'containers' => implode(', ', $containerNames)]),
                    'volumes' => array_values(array_unique($volumes)),
                ];
            }

            $rmCommand = 'docker volume rm '.ShellQuote::quote($staleName);
            $this->executor->execute($target, $rmCommand);
            $removed++;
        }

        return [
            'removed' => $removed,
            'refused' => false,
            'message' => null,
            'volumes' => array_values(array_unique($volumes)),
        ];
    }

    /**
     * Project names (from manifest) of projects that have FAILED deployments
     * whose error belongs to the import-refusal classes: a target database
     * that already contains tables, or a database volume that is not
     * restore-scoped.
     *
     * Shared detection used by both the migration and restore-history cards.
     *
     * @return list<string>
     */
    public function failedProjectsWithRetainedDatabase(Restore $restore): array
    {
        /** @var list<string> $projects */
        $projects = $restore->deployments
            ->filter(fn ($d) => $d->status === DeploymentStatus::FAILED && self::isRetainedDatabaseError((string) $d->error))
            ->pluck('project')
            ->filter(fn ($p) => is_string($p) && $p !== '')
            ->map(fn ($p) => (string) $p)
            ->values()
            ->all();

        return $projects;
    }

    /**
     * Whether a deployment error belongs to the database-import-refusal
     * classes: a target database that already contains tables, or a database
     * volume that is not restore-scoped.
     */
    public static function isRetainedDatabaseError(string $error): bool
    {
        return str_contains($error, 'already contains tables') || str_contains($error, 'not restore-scoped');
    }

    /**
     * Whether a deployment error/log text belongs to the stale bind-backed
     * volume class: compose failed to populate a volume because its bind
     * target no longer exists.
     */
    public static function isStaleBindVolumeError(string $text): bool
    {
        return str_contains($text, 'failed to populate volume') && str_contains($text, 'no such file or directory');
    }

    /**
     * Volume names parsed from FAILED deployments whose error or log_tail
     * carries the stale bind-backed volume daemon line.
     *
     * @return list<string>
     */
    public function staleBindVolumeNames(Restore $restore): array
    {
        $names = [];

        foreach ($restore->deployments as $deployment) {
            if (($deployment->status ?? null) !== DeploymentStatus::FAILED) {
                continue;
            }

            $text = (string) ($deployment->error ?? '')."\n".(string) ($deployment->log_tail ?? '');
            if (! self::isStaleBindVolumeError($text)) {
                continue;
            }

            if (preg_match_all('#/var/lib/docker/volumes/([^/\\s"\'<>]+)/_data#', $text, $matches)) {
                foreach ($matches[1] as $name) {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPlan(Restore $restore, Server $target): array
    {
        $targetPath = $restore->target_path ?? '';
        // read compose files like MigrationDeployer
        $composeYaml = [];
        $manifestComposeFiles = $restore->backup->manifest['compose_files'] ?? [];
        $manifestComposeFiles = ComposeStack::filterManifestEntries($manifestComposeFiles, $restore->deploy_project_keys);
        foreach ($manifestComposeFiles as $entry) {
            $status = $entry['status'] ?? 'ok';
            if ($status === 'failed') {
                continue;
            }
            $manifestPaths = $entry['files'] ?? [];
            foreach ($manifestPaths as $manifestPath) {
                $manifestPath = (string) $manifestPath;
                $restoredPath = $this->composeInputResolver->restoredPath($targetPath, $manifestPath);
                $result = $this->executor->execute($target, 'cat '.escapeshellarg($restoredPath));
                if ($result->failed()) {
                    throw new RuntimeException("restored compose file missing: {$manifestPath}");
                }
                $composeYaml[$restoredPath] = $result->stdout;
            }
        }

        return $this->planner->build($restore, '/', $composeYaml, []);
    }
}
