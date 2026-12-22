<?php

namespace App\Services\Deploy;

use App\Models\Application;
use App\Models\Backup;
use App\Models\ComposeStack;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Backup\BackupImageReferences;
use App\Services\Shared\ComposeInputResolver;
use App\Services\StorageDiscovery\ApplicationNaming;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

/**
 * Exception thrown when two projects in a single deployment plan would have colliding slugs.
 */
class DeploymentSlugCollisionException extends InvalidArgumentException {}

/**
 * Builds a deploy plan from a completed restore.
 * Pure function — no I/O, no DB writes, no config reads.
 */
class DeploymentPlanner
{
    public function __construct(
        private readonly StackProjectPlanBuilder $stackProjectPlanBuilder,
        private readonly ComposeInputResolver $composeInputResolver,
    ) {}

    /**
     * @param  array<string, string>  $composeYaml  Map of absolute restored compose-file path => YAML contents
     * @param  array<int, string>  $excludedSourcePaths  Map of storage_item_id => provided source path for excluded mounts
     * @return array{
     *     deploy_root: string,
     *     projects: list<array{
     *         project: string,
     *         working_dir: string,
     *         slug: string,
     *         deploy_path: string,
     *         compose_dir: string,
     *         files: list<array{source: string, destination: string}>,
     *         env: array{source: string, destination: string}|null,
     *         services: list<array{name: string, image: string, engine: string|null}>,
     *         binds: list<array{host_path: string, source: string, destination: string, move: bool}>,
     *         volumes: list<array{key: string, source: string, destination: string}>,
     *         databases: list<array{
     *             service: string,
     *             engine: string,
     *             database: string,
     *             user: string,
     *             password: string,
     *             dump_source: string,
     *             dump_mount: string,
     *             volume_keys: list<string>,
     *             volume_declarations: array<string, array{external: bool, name?: string}>
     *         }>,
     *         error: string|null,
     *     }>
     * }
     */
    public function build(Restore $restore, string $deployRoot, array $composeYaml, array $excludedSourcePaths = []): array
    {
        $targetPath = $restore->target_path;
        if ($targetPath === null || $targetPath === '') {
            throw new InvalidArgumentException('restore has no target path');
        }

        $targetPath = rtrim($targetPath, '/');
        $targetServerId = $restore->target_server_id ?? $restore->server_id;
        $backup = $restore->backup;
        $sourceServer = $backup->server;

        $manifestComposeFiles = $backup->manifest['compose_files'] ?? [];
        $manifestDbDumps = $backup->manifest['db_dumps'] ?? [];

        // Resolve backup image references for this restore's backup
        $imageReferences = BackupImageReferences::fromBackup($backup);

        // Get all applications for the source server, grouped by compose_project
        /** @var Collection<int, Application> $allApplications */
        $allApplications = Application::where('server_id', $sourceServer->id)->get();
        $applications = $allApplications->groupBy('compose_project');
        $nullComposeApplications = $allApplications->filter(fn ($a) => $a->compose_project === null);

        // Get all storage items for the source server, grouped by application
        /** @var Collection<int, Collection<int, StorageItem>> $storageItems */
        $storageItems = StorageItem::where('server_id', $sourceServer->id)
            ->whereNotNull('application_id')
            ->get()
            ->groupBy('application_id');

        $deployRoot = rtrim($deployRoot, '/');
        $projects = [];

        // Track slugs within this plan to detect collisions
        $slugsInPlan = [];

        foreach ($manifestComposeFiles as $index => $entry) {
            $status = $entry['status'] ?? 'ok';
            if ($status === 'failed') {
                continue;
            }

            // Selected-stacks deploy filter: when the restore names a non-empty
            // list of deploy project keys, only matching manifest entries are
            // planned. Entries with a null project are planned only when the
            // filter is empty.
            $deployProjectKeys = $restore->deploy_project_keys;
            if (is_array($deployProjectKeys) && $deployProjectKeys !== []) {
                $entryProject = $entry['project'] ?? null;
                if ($entryProject === null) {
                    continue;
                }
                $entryWorkingDir = array_key_exists('working_dir', $entry)
                    ? $entry['working_dir']
                    : null;
                if (! in_array(
                    ComposeStack::keyFor($entryProject, $entryWorkingDir),
                    $deployProjectKeys,
                    true,
                )) {
                    continue;
                }
            }

            $rawProject = $entry['project'] ?? null;
            $workingDir = $entry['working_dir'] ?? '';
            $manifestPaths = $entry['files'] ?? [];

            // Skip entries with neither files nor .env
            $hasFiles = false;
            $hasEnv = false;
            foreach ($manifestPaths as $path) {
                $base = basename((string) $path);
                if ($base === '.env') {
                    $hasEnv = true;
                } else {
                    $hasFiles = true;
                }
            }
            if (! $hasFiles && ! $hasEnv) {
                continue;
            }

            // Determine project name for slug: use raw project if available and not 'unknown', otherwise derive stable unique key
            // from manifest entry (working_dir + index) to avoid all 'unknown' entries colliding
            $isExplicitUnknownLabelled = ($rawProject === 'unknown' && $applications->has('unknown'));

            if ($rawProject !== null && $rawProject !== '' && $rawProject !== 'unknown') {
                $project = $rawProject;
                // Friendly deploy slug: name_override -> derived label -> raw project
                $slugProjectName = $this->friendlyDeploySlugName($sourceServer, (string) $rawProject, (string) $workingDir, $allApplications);
            } elseif ($isExplicitUnknownLabelled) {
                $project = 'unknown';
                $slugProjectName = 'unknown';
            } else {
                // Derive stable unique key from working_dir and index
                $baseName = $workingDir !== '' ? basename($workingDir) : 'project';
                $project = $baseName.'-'.($index + 1);
                $slugProjectName = $project;
            }

            $restoreId = $restore->id;

            // Build slug: stratum-<targetServerId>-<restoreId>-<project-slug>
            $slug = 'stratum-'.$targetServerId.'-'.$restoreId.'-'.Str::slug($slugProjectName);

            // Check for slug collision within this plan
            if (isset($slugsInPlan[$slug])) {
                // Two different manifest entries would produce the same slug
                throw new DeploymentSlugCollisionException(
                    "slug collision in deployment plan: projects '{$slugsInPlan[$slug]}' and '{$project}' both slug to '{$slug}'"
                );
            }
            $slugsInPlan[$slug] = $project;

            $deployPath = $deployRoot.'/'.$slug;
            $composeDir = $deployPath.'/compose';

            // Collect restored paths for this project's compose files (non-.env files)
            $restoredPaths = [];
            foreach ($manifestPaths as $manifestPath) {
                $manifestPath = (string) $manifestPath;
                $restoredPath = $this->composeInputResolver->restoredPath($targetPath, $manifestPath);
                if (isset($composeYaml[$restoredPath])) {
                    $restoredPaths[] = $restoredPath;
                }
            }

            if ($restoredPaths === []) {
                continue;
            }

            $files = $this->composeInputResolver->files($composeDir, $restoredPaths);

            // Find .env path: only emit an env entry when the manifest .env restored
            // path is actually present in $composeYaml. The first .env whose restored
            // path exists in $composeYaml wins; absent .env paths never set $envSourcePath.
            $envSourcePath = null;
            foreach ($manifestPaths as $manifestPath) {
                $manifestPath = (string) $manifestPath;
                if (basename($manifestPath) === '.env') {
                    $candidate = $this->composeInputResolver->restoredPath($targetPath, $manifestPath);
                    if (isset($composeYaml[$candidate])) {
                        $envSourcePath = $candidate;

                        break;
                    }
                }
            }
            $env = $envSourcePath !== null ? $this->composeInputResolver->env($composeDir, $envSourcePath) : null;

            if ($files === [] && $env === null) {
                continue;
            }

            $projectComposePaths = array_column($files, 'source');

            $isUnlabelled = ($rawProject === null || $rawProject === '' || $rawProject === 'unknown');

            // Resolve the Applications backing this manifest entry
            $resolutionError = null;
            $dumpProjectKey = $rawProject === null || $rawProject === '' ? 'unknown' : (string) $rawProject;

            if ($isUnlabelled) {
                // Explicitly labelled 'unknown' projects keep their rows when present
                if ($rawProject === 'unknown' && $applications->has('unknown')) {
                    $projectApps = $applications->get('unknown', collect());
                    $dumpProjectKey = 'unknown';
                } else {
                    // Resolve null-compose_project Applications by working_dir label
                    $matched = $nullComposeApplications->filter(function ($app) use ($workingDir) {
                        $label = $app->metadata['labels']['com.docker.compose.project.working_dir'] ?? null;

                        return $label === $workingDir;
                    })->values();

                    if ($matched->count() !== 1) {
                        $projectApps = collect();
                        $resolutionError = "could not resolve applications for entry {$workingDir}";
                    } else {
                        $projectApps = $matched;
                        $dumpProjectKey = 'unknown';
                    }
                }
            } else {
                $projectApps = $applications->get($rawProject, collect());
                $dumpProjectKey = (string) $rawProject;
            }

            // Build project-specific storage items collection
            $projectStorageItems = collect();
            foreach ($projectApps as $app) {
                $projectStorageItems->put($app->id, $storageItems->get($app->id, collect()));
            }

            // Delegate to shared StackProjectPlanBuilder for per-project construction
            $projectPlan = $this->stackProjectPlanBuilder->build(
                targetPath: $targetPath,
                projectName: $project,
                workingDir: $workingDir,
                slug: $slug,
                deployPath: $deployPath,
                composeDir: $composeDir,
                composeYaml: $composeYaml,
                projectComposePaths: $projectComposePaths,
                envSourcePath: $env['source'] ?? null,
                applications: array_values($projectApps->all()),
                storageItems: $projectStorageItems,
                manifestDbDumps: $manifestDbDumps,
                dumpProjectKey: $dumpProjectKey,
                includeDatabaseVolumes: $isUnlabelled,
                excludedSourcePaths: $excludedSourcePaths,
                imageOverrides: $imageReferences->serviceDigests($project, $workingDir),
            );

            // Merge resolution error with builder errors
            $error = $resolutionError;
            if ($projectPlan['error'] !== null) {
                $error = $error ? $error.'; '.$projectPlan['error'] : $projectPlan['error'];
            }
            $projectPlan['error'] = $error;

            $projects[] = $projectPlan;
        }

        return [
            'deploy_root' => $deployRoot,
            'projects' => $projects,
        ];
    }

