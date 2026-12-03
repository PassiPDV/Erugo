<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A running lockout after too many wrong share passwords. See
 * App\Support\SharePasswordGuard. Holds no IP address.
 */
class SharePasswordLockout extends Model
{
    public const SCOPE_VISITOR = 'visitor';
    public const SCOPE_SHARE = 'share';

    protected $fillable = ['share_id', 'scope', 'client_hash', 'failed_attempts', 'locked_until'];

    protected $hidden = ['client_hash'];

    protected function casts(): array
    {
        return [
            'locked_until' => 'datetime',
            'failed_attempts' => 'integer',
        ];
    }

    public function share(): BelongsTo
    {
        return $this->belongsTo(Share::class);
    }

    /** The lockout that applies to this visitor of this share right now, if any. */
    public static function activeFor(int $shareId, string $clientHash): ?self
    {
        return self::where('share_id', $shareId)
            ->where('locked_until', '>', Carbon::now())
            ->where(function ($query) use ($clientHash) {
                $query->where('scope', self::SCOPE_SHARE)
                    ->orWhere(function ($query) use ($clientHash) {
                        $query->where('scope', self::SCOPE_VISITOR)->where('client_hash', $clientHash);
                    });
            })
            ->orderByDesc('locked_until')
            ->first();
    }

    /** Lockouts are only kept while they run. */
    public static function pruneExpired(): int
    {
        return self::where('locked_until', '<=', Carbon::now())->delete();
    }
}
