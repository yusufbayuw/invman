<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class WorkOrderWorkflow extends Model
{
    protected $fillable = [
        'g001_m001_unit_id', 'g002_m003_item_management_id', 'version', 'status', 'steps', 'assign_job_title_id',
        'close_job_title_id', 'dispatch_job_title_id', 'created_by', 'published_at', 'require_initial_assessment',
        'material_procurement_v4', 'purchase_supervisor_title_id', 'purchase_manager_title_id', 'cash_settlement_v4', 'execution_qc_v4', 'budget_backlog_v4',
    ];

    protected $casts = [
        'steps' => 'array',
        'require_initial_assessment' => 'boolean',
        'material_procurement_v4' => 'boolean',
        'cash_settlement_v4' => 'boolean',
        'execution_qc_v4' => 'boolean',
        'budget_backlog_v4' => 'boolean',
        'version' => 'integer',
        'published_at' => 'datetime',
    ];

    public function unit(): BelongsTo
    {
        return $this->belongsTo(G001M001Unit::class, 'g001_m001_unit_id');
    }

    public function management(): BelongsTo
    {
        return $this->belongsTo(G002M003ItemManagement::class, 'g002_m003_item_management_id');
    }

    public function scopeForScope(\Illuminate\Database\Eloquent\Builder $query, ?int $unitId, ?int $managementId = null): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('g001_m001_unit_id', $unitId)->where('g002_m003_item_management_id', $managementId);
    }

    public function assignTitle(): BelongsTo
    {
        return $this->belongsTo(WorkOrderJobTitle::class, 'assign_job_title_id');
    }

    public function closeTitle(): BelongsTo
    {
        return $this->belongsTo(WorkOrderJobTitle::class, 'close_job_title_id');
    }

    public function dispatchTitle(): BelongsTo
    {
        return $this->belongsTo(WorkOrderJobTitle::class, 'dispatch_job_title_id');
    }

    public function purchaseSupervisorTitle(): BelongsTo
    {
        return $this->belongsTo(WorkOrderJobTitle::class, 'purchase_supervisor_title_id');
    }

    public function purchaseManagerTitle(): BelongsTo
    {
        return $this->belongsTo(WorkOrderJobTitle::class, 'purchase_manager_title_id');
    }

    public function procurementTitles(): ?array
    {
        $titles = [
            'staff' => (int) $this->assign_job_title_id,
            'supervisor' => (int) $this->purchase_supervisor_title_id,
            'manager' => (int) $this->purchase_manager_title_id,
        ];

        return $this->material_procurement_v4 && min($titles) > 0 && count(array_unique($titles)) === 3
            ? $titles : null;
    }

    protected static function booted(): void
    {
        static::updating(function (self $workflow): void {
            if ($workflow->isDirty(['g001_m001_unit_id', 'g002_m003_item_management_id'])) {
                throw ValidationException::withMessages(['workflow' => 'Cakupan workflow tidak dapat dipindahkan. Buat draft baru.']);
            }
            if ($workflow->getOriginal('status') === 'published') {
                throw ValidationException::withMessages(['workflow' => 'Versi terpublikasi tidak dapat diubah. Buat draft baru.']);
            }
        });
        static::deleting(fn (): never => throw ValidationException::withMessages([
            'workflow' => 'Histori aturan tidak boleh dihapus. Buat versi baru jika perlu perubahan.',
        ]));
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(WorkOrderApproval::class, 'work_order_workflow_id');
    }
}
