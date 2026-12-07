<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class WorkOrderExecutionDecision extends Model
{
    public $timestamps = false;
    protected $fillable = ['notes'];
    protected $casts = ['actor_id' => 'integer', 'job_title_id' => 'integer', 'decided_at' => 'datetime'];

    protected static function booted(): void
    {
        $immutable = fn (): never => throw ValidationException::withMessages(['execution' => 'Keputusan pemeriksaan hasil bersifat tetap.']);
        static::updating($immutable);
        static::deleting($immutable);
    }

    public function actor(): BelongsTo { return $this->belongsTo(User::class, 'actor_id'); }
}
