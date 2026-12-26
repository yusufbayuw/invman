<?php

namespace App\Models;

use App\Services\AssetManagerRoleSynchronizer;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;

/**
 * Covers attach/detach/sync from both User and Pengelola Barang, including
 * seeders and service code that use Eloquent's relationship APIs.
 */
class ItemManagementMembership extends Pivot
{
    protected $table = 'g002_m003_item_management_user';

    /** Only the two relationship keys may be filled; IDs, timestamps and flags are protected. */
    protected $fillable = ['user_id', 'g002_m003_item_management_id'];

    public $incrementing = true;

    public $timestamps = true;

    /** Read the current membership and retain its lock until a mutation commits. */
    public static function containsCurrent(int $userId, ?int $managementId): bool
    {
        if ($managementId === null) {
            return false;
        }

        $membership = self::query()->where('g002_m003_item_management_id', $managementId)
            ->where('user_id', $userId);

        // A normal EXISTS can read revoked membership from an earlier MySQL
        // REPEATABLE READ snapshot. A shared locking read also blocks deletion
        // until the authorizing transaction commits, without blocking readers.
        return DB::transactionLevel() > 0
            ? $membership->sharedLock()->first(['id']) !== null
            : $membership->exists();
    }

    protected static function booted(): void
    {
        static::created(fn (self $membership) => app(AssetManagerRoleSynchronizer::class)
            ->syncUserId((int) $membership->user_id));

        static::deleted(fn (self $membership) => app(AssetManagerRoleSynchronizer::class)
            ->syncUserId((int) $membership->user_id));
    }
}
