<?php

namespace App\Models;

use App\Enums\AlertType;
use Database\Factories\AlertFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property AlertType $alert_type
 * @property int|null $storage_item_id
 * @property string $message
 * @property array<string, mixed>|null $context
 * @property string $dedup_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'server_id',
    'alert_type',
    'storage_item_id',
    'message',
    'context',
    'dedup_key',
])]
class Alert extends Model
{
    /** @use HasFactory<AlertFactory> */
    use HasFactory;

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<StorageItem, $this> */
    public function storageItem(): BelongsTo
    {
        return $this->belongsTo(StorageItem::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'alert_type' => AlertType::class,
            'context' => 'array',
        ];
    }

    /**
     * Mirror of the alerts page's alertContextDetails() flagged-evidence idiom:
     * one line naming up to three flagged mounts/apps plus an overflow count.
     *
     * @param  string  $contextKey  'mounts' or 'apps'
     * @param  string  $label  e.g. __('Flagged mounts:')
     * @return string|null null when context is not an array, the key is absent,
     *                     or the value is not a non-empty array
     */
    public function flaggedListLine(string $contextKey, string $label): ?string
    {
        $context = $this->context;

        if (! is_array($context)) {
            return null;
        }

        $list = $context[$contextKey] ?? null;

        if (! is_array($list) || $list === []) {
            return null;
        }

        $shown = array_map(fn (mixed $entry): string => (string) $entry, array_slice($list, 0, 3));

        return $label.' '.implode(', ', $shown).(count($list) > 3 ? ' and '.(count($list) - 3).' more' : '');
    }
}
