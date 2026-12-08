<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class WorkOrderProcurementRevision extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'version', 'material_name', 'unit', 'quantity', 'specification', 'estimate_idr',
        'budget_reference', 'reviewed_by', 'reviewed_at',
    ];

    protected $casts = ['quantity' => 'decimal:3', 'estimate_idr' => 'decimal:0', 'reviewed_at' => 'datetime'];

    protected static function booted(): void
    {
        $immutable = fn (): never => throw ValidationException::withMessages([
            'material' => 'Versi pengadaan sudah tercatat dan tidak dapat diubah atau dihapus.',
        ]);
        static::updating($immutable);
        static::deleting($immutable);
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(WorkOrderProcurementDecision::class, 'revision_id');
    }
}
