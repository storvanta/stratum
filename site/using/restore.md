# Restore

Restore copies data out of a restic snapshot into a **fresh directory alongside the original** — never on top of it. Restores are never in-place (architecture rule 9, `docs/architecture.md`); each run lands under `config('restore.base_dir')` (`RESTORE_BASE_DIR`, default `/var/tmp/stratum/restores`) in a collision-proof directory keyed by the target (`config/restore.php:10-11`).

## What you can restore

The restore wizard offers three component presets — database, persistent files, or both (`docs/backup-model.md:222-223`):

- **Database only** — restores the captured `pg_dump`/`mysqldump` directory; the compose staging dir is excluded.
- **Persistent only** — restores all snapshot paths except the dump dir; the compose staging dir rides along automatically.
- **Both** — restores everything (empty include list).
- **Detected stack** — the wizard lists the server's non-archived detected compose stacks (the same compose-project grouping the server page uses) that have data in the selected backup; picking one or several (multi-select) fills an explicit path selection (`include_paths`) that is the union of each picked stack's backed-up volume paths across all of the stack's containers (intersected with the snapshot: paths absent from the snapshot are never included), the stack's compose staging files, and its ok-status database dumps. This derivation is handled by `AppRestorePathResolver::resolve()` (`app/Services/Restore/AppRestorePathResolver.php:20`). Stacks are grouped by compose project via the wizard's `stacksInBackup` method (`resources/views/pages/restores/⚡create.blade.php:100`), where containers of one compose project (e.g. an app's server, redis, worker, and db containers) restore together as one stack, matching the server page's stack view.

**"Cache" is greyed out, not merely unchecked** — excluded data was never a restore option (`docs/backup-model.md:225`). This matters for the Proxmox restore-safety conversation: excluded cache paths must be recreated empty on the target, not expected to reappear from the snapshot.

## Purge cutoff

If a repository has been purged (`purged_at` set), backups completed at or before `purged_at` are hidden from the restore and migration pickers — they are not restorable. A backup completed after the purge stays restorable (`docs/backup-model.md:219`).

## Explicit path selection (`include_paths`)

Instead of a component preset you can restore exactly the paths you choose, via `Restore.include_paths` (nullable JSON array, `app/Models/Restore.php:27`). Behavior (`docs/backup-model.md:229-246`):

