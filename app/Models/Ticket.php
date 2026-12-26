<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

class Ticket extends Model
{
    use HasUuids;

    protected $fillable = [
        'number', 'ticket_category_id', 'reporter_id', 'g001_m001_unit_id',
        'g002_m003_item_management_id', 'assigned_to', 'g004_m008_activity_id',
        'source_key', 'title', 'description', 'location', 'reported_urgency', 'priority', 'status', 'resolved_at', 'closed_at',
    ];

    protected $casts = ['resolved_at' => 'datetime', 'closed_at' => 'datetime', 'no_material_at' => 'datetime', 'handling_scoped' => 'boolean'];

    protected static function booted(): void
    {
        static::creating(function (self $ticket): void {
            // Only internal workflow entry points set the immutable mode with forceFill.
            if ($ticket->workflow_mode !== null && ! in_array($ticket->workflow_mode, ['simple', 'advanced'], true)) {
                throw ValidationException::withMessages(['workflow_mode' => 'Mode penanganan tidak valid.']);
            }
        });
        static::updating(function (self $ticket): void {
            if ($ticket->isDirty('procurement_workflow_id') && $ticket->getOriginal('procurement_workflow_id') !== null) {
                throw ValidationException::withMessages(['workflow' => 'Snapshot pengadaan tiket tidak dapat diubah.']);
            }
            if ($ticket->isDirty('handling_scoped') || ($ticket->getOriginal('handling_scoped')
                && $ticket->isDirty('g002_m003_item_management_id'))) {
                throw ValidationException::withMessages(['management' => 'Cakupan pengelola tiket yang sudah dirutekan tidak dapat diubah.']);
            }
            if ($ticket->isDirty('workflow_mode')) {
                throw ValidationException::withMessages(['workflow_mode' => 'Mode penanganan tiket tidak dapat diubah.']);
            }
        });

        static::deleting(fn (): never => throw ValidationException::withMessages([
            'ticket' => 'Tiket dan auditnya tidak dapat dihapus. Gunakan status Dibatalkan.',
        ]));
    }

    public function usesAdvancedWorkflow(): bool
    {
        // Historical tickets retain their original behavior regardless of toggles.
        return $this->workflow_mode !== 'simple';
    }

    public function procurementWorkflow(): BelongsTo
    {
        return $this->belongsTo(WorkOrderWorkflow::class, 'procurement_workflow_id');
    }

    public function cashSettlementEnabled(): bool
    {
        return $this->procurement_workflow_id !== null && (bool) $this->procurementWorkflow?->cash_settlement_v4;
    }

    public function executionQcEnabled(): bool
    {
        return $this->procurement_workflow_id !== null && (bool) $this->procurementWorkflow?->execution_qc_v4;
    }

    public function budgetBacklogEnabled(): bool
    {
        return $this->procurement_workflow_id !== null && (bool) $this->procurementWorkflow?->budget_backlog_v4;
    }

    public function budgetReviews(): HasMany
    {
        return $this->hasMany(WorkOrderBudgetReview::class, 'ticket_id');
    }

    public function workOrderBacklogs(): HasMany
    {
        return $this->hasMany(WorkOrderBacklog::class, 'ticket_id');
    }

    public function executionResults(): HasMany
    {
        return $this->hasMany(WorkOrderExecutionResult::class, 'ticket_id');
    }

    public function currentExecutionResult(): HasOne
    {
        return $this->hasOne(WorkOrderExecutionResult::class, 'ticket_id')->latestOfMany('version');
    }

    public function executionProgress(): HasMany
    {
        return $this->hasMany(WorkOrderExecutionProgress::class, 'ticket_id');
    }

