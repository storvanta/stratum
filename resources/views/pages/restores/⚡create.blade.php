<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Jobs\RunRestoreJob;
use App\Jobs\RunDeploymentJob;
use App\Livewire\Concerns\HandlesDeploySources;
use App\Livewire\Concerns\ProvidesRestoreArtifacts;
use App\Livewire\Restore\FileBrowser;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\ComposeStack;
use App\Models\Restore;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\Backup\DatabaseContainerDetector;
use App\Services\Deploy\DeploySourceRequirement;
use App\Services\Deploy\ManifestComposeFile;
use App\Services\Restore\AppRestorePathResolver;
use App\Services\Restore\RestoreRunner;
use App\Services\Deploy\RetainedDatabaseResetter;
use App\Services\Restore\StaleInFlightRestoreReaper;
use App\Services\StorageDiscovery\ApplicationNaming;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Restore')] class extends Component
{
    use ProvidesRestoreArtifacts;
    use HandlesDeploySources;

    public ?int $serverId = null;

    public ?int $backupId = null;

    public ?int $targetServerId = null;

    #[Url(as: 'restore', history: true)]
    public ?int $restoreId = null;

    public bool $restoreDatabases = false;

    public bool $restorePersistent = true;

    public bool $showConfirmModal = false;

    public bool $showBrowseModal = false;

    public bool $showResetRetainedDatabaseModal = false;

    public ?int $resettingRestoreId = null;

    /** @var list<string> */
    public array $resetVolumeNames = [];

    public string $resetVolumeName = '';

    /** @var list<string> */
    public array $selectedBrowsePaths = [];

    /** @var list<string> */
    public array $pickedStackHandles = [];

    public bool $deployAfterRestore = false;

    /** @var array<int, string> */
    public array $deploySourcePaths = [];

    public bool $restoreBarDismissed = false;

    /**
     * The authenticated user's servers that have at least one restorable
     * backup, ordered by name.
     *
     * @return Collection<int, Server>
     */
    #[Computed]
    public function allServers(): Collection
    {
        return Server::query()
            ->where('user_id', Auth::id())
            ->get()
            ->each(function (Server $server): void {
                $this->authorize('view', $server);
            });
    }

    #[Computed]
    public function servers(): Collection
    {
        return Server::query()
            ->where('user_id', Auth::id())
            ->whereHas('backups', fn ($q) => $q->where('status', BackupStatus::COMPLETED)->whereNotNull('snapshot_id'))
            ->with('backups')
            ->orderBy('name')
            ->get()
            ->each(function (Server $server): void {
                $this->authorize('view', $server);
            });
    }

    /**
     * Completed backups for the selected server that have a snapshot id,
     * latest first.
     *
     * @return Collection<int, Backup>
     */
    #[Computed]
    public function backups(): Collection
    {
        if ($this->selectedServer === null) {
            return collect();
        }

        return Backup::query()->where('server_id', $this->selectedServer->id)->restorable()->where('status', BackupStatus::COMPLETED)->whereNotNull('snapshot_id')->whereHas('repository.destination', fn ($query) => $query->where('user_id', Auth::id()))->with('repository.destination')->orderByDesc('id')->get();
    }

    /**
     * Non-archived applications on the selected server whose data exists in
     * the selected backup snapshot, grouped by compose stack.
     *
     * Null-project apps are individual groups (never merged into one null pile).
     *
     * @return list<array{handle: string, display_name: string, path_count: int, application_ids: list<int>}>
     */
    #[Computed]
    public function stacksInBackup(): array
    {
        $backup = $this->selectedBackup;
        $server = $this->selectedServer;

        if ($backup === null || $server === null) {
            return [];
        }

        $applications = Application::query()->where('server_id', $server->id)->whereNull('archived_at')->orderBy('id')->get();

        if ($applications->isEmpty()) {
            return [];
        }

        /** @var array<string, list<Application>> $groups */
        $groups = [];
        foreach ($applications as $application) {
            $groupKey = $application->compose_project !== null ? ComposeStack::keyFor($application->compose_project, $application->compose_working_dir) : 'app-'.$application->id;

            $groups[$groupKey][] = $application;
        }

        $stackRows = ComposeStack::query()->where('server_id', $server->id)->get()->keyBy(fn (ComposeStack $stack): string => ComposeStack::keyFor($stack->compose_project, $stack->compose_working_dir));

        $resolver = app(AppRestorePathResolver::class);
        $entries = [];

        foreach ($groups as $groupKey => $groupApps) {
            $derived = $resolver->resolve($backup, $groupApps);

            if ($derived === []) {
                continue;
            }

            $first = $groupApps[0];
            $isStandalone = $first->compose_project === null;

            if ($isStandalone) {
                $displayName = $first->displayName();
            } else {
                $stackRow = $stackRows->get($groupKey);
                $displayName = is_string($stackRow?->name_override) && $stackRow->name_override !== '' ? $stackRow->name_override : ApplicationNaming::projectLabels($server->id, ApplicationNaming::factsFor(collect($groupApps)))[$first->compose_project] ?? $first->compose_project;
            }

            $entries[] = [
                'handle' => md5($groupKey),
                'display_name' => $displayName,
                'path_count' => count($derived),
                'application_ids' => array_map(static fn (Application $app): int => (int) $app->id, $groupApps),
            ];
        }

        usort($entries, static fn (array $a, array $b): int => strnatcasecmp($a['display_name'], $b['display_name']));

        return $entries;
    }

    #[Computed]
    public function selectedServer(): ?Server
    {
        if ($this->serverId === null) {
            return null;
        }

        return $this->servers->firstWhere('id', $this->serverId);
    }

    #[Computed]
    public function selectedBackup(): ?Backup
    {
        if ($this->backupId === null) {
            return null;
        }

        return $this->backups->firstWhere('id', $this->backupId);
    }

    /**
     * Whether the selected backup actually contains DB dumps in its snapshot.
     * The Database component is enabled only when a dump exists.
     */
    #[Computed]
    public function backupHasDumps(): bool
    {
        $backup = $this->selectedBackup;

        return $backup !== null && is_array($backup->manifest['db_dumps'] ?? null) && count($backup->manifest['db_dumps']) > 0;
    }

    /**
     * The target root the restore will land in. Shows the stable base
     * (base/server/backup) before the run is dispatched; the exact
     * deterministic path from RestoreRunner::buildTargetPath() requires
     * a persisted row ID which we only have after confirm.
     */
    #[Computed]
    public function targetPreview(): string
    {
        $selectedServer = $this->selectedServer;
        $executionServer = $this->selectedTarget ?? $selectedServer;
        $base = config('restore.base_dir');

        if ($executionServer === null) {
            return $base;
        }

        return "{$base}/{$executionServer->id}/".($this->backupId ?? '…');
    }

    /**
     * Eligible target servers for a cross-host data restore: owned by the
     * authenticated user, CONNECTED, and not the source server.
     *
     * @return Collection<int, Server>
     */
    #[Computed]
    public function targetServers(): Collection
    {
        $source = $this->selectedServer;

        if ($source === null) {
            return collect();
        }

        return Server::query()
            ->where('user_id', Auth::id())
            ->where('id', '!=', $source->id)
            ->where('connection_status', ServerConnectionStatus::CONNECTED)
            ->orderBy('name')
            ->get()
            ->each(function (Server $server): void {
                $this->authorize('view', $server);
            });
    }

    /**
     * The selected target server, resolved against the eligible set.
     */
    #[Computed]
    public function selectedTarget(): ?Server
    {
        if ($this->targetServerId === null) {
            return null;
        }

        return $this->targetServers->firstWhere('id', $this->targetServerId);
    }

    public function updatedServerId(): void
    {
        $this->targetServerId = null;
        $this->backupId = null;
        $this->restoreDatabases = false;
        $this->restorePersistent = true;
        $this->selectedBrowsePaths = [];
        $this->pickedStackHandles = [];
        $this->deployAfterRestore = false;
        $this->deploySourcePaths = [];
    }

    public function updatedTargetServerId(): void
    {
        $this->deployAfterRestore = false;
        $this->deploySourcePaths = [];
    }
    public function updatedBackupId(): void
    {
        $this->restoreDatabases = $this->backupHasDumps;
        $this->restorePersistent = true;
        $this->selectedBrowsePaths = [];
        $this->pickedStackHandles = [];
        $this->deploySourcePaths = [];
    }

    public function mount(): void
    {
        if ($this->restoreId === null) {
            return;
        }

        $restore = Restore::query()->whereKey($this->restoreId)->whereHas('backup', fn ($query) => $query->whereHas('repository.destination', fn ($destQuery) => $destQuery->where('user_id', Auth::id())))->first();

        if (! $restore instanceof Restore) {
            $this->restoreId = null;

            return;
        }

        try {
            $this->authorize('view', $restore);
        } catch (AuthorizationException $e) {
            $this->restoreId = null;

            return;
        }

        $this->serverId = $restore->server_id;
    }

    /**
     * D6: at most one QUEUED/RUNNING restore per server, scoped to owned servers.
     * Mirrors the partial unique indexes on restores (target_server_id when set,
     * else server_id).
     */
    #[Computed]
    public function serverHasActiveRestore(): bool
    {
        if ($this->selectedServer === null) {
            return false;
        }

        $owned = fn ($server) => Restore::executingOn($server)
            ->whereHas('backup', fn ($query) => $query->whereHas('repository.destination', fn ($destQuery) => $destQuery->where('user_id', Auth::id())))
            ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
            ->exists();

        if ($owned($this->selectedServer)) {
            return true;
        }

        $target = $this->selectedTarget;

        if ($target !== null) {
            return $owned($target);
        }

        return false;
    }

    /**
     * Recent restores for the selected server, newest first.
     *
     * @return Collection<int, Restore>
     */
    #[Computed]
    public function recentRestores(): Collection
    {
        if ($this->selectedServer === null) {
            return collect();
        }

        $restores = Restore::where('server_id', $this->selectedServer->id)
            ->whereHas('backup', fn ($query) => $query->whereHas('repository.destination', fn ($destQuery) => $destQuery->where('user_id', Auth::id())))
            ->with(['backup', 'deployments'])
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        if ($this->restoreId !== null) {
            $deepLinked = Restore::query()
                ->whereKey($this->restoreId)
                ->where('server_id', $this->selectedServer->id)
                ->whereHas('backup', fn ($query) => $query->whereHas('repository.destination', fn ($destQuery) => $destQuery->where('user_id', Auth::id())))
                ->with(['backup', 'deployments'])
                ->first();

            if ($deepLinked instanceof Restore && ! $restores->contains('id', $deepLinked->id)) {
                $restores = $restores->push($deepLinked)->sortByDesc('id')->values();
            }
        }

        return $restores;
    }

    /**
     * Open the confirm modal for resetting a retained database volume.
     */
    public function openResetRetainedDatabaseModal(int $restoreId): void
    {
        $restore = $this->authorizeDownload($restoreId);

        $this->resettingRestoreId = $restore->id;
        $resetter = app(RetainedDatabaseResetter::class);
        $failedProjectSlugs = $resetter->failedProjectsWithRetainedDatabase($restore);
        $this->resetVolumeNames = $resetter->volumeNames($restore, $failedProjectSlugs);
        $this->resetVolumeName = '';
        $this->showResetRetainedDatabaseModal = true;
    }

    public function closeResetRetainedDatabaseModal(): void
    {
        $this->showResetRetainedDatabaseModal = false;
        $this->resettingRestoreId = null;
        $this->resetVolumeNames = [];
        $this->resetVolumeName = '';
    }

    /**
     * User-gated reset of a retained database import on a failed deployment.
     */
    public function resetRetainedDatabase(int $restoreId): void
    {
        $restore = $this->authorizeDownload($restoreId);

        $expected = $this->resetVolumeNames[0] ?? null;
        if ($expected !== null) {
            $typed = $this->resetVolumeName;
            if ($typed !== $expected) {
                Flux::toast(variant: 'danger', text: __('Type the volume name to confirm before resetting.'));

                return;
            }
        }

        $resetter = app(RetainedDatabaseResetter::class);
        $failedProjectSlugs = $resetter->failedProjectsWithRetainedDatabase($restore);

        $result = $resetter->resetRetainedDatabase($restore, $failedProjectSlugs);

        if (($result['refused'] ?? false) === true) {
            Flux::toast(variant: 'danger', text: (string) ($result['message'] ?? __('Cannot reset retained database')));

            return;
        }

        if (($result['removed'] ?? 0) > 0) {
            $restore
                ->deployments()
                ->where('status', DeploymentStatus::FAILED)
                ->where(function ($query) {
                    $query->where('error', 'like', '%not retryable%')
                        ->orWhere('error', 'like', '%failed to populate volume%')
                        ->orWhere('log_tail', 'like', '%failed to populate volume%');
                })
                ->update(['error' => null]);

            $this->closeResetRetainedDatabaseModal();

            try {
                RunDeploymentJob::dispatch($restore->id);
            } catch (\Throwable $e) {
                Flux::toast(variant: 'danger', text: __('Deployment retry failed: :message', ['message' => $e->getMessage()]));

                return;
            }

            Flux::toast(variant: 'success', text: __('Deployment retry queued'));

            return;
        }

        Flux::toast(variant: 'info', text: __('No retained database volumes were removed'));
    }

    #[Computed]
    public function hasRunningRestore(): bool
    {
        if ($this->selectedServer === null) {
            return false;
        }

        $exists = Restore::executingOn($this->selectedServer)
            ->whereHas('backup', fn ($query) => $query->whereHas('repository.destination', fn ($destQuery) => $destQuery->where('user_id', Auth::id())))
            ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
            ->exists();

        // Reset dismiss flag when no in-flight restore exists, so the bar
        // reappears automatically when a new restore starts.
        if (! $exists) {
            $this->restoreBarDismissed = false;
        }

        return $exists;
    }

    /**
     * Get the newest in-flight restore for the selected server.
     */
    #[Computed]
    public function newestInFlightRestore(): ?Restore
    {
        if ($this->selectedServer === null) {
            return null;
        }

        return Restore::executingOn($this->selectedServer)
            ->whereHas('backup', fn ($query) => $query->whereHas('repository.destination', fn ($destQuery) => $destQuery->where('user_id', Auth::id())))
            ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
            ->orderByRaw("case when status = 'running' then 0 else 1 end")
            ->orderByRaw('started_at desc nulls last')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Plan items with SKIP or EXCLUDE policy that require deploy source paths when deployAfterRestore is true,
     * restricted to the stacks that will deploy.
     *
     * @return Collection<int, BackupPlanItem>
     */
    #[Computed]
    public function deploySourceItems(): Collection
    {
        $backup = $this->selectedBackup;

        if ($backup === null) {
            return collect();
        }

        $plan = $backup->plan;

        if ($plan === null) {
            return collect();
        }

        $manifestComposeFiles = $backup->manifest['compose_files'] ?? [];

        // Restrict to stacks that will deploy when stack selection is used.
        $pickedKeys = $this->pickedStackKeys();

        if ($this->pickedStackHandles !== [] && $pickedKeys !== []) {
            $manifestComposeFiles = ComposeStack::filterManifestEntries($manifestComposeFiles, $pickedKeys);
        }

        $manifestComposeFiles = collect($manifestComposeFiles)
            ->map(fn (array $file) => new ManifestComposeFile(
                project: $file['project'] ?? null,
                status: $file['status'] ?? null,
                workingDir: $file['working_dir'] ?? null,
                files: $file['files'] ?? null,
            ))
            ->all();

        $requirement = $this->deploySourceRequirement();

        $items = $requirement->get($plan, $manifestComposeFiles)
            ->reject(fn (BackupPlanItem $item): bool => $requirement->isStaleForDeploy($item));

        if ($this->pickedStackHandles !== [] && $pickedKeys !== []) {
            $items = $items->filter(function (BackupPlanItem $item) use ($pickedKeys): bool {
                $application = $item->storageItem?->application;

                if ($application === null || $application->compose_project === null || $application->compose_project === '' || $application->compose_project === 'unknown') {
                    return false;
                }

                return in_array(
                    ComposeStack::keyFor($application->compose_project, $application->compose_working_dir),
                    $pickedKeys,
                    true,
                );
            });
        }

        return $items->values();
    }

    /**
     * Compose keys of the picked stacks.
     *
     * @return list<string>
     */
    private function pickedStackKeys(): array
    {
        if ($this->pickedStackHandles === []) {
            return [];
        }

        $stacksByHandle = collect($this->stacksInBackup)->keyBy('handle');
        $keys = [];

        foreach ($this->pickedStackHandles as $handle) {
            $entry = $stacksByHandle->get($handle);

            if (! is_array($entry)) {
                continue;
            }

            $apps = Application::query()->whereIn('id', $entry['application_ids'])->get();

            foreach ($apps as $app) {
                if ($app->compose_project === null || $app->compose_project === '' || $app->compose_project === 'unknown') {
                    continue;
                }

                $key = ComposeStack::keyFor($app->compose_project, $app->compose_working_dir);

                if (! in_array($key, $keys, true)) {
                    $keys[] = $key;
                }
            }
        }

        return $keys;
    }

    /**
     * Applications belonging to the stacks that will deploy.
     *
     * @return Collection<int, Application>
     */
    private function deployingApplications(): Collection
    {
        $stacks = $this->stacksInBackup;
        $handles = $this->pickedStackHandles !== [] ? $this->pickedStackHandles : array_column($stacks, 'handle');

        $stacksByHandle = collect($stacks)->keyBy('handle');
        $ids = [];

        foreach ($handles as $handle) {
            $entry = $stacksByHandle->get($handle);

            if (is_array($entry)) {
                foreach ($entry['application_ids'] as $id) {
                    $ids[] = $id;
                }
            }
        }

        if ($ids === []) {
            return collect();
        }

        return Application::query()->whereIn('id', $ids)->get();
    }

    /**
     * Whether any deploying stack contains a database container.
     */
    private function deployingStackHasDatabase(): bool
    {
        foreach ($this->deployingApplications() as $application) {
            if (DatabaseContainerDetector::engineFor((string) ($application->image ?? '')) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate the selection and open the confirmation modal.
     * The QUEUED Restore row is created at dispatch time in confirmRestore()
     * (create-at-dispatch), so an abandoned modal never leaves a row that
     * blocks re-dispatch via the partial unique index.
     */
    public function openConfirm(): void
    {
        $server = $this->selectedServer;
        $backup = $this->selectedBackup;

        if ($server === null || $backup === null) {
            $this->dispatch('toast', text: 'Select a server and a backup to restore', variant: 'error');

            return;
        }

        $this->authorize('update', $server);

        // File-browser path selections (no stack grouping) materialise an
        // arbitrary subset of the snapshot and never deploy; stack-picked
        // selections restore exactly the picked stacks' data, compose files,
        // and dumps and are the designed deploy flow (ADR 0005 §10).
        if ($this->deployAfterRestore && $this->hasBrowseSelection && $this->pickedStackHandles === []) {
            $this->dispatch('toast', text: 'Deploying stacks needs a full component restore — path-selected restores cannot deploy', variant: 'error');

            return;
        }

        // Resolve the target host (if any) against the eligible set. A
        // missing, foreign, not-CONNECTED, or source-equal target aborts.
        $target = $this->selectedTarget;

        if ($this->targetServerId !== null && $target === null) {
            $this->dispatch('toast', text: 'Invalid target server', variant: 'error');

            return;
        }

        // Reap orphaned QUEUED/RUNNING restores for this server BEFORE the
        // guard — a stranded row would otherwise refuse the very run that
        // could clear it.
        app(StaleInFlightRestoreReaper::class)->reap($server);

        if ($target !== null) {
            app(StaleInFlightRestoreReaper::class)->reap($target);
        }

        if ($this->serverHasActiveRestore) {
            $this->dispatch('toast', text: 'A restore is already running for this server', variant: 'error');

            return;
        }

        // Validation differs by mode: browse selection (include_paths) vs component checkboxes
        if ($this->hasBrowseSelection) {
            // Browse mode: at least one path must be selected (enforced by FileBrowser cap)
            // No component checkbox validation needed
        } else {
            // Component mode: at least one component checkbox must be checked
            if (! $this->restoreDatabases && ! $this->restorePersistent) {
                $this->dispatch('toast', text: 'Select at least one component to restore', variant: 'error');

                return;
            }

            if ($this->restoreDatabases && ! $this->backupHasDumps) {
                $this->dispatch('toast', text: 'This backup contains no database dumps', variant: 'error');

                return;
            }
        }

        // Database hard-require for deploy-after-restore
        if ($this->deployAfterRestore && $this->deployingStackHasDatabase() && ! $this->restoreDatabases) {
            $this->dispatch('toast', text: 'restore the databases too — deployed stacks start their database services from the restored dumps', variant: 'error');

            return;
        }

        $this->seedDeploySourcePaths($this->deploySourceItems);

        $this->showConfirmModal = true;
    }

    public function confirmRestore(AuditLogger $audit): void
    {
        $server = $this->selectedServer;
        $backup = $this->selectedBackup;

        if ($server === null || $backup === null) {
            $this->dispatch('toast', text: 'Select a server and a backup to restore', variant: 'error');

            return;
        }

        $this->authorize('update', $server);

        // File-browser path selections (no stack grouping) materialise an
        // arbitrary subset of the snapshot and never deploy; stack-picked
        // selections restore exactly the picked stacks' data, compose files,
        // and dumps and are the designed deploy flow (ADR 0005 §10).
        if ($this->deployAfterRestore && $this->hasBrowseSelection && $this->pickedStackHandles === []) {
            $this->dispatch('toast', text: 'Deploying stacks needs a full component restore — path-selected restores cannot deploy', variant: 'error');

            return;
        }

        // Resolve the target host (if any) against the eligible set. A
        // missing, foreign, not-CONNECTED, or source-equal target aborts.
        $target = $this->selectedTarget;

        if ($this->targetServerId !== null && $target === null) {
            $this->dispatch('toast', text: 'Invalid target server', variant: 'error');

            return;
        }

        // Defense-in-depth: deploying stacks requires a target host different
        // from the source. The UI hides the toggle for same-host restores, but
        // Livewire state can be forced; never persist deploy_after_restore on
        // a restore with no target_server_id.
        if ($this->deployAfterRestore && $target === null) {
            $this->dispatch('toast', text: 'Start stacks needs a target host different from the source', variant: 'error');

            return;
        }

        // Re-validate the guard at dispatch time (create-at-dispatch)
        app(StaleInFlightRestoreReaper::class)->reap($server);

        if ($target !== null) {
            app(StaleInFlightRestoreReaper::class)->reap($target);
        }

        if ($this->serverHasActiveRestore) {
            $this->dispatch('toast', text: 'A restore is already running for this server', variant: 'error');

            return;
        }

        // Validation differs by mode: browse selection (include_paths) vs component checkboxes
        if ($this->hasBrowseSelection) {
            // Browse mode: at least one path must be selected
            // (FileBrowser enforces cap server-side; empty array would be caught by runner)
        } else {
            // Component mode: at least one component checkbox must be checked
            if (! $this->restoreDatabases && ! $this->restorePersistent) {
                $this->dispatch('toast', text: 'Select at least one component to restore', variant: 'error');

                return;
            }

            if ($this->restoreDatabases && ! $this->backupHasDumps) {
                $this->dispatch('toast', text: 'This backup contains no database dumps', variant: 'error');

                return;
            }
        }

        // Database hard-require for deploy-after-restore
        if ($this->deployAfterRestore && $this->deployingStackHasDatabase() && ! $this->restoreDatabases) {
            $this->dispatch('toast', text: 'restore the databases too — deployed stacks start their database services from the restored dumps', variant: 'error');

            return;
        }

        // Excluded-mount deploy source capture
        if ($this->deployAfterRestore) {
            $unresolved = $this->guardAndPersistDeploySources(
                $this->deploySourceItems,
                fn (string $text) => $this->dispatch('toast', text: $text, variant: 'error'),
                fn (BackupPlanItem $item) => ($item->storageItem?->application?->name ?? $item->storageItem?->name ?? 'Unknown').': '.$item->mount_path,
                fn (array $labels) => 'Deploy source path required for '.implode(', ', $labels),
            );

            if ($unresolved !== []) {
                return;
            }
        }

        // Compute deploy_project_keys when stack selection used
        $deployProjectKeys = null;

        if ($this->pickedStackHandles !== []) {
            $keys = $this->pickedStackKeys();

            $deployProjectKeys = $keys === [] ? null : $keys;
        }

        // Create the QUEUED Restore row at dispatch moment
        $restore = Restore::create([
            'server_id' => $server->id,
            'backup_id' => $backup->id,
            'target_server_id' => $this->targetServerId,
            'status' => RestoreStatus::QUEUED,
            'restore_databases' => $this->restoreDatabases,
            'restore_persistent' => $this->restorePersistent,
            'include_paths' => $this->hasBrowseSelection ? $this->selectedBrowsePaths : null,
            'deploy_after_restore' => $this->deployAfterRestore,
            'deploy_project_keys' => $deployProjectKeys,
        ]);

        $runner = app(RestoreRunner::class);
        $targetPath = $runner->buildTargetPath($restore, $target);

        $restore->update(['target_path' => $targetPath]);

        RunRestoreJob::dispatch($restore->id);

        $audit->record(AuditAction::RESTORE_CREATE, AuditResult::SUCCESS, Restore::class, $restore->id, "Restore #{$restore->id} for {$server->name}", ['restore_id' => $restore->id, 'server_id' => $server->id, 'backup_id' => $restore->backup_id, 'target_server_id' => $restore->target_server_id]);

        $this->dispatch('toast', text: 'Restore started — files land in a fresh folder, originals untouched', variant: 'success');

        $this->resetWizard();
    }

    /**
     * Cancel the confirmation modal without dispatching anything.
     * No staged row exists (create-at-dispatch), so just close the modal.
     */
    public function closeConfirm(): void
    {
        $this->showConfirmModal = false;
    }

    /**
     * Dismiss the sticky in-flight restore bar.
     */
    public function dismissRestoreBar(): void
    {
        $this->restoreBarDismissed = true;
    }

    #[Computed]
    public function hasBrowseSelection(): bool
    {
        return $this->selectedBrowsePaths !== [];
    }

    public function openBrowse(): void
    {
        [$server, $backup] = $this->resolvedBackupContext();

        // Authorize FIRST (16c) — even if null, the policy will deny
        $this->authorize('view', $server);
        $this->authorize('view', $backup);

        if ($server === null || $backup === null) {
            $this->dispatch('toast', text: 'Select a server and a backup to restore', variant: 'error');

            return;
        }

        $this->showBrowseModal = true;
    }

    public function closeBrowse(): void
    {
        $this->showBrowseModal = false;
    }

    #[On('apply-selection')]
    public function applyBrowseSelection(array $paths): void
    {
        [$server, $backup] = $this->resolvedBackupContext();

        $this->authorize('view', $server);
        $this->authorize('view', $backup);

        // Server-side cap on the carried payload: the FileBrowser already caps
        // per-path toggles, but the wizard must refuse an over-cap list on this
        // trust boundary too (a forged event or direct component-state write
        // never reaches the browse component's own guard).
        $maxSelected = (int) config('restore.browse_max_selected', 50);

        if (count($paths) > $maxSelected) {
            $this->dispatch('toast', text: "Selection limit of {$maxSelected} paths reached.", variant: 'error');

            return;
        }

        $this->selectedBrowsePaths = $paths;
        $this->pickedStackHandles = [];
        $this->showBrowseModal = false;

        // Applied selection switches the blade into browse mode via hasBrowseSelection;
        // checkboxes keep their values so clearing the selection restores the previous component intent.
    }

    public function applyStackToggle(string $stackHandle): void
    {
        [$server, $backup] = $this->resolvedBackupContext();

        $this->authorize('view', $server);
        $this->authorize('view', $backup);

        if ($server === null || $backup === null) {
            $this->dispatch('toast', text: 'Select a server and a backup to restore', variant: 'error');

            return;
        }

        $entry = collect($this->stacksInBackup)->firstWhere('handle', $stackHandle);

        if (! is_array($entry)) {
            $this->dispatch('toast', text: 'Selected stack is not available for this backup', variant: 'error');

            return;
        }

        $isPicked = in_array($stackHandle, $this->pickedStackHandles, true);
        $nextHandles = $isPicked ? array_values(array_filter($this->pickedStackHandles, static fn (string $handle): bool => $handle !== $stackHandle)) : [...$this->pickedStackHandles, $stackHandle];

        $union = $this->unionPathsForStackHandles($server, $backup, $nextHandles);

        if ($union === null) {
            $this->dispatch('toast', text: 'Selected stack is not available for this backup', variant: 'error');

            return;
        }

        $maxSelected = (int) config('restore.browse_max_selected', 50);

        if (count($union) > $maxSelected) {
            $this->dispatch('toast', text: "Selection limit of {$maxSelected} paths reached.", variant: 'error');

            return;
        }

        $this->pickedStackHandles = $nextHandles;
        $this->selectedBrowsePaths = $union;
        $this->showBrowseModal = false;
    }

    /**
     * @return array{0: ?Server, 1: ?Backup}
     */
    private function resolvedBackupContext(): array
    {
        $server = Server::query()->where('user_id', Auth::id())->where('id', $this->serverId)->first();

        $backup = null;
        if ($server !== null) {
            $backup = Backup::query()->where('server_id', $server->id)->restorable()->where('id', $this->backupId)->where('status', BackupStatus::COMPLETED)->whereNotNull('snapshot_id')->whereHas('repository.destination', fn ($query) => $query->where('user_id', Auth::id()))->with('repository.destination')->first();
        }

        return [$server, $backup];
    }

    /**
     * @param  list<string>  $handles
     * @return list<string>|null
     */
    private function unionPathsForStackHandles(Server $server, Backup $backup, array $handles): ?array
    {
        if ($handles === []) {
            return [];
        }

        $stacksByHandle = collect($this->stacksInBackup)->keyBy('handle');
        $resolver = app(AppRestorePathResolver::class);
        $paths = [];

        foreach ($handles as $handle) {
            $entry = $stacksByHandle->get($handle);

            if (! is_array($entry)) {
                return null;
            }

            $apps = Application::query()->whereIn('id', $entry['application_ids'])->where('server_id', $server->id)->whereNull('archived_at')->orderBy('id')->get()->all();

            if ($apps === []) {
                return null;
            }

            $derived = $resolver->resolve($backup, $apps);

            if ($derived === []) {
                return null;
            }

            foreach ($derived as $path) {
                $paths[$path] = true;
            }
        }

        $union = array_keys($paths);
        sort($union);

        return array_values($union);
    }

    public function clearBrowseSelection(): void
    {
        $this->selectedBrowsePaths = [];
        $this->pickedStackHandles = [];
    }

    private function resetWizard(): void
    {
        $this->targetServerId = null;
        $this->showConfirmModal = false;
        $this->showBrowseModal = false;
        $this->selectedBrowsePaths = [];
        $this->pickedStackHandles = [];
        $this->backupId = null;
        $this->restoreDatabases = false;
        $this->restorePersistent = true;
        $this->deployAfterRestore = false;
        $this->deploySourcePaths = [];
    }
};
?>

<x-slot name="title">{{ __('Restore') }}</x-slot>

<section class="w-full">
    <div class="flex flex-col gap-6">
        <div>
            <flux:heading size="xl">{{ __('Restore backups') }}</flux:heading>
            <flux:subheading>
                {{ __('Select a backup, choose what to restore, and keep your running data untouched.') }}
            </flux:subheading>
        </div>

        @if ($this->allServers->isEmpty())
            <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-border px-6 py-16 text-center">
                <flux:icon.archive-box variant="solid" class="size-10 text-text-muted" />

                <flux:heading level="2" class="mt-4">{{ __('No servers yet') }}</flux:heading>

                <flux:text class="mt-2 max-w-sm">
                    {{ __('Connect a server and run a backup before you can restore.') }}
                </flux:text>

                <flux:button :href="route('servers.create')" variant="primary" class="mt-6" wire:navigate data-test="add-first-server">
                    <flux:icon.plus variant="mini" />
                    {{ __('Add your first server') }}
                </flux:button>
            </div>
        @elseif ($this->servers->isEmpty())
            <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-border px-6 py-16 text-center">
                <flux:icon.archive-box variant="solid" class="size-10 text-text-muted" />

                <flux:heading level="2" class="mt-4">{{ __('No restorable backups yet') }}</flux:heading>

                <flux:text class="mt-2 max-w-sm">
                    {{ __('Your servers are connected, but none has a completed backup yet. Once a backup completes, its restorable points appear here.') }}
                </flux:text>

                <flux:button :href="route('servers.index')" variant="primary" class="mt-6" wire:navigate data-test="view-servers">
                    <flux:icon.eye variant="mini" />
                    {{ __('View your servers') }}
                </flux:button>
            </div>
        @else
            {{-- In-flight restore sticky bar --}}
            <div wire:poll.3s class="contents">
                @if ($this->hasRunningRestore && !$this->restoreBarDismissed)
                    @php
                        $latestRestore = $this->newestInFlightRestore;
                        $label = '1 restore running for ' . $this->selectedServer->name;
                        $badgeLabel = $latestRestore ? $latestRestore->status->label() : '';
                        $badgeColor = $latestRestore ? $latestRestore->status->badgeColor() : 'slate';
                    @endphp
                    <x-ops.in-flight variant="sticky" :label="$label" :badgeLabel="$badgeLabel" :badgeColor="$badgeColor" :percent="$latestRestore?->progress_percent" :bytes-done="$latestRestore?->progress_bytes_done" :bytes-total="$latestRestore?->progress_total_bytes" :dismiss="'dismissRestoreBar'" data-test="restore-in-flight-bar">
                    </x-ops.in-flight>
                @endif
            </div>

            <flux:card>
                <div class="grid gap-6 sm:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('Server') }}</flux:label>
                        <flux:select wire:model.live="serverId" searchable data-test="restore-server-select">
                            <flux:select.option value="">—</flux:select.option>
                            @foreach ($this->servers as $serverOption)
                                <flux:select.option :value="$serverOption->id" :selected="$serverOption->id === (int) $this->serverId">
                                    {{ $serverOption->name }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Backup snapshot') }}</flux:label>
                        <flux:select wire:model.live="backupId" searchable data-test="restore-backup-select" :disabled="$this->serverId === null">
                            <flux:select.option value="">—</flux:select.option>
                            @foreach ($this->backups as $backupOption)
                                <flux:select.option :value="$backupOption->id">
                                    #{{ $backupOption->id }} · {{ \App\Support\LocalTime::format($backupOption->created_at) }} ·
                                    {{ \Illuminate\Support\Str::limit($backupOption->snapshot_id, 16) }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Restore to (target host)') }}</flux:label>
                        <flux:select wire:model.live="targetServerId" searchable data-test="restore-target-select" :disabled="$this->serverId === null">
                            <flux:select.option value="">{{ __('Source server (default)') }}</flux:select.option>
                            @foreach ($this->targetServers as $targetOption)
                                <flux:select.option :value="$targetOption->id" :selected="$targetOption->id === (int) $this->targetServerId">
                                    {{ $targetOption->name }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </flux:field>
            </flux:card>

            @if ($this->selectedBackup !== null)
                <flux:card>
                    <flux:heading size="sm">{{ __('Choose what to restore') }}</flux:heading>

                    @if ($this->stacksInBackup !== [])
                        <div class="mt-4 rounded-lg border border-border p-4" data-test="apps-in-backup">
                            <div class="flex items-center justify-between gap-3">
                                <div>
                                    <flux:heading size="xs">{{ __('Apps in this backup') }}</flux:heading>
                                    <flux:text size="sm" class="text-text-muted">
                                        {{ __('Pick a stack to fill the restore selection with its backed-up paths.') }}
                                    </flux:text>
                                </div>
                            </div>

                            <div class="mt-3 space-y-2">
                                @foreach ($this->stacksInBackup as $stack)
                                    @php
                                        $isSelectedStack = in_array($stack['handle'], $this->pickedStackHandles, true);
                                        $pathCount = (int) $stack['path_count'];
                                    @endphp
                                    <button type="button" wire:click="applyStackToggle('{{ $stack['handle'] }}')" wire:key="restore-stack-{{ $stack['handle'] }}" data-test="restore-stack-{{ $stack['handle'] }}" @class([
                                        'flex w-full items-center justify-between gap-4 rounded-lg border px-3 py-2 text-left transition',
                                        'border-blue-200 bg-blue-50 dark:border-blue-800 dark:bg-blue-900/30' => $isSelectedStack,
                                        'border-border hover:border-border hover:bg-surface-sunken' => !$isSelectedStack,
                                    ]) aria-pressed="{{ $isSelectedStack ? 'true' : 'false' }}">
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-2">
                                                <span class="truncate font-medium text-text-primary">{{ $stack['display_name'] }}</span>
                                                @if ($isSelectedStack)
                                                    <flux:icon.check-circle variant="mini" class="size-4 shrink-0 text-blue-600 dark:text-blue-400" aria-hidden="true" />
                                                @endif
                                            </div>
                                            <flux:text size="sm" class="text-text-muted">
                                                {{ trans_choice(':count path|:count paths', $pathCount, ['count' => $pathCount]) }}
                                            </flux:text>
                                        </div>
                                        <span @class([
                                            'text-sm font-medium',
                                            'text-blue-700 dark:text-blue-300' => $isSelectedStack,
                                            'text-text-secondary' => !$isSelectedStack,
                                        ])>
                                            {{ $isSelectedStack ? __('Selected') : __('Use paths') }}
                                        </span>
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    <div class="mt-4 grid gap-3 sm:grid-cols-3">
                        <div class="space-y-3">
                            @if ($this->hasBrowseSelection)
                                {{-- Browse mode: component checkboxes disabled with caption --}}
                                <div class="flex items-center justify-between gap-3 rounded-lg border border-border p-3">
                                    <div>
                                        <flux:text class="font-medium">{{ __('Database') }}</flux:text>
                                        <flux:text size="sm" class="text-text-muted">
                                            {{ __('Specific files selected via file browser') }}
                                        </flux:text>
                                    </div>
                                    <flux:checkbox disabled />
                                </div>

                                <div class="flex items-center justify-between gap-3 rounded-lg border border-border p-3">
                                    <div>
                                        <flux:text class="font-medium">{{ __('Persistent files') }}</flux:text>
                                        <flux:text size="sm" class="text-text-muted">
                                            {{ __('Specific files selected via file browser') }}
                                        </flux:text>
                                    </div>
                                    <flux:checkbox disabled />
                                </div>

                                {{-- Cache: deliberately unavailable/greyed out, never just an unchecked box --}}
                                <div class="flex items-center justify-between gap-3 rounded-lg border border-border bg-surface-sunken p-3 opacity-60">
                                    <div>
                                        <flux:text class="font-medium text-text-muted">
                                            {{ __('Cache') }}</flux:text>
                                        <flux:text size="sm" class="text-text-muted">
                                            {{ __('Never backed up — excluded data is not a restore option') }}
                                        </flux:text>
                                    </div>
                                    <flux:checkbox disabled data-test="restore-component-cache" />
                                </div>

                                {{-- Browse selection summary + clear action --}}
                                <div class="mt-3 flex items-center justify-between gap-4 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 dark:border-blue-800 dark:bg-blue-900/30">
                                    <div class="flex items-center gap-3">
                                        <flux:icon.check-circle class="size-5 shrink-0 text-blue-600 dark:text-blue-400" aria-hidden="true" />
                                        <div>
                                            <flux:text class="font-medium text-blue-800 dark:text-blue-200">
                                                @if ($this->pickedStackHandles !== [])
                                                    {{ trans_choice(':count stack|:count stacks', count($this->pickedStackHandles), ['count' => count($this->pickedStackHandles)]) }} · {{ trans_choice(':count path selected|:count paths selected', count($this->selectedBrowsePaths), ['count' => count($this->selectedBrowsePaths)]) }}
                                                @else
                                                    {{ trans_choice(':count path selected|:count paths selected', count($this->selectedBrowsePaths), ['count' => count($this->selectedBrowsePaths)]) }}
                                                @endif
                                            </flux:text>
                                            <flux:text size="sm" class="text-blue-700 dark:text-blue-300">
                                                {{ __('Click to change selection') }}
                                            </flux:text>
                                        </div>
                                    </div>
                                    <flux:button variant="ghost" size="xs" wire:click="clearBrowseSelection" icon="x-mark" aria-label="{{ __('Clear file selection and return to component mode') }}" data-test="browse-clear-selection-wizard" />
                                </div>
                            @else
                                {{-- Component mode: normal checkboxes --}}
                                <div class="flex items-center justify-between gap-3 rounded-lg border border-border p-3">
                                    <div>
                                        <flux:text class="font-medium">{{ __('Database') }}</flux:text>
                                        <flux:text size="sm" class="text-text-muted">
                                            {{ $this->backupHasDumps ? __('Restores the pg_dump/mysqldump output from the snapshot') : __('This backup contains no database dumps') }}
                                        </flux:text>
                                    </div>
                                    <flux:checkbox wire:model="restoreDatabases" :disabled="! $this->backupHasDumps" data-test="restore-component-databases" />
                                </div>

                                <div class="flex items-center justify-between gap-3 rounded-lg border border-border p-3">
                                    <div>
                                        <flux:text class="font-medium">{{ __('Persistent files') }}</flux:text>
                                        <flux:text size="sm" class="text-text-muted">
                                            {{ __('Every persistent path in the snapshot') }}
                                        </flux:text>
                                    </div>
                                    <flux:checkbox wire:model="restorePersistent" data-test="restore-component-persistent" />
                                </div>

                                {{-- Cache: deliberately unavailable/greyed out, never just an unchecked box --}}
                                <div class="flex items-center justify-between gap-3 rounded-lg border border-border bg-surface-sunken p-3 opacity-60">
                                    <div>
                                        <flux:text class="font-medium text-text-muted">
                                            {{ __('Cache') }}</flux:text>
                                        <flux:text size="sm" class="text-text-muted">
                                            {{ __('Never backed up — excluded data is not a restore option') }}
                                        </flux:text>
                                    </div>
                                    <flux:checkbox disabled data-test="restore-component-cache" />
                                </div>

                                {{-- Browse files button --}}
                                <div class="mt-3">
                                    <flux:button variant="outline" wire:click="openBrowse" icon="folder-open" class="w-full" data-test="open-file-browser">
                                        {{ __('Browse files…') }}
                                    </flux:button>
                                </div>
                            @endif
                        </div>

                        <flux:card class="sm:col-span-2">
                            <flux:heading size="sm">{{ __('Destination') }}</flux:heading>
                            <flux:callout variant="warning" class="mt-3" data-test="never-in-place-callout">
                                <div class="flex items-start gap-2">
                                    <flux:icon.shield-exclamation variant="solid" class="size-5 shrink-0 mt-0.5 text-warning" />
                                    <flux:text size="sm">{{ __('Data always lands in a fresh folder; your running data is never overwritten.') }}</flux:text>
                                </div>
                            </flux:callout>
                            <div class="mt-3 rounded-lg bg-surface-sunken px-3 py-2 font-mono text-sm break-all">
                                {{ $this->targetPreview }}<span class="text-text-muted">/…</span>
                            </div>

                            <div class="mt-4 flex justify-end">
                                <flux:button variant="primary" wire:click="openConfirm" data-test="open-restore-confirm">
                                    {{ __('Review restore + destination') }}
                                </flux:button>
                            </div>
                        </flux:card>
                    </div>
                </flux:card>
            @endif

            <flux:card>
                <flux:heading size="sm">{{ __('Recent restores') }}</flux:heading>
                <div class="mt-3" @if ($this->hasRunningRestore) wire:poll.3s @endif data-test="restore-history">
                    @forelse ($this->recentRestores as $restore)
                        @if (in_array($restore->status, [RestoreStatus::QUEUED, RestoreStatus::RUNNING]))
                            <div wire:key="restore-{{ $restore->id }}" @if ($this->restoreId === $restore->id) data-test="restore-highlight-{{ $restore->id }}" x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'nearest' })" class="ring-2 ring-access-blue dark:ring-access-blue" @endif>
                                <x-ops.in-flight variant="row" :label="'#' . $restore->id . ' · backup #' . $restore->backup_id" :badgeLabel="$restore->status->label()" :badgeColor="$restore->status->badgeColor()" :percent="$restore->progress_percent" :bytes-done="$restore->progress_bytes_done" :bytes-total="$restore->progress_total_bytes" data-test="restore-history-row">
                                    <div class="block truncate font-mono text-sm text-text-muted">
                                        {{ $restore->target_path ?? '—' }}
                                    </div>
                                </x-ops.in-flight>
                            </div>
                        @else
                            <div wire:key="restore-{{ $restore->id }}" class="flex items-center justify-between gap-4 border-b border-border py-2 last:border-0 @if ($this->restoreId === $restore->id) ring-2 ring-access-blue dark:ring-access-blue @endif" @if ($this->restoreId === $restore->id) data-test="restore-highlight-{{ $restore->id }}" x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'nearest' })" @endif>
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2">
                                        <span class="font-medium">#{{ $restore->id }} · backup #{{ $restore->backup_id }}</span>
                                        <flux:badge :color="$restore->status->badgeColor()" class="ml-2">
                                            {{ $restore->status->label() }}
                                        </flux:badge>
                                    </div>
                                    @php
                                        // For migration restores (target_server_id set), check if any project deployment has started
                                        $isMigrationRestore = $restore->target_server_id !== null;
                                        $projectDeployments = $isMigrationRestore ? $restore->deployments->reject(fn($d) => $d->project === '__deployment__') : collect();

                                        $hasStartedProjectDeployment = $projectDeployments->where('started_at', '!=', null)->isNotEmpty();
                                        $startedProjectDeploymentsWithPath = $projectDeployments->where('started_at', '!=', null)->where('deploy_path', '!=', null);

                                        // Show relaunch command only for same-host restores OR migration restores with no started project deployments
                                        $showRelaunchCommand = $restore->status === RestoreStatus::COMPLETED && (!$isMigrationRestore || !$hasStartedProjectDeployment);

                                        // Deploy-after-restore flag driven by actual deploy state, not request flag
                                        $deployAfterRestore = $isMigrationRestore && $hasStartedProjectDeployment;
                                    @endphp
                                    @if ($startedProjectDeploymentsWithPath->isNotEmpty())
                                        @foreach ($startedProjectDeploymentsWithPath as $deployment)
                                            <flux:text size="sm" class="block truncate font-mono text-recovery-teal" data-test="deploy-path">
                                                {{ $deployment->deploy_path }}
                                            </flux:text>
                                        @endforeach
                                    @else
                                        <flux:text size="sm" class="block truncate font-mono text-text-muted">
                                            {{ $restore->target_path ?? '—' }}
                                        </flux:text>
                                    @endif
                                    @if ($projectDeployments->isNotEmpty())
                                        <div class="mt-2 border-t border-border pt-2" data-test="deployment-block">
                                            @php
                                                $labels = $this->composeProjectLabelsFor($restore);
                                            @endphp
                                            @foreach ($projectDeployments as $deployment)
                                                @php
                                                    $isInProgress = in_array($deployment->status, [DeploymentStatus::PENDING, DeploymentStatus::RUNNING], true);
                                                @endphp
                                                <div class="mt-2" data-test="deployment-row">
                                                    <div class="flex items-center gap-2">
                                                        @if ($isInProgress)
                                                            <x-ops.in-flight variant="row" :label="$labels[$deployment->project] ?? 'unknown-compose-project'" :badgeLabel="$deployment->status->label()" :badgeColor="$deployment->status->badgeColor()" class="ml-2" data-test="deployment-status-{{ $deployment->status->value }}" />
                                                        @else
                                                            <span class="font-medium text-sm">{{ $labels[$deployment->project] ?? 'unknown-compose-project' }}</span>
                                                            <flux:badge :color="$deployment->status->badgeColor()" class="ml-2" data-test="deployment-status-{{ $deployment->status->value }}">
                                                                {{ $deployment->status->label() }}
                                                            </flux:badge>
                                                        @endif
                                                    </div>
                                                    @if ($deployment->phase !== null)
                                                        <flux:text size="xs" class="text-text-muted">
                                                            {{ $deployment->phase->label() }}
                                                        </flux:text>
                                                    @endif
                                                    @if ($deployment->error)
                                                        <flux:text size="xs" class="{{ $deployment->status === DeploymentStatus::SKIPPED ? 'text-amber-600 dark:text-amber-400' : 'text-red-600 dark:text-red-400' }} whitespace-pre-wrap break-all min-w-0 max-h-24 overflow-y-auto">
                                                            {{ $deployment->error }}
                                                        </flux:text>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                    @if ($restore->status === RestoreStatus::FAILED && $restore->error)
                                        <flux:text size="sm" class="block truncate text-danger">
                                            {{ $restore->error }}
                                        </flux:text>
                                    @endif
                                    @php
                                        $hasFailedResetDeployment = $restore->deployments->contains(fn ($d) => $d->status === DeploymentStatus::FAILED && ($d->error || $d->log_tail) && (RetainedDatabaseResetter::isRetainedDatabaseError((string) ($d->error ?? '')) || RetainedDatabaseResetter::isStaleBindVolumeError((string) ($d->error ?? '') . "\n" . (string) ($d->log_tail ?? ''))));
                                    @endphp
                                    @if ($hasFailedResetDeployment)
                                        <flux:button variant="outline" size="sm" class="mt-2" wire:click="openResetRetainedDatabaseModal({{ $restore->id }})" data-test="reset-retained-database">
                                            {{ __('Reset retained database') }}
                                        </flux:button>
                                    @endif
                                    @if ($restore->status === RestoreStatus::COMPLETED)
                                        <x-restore.compose-downloads :restore="$restore" :entries="$this->composeArtifactsFor($restore)" :labels="$this->composeProjectLabelsFor($restore)" :warnings="$this->composeWarningsFor($restore)" :deploy-after-restore="$deployAfterRestore" />
                                    @endif
                                </div>
                                <flux:text size="sm" class="shrink-0 text-text-muted">
                                    {{ $restore->started_at?->diffForHumans() ?? 'queued' }}
                                </flux:text>
                            </div>

                            @if ($showRelaunchCommand)
                                <x-restore.relaunch-commands :restore="$restore" :applications="$this->relaunchApplicationsFor($restore)" :restored-paths="$this->restoredHostPathsFor($restore)" :stack-entries="$this->stackRelaunchEntriesFor($restore)" />
                            @endif
                        @endif
                    @empty
                        <flux:text size="sm" class="text-text-muted">{{ __('No restores for this server yet.') }}
                        </flux:text>
                    @endforelse
                </div>
            </flux:card>
        @endif

        {{-- Destination confirmation --}}
        <flux:modal name="restore-confirm" wire:model="showConfirmModal" @close="closeConfirm" class="max-w-lg">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Restore into a fresh location?') }}</flux:heading>
                    <flux:subheading>
                        {{ __('The snapshot will be restored into a NEW folder on the server. Nothing at the original paths is touched — restore is designed so a bad restore cannot destroy your working data.') }}
                    </flux:subheading>
                </div>

                @if ($this->showConfirmModal)
                    @if ($this->hasBrowseSelection)
                        <div class="space-y-4">
                            <div>
                                <flux:label>{{ __('Selected paths') }}</flux:label>
                                <flux:text class="font-medium">
                                    {{ trans_choice(':count path|:count paths', count($this->selectedBrowsePaths), ['count' => count($this->selectedBrowsePaths)]) }}
                                </flux:text>
                                <div class="mt-2 flex flex-wrap gap-1.5">
                                    @foreach (array_slice($this->selectedBrowsePaths, 0, 3) as $path)
                                        <span class="inline-flex items-center rounded bg-surface-sunken px-2 py-0.5 text-xs font-mono text-text-primary">
                                            {{ Str::limit($path, 40) }}
                                        </span>
                                    @endforeach
                                    @if (count($this->selectedBrowsePaths) > 3)
                                        <span class="inline-flex items-center rounded bg-surface-sunken px-2 py-0.5 text-xs text-text-muted">
                                            {{ __('and :count more', ['count' => count($this->selectedBrowsePaths) - 3]) }}
                                        </span>
                                    @endif
                                </div>
                            </div>

                            <div>
                                <flux:label>{{ __('Restore destination') }}</flux:label>
                                <div class="rounded-lg bg-surface-sunken px-3 py-2 font-mono text-sm break-all">
                                    {{ $this->targetPreview }}
                                </div>
                                <flux:text size="sm" class="mt-2">
                                    {{ __('A fresh numbered folder under this base is created for this run.') }}
                                </flux:text>
                            </div>

                            <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 dark:border-amber-800 dark:bg-amber-900/30">
                                <flux:text size="sm" class="text-warning">
                                    {{ __('Parent folders of selected paths are included in the restored tree (restic materializes the parent chain).') }}
                                </flux:text>
                            </div>
                        </div>
                    @else
                        <div>
                            <flux:label>{{ __('Restore destination') }}</flux:label>
                            <div class="rounded-lg bg-surface-sunken px-3 py-2 font-mono text-sm break-all">
                                {{ $this->targetPreview }}
                            </div>
                            <flux:text size="sm" class="mt-2">
                                {{ __('A fresh numbered folder under this base is created for this run.') }}
                            </flux:text>
                        </div>
                    @endif

                    @if ($this->selectedTarget !== null)
                        <div class="mt-4 space-y-3">
                            <flux:field>
                                <flux:checkbox wire:model="deployAfterRestore" data-test="deploy-after-restore" :label="__('Start stacks after the data lands')" />
                            </flux:field>

                            @if ($this->deployAfterRestore && $this->deploySourceItems->isNotEmpty())
                                <div class="space-y-2">
                                    @foreach ($this->deploySourceItems as $item)
                                        @if (! $this->deploySourceRequirement()->requiresUserDeploySource($item))
                                            @continue
                                        @endif
                                        <flux:field>
                                            <flux:label>{{ $item->storageItem?->application?->name ?? $item->storageItem?->name }} — {{ $item->mount_path }}</flux:label>
                                            <flux:input wire:model.live.debounce.300ms="deploySourcePaths.{{ $item->id }}" :value="$this->effectiveDeploySourcePath($item)" placeholder="{{ $item->storageItem?->host_path ?? __('Enter deploy source path') }}" data-test="deploy-source-{{ $item->storageItem?->id ?? $item->id }}" />
                                        </flux:field>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif

                    <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                        <flux:button variant="filled" wire:click="closeConfirm">{{ __('Cancel') }}</flux:button>
                        <flux:button variant="primary" wire:click="confirmRestore" data-test="confirm-restore">
                            {{ __('Start restore') }}
                        </flux:button>
                    </div>
                @endif
            </div>
        </flux:modal>

        {{-- File browser modal --}}
        <flux:modal name="restore-browse" wire:model="showBrowseModal" @close="closeBrowse" class="max-w-4xl max-h-[85svh] w-[calc(100vw-2rem)]">
            @if ($this->showBrowseModal && $this->selectedServer !== null && $this->selectedBackup !== null)
                <livewire:restore.file-browser :serverId="$this->selectedServer->id" :backupId="$this->selectedBackup->id" :selectedPaths="$this->selectedBrowsePaths" />
            @endif
        </flux:modal>

        {{-- Reset retained database confirmation modal (shared) --}}
        @include('partials.reset-retained-database-modal')
    </div>
</section>
