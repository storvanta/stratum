<?php

namespace App\Models;

use Database\Factories\ComposeStackFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property string $compose_project
 * @property string $compose_working_dir
 * @property string|null $name_override
 * @property Carbon|null $excluded_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['server_id', 'compose_project', 'compose_working_dir', 'name_override', 'excluded_at'])]
class ComposeStack extends Model
{
    /** @use HasFactory<ComposeStackFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'excluded_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * Build a delimiter-safe stack key from a compose project and working dir.
     *
     * Uses NUL as the separator so project/working-dir values containing
     * ":" or "|" cannot collide or be confused with the delimiter.
     */
    public static function keyFor(string $composeProject, ?string $composeWorkingDir): string
    {
        return $composeProject."\0".($composeWorkingDir ?? '');
    }

    /**
     * Entries kept for a deploy filtered to the given ComposeStack::keyFor
     * keys. Inactive when the key list is null or empty (every staged entry
     * deploys, unlabelled entries included). Active: only entries with a
     * non-null, non-empty, non-'unknown' project whose keyFor(project,
     * working_dir) is in the list survive.
     *
     * @param  array<int, array<string, mixed>>  $manifestComposeFiles
     * @param  array<int, string>|null  $deployProjectKeys
     * @return array<int, array<string, mixed>>
     */
    public static function filterManifestEntries(array $manifestComposeFiles, ?array $deployProjectKeys): array
    {
        if ($deployProjectKeys === null || $deployProjectKeys === []) {
            return $manifestComposeFiles;
        }

        $kept = [];

        foreach ($manifestComposeFiles as $key => $entry) {
            $entryProject = $entry['project'] ?? null;

            if ($entryProject === null || $entryProject === '' || $entryProject === 'unknown') {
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

            $kept[$key] = $entry;
        }

        return $kept;
    }
}
