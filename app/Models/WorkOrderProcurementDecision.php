<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class WorkOrderProcurementDecision extends Model
{
    public $timestamps = false;

    protected $fillable = ['stage', 'decision', 'actor_id', 'job_title_id', 'decided_at', 'reason'];

    protected $casts = ['decided_at' => 'datetime'];

    protected static function booted(): void
    {
        $immutable = fn (): never => throw ValidationException::withMessages([
            'material' => 'Keputusan pengadaan tidak dapat diubah atau dihapus.',
        ]);
        static::updating($immutable);
        static::deleting($immutable);
    }
}
