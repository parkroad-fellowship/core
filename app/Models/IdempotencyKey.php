<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * The first answer to a write sent with an `Idempotency-Key`. A row without a status is a request
 * that is still running. `response` is the raw JSON body, replayed as it was sent.
 *
 * @property string $tenant_id
 * @property int $user_id
 * @property string $key
 * @property string $method
 * @property string $path
 * @property int|null $status
 * @property string|null $response
 * @property \Illuminate\Support\Carbon|null $locked_until
 */
#[Fillable(['user_id', 'key', 'method', 'path', 'status', 'response', 'locked_until'])]
class IdempotencyKey extends Model
{
    use BelongsToTenant;

    public const RETENTION_DAYS = 7;

    protected function casts(): array
    {
        return [
            'status' => 'integer',
            'locked_until' => 'datetime',
        ];
    }
}