    /**
     * Resolve the friendly stack name used in the deploy slug for a labelled
     * manifest entry, per the precedence:
     *   1. ComposeStack.name_override of the source-server stack row matching
     *      ComposeStack::keyFor(project, working_dir), when set and non-empty;
     *   2. the derived stack label from ApplicationNaming::projectLabels();
     *   3. the raw project label.
     *
     * @param  Collection<int, Application>  $allApplications
     */
    private function friendlyDeploySlugName(Server $sourceServer, string $rawProject, string $workingDir, Collection $allApplications): string
    {
        // 1. ComposeStack name_override — exact (project, working_dir) match
        $stackRows = ComposeStack::where('server_id', $sourceServer->id)->get()->keyBy(
            fn (ComposeStack $stack): string => ComposeStack::keyFor($stack->compose_project, $stack->compose_working_dir)
        );
        $stackRow = $stackRows->get(ComposeStack::keyFor($rawProject, $workingDir));
        if ($stackRow instanceof ComposeStack
            && is_string($stackRow->name_override)
            && $stackRow->name_override !== '') {
            return $stackRow->name_override;
        }

        // 2. Derived label — regroup by (project, working_dir) for this entry, matching
        //    the restore wizard's stack grouping.
        $projectApps = $allApplications
            ->groupBy(fn (Application $app): string => $app->compose_project === null
                ? 'app-'.$app->id
                : ComposeStack::keyFor($app->compose_project, $app->compose_working_dir))
            ->get(ComposeStack::keyFor($rawProject, $workingDir), collect());

        if ($projectApps->isNotEmpty()) {
            $labels = ApplicationNaming::projectLabels(
                (int) $sourceServer->id,
                ApplicationNaming::factsFor($projectApps),
            );
            if (isset($labels[$rawProject]) && $labels[$rawProject] !== '') {
                return $labels[$rawProject];
            }
        }

        // 3. Raw project label
        return $rawProject;
    }
}
