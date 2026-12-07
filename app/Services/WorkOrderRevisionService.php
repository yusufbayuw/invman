<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketMaintenanceCase;
use App\Models\TicketTeamMember;
use App\Models\User;
use App\Models\WorkOrderApproval;
use App\Models\WorkOrderHandlingPlan;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class WorkOrderRevisionService
{
    public function dispositionRejection(Ticket $ticket, User $actor): ?WorkOrderApproval
    {
        if (! app(ModuleManager::class)->enabled('work_orders') || ! $ticket->usesAdvancedWorkflow()) {
            return null;
        }

        return $this->eligibleDispositionRejection($ticket, $actor, $ticket->workOrderApprovals()->get());
    }

    private function eligibleDispositionRejection(
        Ticket $ticket, User $actor, Collection $steps, ?WorkOrderAuthoritySnapshot $authority = null,
    ): ?WorkOrderApproval {
        $case = $ticket->maintenance;
        $plan = $ticket->handlingPlan;
        $start = $steps->where('checkpoint', 'start');
        $rejected = $steps->where('checkpoint', 'final')->firstWhere('status', 'rejected');
        if (! $rejected || $ticket->status !== 'open' || $ticket->assigned_to !== null
            || ! $case || $case->approved_at || $case->accepted_at || $case->work_finished_at
            || $case->verified_at || $case->final_approved_at
            || ! $plan || ! in_array($plan->decision, WorkOrderHandlingService::NON_REPAIR, true)
            || ! $plan->acknowledged_at || (int) $plan->acknowledged_by !== (int) $ticket->reporter_id
            || $start->isEmpty() || $start->contains(fn (WorkOrderApproval $step): bool => $step->status !== 'approved')
            || ! app(WorkOrderWorkflowService::class)->canPerform($ticket, $actor, 'assign', $authority, requireConfigured: true)
            || ! app(TicketVisibility::class)->canView($actor, $ticket)) {
            return null;
        }

        return $rejected;
    }

    public function reviseDisposition(
        Ticket $ticket, User $actor, int $rejectionId, string $decision, ?string $mode,
        ?string $vendorName, ?string $vendorScope, string $planReason, string $revisionReason,
    ): void {
        $revisionReason = trim($revisionReason);
        Validator::make(['revision_reason' => $revisionReason], ['revision_reason' => 'required|string|min:10|max:2000'])->validate();
        $values = app(WorkOrderHandlingService::class)->planValues($decision, $mode, $vendorName, $vendorScope, $planReason);

        DB::transaction(function () use ($ticket, $actor, $rejectionId, $values, $revisionReason): void {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertAdvanced($locked);
            $steps = $locked->workOrderApprovals()->orderBy('id')->lockForUpdate()->get();
            $locked->setRelation('maintenance', $locked->maintenance()->lockForUpdate()->first());
            $plan = $locked->handlingPlan()->lockForUpdate()->first();
            $locked->setRelation('handlingPlan', $plan);
            $authority = WorkOrderAuthoritySnapshot::lock([$actor->id]);
            $actor = $authority->user($actor->id);
            $rejected = $this->eligibleDispositionRejection($locked, $actor, $steps, $authority);
            if ($rejected?->id !== $rejectionId) {
                throw ValidationException::withMessages(['revision' => 'Penolakan telah berubah atau Anda tidak berwenang merevisi keputusan ini.']);
            }

            $before = $plan->dispositionSnapshot();
            $plan->fill($values);
            if (! $plan->isDirty(array_keys($values))) {
                throw ValidationException::withMessages(['reason' => 'Ubah rencana atau dasar keputusannya sesuai catatan penolakan.']);
            }
            $plan->forceFill([
                'version' => $plan->version + 1, 'recorded_by' => $actor->id, 'recorded_at' => now(),
                'acknowledged_by' => null, 'acknowledged_at' => null,
            ])->save();
            $revision = app(WorkOrderWorkflowService::class)->renewApprovals($locked, $steps);
            $this->recordRevision($locked, $actor, $rejected, $revision, $revisionReason, $before, $plan->dispositionSnapshot(), 'plan');
            app(WorkOrderBacklogService::class)->reconcileAfterChange($locked, $actor, 'Revisi keputusan penanganan.');
        }, 3);
    }

    public function canRevise(Ticket $ticket, User $actor, string $checkpoint, ?WorkOrderApproval $rejection = null): bool
    {
        if (! app(ModuleManager::class)->enabled('work_orders') || ! $ticket->usesAdvancedWorkflow() || ! $actor->is_enabled || ! $ticket->maintenance
            || ! ($rejection ? ($rejection->ticket_id === $ticket->id && $rejection->checkpoint === $checkpoint && $rejection->status === 'rejected' && ! $rejection->superseded_at) : $ticket->workOrderApprovals()->where('checkpoint', $checkpoint)->where('status', 'rejected')->exists())) {
            return false;
        }

        return $checkpoint === 'start'
            ? $ticket->status === 'open' && ! $ticket->maintenance->approved_at && $ticket->reporter_id === $actor->id
            : $checkpoint === 'final' && $ticket->status === 'resolved' && ! $ticket->maintenance->final_approved_at
                && $ticket->assigned_to === $actor->id && TicketTeamMember::qualifiesFor($ticket, $actor);
    }

    /** Start: reporter corrects the report. Final: assignee reworks and obtains fresh verification. */
    public function resubmit(Ticket $ticket, User $actor, int $rejectionId, string $reason, array $report = []): void
    {
        $reason = trim($reason);
        Validator::make(['reason' => $reason], ['reason' => 'required|string|min:10|max:2000'])->validate();
        DB::transaction(function () use ($ticket, $actor, $rejectionId, $reason, $report): void {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertAdvanced($locked);
            $authority = WorkOrderAuthoritySnapshot::lock([$actor->id, $locked->reporter_id]);
            $actor = $authority->user($actor->id);
            $case = TicketMaintenanceCase::query()->lockForUpdate()->findOrFail($locked->id);
            $locked->setRelation('maintenance', $case);
            $rejected = $locked->workOrderApprovals()->whereKey($rejectionId)->where('status', 'rejected')->lockForUpdate()->first();
            if (! $rejected || ! $this->canRevise($locked, $actor, $rejected->checkpoint, $rejected)) {
                throw ValidationException::withMessages(['revision' => 'Penolakan sudah berubah atau Anda tidak berwenang merevisi tahap ini.']);
            }
            $checkpoint = $rejected->checkpoint;
            $fields = ['title', 'description', 'location', 'reported_urgency'];
            if ($checkpoint === 'start') {
                if (array_diff(array_keys($report), $fields)) {
                    throw ValidationException::withMessages(['revision' => 'Hanya isi laporan yang boleh direvisi.']);
                }
                $report = Validator::make($report, [
                    'title' => 'required|string|min:5|max:255',
                    'description' => 'required|string|min:10|max:10000',
                    'location' => 'required|string|max:255',
                    'reported_urgency' => 'required|in:normal,urgent,emergency',
                ])->validate();
                $before = $locked->only($fields);
                $locked->fill($report);
                if (! $locked->isDirty($fields)) {
                    throw ValidationException::withMessages(['revision' => 'Perbaiki isi laporan sesuai alasan penolakan.']);
                }
                $locked->save();
                $after = $locked->only($fields);
            } else {
                if ($report !== []) {
                    throw ValidationException::withMessages(['revision' => 'Teknisi tidak boleh mengubah laporan pelapor.']);
                }
                $before = $case->only(['diagnosis', 'repair_actions', 'materials', 'outcome', 'work_finished_at', 'verified_by', 'verified_at']);
                $case->forceFill(['work_finished_at' => null, 'verified_by' => null, 'verified_at' => null, 'execution_acknowledged_at' => null])->save();
                $locked->forceFill(['status' => 'in_progress', 'resolved_at' => null])->save();
                $after = ['status' => 'in_progress', 'requires_new_result_and_verification' => true];
            }
            // Preserve the workflow version, candidate snapshot and all prior decisions.
            // A changed report invalidates every approval; rework invalidates final approvals only.
            $steps = $locked->workOrderApprovals()
                ->when($checkpoint === 'final', fn ($query) => $query->where('checkpoint', 'final'))
                ->lockForUpdate()->get();
            $revision = app(WorkOrderWorkflowService::class)->renewApprovals($locked, $steps);
            $this->recordRevision($locked, $actor, $rejected, $revision, $reason, $before, $after);
            app(WorkOrderBacklogService::class)->reconcileAfterChange($locked, $actor, 'Revisi laporan atau hasil pekerjaan.');
        }, 3);
    }

    private function recordRevision(
        Ticket $ticket, User $actor, WorkOrderApproval $rejected, int $revision, string $reason,
        array $before, array $after, ?string $target = null,
    ): void {
        $ticket->workOrderRevisions()->create([
            'rejected_approval_id' => $rejected->id, 'actor_id' => $actor->id,
            'revision' => $revision, 'checkpoint' => $rejected->checkpoint, 'target' => $target, 'reason' => $reason,
            'before' => $before, 'after' => $after,
        ]);
        $ticket->events()->create([
            'actor_id' => $actor->id, 'action' => 'work_order_revision_submitted',
            'from_value' => (string) $rejected->id, 'to_value' => (string) $revision, 'notes' => $reason,
        ]);
    }
}
