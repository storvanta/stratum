<?php

namespace App\Services\Alerts;

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Deployment;
use App\Models\Restore;
use App\Services\Backup\ResticJsonParser;
use App\Services\Deploy\RetainedDatabaseResetter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class ExecutionAlerts
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function failure(AlertType $type, Model $run, string $message, array $context = []): ?Alert
    {
        try {
            $server = $this->resolveServer($run);

            if ($server === null) {
                return null;
            }

            $dedupKey = $this->dedupKey($type, $server, $run);

            if ($this->isDeduped($server, $dedupKey)) {
                return null;
            }

            $alertMessage = trim($message).' #'.$run->getKey();

            $alertContext = array_merge([
                'run_id' => $run->getKey(),
                'run_class' => get_class($run),
            ], $this->sanitize($context));

            return $this->persist([
                'server_id' => $server->getKey(),
                'alert_type' => $type,
                'storage_item_id' => null,
                'message' => $alertMessage,
                'context' => $alertContext,
                'dedup_key' => $dedupKey,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to create execution alert', [
                'alert_type' => $type->value,
                'run_class' => get_class($run),
                'run_id' => $run->getKey(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function completion(Model $run, string $message, array $context = []): ?Alert
    {
        return $this->failure(AlertType::RESTORE_COMPLETED, $run, $message, $context);
    }

    /**
     * Fire a deployment_failed alert for a restore-initiated deployment row
     * that has transitioned to FAILED. Dedup is per (restore, project) so a
     * retried-and-failed-again deployment does not create a duplicate row.
     *
     * @param  array<string, mixed>  $context
     */
    public function deploymentFailure(Restore $restore, string $project, string $error, array $context = []): ?Alert
    {
        try {
            $server = $this->resolveDeploymentServer($restore);

            if ($server === null) {
                return null;
            }

            $dedupKey = sprintf(
                '%s:%s:%s:%s',
                AlertType::DEPLOYMENT_FAILED->value,
                $server->getKey(),
                $restore->getKey(),
                $project,
            );

            if ($this->isDeduped($server, $dedupKey)) {
                return null;
            }

            $deployment = Deployment::query()
                ->where('restore_id', $restore->getKey())
                ->where('project', $project)
                ->first();

            $message = "Deployment failed for {$project} — restore #{$restore->getKey()}";

            // Stale-bind daemon lines may live in the deployment's log_tail rather
            // than the error field, so include it in the checked text.
            $checkedText = $error;
            if ($deployment !== null && is_string($deployment->log_tail) && $deployment->log_tail !== '') {
                $checkedText .= "\n".$deployment->log_tail;
            }
            if (isset($context['log_tail']) && is_string($context['log_tail']) && $context['log_tail'] !== '') {
                $checkedText .= "\n".$context['log_tail'];
            }

            if (RetainedDatabaseResetter::isRetainedDatabaseError($error)
                || RetainedDatabaseResetter::isStaleBindVolumeError($error)
                || RetainedDatabaseResetter::isStaleBindVolumeError($checkedText)) {
                $message .= ' reset the database volume from the deployment card and retry';
            }

            $alertContext = array_merge([
                'restore_id' => $restore->getKey(),
                'project' => $project,
                'error' => $error,
            ], $deployment !== null ? ['deployment_id' => $deployment->getKey()] : [], $this->sanitize($context));

            return $this->persist([
                'server_id' => $server->getKey(),
                'alert_type' => AlertType::DEPLOYMENT_FAILED,
                'storage_item_id' => null,
                'message' => $message,
                'context' => $alertContext,
                'dedup_key' => $dedupKey,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to create execution alert', [
                'alert_type' => AlertType::DEPLOYMENT_FAILED->value,
                'run_class' => get_class($restore),
                'run_id' => $restore->getKey(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    protected function resolveDeploymentServer(Restore $restore): ?Model
    {
        foreach (['targetServer', 'server'] as $relation) {
            if (! method_exists($restore, $relation)) {
                continue;
            }

            try {
                $server = $restore->{$relation};
            } catch (\Throwable) {
                continue;
            }

            if ($server instanceof Model) {
                return $server;
            }
        }

        return null;
    }

    /**
     * Truncate and redact caller-supplied context strings so no raw remote
     * output (and no embedded credential) is ever persisted on an alert.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function sanitize(array $context): array
    {
        $sanitized = [];

        foreach ($context as $key => $value) {
            $sanitized[$key] = is_string($value) ? ResticJsonParser::tailErrorOutput($value) : $value;
        }

        return $sanitized;
    }

    /**
     * The persistence boundary. Kept as its own method so a failing store can
     * be exercised without breaking the surrounding run.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function persist(array $attributes): Alert
    {
        return Alert::create($attributes);
    }

    protected function dedupKey(AlertType $type, Model $server, Model $run): string
    {
        return sprintf('%s:%s:%s:%s', $type->value, $server->getKey(), get_class($run), $run->getKey());
    }

    protected function isDeduped(Model $server, string $dedupKey): bool
    {
        return Alert::query()
            ->where('server_id', $server->getKey())
            ->where('dedup_key', $dedupKey)
            ->exists();
    }

    protected function resolveServer(Model $run): ?Model
    {
        if (! method_exists($run, 'server')) {
            return null;
        }

        try {
            $server = $run->server()->first();
        } catch (\Throwable) {
            return null;
        }

        return $server instanceof Model ? $server : null;
    }
}
