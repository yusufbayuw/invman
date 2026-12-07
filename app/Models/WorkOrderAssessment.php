<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class WorkOrderAssessment extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'recorded_by', 'version', 'priority', 'diagnosis', 'observations', 'estimated_work', 'estimated_cost', 'recorded_at',
    ];
    protected $casts = ['version' => 'integer', 'estimated_cost' => 'integer', 'recorded_at' => 'datetime'];

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    protected static function booted(): void
    {
        $deny = fn (): never => throw ValidationException::withMessages(['assessment' => 'Riwayat penilaian bersifat permanen.']);
        static::updating($deny);
        static::deleting($deny);
    }
}
