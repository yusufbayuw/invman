<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class WorkOrderBudgetReview extends Model
{
    public $timestamps = false;
    protected $fillable = ['notes'];
    protected $casts = [
        'version' => 'integer', 'budget_year' => 'integer', 'actor_id' => 'integer',
        'estimate_idr' => 'integer', 'available_idr' => 'integer', 'checked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        $immutable = fn (): never => throw ValidationException::withMessages(['budget' => 'Hasil pemeriksaan anggaran tidak dapat diubah atau dihapus.']);
        static::updating($immutable);
        static::deleting($immutable);
    }
}
