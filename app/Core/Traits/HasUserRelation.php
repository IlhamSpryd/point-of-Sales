<?php

declare(strict_types=1);

namespace App\Core\Traits;

use App\Modules\Organization\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Provides cross-module BelongsTo User relations without requiring domain models
 * to directly import App\Modules\Organization\Models\User.
 */
trait HasUserRelation
{
    /**
     * @return BelongsTo<User, $this>
     */
    protected function belongsToUser(?string $foreignKey = null, ?string $ownerKey = null, ?string $relation = null): BelongsTo
    {
        /** @var class-string<User> $model */
        $model = config('auth.providers.users.model', User::class);

        if ($relation === null) {
            $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
            $relation = $trace[1]['function'] ?? 'user';
        }

        return $this->belongsTo($model, $foreignKey, $ownerKey, $relation);
    }
}
