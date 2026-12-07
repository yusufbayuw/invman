<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class WorkOrderMaterialDisposition extends Model
{
    public $timestamps = false;
    protected $fillable = ['notes'];
    protected $casts = [
        'attempt' => 'integer', 'quantity' => 'decimal:3', 'actor_id' => 'integer',
        'decided_by' => 'integer', 'recorded_at' => 'datetime', 'decided_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw ValidationException::withMessages(['material' => 'Riwayat pemakaian material tidak dapat dihapus.']));
        static::updating(function (self $entry): void {
            if ($entry->getOriginal('kind') !== 'return' || $entry->getOriginal('status') !== 'pending'
                || ! in_array($entry->status, ['confirmed', 'rejected'], true)
                || ! $entry->decided_by || ! $entry->decided_at || ! $entry->decision_notes
                || array_diff(array_keys($entry->getDirty()), ['status', 'decided_by', 'decided_at', 'decision_notes'])) {
                throw ValidationException::withMessages(['material' => 'Hanya keputusan pertama pengembalian tertunda dapat dicatat.']);
            }
        });
    }
}
