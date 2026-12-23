<?php

namespace App\Livewire\Concerns;

use App\Models\BackupPlanItem;
use App\Services\Deploy\DeploySourceRequirement;
use Illuminate\Support\Collection;

/**
 * Shared deploy-source capture plumbing for the migration and restore wizards.
 *
 * @phpstan-ignore trait.unused
 */
trait HandlesDeploySources
{
    private ?DeploySourceRequirement $deploySourceRequirementInstance = null;

    /**
     * Memoized DeploySourceRequirement instance shared across the component.
     */
    private function deploySourceRequirement(): DeploySourceRequirement
    {
        return $this->deploySourceRequirementInstance ??= new DeploySourceRequirement;
    }

    /**
     * Effective deploy source path for a plan item: empty string when no
     * user deploy source is required (REGENERATABLE or DERIVED); otherwise
     * the user-typed/persisted value, falling back to the storage item host
     * path, then empty string.
     */
    private function effectiveDeploySourcePath(BackupPlanItem $item): string
    {
        if (! $this->deploySourceRequirement()->requiresUserDeploySource($item)) {
            return '';
        }

        return $this->deploySourcePaths[$item->id] ?? ($item->deploy_source_path ?? ($item->storageItem?->host_path ?? ''));
    }

    /**
     * Seed deploySourcePaths with the effective default for every deploy source
     * item that requires a user deploy source (persisted deploy_source_path,
     * else the storage item host_path, else empty string) without overwriting
     * a value the user already typed. Items that do not require a user deploy
     * source (REGENERATABLE or DERIVED) are skipped.
     */
    private function seedDeploySourcePaths(Collection $items): void
    {
        foreach ($items as $item) {
            if (! $this->deploySourceRequirement()->requiresUserDeploySource($item)) {
                continue;
            }
            if (! array_key_exists($item->id, $this->deploySourcePaths)) {
                $this->deploySourcePaths[$item->id] = $this->effectiveDeploySourcePath($item);
            }
        }
    }

    /**
     * Confirm-time guard and persist for deploy sources.
     *
     * When $persistBeforeCheck is true the persist loop runs before the
     * unresolved check (so effective paths are flushed even when some remain
     * unresolved); otherwise the unresolved check runs first and persistence
     * only happens when every required source is resolved.
     *
     * Returns the list of unresolved labels (empty when all resolved).
     *
     * @param  Collection<int, BackupPlanItem>  $items
     * @param  callable(string): void  $toast
     * @param  callable(BackupPlanItem): string  $label
     * @param  callable(array<int, string>): string  $format
     * @return list<string>
     */
    protected function guardAndPersistDeploySources(
        Collection $items,
        callable $toast,
        callable $label,
        callable $format,
        bool $persistBeforeCheck = false,
        bool $enforce = true,
    ): array {
        if ($persistBeforeCheck) {
            foreach ($items as $item) {
                if (! $this->deploySourceRequirement()->requiresUserDeploySource($item)) {
                    continue;
                }

                $effective = $this->effectiveDeploySourcePath($item);

                if ($item->deploy_source_path !== $effective) {
                    $item->update(['deploy_source_path' => $effective]);
                }
            }
        }

        $unresolved = [];

        foreach ($items as $item) {
            if (! $this->deploySourceRequirement()->requiresUserDeploySource($item)) {
                continue;
            }

            if ($this->effectiveDeploySourcePath($item) === '') {
                $unresolved[] = $label($item);
            }
        }

        if ($unresolved !== [] && $enforce) {
            $toast($format($unresolved));

            return $unresolved;
        }

        if (! $persistBeforeCheck) {
            foreach ($items as $item) {
                if (! $this->deploySourceRequirement()->requiresUserDeploySource($item)) {
                    continue;
                }

                $effective = $this->effectiveDeploySourcePath($item);

                if ($item->deploy_source_path !== $effective) {
                    $item->update(['deploy_source_path' => $effective]);
                }
            }
        }

        return $unresolved;
    }
}