    public function procurementTitles(): ?array
    {
        $workflow = $this->procurementWorkflow;

        return $workflow?->status === 'published'
            && ($workflow->g001_m001_unit_id === null || $workflow->g001_m001_unit_id === $this->g001_m001_unit_id)
            && ($workflow->g002_m003_item_management_id === null || (int) $workflow->g002_m003_item_management_id === (int) $this->g002_m003_item_management_id)
            ? $workflow->procurementTitles() : null;
    }

    public function operationalOverrides(): HasMany
    {
        return $this->hasMany(OperationalOverride::class, 'entity_id', 'id')
            ->where('entity_type', 'ticket')->orderBy('id');
    }

    public function category(): BelongsTo { return $this->belongsTo(TicketCategory::class, 'ticket_category_id'); }
    public function reporter(): BelongsTo { return $this->belongsTo(User::class, 'reporter_id'); }
    public function unit(): BelongsTo { return $this->belongsTo(G001M001Unit::class, 'g001_m001_unit_id'); }
    public function management(): BelongsTo { return $this->belongsTo(G002M003ItemManagement::class, 'g002_m003_item_management_id'); }
    public function assignee(): BelongsTo { return $this->belongsTo(User::class, 'assigned_to'); }
    public function activity(): BelongsTo { return $this->belongsTo(G004M008Activity::class, 'g004_m008_activity_id'); }
    public function maintenance(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(TicketMaintenanceCase::class, 'ticket_id'); }
    public function handlingPlan(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(WorkOrderHandlingPlan::class, 'ticket_id'); }
    public function workOrderIntake(): HasOne { return $this->hasOne(WorkOrderIntake::class, 'ticket_id'); }
    public function workOrderAssessments(): HasMany { return $this->hasMany(WorkOrderAssessment::class, 'ticket_id'); }
    public function workOrderConsultations(): HasMany { return $this->hasMany(WorkOrderConsultation::class, 'ticket_id'); }
    public function workOrderMaterials(): HasMany { return $this->hasMany(WorkOrderMaterialLine::class, 'ticket_id'); }
    public function materialPurchaseOrders(): HasMany { return $this->hasMany(WorkOrderMaterialOrder::class, 'ticket_id'); }
    public function assets(): HasMany { return $this->hasMany(TicketAssetLink::class); }

    /** Presentation-only filter. Retain internal asset links for safety and audit. */
    public function visibleAssets(): HasMany
    {
        $types = array_keys(app(\App\Services\TicketService::class)->assetTypeOptions());

        return $this->assets()->whereIn('asset_type', $types);
    }
    public function comments(): HasMany { return $this->hasMany(TicketComment::class); }
    public function attachments(): HasMany { return $this->hasMany(TicketAttachment::class); }
    public function visibleComments(): HasMany
    {
        $query = $this->comments()->with(['author', 'attachments'])->oldest('created_at');
        if (! app(\App\Services\TicketVisibility::class)->canManage(auth()->user(), $this)) {
            $query->where('is_internal', false);
        }
        return $query;
    }
    public function visibleAttachments(): HasMany
    {
        $query = $this->attachments()->with('comment')->oldest('created_at');
        if (! app(\App\Services\TicketVisibility::class)->canManage(auth()->user(), $this)) {
            $query->where(function ($filter): void {
                $filter->whereNull('ticket_comment_id')
                    ->orWhereHas('comment', fn ($comment) => $comment->where('is_internal', false));
            });
        }
        return $query;
    }
    public function events(): HasMany { return $this->hasMany(TicketEvent::class); }
    public function workOrderApprovals(): HasMany { return $this->hasMany(WorkOrderApproval::class, 'ticket_id')->whereNull('superseded_at'); }
    public function workOrderApprovalHistory(): HasMany { return $this->hasMany(WorkOrderApproval::class, 'ticket_id'); }
    public function workOrderRevisions(): HasMany { return $this->hasMany(WorkOrderRevision::class, 'ticket_id'); }
    public function workOrderEstimates(): HasMany { return $this->hasMany(WorkOrderEstimate::class, 'ticket_id'); }
}