- `null` (default) → component-preset behavior, byte-identical.
- `[]` (empty array) → `InvalidArgumentException` — selecting nothing is an error, never "restore everything".
- Non-null, non-empty → every path is validated **against the snapshot**, not the user string: it must be absolute, contain no `..` segments, and exist as a listed node (proven via a `ResticWrapper::listDirectory` probe on the path's parent). Rejected paths throw `InvalidArgumentException` listing every rejected path — never best-effort; a listing that cannot run propagates and fails the row. Paths are deduplicated and capped at `restore.browse_max_selected` (default 50, `config/restore.php:172`); over-cap lists are rejected.
- Glob metacharacters (`* ? [ ] \`) in each path are backslash-escaped before shell-quoting so restic receives the literal path — proven live against `restic/restic:0.19.1` (`docs/backup-model.md:241`).
- The target is always `RestoreRunner::buildTargetPath()` — a user-supplied `target_path` is never used (P2-13), so path selection never changes where data lands (`docs/backup-model.md:242`).
- `include_paths_count` goes into the `restore.run` audit context on both SUCCESS and FAILURE — count only, no paths, no secrets (`docs/backup-model.md:243`).
- Per-app selection produces a plain `include_paths` list, so the validation, cap, and target rules above apply unchanged to it. Multi-select extends this: several stacks union into one selection under the same validation, cap, and target rules.

## Fresh target, no leftovers

A FAILED run never leaves its partial tree behind: `RestoreRunner`'s teardown removes the target tree (`App\Services\Restore\RestoreTreeRetention`), because a partial copy of a whole snapshot can never be delivered (`docs/backup-model.md:227`). A COMPLETED run keeps its target — that tree is the delivered data.

Downloads resolve `env_file` references against the staged bundle — an absolute ref whose basename is staged becomes relative (`./<basename>`) — and bundle warnings (duplicate `.env` ignored, unmatched absolute `env_file`) surface under the project's download links (`app/Services/Restore/ComposeBundleBuilder.php:234-332`). A path-selected restore's compose artifacts panel and downloads cover exactly the projects whose compose files it selected (per-project coverage) via `ComposeBundleBuilder::coveredComposeEntries()` (`app/Services/Restore/ComposeBundleBuilder.php:106`). The downloaded files are rewritten against the restored tree for a side-by-side relaunch — see [Relaunch a restored stack](#relaunch-a-restored-stack). Stacks and containers without covered compose files keep the per-app `docker run` command as fallback.

## Relaunch a restored stack

A COMPLETED persistent restore surfaces relaunch artifacts: for every stack whose compose files were covered by `ComposeBundleBuilder::coveredComposeEntries()` (`app/Services/Restore/ComposeBundleBuilder.php:106`), `RestoreRelaunchCommandBuilder::buildStackCommand()` (`app/Support/RestoreRelaunchCommandBuilder.php:98`) assembles one `docker compose -p {project}-restored … up -d` command per restored stack, one per covered compose project.

The downloads serve compose files rewritten against the restored tree via `RestoreComposeRewriter` (`app/Services/Restore/RestoreComposeRewriter.php:44`): bind sources are remapped to the restored tree, named volumes are remapped to `{targetPath}/var/lib/docker/volumes/{name}/_data` (unrestored volumes mount empty), each service's `container_name` is re-exposed as a DNS alias on the isolated `stratum-restore` network (no live/external network is joined), and the top-level `networks` section is replaced with `['stratum-restore' => null]`.

The side-by-side guarantee is preserved: volumes that were not restored mount empty; restores are never in-place (architecture rule 9, `docs/backup-model.md:217`); the original live data is untouched.

Stacks and containers without covered compose files keep the per-app `docker run` command as fallback. The UI cites the Relaunch command section component (`resources/views/components/restore/relaunch-commands.blade.php:29-50`) rendered in two places: `resources/views/pages/restores/⚡create.blade.php:1003` and `resources/views/pages/servers/⚡migrate.blade.php:1897`.

The only retention window, `restore.scratch_failed_retention_days` (default 7, `config/restore.php:32`), applies to a failed **verified restore test**'s scratch tree, kept for inspection and reaped by `ScratchRetentionSweeper`. It never keeps a failed restore's target.

Before writing anything, the restore checks free space on the base dir against the snapshot size plus `restore.min_free_bytes` (default 2 GiB, `config/restore.php:87`). v1 limitation: this gate covers full-snapshot restores only (`include_paths === null`); path-selected restores are not size-gated (`config/restore.php:82-85`).

## Verified restore test

A restore can be followed by a verified restore test: the persistent volumes plus captured compose files and `.env` launch in an isolated scratch environment (unique `stratum-verify-<server id>-<run id>-<project slug>` slug, no `container_name` overrides, no published ports, internal-only network, scratch volumes, per-service memory/CPU caps) (`docs/verification-model.md:10-16`). The run passes only when every service with a healthcheck is healthy and no service exits non-zero, and services without a healthcheck hold the ready state for the soak window (default 120s) before the run passes, because time is the only proof a healthcheck-less service has (`docs/verification-model.md:23`). See [Restore-safety (Proxmox VM vs LXC)](../trust/restore-safety) for the VM/LXC restore-safety branch that scores alongside it (`docs/verification-model.md:84-100`).

The scratch environment is an internal-only network with no egress, so a service whose init downloads packages at boot fails readiness by design — the isolated network blocks the download. When the captured service logs carry that signature (`Package not found` / `Unable to locate package`), the failure detail's hint names the mechanism instead of showing only raw logs; the durable fix is baking those dependencies into a derived image rather than installing them at boot (paperless's OCR language packs are the canonical example).

## Restore to another host

The restore wizard accepts an optional target host (cross-host data restore). Eligibility mirrors `RunMigrationJob`: the source and target share a `user_id`, the target is not the source, and the target's `connection_status` is `CONNECTED` (`app/Jobs/RunMigrationJob.php:99-117`). With no target selected the restore lands on the source server and the flow is byte-identical to the default.

When a target is chosen, the data lands under `{restore.base_dir}/{targetServerId}/{backupId}/{restoreId}` on the chosen host — `RestoreRunner` keys the server segment by the execution host (`app/Services/Restore/RestoreRunner.php:103-109`, `app/Services/Restore/RestoreRunner.php:337-343`).

### Optional deploy after a cross-host restore

On a cross-host restore only, the confirm modal offers a checkbox labelled "Start stacks after the data lands" (`resources/views/pages/restores/⚡create.blade.php`, `deployAfterRestore` state, default `false`). It is hidden for same-host restores. Ticking it chains `RunDeploymentJob` on `COMPLETED` (`app/Jobs/RunRestoreJob.php:115-116`) and reuses ADR 0005 §4's excluded-mount deploy source contract verbatim: `DeploySourceRequirement::get()` over the backup's plan items restricted to the stacks that will deploy, `requiresUserDeploySource()` deciding which items need a user path, persisted on `BackupPlanItem.deploy_source_path` (`app/Services/Deploy/DeploySourceRequirement.php:44,149`).

Guardrails:
- A database-container stack in the deploying set with `restoreDatabases` false is rejected at both `openConfirm()` and `confirmRestore()` with "restore the databases too — deployed stacks start their database services from the restored dumps" (`resources/views/pages/restores/⚡create.blade.php`).
- Required (persistent) excluded-mount sources must be provided; a missing path blocks `confirmRestore()` naming the application and mount path.
- With stack selection (`pickedStackHandles`), `Restore.deploy_project_keys` carries the picked stacks' `ComposeStack::keyFor(project, working_dir)` keys; without selection it stays `null` and every staged stack deploys (`app/Models/Restore.php:29`).

**Deployment-state display on the history card.** For restores that deploy, the restore history card shows each project's deployment state — the stack's friendly label, its phase, and any error text (`resources/views/pages/restores/⚡create.blade.php:1395-1426`). A completed-data restore whose deployment failed therefore reads as "completed data, failed deploy" rather than as a plain "completed" restore (`resources/views/pages/restores/⚡create.blade.php:1404-1424` shows per-project `DeploymentStatus` badge, `DeploymentPhase` label, and the error block).

### Deployment management (retry, reset, logs)

Deployment management — retry, reset of retained database volumes, and log tail — now lives on the **deployment page** (`resources/views/pages/servers/deployments/⚡show.blade.php`), reachable from the **Manage deployment** button on both the restore and migration cards and from `deployment_failed` alerts. The restore/migration cards keep the per-project deployment state (status, phase, error) and the deploy-path display, but no longer host the action buttons.

When a deployment fails because the target database **already contains tables** or the volume is **not restore-scoped** (the **import-refusal class**), **or because compose failed to populate a volume whose bind target no longer exists** (the **stale bind-backed volume class** — daemon error lines contain both `failed to populate volume` and `no such file or directory`, detected by `RetainedDatabaseResetter::isStaleBindVolumeError`, `app/Services/Deploy/RetainedDatabaseResetter.php:255-258`), the deployment page offers **Reset retained database & retry**. The trigger renders for deployments whose error or log tail matches either class (`resources/views/pages/servers/deployments/⚡show.blade.php:258-259`).

Clicking it opens the shared confirmation modal (`resources/views/partials/reset-retained-database-modal.blade.php`) that:

1. **Lists the exact database volumes** to be removed — for the import-refusal class, resolved from the failed project's rebuilt plan; for the stale bind-backed class, parsed from the failing daemon lines (`RetainedDatabaseResetter::volumeNames()` collects both via `staleBindVolumeNames()`, `app/Services/Deploy/RetainedDatabaseResetter.php:82-87,266-288`).
2. **Requires retyping the first volume name** to confirm (`resources/views/partials/reset-retained-database-modal.blade.php:25-28` — `resetVolumeName` must equal `resetVolumeNames[0]`).
3. **Refuses volumes a container still references** — `docker ps -a --filter volume=<name>` guards removal for both classes (`app/Services/Deploy/RetainedDatabaseResetter.php:140-153,189-200`).
4. **Refuses `external:true` volumes** — never touched (import-refusal class only; stale bind-backed volumes are never `external:true`) (`app/Services/Deploy/RetainedDatabaseResetter.php:130-138`).
5. **Removes accepted volumes** via `docker volume rm` (`app/Services/Deploy/RetainedDatabaseResetter.php:156-158,203-205`).
6. **Requeues the deployment** automatically after successful removal (`resources/views/pages/servers/deployments/⚡show.blade.php:114` — `RunDeploymentJob::dispatch`).

The alert for this failure class deep-links to the deployment page (`app/Models/Alert.php` deployment_failed branch) and carries the remedy pointer: "reset the database volume from the deployment card and retry" (`app/Services/Alerts/ExecutionAlerts.php:97-99`).

## How it runs

The Restore wizard dispatches `RunRestoreJob` (`app/Jobs/RunRestoreJob.php:26`), which flips QUEUED → RUNNING, reaps stranded in-flight rows via `StaleInFlightRestoreReaper`, then hands off to `RestoreRunner` (`app/Services/Restore/RestoreRunner.php`). `RunRestoreJob` runs on the `restore` queue with a 7200s wall-clock ceiling and one attempt (`app/Jobs/RunRestoreJob.php:30-41`).

Restore statuses: `QUEUED`, `RUNNING`, `COMPLETED`, `FAILED`, `CANCELED` (`app/Enums/RestoreStatus.php:7-11`).

## Links

- `docs/backup-model.md` §4 (restore), §4.1 (include_paths mode)
- `docs/verification-model.md` §1 (verified restore test), §3 (restore-safety)
- `config/restore.php` (`base_dir`, `scratch_failed_retention_days`, `min_free_bytes`, `browse_max_selected`)
- `app/Jobs/RunRestoreJob.php`, `app/Services/Restore/RestoreRunner.php`, `app/Enums/RestoreStatus.php`, `app/Models/Restore.php`
- [Restore-safety (Proxmox VM vs LXC)](../trust/restore-safety)
