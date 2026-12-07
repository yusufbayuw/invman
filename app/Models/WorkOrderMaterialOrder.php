<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

class WorkOrderMaterialOrder extends Model
{
    public const PROCUREMENT_STAGES = [
        'staff_review' => 'Staf: tinjau kekurangan dan anggaran',
        'supervisor_review' => 'Supervisor: putuskan permintaan',
        'manager_review' => 'Manajer: putuskan permintaan',
        'revision_requested' => 'Staf: perbaiki permintaan',
        'approved' => 'Staf: catat pembelian yang disetujui',
        'ordered' => 'Staf: catat penerimaan dan QC',
        'rejected' => 'Ditolak',
        'cancelled' => 'Dibatalkan',
    ];

    protected $fillable = [
        'work_order_material_line_id', 'ticket_id', 'quantity', 'status', 'vendor_name',
        'order_reference', 'amount', 'reason', 'requested_by', 'approved_by',
        'ordered_by', 'approved_at', 'ordered_at',
    ];

    protected $casts = [
        'quantity' => 'decimal:3', 'requested_quantity' => 'decimal:3', 'amount' => 'decimal:0',
        'approved_at' => 'datetime', 'ordered_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $order): void {
            if ($order->getOriginal('requested_quantity') !== null
                && $order->isDirty(['requested_quantity', 'submission_key', 'ticket_id', 'work_order_material_line_id', 'requested_by', 'reason'])) {
                throw ValidationException::withMessages(['material' => 'Pengajuan awal tim tidak dapat diubah.']);
            }
        });
        static::deleting(fn (): never => throw ValidationException::withMessages([
            'order' => 'Permintaan dan pembelian material tidak dapat dihapus.',
        ]));
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(WorkOrderProcurementRevision::class, 'order_id');
    }

    public function currentRevision(): HasOne
    {
        return $this->hasOne(WorkOrderProcurementRevision::class, 'order_id')->latestOfMany('version');
    }

    public function line(): BelongsTo { return $this->belongsTo(WorkOrderMaterialLine::class, 'work_order_material_line_id'); }
    public function receipts(): HasMany { return $this->hasMany(WorkOrderMaterialReceipt::class); }
}
