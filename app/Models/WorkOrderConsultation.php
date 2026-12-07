<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class WorkOrderConsultation extends Model
{
    public const STATUS_LABELS = ['pending' => 'Menunggu jawaban', 'responded' => 'Sudah dijawab', 'withdrawn' => 'Ditarik'];

    protected $fillable = ['unit_id', 'management_id', 'requested_by', 'participant_id', 'question', 'due_at'];
    protected $casts = [
        'unit_id' => 'integer', 'management_id' => 'integer', 'participant_id' => 'integer', 'requested_by' => 'integer',
        'due_at' => 'datetime', 'responded_at' => 'datetime', 'withdrawn_at' => 'datetime',
    ];
    protected $attributes = ['status' => 'pending'];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'participant_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $consultation): void {
            $fields = match ($consultation->status) {
                'responded' => ['answer', 'evidence_reference', 'responded_at'],
                'withdrawn' => ['withdrawn_by', 'withdrawal_reason', 'withdrawn_at'],
                default => [],
            };
            if ($consultation->getOriginal('status') !== 'pending' || $fields === []
                || array_diff(array_keys($consultation->getDirty()), [...$fields, 'status', 'updated_at'])) {
                throw ValidationException::withMessages(['consultation' => 'Riwayat konsultasi tidak dapat diubah.']);
            }
        });
        static::deleting(fn (): never => throw ValidationException::withMessages(['consultation' => 'Riwayat konsultasi tidak dapat dihapus.']));
    }
}
