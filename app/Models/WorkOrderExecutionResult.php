<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class WorkOrderExecutionResult extends Model
{
    public $timestamps = false;

    protected $fillable = ['diagnosis', 'actions'];
    protected $hidden = ['evidence', 'evidence_comment_id'];
    protected $casts = [
        'version' => 'integer', 'submitted_by' => 'integer', 'submitted_at' => 'datetime',
        'material_snapshot' => 'array', 'evidence' => 'array',
    ];

    protected static function booted(): void
    {
        $immutable = fn (): never => throw ValidationException::withMessages(['execution' => 'Versi hasil pekerjaan tidak dapat diubah atau dihapus.']);
        static::updating($immutable);
        static::deleting($immutable);
    }

    public function ticket(): BelongsTo { return $this->belongsTo(Ticket::class); }
    public function decisions(): HasMany { return $this->hasMany(WorkOrderExecutionDecision::class, 'result_id'); }
    public function submitter(): BelongsTo { return $this->belongsTo(User::class, 'submitted_by'); }
}
