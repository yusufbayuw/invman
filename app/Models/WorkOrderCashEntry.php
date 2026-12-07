<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class WorkOrderCashEntry extends Model
{
    public $timestamps = false;
    // Only descriptive input is mass assignable. Financial values, ownership,
    // links and decisions must be assigned explicitly by WorkOrderCashService.
    // Persisted history remains protected by the immutable model events below.
    protected $fillable = ['reference'];
    protected $hidden = ['evidence_path', 'invoice_key', 'evidence_sha256'];
    protected $casts = [
        'amount' => 'integer', 'quantity' => 'decimal:3',
        'revision_id' => 'integer', 'advance_id' => 'integer', 'actor_id' => 'integer',
        'custodian_id' => 'integer', 'decided_by' => 'integer',
        'recorded_at' => 'datetime', 'decided_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw ValidationException::withMessages(['cash' => 'Histori kas tidak dapat dihapus.']));
        static::updating(function (self $entry): void {
            if ($entry->getOriginal('status') !== 'pending'
                || ! in_array($entry->status, ['confirmed', 'rejected'], true)
                || ! $entry->decided_by || ! $entry->decided_at || ! $entry->decision_note
                || array_diff(array_keys($entry->getDirty()), ['status', 'decided_by', 'decided_at', 'decision_note'])) {
                throw ValidationException::withMessages(['cash' => 'Hanya keputusan pertama atas transaksi tertunda dapat dicatat.']);
            }
        });
    }
}
