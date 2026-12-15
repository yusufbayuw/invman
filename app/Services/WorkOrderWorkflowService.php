<?php

namespace App\Services;

use App\Models\G001M001Unit;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkOrderApproval;
use App\Models\WorkOrderAssignment;
use App\Models\WorkOrderWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class WorkOrderWorkflowService
{
    public function current(?int $unitId, ?int $managementId = null): ?WorkOrderWorkflow
    {
        // Group-specific rules win over generic rules; within a group, unit-specific wins.
        $scopes = $managementId ? [[$unitId, $managementId], [null, $managementId], [$unitId, null], [null, null]]
            : [[$unitId, null], [null, null]];
        foreach ($scopes as [$unit, $group]) {
            $workflow = WorkOrderWorkflow::query()->forScope($unit, $group)
                ->where('status', 'published')->orderByDesc('version')->first();
            if ($workflow) {
                return $workflow;
            }
        }

        return null;
    }

    public function validateSteps(array $steps): array
    {
        if (count($steps) < 1 || count($steps) > 12) {
            throw ValidationException::withMessages(['steps' => 'Buat 1 sampai 12 langkah persetujuan.']);
        }
        $seen = [];
        $normalized = [];
        foreach ($steps as $step) {
            $key = trim((string) ($step['key'] ?? ''));
            $label = trim((string) ($step['label'] ?? ''));
            $checkpoint = $step['checkpoint'] ?? null;
            $resolver = $step['resolver'] ?? null;
            $titleId = filled($step['job_title_id'] ?? null) ? (int) $step['job_title_id'] : null;
            if (! preg_match('/^[a-z][a-z0-9_]{0,59}$/', $key) || isset($seen[$key])
                || $label === '' || mb_strlen($label) > 150
                || ! in_array($checkpoint, ['start', 'final'], true)
                || ! in_array($resolver, ['job_title', 'reporter_supervisor'], true)
                || ($resolver === 'job_title' && (! $titleId || ! DB::table('work_order_job_titles')->where('id', $titleId)->where('is_active', true)->exists()))) {
                throw ValidationException::withMessages(['steps' => 'Langkah workflow tidak valid, duplikat, atau jabatan tidak aktif.']);
            }
            $seen[$key] = true;
            $normalized[] = compact('key', 'label', 'checkpoint', 'resolver') + ['job_title_id' => $resolver === 'job_title' ? $titleId : null];
            if (filter_var($step['requires_estimate'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                if ($checkpoint !== 'start') {
                    throw ValidationException::withMessages(['steps' => 'Persetujuan estimasi harus sebelum penugasan.']);
                }
                $normalized[array_key_last($normalized)]['requires_estimate'] = true;
            }
        }
        $finalSeen = false;
        foreach ($normalized as $step) {
            if ($step['checkpoint'] === 'final') {
                $finalSeen = true;
            } elseif ($finalSeen) {
                throw ValidationException::withMessages(['steps' => 'Persetujuan sebelum pekerjaan harus mendahului pengesahan akhir.']);
            }
        }

        return $normalized;
    }

    /** Both creation and publication serialize on the same stable scope row. */
    public function lockScope(?int $unitId, ?int $managementId = null): void
    {
        if ($managementId) {
            \App\Models\G002M003ItemManagement::query()->lockForUpdate()->findOrFail($managementId);
        }
        if ($unitId) {
            G001M001Unit::query()->lockForUpdate()->findOrFail($unitId);
        } else {
            // A global scope has no unit row. Lock one shared principal, not
            // the current administrator (different admins must serialize).
            User::query()->orderBy('id')->lockForUpdate()->firstOrFail();
        }
    }

    public function publish(WorkOrderWorkflow $workflow, User $actor): void
    {
        app(ModuleManager::class)->assertEnabled('work_orders');
        if (! $actor->is_enabled || ! $actor->isAdmin()) {
            abort(403);
        }
        DB::transaction(function () use ($workflow, $actor): void {
            $draft = WorkOrderWorkflow::query()->findOrFail($workflow->id);
            $scope = $draft->g001_m001_unit_id;
            $management = $draft->g002_m003_item_management_id;
            $this->lockScope($scope, $management);
            $authority = WorkOrderAuthoritySnapshot::lock([$actor->id]);
            $actor = $authority->user($actor->id);
            abort_unless($actor->is_enabled && $actor->isAdmin(), 403);
            $locked = WorkOrderWorkflow::query()->lockForUpdate()->findOrFail($workflow->id);
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['workflow' => 'Hanya draft yang dapat dipublikasikan.']);
            }
            if ($locked->g001_m001_unit_id !== $scope
                || $locked->g002_m003_item_management_id !== $management
                || WorkOrderWorkflow::query()->forScope($scope, $management)
                    ->where('status', 'published')->where('version', '>=', $locked->version)->exists()) {
                throw ValidationException::withMessages(['workflow' => 'Draft sudah usang atau versi cakupan ini telah dipublikasikan.']);
            }
            $steps = $this->validateSteps($locked->steps ?? []);
            if ($management && ! $locked->management->users()->where('is_enabled', true)->exists()) {
                throw ValidationException::withMessages(['workflow' => 'Pengelola belum memiliki anggota aktif.']);
            }

            if ($locked->require_initial_assessment && ! $locked->assign_job_title_id) {
                throw ValidationException::withMessages(['assign_job_title_id' => 'Penilaian awal wajib memerlukan jabatan penugasan yang aktif.']);
            }

            $procurementTitles = $locked->procurementTitles();
            if ($locked->budget_backlog_v4 && ! $locked->execution_qc_v4) {
                throw ValidationException::withMessages(['workflow' => 'Backlog RKA V4 memerlukan pemeriksaan hasil V4.']);
            }
            if ($locked->execution_qc_v4 && (! $locked->cash_settlement_v4 || ! $locked->material_procurement_v4)) {
                throw ValidationException::withMessages(['workflow' => 'Pemeriksaan hasil V4 memerlukan pengadaan dan pertanggungjawaban kas V4.']);
            }
            if ($locked->cash_settlement_v4 && ! $locked->material_procurement_v4) {
                throw ValidationException::withMessages(['workflow' => 'Pertanggungjawaban kas membutuhkan pengadaan material V4.']);
            }
            if ($locked->material_procurement_v4 && (! $procurementTitles
                || ! $this->hasOrderedProcurementStart($steps, $procurementTitles))) {
                throw ValidationException::withMessages(['workflow' =>
                    'Pengadaan V4 membutuhkan jabatan staf, supervisor, dan manajer yang berbeda, serta tahap awal supervisor lalu manajer.']);
            }
            // Do not activate a role-based workflow with no active person to approve.
            $titleIds = array_values(array_filter(array_unique(array_merge(
                array_column($steps, 'job_title_id'),
                [$locked->assign_job_title_id, $locked->close_job_title_id, $locked->dispatch_job_title_id],
                $procurementTitles ?? [],
            ))));
            $purchaseActors = [];
            foreach ($titleIds as $titleId) {
                $eligible = WorkOrderAssignment::query()->where('work_order_job_title_id', $titleId)
                    ->where('is_active', true)
                    ->whereHas('user', fn ($query) => $query->where('is_enabled', true))
                    ->where(function ($query) use ($locked): void {
                        $query->whereNull('g001_m001_unit_id');
                        if ($locked->g001_m001_unit_id) {
                            $query->orWhere('g001_m001_unit_id', $locked->g001_m001_unit_id);
                        }
                    })->when($management, fn ($query) => $query->where(fn ($group) => $group
                        ->whereNull('g002_m003_item_management_id')->orWhere('g002_m003_item_management_id', $management)));
                if ($management && in_array((int) $titleId, [(int) $locked->assign_job_title_id, (int) $locked->close_job_title_id], true)) {
                    $eligible->whereHas('user.itemManagements', fn ($groups) => $groups->whereKey($management));
                }
                if ($procurementTitles && in_array((int) $titleId, [$procurementTitles['supervisor'], $procurementTitles['manager']], true)) {
                    $actorIds = $eligible->distinct()->limit(2)->pluck('user_id')->all();
                    $purchaseActors = array_merge($purchaseActors, $actorIds);
                    $hasApprover = $actorIds !== [];
                } else {
                    $hasApprover = $eligible->exists();
                }
                if (! $hasApprover) {
                    throw ValidationException::withMessages(['steps' => 'Jabatan approver belum memiliki pegawai aktif sesuai cakupan workflow.']);
                }
            }
            if ($procurementTitles && count(array_unique($purchaseActors)) < 2) {
                throw ValidationException::withMessages(['workflow' => 'Jabatan supervisor dan manajer membutuhkan dua pegawai berbeda.']);
            }
            foreach (['assign_job_title_id', 'close_job_title_id', 'dispatch_job_title_id'] as $field) {
                if ($locked->{$field} && ! DB::table('work_order_job_titles')->where('id', $locked->{$field})->where('is_active', true)->exists()) {
                    throw ValidationException::withMessages([$field => 'Jabatan yang tidak aktif tidak dapat dipakai.']);
                }
            }
            $locked->forceFill(['steps' => $steps, 'status' => 'published', 'published_at' => now()])->save();
        }, 3);
    }

    public function snapshot(Ticket $ticket, ?WorkOrderWorkflow $workflow = null): void
    {
        if (! $ticket->usesAdvancedWorkflow() || $ticket->workOrderApprovalHistory()->exists()) {
            return;
        }
        $workflow ??= $this->current($ticket->g001_m001_unit_id, $ticket->g002_m003_item_management_id);
        if (! $workflow) {
            return;
        }
        if ($workflow->material_procurement_v4) {
            $ticket->forceFill(['procurement_workflow_id' => $workflow->id])->save();
        }
        foreach ($workflow->steps as $sequence => $step) {
            $candidates = $this->resolveCandidates($ticket, $step);
            WorkOrderApproval::query()->firstOrCreate([
                'ticket_id' => $ticket->id, 'step_key' => $step['key'],
            ], [
                'work_order_workflow_id' => $workflow->id,
                'label' => $step['label'],
                'checkpoint' => $step['checkpoint'],
                'resolver' => $step['resolver'],
                'job_title_id' => $step['job_title_id'] ?? null,
                'target_user_id' => $step['resolver'] === 'reporter_supervisor' ? ($candidates[0] ?? null) : null,
                'candidate_user_ids' => $candidates,
                'sequence' => $sequence,
                'status' => 'pending',
            ]);
        }
    }

    private function resolveCandidates(Ticket $ticket, array $step): array
    {
        if ($step['resolver'] === 'reporter_supervisor') {
            $candidate = $this->reporterAssignments($ticket)->whereNotNull('supervisor_user_id')
                ->whereHas('supervisor', fn (Builder $query) => $query->where('is_enabled', true))
                ->orderBy('id')->value('supervisor_user_id');

            return $candidate ? [(int) $candidate] : [];
        }

        return WorkOrderAssignment::query()->where('work_order_job_title_id', $step['job_title_id'])
            ->where('is_active', true)
            ->where(function ($query) use ($ticket): void {
                $query->whereNull('g001_m001_unit_id');
                if ($ticket->g001_m001_unit_id) {
                    $query->orWhere('g001_m001_unit_id', $ticket->g001_m001_unit_id);
                }
            })->where(function ($query) use ($ticket): void {
                $query->whereNull('g002_m003_item_management_id');
                if ($ticket->g002_m003_item_management_id) {
                    $query->orWhere('g002_m003_item_management_id', $ticket->g002_m003_item_management_id);
                }
            })->whereHas('user', fn ($query) => $query->where('is_enabled', true))
            ->pluck('user_id')->unique()->map(fn ($id): int => (int) $id)->values()->all();
    }

    public function required(Ticket $ticket, string $checkpoint): bool
    {
        return $ticket->workOrderApprovals()->where('checkpoint', $checkpoint)->exists();
    }

    public function next(Ticket $ticket, string $checkpoint): ?WorkOrderApproval
    {
        return $ticket->workOrderApprovals()->where('checkpoint', $checkpoint)
            ->where('status', 'pending')->orderBy('sequence')->first();
    }

    /**
     * An acknowledged non-repair disposition is an administrative final
     * decision, not a fabricated technician completion or requester QC.
     */
    public function nonRepairFinalReady(Ticket $ticket): bool
    {
        // A previously loaded ticket/approval can retain an old relation after
        // reporter acknowledgement. Always read the current decision from DB.
        $plan = \App\Models\WorkOrderHandlingPlan::query()->whereKey($ticket->id)->first();
        return $ticket->status === 'open' && $ticket->assigned_to === null
            && $plan !== null
            && in_array($plan->decision, WorkOrderHandlingService::NON_REPAIR, true)
            && $plan->acknowledged_at !== null
            && ! $ticket->workOrderApprovals()->where('checkpoint', 'start')
                ->whereIn('status', ['pending', 'rejected'])->exists();
    }

    public function canDecide(WorkOrderApproval $approval, User $user, ?WorkOrderAuthoritySnapshot $authority = null): bool
    {
        if (! app(ModuleManager::class)->enabled('work_orders') || ! $user->is_enabled || $approval->status !== 'pending' || $approval->superseded_at) {
            return false;
        }
        if ($approval->checkpoint === 'start' && ! $this->startStepReady($approval)) {
            return false;
        }
        if ($approval->checkpoint === 'final'
            && ! (($this->repairFinalReady($approval->ticket))
                || $this->nonRepairFinalReady($approval->ticket))) {
            return false;
        }
        if ($approval->ticket->workOrderApprovals()->where('checkpoint', $approval->checkpoint)->where('status', 'rejected')->exists()) {
            return false;
        }
        $first = $this->next($approval->ticket, $approval->checkpoint);
        if (! $first || $first->id !== $approval->id) {
            return false;
        }

        if ($this->isProcurementStartStep($approval)
            && $approval->ticket->workOrderApprovals()->where('checkpoint', 'start')
                ->where('status', 'approved')->where('decided_by', $user->id)
                ->whereIn('job_title_id', $this->procurementStartTitles($approval->ticket))->exists()) {
            return false;
        }

        return $user->id !== $approval->ticket->reporter_id
            && ($approval->checkpoint !== 'final' || $user->id !== $approval->ticket->assigned_to)
            && in_array($user->id, array_map('intval', $approval->candidate_user_ids ?? []), true)
            && $this->currentlyEligible($approval, $user, $authority);
    }

    public function canOverrideDecide(WorkOrderApproval $approval, User $user): bool
    {
        if ($this->isProcurementStartStep($approval) || ! $this->hasPendingDecision($approval)) {
            return false;
        }
        $subjectId = $approval->target_user_id ?: ($approval->candidate_user_ids[0] ?? null);
        $subject = $subjectId ? User::query()->find($subjectId) : null;
        return app(TicketVisibility::class)->canOverride($user, $subject, $approval->ticket);
    }

    private function hasPendingDecision(WorkOrderApproval $approval): bool
    {
        if (! app(ModuleManager::class)->enabled('work_orders') || $approval->status !== 'pending' || $approval->superseded_at) {
            return false;
        }
        $ticket = $approval->ticket;
        if (($approval->checkpoint === 'start' && ! $this->startStepReady($approval))
            || ($approval->checkpoint === 'final'
                && ! (($this->repairFinalReady($ticket))
                    || $this->nonRepairFinalReady($ticket)))) {
            return false;
        }
        if ($ticket->workOrderApprovals()->where('checkpoint', $approval->checkpoint)->where('status', 'rejected')->exists()) {
            return false;
        }
        return $this->next($ticket, $approval->checkpoint)?->id === $approval->id;
    }

    private function repairFinalReady(Ticket $ticket): bool
    {
        return $ticket->status === 'resolved' && $ticket->maintenance?->verified_at
            && (! $ticket->executionQcEnabled() || $ticket->maintenance->execution_acknowledged_at);
    }

    private function startStepReady(WorkOrderApproval $approval): bool
    {
        $ticket = $approval->ticket;
        if (! $this->startDecisionReady($ticket)) {
            return false;
        }
        $estimates = app(WorkOrderEstimateService::class);

        return ! $this->requiresInitialAssessment($ticket) || ! $estimates->requiresEstimate($approval)
            || $estimates->current($ticket, revision: $approval->revision) !== null;
    }

    private function startDecisionReady(Ticket $ticket): bool
    {
        return $this->initialPlanReady($ticket) && $ticket->status === 'open' && ($ticket->handlingPlan?->decision !== 'defer'
            || ! $ticket->workOrderRevisions()->where('target', 'plan')->exists());
    }

    public function decide(
        WorkOrderApproval $approval, User $user, bool $approved, ?string $notes,
        ?int $expectedEstimateId = null, ?string $overrideReason = null,
    ): void
    {
        if (mb_strlen((string) $notes) > 2000) {
            throw ValidationException::withMessages(['notes' => 'Catatan maksimal 2.000 karakter.']);
        }
        if ($overrideReason !== null) {
            $overrideReason = app(HierarchyOverrideService::class)->validateReason($overrideReason);
        }
        DB::transaction(function () use ($approval, $user, $approved, $notes, $expectedEstimateId, $overrideReason): void {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($approval->ticket_id);
            app(ModuleManager::class)->assertAdvanced($ticket);
            $locked = WorkOrderApproval::query()->lockForUpdate()->findOrFail($approval->id);
            $locked->setRelation('ticket', $ticket);
            $subjectId = $locked->target_user_id ?: ($locked->candidate_user_ids[0] ?? null);
            $authority = WorkOrderAuthoritySnapshot::lock(
                [$user->id, $ticket->reporter_id, $subjectId], [$locked->job_title_id],
            );
            $user = $authority->user($user->id);
            $subject = $subjectId ? $authority->user((int) $subjectId) : null;
            if ($overrideReason !== null) {
                if ($this->isProcurementStartStep($locked) || ! $this->hasPendingDecision($locked)) {
                    throw ValidationException::withMessages(['approval' => 'Tahap approval sudah berubah atau tidak aktif.']);
                }
                app(TicketVisibility::class)->authorizeOverride($user, $subject, $ticket);
            } elseif (! $this->canDecide($locked, $user, $authority)) {
                throw ValidationException::withMessages(['approval' => 'Tidak berwenang atau bukan tahap persetujuan yang aktif.']);
            }
            if (! $approved && mb_strlen(trim((string) $notes)) < 5) {
                throw ValidationException::withMessages(['notes' => 'Alasan penolakan minimal lima karakter.']);
            }
            if ($approved && $locked->checkpoint === 'start' && $ticket->handlingPlan?->decision === 'defer') {
                throw ValidationException::withMessages(['decision' => 'Perbarui keputusan penanganan yang ditunda sebelum menyetujui.']);
            }
            if ($approved && $locked->checkpoint === 'start') {
                app(WorkOrderBacklogService::class)->assertPlanReady($ticket);
            }
            $estimateId = null;
            $estimates = app(WorkOrderEstimateService::class);
            if ($approved && $estimates->requiresEstimate($locked)) {
                $estimate = $estimates->current($ticket, true, $locked->revision);
                if (! $estimate || ($overrideReason === null && $estimate->recorded_by === $user->id) || $estimate->id !== $expectedEstimateId) {
                    throw ValidationException::withMessages(['estimate' => 'Periksa versi estimasi terbaru; pencatat dan penyetuju harus berbeda.']);
                }
                $plan = $ticket->handlingPlan;
                if ($plan?->decision === 'repair'
                    && ($estimate->execution_mode !== $plan->execution_mode
                        || ($plan->execution_mode !== 'internal' && $estimate->vendor_name !== $plan->vendor_name))) {
                    throw ValidationException::withMessages(['estimate' => 'Estimasi yang dipilih tidak lagi sesuai dengan rencana pelaksanaan.']);
                }
                $estimateId = $estimate->id;
            }
            $locked->forceFill([
                'status' => $approved ? 'approved' : 'rejected',
                'decided_by' => $user->id,
                'decided_at' => now(),
                'notes' => $notes,
                'estimate_id' => $estimateId,
            ])->save();
            if ($overrideReason !== null) {
                app(HierarchyOverrideService::class)->record(
                    $user, $subject, 'ticket', $ticket->id, 'work_order_decision',
                    $overrideReason, 'pending', $approved ? 'approved' : 'rejected',
                    ['step_key' => $locked->step_key, 'checkpoint' => $locked->checkpoint,
                        'estimate_id' => $estimateId, 'self_approval' => $ticket->reporter_id === $user->id || $ticket->assigned_to === $user->id],
                );
            }
            $ticket->events()->create([
                'actor_id' => $user->id,
                'action' => $overrideReason !== null ? 'work_order_approval_overridden'
                    : ($approved ? 'work_order_approval_granted' : 'work_order_approval_rejected'),
                'from_value' => $locked->step_key,
                'to_value' => $locked->status,
                'notes' => $overrideReason !== null ? 'OVERRIDE: '.$overrideReason.'; '.(string) $notes : $notes,
            ]);
        }, 3);
    }

    private function procurementStartTitles(Ticket $ticket): array
    {
        $titles = $ticket->procurementTitles();

        return $titles ? [$titles['supervisor'], $titles['manager']] : [];
    }

    private function isProcurementStartStep(WorkOrderApproval $approval): bool
    {
        return $approval->checkpoint === 'start' && in_array((int) $approval->job_title_id, $this->procurementStartTitles($approval->ticket), true);
    }

    private function hasOrderedProcurementStart(array $steps, array $titles): bool
    {
        $matching = array_filter($steps, fn (array $step): bool => $step['checkpoint'] === 'start'
            && $step['resolver'] === 'job_title' && in_array($step['job_title_id'], [$titles['supervisor'], $titles['manager']], true));

        return array_column($matching, 'job_title_id') === [$titles['supervisor'], $titles['manager']];
    }

    public function assertReady(Ticket $ticket, string $checkpoint): void
    {
        if ($checkpoint === 'start' && ! $this->initialPlanReady($ticket)) {
            throw ValidationException::withMessages(['approval' => 'Lengkapi penerimaan, penilaian awal dan keputusan penanganan sebelum penugasan.']);
        }

        if ($checkpoint === 'start' && ! $this->procurementStartReady($ticket, lock: true)) {
            throw ValidationException::withMessages(['approval' =>
                'Penugasan V4 memerlukan persetujuan awal dari supervisor dan manajer yang berbeda.']);
        }

        if ($ticket->workOrderApprovals()->where('checkpoint', $checkpoint)->where('status', 'rejected')->exists()
            || $ticket->workOrderApprovals()->where('checkpoint', $checkpoint)->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['approval' => 'Tahap persetujuan Work Order belum selesai atau ditolak.']);
        }
    }

    /** The caller holds the ticket row lock. Copy the published steps and candidate snapshots. */
    public function renewApprovals(Ticket $ticket, Collection $steps): int
    {
        $revision = (int) $ticket->workOrderApprovalHistory()->orderByDesc('revision')->lockForUpdate()->value('revision') + 1;
        $now = now();
        foreach ($steps as $step) {
            $step->forceFill(['superseded_at' => $now])->save();
            $next = $step->replicate(['decided_by', 'decided_at', 'notes', 'superseded_at', 'estimate_id']);
            $next->forceFill(['revision' => $revision, 'status' => 'pending'])->save();
        }

        return $revision;
    }

    /** Apply the same current authority boundary to list/detail/files as decisions. */
    public function scopeEligibleCandidates(Builder $query, User $user): Builder
    {
        if (! app(ModuleManager::class)->enabled('work_orders') || ! $user->is_enabled) {
            return $query->whereRaw('1=0');
        }

        return $query->whereNull('superseded_at')->where('status', 'pending')
            ->whereJsonContains('candidate_user_ids', (int) $user->id)
            ->whereHas('ticket', fn (Builder $tickets) => $tickets->where(fn (Builder $reporter) => $reporter->whereNull('reporter_id')->orWhere('reporter_id', '!=', $user->id)))
            ->where(function (Builder $candidates) use ($user): void {
                $candidates->where(function (Builder $byTitle) use ($user): void {
                    $byTitle->where('resolver', 'job_title')->whereHas('ticket', function (Builder $tickets) use ($user): void {
                        $tickets->whereExists(function ($assignments) use ($user): void {
                            $assignments->selectRaw('1')->from('work_order_assignments as wo_candidate')
                                ->join('work_order_job_titles as wo_title', 'wo_title.id', '=', 'wo_candidate.work_order_job_title_id')
                                ->where('wo_candidate.user_id', $user->id)->where('wo_candidate.is_active', true)
                                ->where('wo_title.is_active', true)
                                ->whereColumn('wo_candidate.work_order_job_title_id', 'work_order_approvals.job_title_id')
                                ->where(fn ($scope) => $scope->whereNull('wo_candidate.g001_m001_unit_id')
                                    ->orWhereColumn('wo_candidate.g001_m001_unit_id', 'tickets.g001_m001_unit_id'))
                                ->where(fn ($scope) => $scope->whereNull('wo_candidate.g002_m003_item_management_id')
                                    ->orWhereColumn('wo_candidate.g002_m003_item_management_id', 'tickets.g002_m003_item_management_id'));
                        });
                    });
                })->orWhere(function (Builder $bySupervisor) use ($user): void {
                    $bySupervisor->where('resolver', 'reporter_supervisor')->whereHas('ticket', function (Builder $tickets) use ($user): void {
                        $tickets->whereExists(function ($assignments) use ($user): void {
                            $assignments->selectRaw('1')->from('work_order_assignments as wo_reporter')
                                ->join('work_order_job_titles as wo_reporter_title', 'wo_reporter_title.id', '=', 'wo_reporter.work_order_job_title_id')
                                ->whereColumn('wo_reporter.user_id', 'tickets.reporter_id')
                                ->where('wo_reporter.supervisor_user_id', $user->id)
                                ->where('wo_reporter.is_active', true)->where('wo_reporter_title.is_active', true)
                                ->where(fn ($scope) => $scope->whereNull('wo_reporter.g001_m001_unit_id')
                                    ->orWhereColumn('wo_reporter.g001_m001_unit_id', 'tickets.g001_m001_unit_id'))
                                ->where(fn ($scope) => $scope->whereNull('wo_reporter.g002_m003_item_management_id')
                                    ->orWhereColumn('wo_reporter.g002_m003_item_management_id', 'tickets.g002_m003_item_management_id'));
                        });
                    });
                });
            });
    }

    /**
     * Queue only the step that can be decided NOW, not every snapshotted
     * pending candidate. Both checkpoints are created when a ticket opens,
     * but the final checkpoint must wait for requester verification.
     *
     * Keep this query in sync with canDecide(): only the first pending step
     * within its checkpoint, no rejected predecessor, current assignments,
     * and no approver acting as the final assignee.
     */
    public function scopeActionableCandidates(Builder $query, User $user): Builder
    {
        return $this->scopeEligibleCandidates($query, $user)
            ->where(function (Builder $checkpoints) use ($user): void {
                $checkpoints->where(function (Builder $start): void {
                    $start->where('work_order_approvals.checkpoint', 'start')
                        ->whereHas('ticket', fn (Builder $tickets) => $tickets->where('status', 'open')
                            ->where(fn (Builder $ready) => $ready
                                ->whereDoesntHave('handlingPlan', fn (Builder $plan) => $plan->where('decision', 'defer'))
                                ->orWhereDoesntHave('workOrderRevisions', fn (Builder $revision) => $revision->where('target', 'plan'))));
                })->orWhere(function (Builder $final) use ($user): void {
                    $final->where('work_order_approvals.checkpoint', 'final')
                        ->where(function (Builder $allowed) use ($user): void {
                            $allowed->whereHas('ticket', fn (Builder $tickets) => $tickets
                                ->where('status', 'resolved')
                                ->where(function (Builder $assignee) use ($user): void {
                                    $assignee->whereNull('assigned_to')->orWhere('assigned_to', '!=', $user->id);
                                })
                                ->whereHas('maintenance', fn (Builder $cases) => $cases->whereNotNull('verified_at'))
                                ->where(fn (Builder $qc) => $qc
                                    ->whereDoesntHave('procurementWorkflow', fn (Builder $profile) => $profile->where('execution_qc_v4', true))
                                    ->orWhereHas('maintenance', fn (Builder $cases) => $cases->whereNotNull('execution_acknowledged_at'))))
                                ->orWhereHas('ticket', $this->whereNonRepairFinalReady(...));
                        });
                });
            })
            ->whereNotExists(function ($earlier): void {
                $earlier->selectRaw('1')->from('work_order_approvals as earlier')
                    ->whereColumn('earlier.ticket_id', 'work_order_approvals.ticket_id')
                    ->whereColumn('earlier.checkpoint', 'work_order_approvals.checkpoint')
                    ->whereNull('earlier.superseded_at')
                    ->where('earlier.status', 'pending')
                    ->whereColumn('earlier.sequence', '<', 'work_order_approvals.sequence');
            })
            ->whereNotExists(function ($rejections): void {
                $rejections->selectRaw('1')->from('work_order_approvals as rejected')
                    ->whereColumn('rejected.ticket_id', 'work_order_approvals.ticket_id')
                    ->whereColumn('rejected.checkpoint', 'work_order_approvals.checkpoint')
                    ->whereNull('rejected.superseded_at')
                    ->where('rejected.status', 'rejected');
            });
    }

    private function whereNonRepairFinalReady(Builder $tickets): void
    {
        $tickets->where('status', 'open')->whereNull('assigned_to')
            ->whereHas('handlingPlan', fn (Builder $plans) => $plans
                ->whereIn('decision', WorkOrderHandlingService::NON_REPAIR)
                ->whereNotNull('acknowledged_at'))
            ->whereDoesntHave('workOrderApprovals', fn (Builder $steps) => $steps
                ->where('checkpoint', 'start')->whereIn('status', ['pending', 'rejected']));
    }

    /** Give a scoped closer access for the final action after decisions are complete. */
    public function scopeClosingAuthority(Builder $tickets, User $user): void
    {
        $assignments = $this->activeTitleAssignments($user)
            ->whereColumn('work_order_job_title_id', 'work_order_workflows.close_job_title_id')
            ->where(fn (Builder $scope) => $scope->whereNull('g001_m001_unit_id')
                ->orWhereColumn('g001_m001_unit_id', 'tickets.g001_m001_unit_id'))
            ->where(fn (Builder $scope) => $scope->whereNull('g002_m003_item_management_id')
                ->orWhereColumn('g002_m003_item_management_id', 'tickets.g002_m003_item_management_id'));

        $tickets->where(fn (Builder $mode) => $mode->whereNull('workflow_mode')->orWhere('workflow_mode', 'advanced'))
            ->where(fn (Builder $reporter) => $reporter->whereNull('reporter_id')->orWhere('reporter_id', '!=', $user->id))
            ->where(fn (Builder $assignee) => $assignee->whereNull('assigned_to')->orWhere('assigned_to', '!=', $user->id))
            ->whereHas('workOrderApprovals.workflow', fn (Builder $workflows) => $workflows->whereExists($assignments))
            ->whereDoesntHave('workOrderApprovals', fn (Builder $steps) => $steps
                ->where('checkpoint', 'final')->whereIn('status', ['pending', 'rejected']))
            ->where(function (Builder $ready): void {
                $ready->where(fn (Builder $repair) => $repair->where('status', 'resolved')
                    ->whereHas('maintenance', fn (Builder $cases) => $cases
                        ->whereNotNull('approved_at')->whereNotNull('work_finished_at')
                        ->whereNotNull('verified_at')->whereNull('final_approved_at')))
                    ->orWhere(function (Builder $noRepair): void {
                        $this->whereNonRepairFinalReady($noRepair);
                        $noRepair->whereHas('maintenance', fn (Builder $cases) => $cases->whereNull('approved_at'));
                    });
            });
    }

    private function reporterAssignments(Ticket $ticket): Builder
    {
        return WorkOrderAssignment::query()->where('user_id', $ticket->reporter_id)
            ->where('is_active', true)->whereHas('jobTitle', fn (Builder $query) => $query->where('is_active', true))
            ->where(fn (Builder $query) => $query->whereNull('g001_m001_unit_id')
                ->when($ticket->g001_m001_unit_id, fn (Builder $scope) => $scope->orWhere('g001_m001_unit_id', $ticket->g001_m001_unit_id)))
            ->where(fn (Builder $query) => $query->whereNull('g002_m003_item_management_id')
                ->when($ticket->g002_m003_item_management_id, fn (Builder $scope) => $scope->orWhere('g002_m003_item_management_id', $ticket->g002_m003_item_management_id)));
    }

    private function currentlyEligible(WorkOrderApproval $approval, User $user, ?WorkOrderAuthoritySnapshot $authority = null): bool
    {
        if ($authority) {
            return $approval->resolver === 'reporter_supervisor'
                ? $authority->isReporterSupervisor($approval->ticket, $user)
                : ($approval->resolver === 'job_title' && $approval->job_title_id && $authority->hasTitle($approval->ticket, $user, (int) $approval->job_title_id));
        }
        if ($approval->resolver === 'reporter_supervisor') {
            return $this->reporterAssignments($approval->ticket)->where('supervisor_user_id', $user->id)->exists();
        }

        return $approval->resolver === 'job_title' && $approval->job_title_id
            && $this->hasActiveTitle($approval->ticket, $user, (int) $approval->job_title_id);
    }

    public function hasActiveTitle(Ticket $ticket, User $user, int $titleId, ?WorkOrderAuthoritySnapshot $authority = null): bool
    {
        if ($authority) {
            return $authority->hasTitle($ticket, $user, $titleId);
        }

        return $this->activeTitleAssignments($user)->where('work_order_job_title_id', $titleId)
            ->where(function ($query) use ($ticket): void {
                $query->whereNull('g001_m001_unit_id');
                if ($ticket->g001_m001_unit_id) {
                    $query->orWhere('g001_m001_unit_id', $ticket->g001_m001_unit_id);
                }
            })->where(function ($query) use ($ticket): void {
                $query->whereNull('g002_m003_item_management_id');
                if ($ticket->g002_m003_item_management_id) {
                    $query->orWhere('g002_m003_item_management_id', $ticket->g002_m003_item_management_id);
                }
            })->exists();
    }

    private function activeTitleAssignments(User $user): Builder
    {
        return WorkOrderAssignment::query()->where('user_id', $user->id)->where('is_active', true)
            ->whereHas('jobTitle', fn (Builder $query) => $query->where('is_active', true));
    }

    public function reassign(WorkOrderApproval $approval, User $admin, User $replacement, string $reason, ?string $expectedCandidates = null): void
    {
        if (! $admin->isAdmin() || ! $admin->is_enabled) {
            abort(403);
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'Alasan pengalihan minimal sepuluh karakter.']);
        }
        $expectedCandidates ??= $this->candidateFingerprint($approval);
        DB::transaction(function () use ($approval, $admin, $replacement, $reason, $expectedCandidates): void {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($approval->ticket_id);
            app(ModuleManager::class)->assertAdvanced($ticket);
            $locked = WorkOrderApproval::query()->lockForUpdate()->findOrFail($approval->id);
            $authority = WorkOrderAuthoritySnapshot::lock([$admin->id, $replacement->id, $ticket->reporter_id], [$locked->job_title_id]);
            $admin = $authority->user($admin->id);
            $replacement = $authority->user($replacement->id);
            abort_unless($admin->is_enabled && $admin->isAdmin(), 403);
            if (! hash_equals($expectedCandidates, $this->candidateFingerprint($locked))) {
                throw ValidationException::withMessages(['approval' => 'Kandidat sudah berubah. Muat ulang sebelum mengalihkan.']);
            }
            if ($locked->status !== 'pending' || $locked->superseded_at || ! $replacement->is_enabled
                || $replacement->id === $ticket->reporter_id) {
                throw ValidationException::withMessages(['approval' => 'Hanya approval tertunda dapat dialihkan kepada pegawai aktif selain pelapor.']);
            }
            $locked->setRelation('ticket', $ticket);
            if (($locked->checkpoint === 'start' && $ticket->status !== 'open')
                || ($locked->checkpoint === 'final' && $ticket->status !== 'resolved' && ! $this->nonRepairFinalReady($ticket))) {
                throw ValidationException::withMessages(['approval' => 'Status tiket tidak cocok untuk pengalihan persetujuan.']);
            }
            if ($locked->resolver === 'job_title' && ! $this->hasActiveTitle($ticket, $replacement, (int) $locked->job_title_id, $authority)) {
                throw ValidationException::withMessages(['approval' => 'Pengganti harus memegang jabatan aktif pada cakupan ini.']);
            }
            if ($locked->resolver === 'reporter_supervisor') {
                $locked->setRelation('ticket', $ticket);
                if (! $this->currentlyEligible($locked, $replacement, $authority)) {
                    throw ValidationException::withMessages(['approval' => 'Tetapkan pengganti sebagai atasan aktif pelapor terlebih dahulu.']);
                }
            }
            $old = json_encode($locked->candidate_user_ids);
            $locked->forceFill(['candidate_user_ids' => [(int) $replacement->id],
                'target_user_id' => $replacement->id])->save();
            $ticket->events()->create([
                'actor_id' => $admin->id, 'action' => 'work_order_approver_reassigned',
                'from_value' => $locked->step_key, 'to_value' => (string) $replacement->id,
                'notes' => $reason.'; kandidat lama: '.$old,
            ]);
        }, 3);
    }

    public function candidateFingerprint(WorkOrderApproval $approval): string
    {
        $ids = array_map('intval', $approval->candidate_user_ids ?? []);
        sort($ids);

        return hash('sha256', json_encode($ids));
    }

    /** Optional stages are defined by the immutable workflow version attached to this ticket. */
    public function requiresInitialAssessment(Ticket $ticket): bool
    {
        return $ticket->usesAdvancedWorkflow() && (bool) $this->ticketWorkflow($ticket)?->require_initial_assessment;
    }

    public function initialAssessmentReady(Ticket $ticket): bool
    {
        return ! $this->requiresInitialAssessment($ticket)
            || ($ticket->workOrderIntake()->exists() && $ticket->workOrderAssessments()->exists());
    }

    public function initialPlanReady(Ticket $ticket): bool
    {
        return $this->initialAssessmentReady($ticket)
            && (! $this->requiresInitialAssessment($ticket) || $ticket->handlingPlan()->exists());
    }

    public function checkpointReady(Ticket $ticket, string $checkpoint): bool
    {
        if ($checkpoint === 'start' && (! $this->initialPlanReady($ticket) || ! $this->procurementStartReady($ticket))) {
            return false;
        }

        return ! $ticket->workOrderApprovals()->where('checkpoint', $checkpoint)
            ->whereIn('status', ['pending', 'rejected'])->exists();
    }

    private function procurementStartReady(Ticket $ticket, bool $lock = false): bool
    {
        if ($ticket->procurement_workflow_id === null) {
            return true;
        }

        $titles = $this->procurementStartTitles($ticket);
        $steps = $ticket->workOrderApprovals()->where('checkpoint', 'start')->where('resolver', 'job_title')
            ->where('work_order_workflow_id', $ticket->procurement_workflow_id)
            ->whereIn('job_title_id', $titles)->orderBy('sequence')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get();

        return $titles !== [] && $steps->pluck('job_title_id')->map(fn ($id) => (int) $id)->all() === $titles
            && ! $steps->contains(fn (WorkOrderApproval $step): bool => $step->status !== 'approved' || ! $step->decided_by)
            && $steps[0]->decided_by !== $steps[1]->decided_by;
    }

    public function configuredDispositionAuthority(Ticket $ticket): bool
    {
        return (bool) $this->ticketWorkflow($ticket)?->assign_job_title_id;
    }

    private function ticketWorkflow(Ticket $ticket): ?WorkOrderWorkflow
    {
        return $ticket->workOrderApprovals()->with('workflow')->orderBy('sequence')->first()?->workflow;
    }

    public function canPerform(
        Ticket $ticket, User $user, string $action, ?WorkOrderAuthoritySnapshot $authority = null, bool $requireConfigured = false,
    ): bool
    {
        $user = $authority ? $authority->user($user->id) : User::query()->findOrFail($user->id);
        if (! $user->is_enabled || (int) $user->id === (int) $ticket->reporter_id
            || ($action === 'close' && (int) $user->id === (int) $ticket->assigned_to)) {
            return false;
        }
        if (! app(TicketVisibility::class)->hasHandlingScope($user, $ticket)) {
            return false;
        }
        $workflow = $this->ticketWorkflow($ticket);
        $titleId = $action === 'assign' ? $workflow?->assign_job_title_id : $workflow?->close_job_title_id;
        if (! $titleId) {
            return ! $requireConfigured && ($ticket->handling_scoped || $user->isFacility());
        }

        return $user->is_enabled && $user->id !== $ticket->reporter_id
            && $this->hasActiveTitle($ticket, $user, (int) $titleId, $authority);
    }

    public function canDispatchAcrossUnits(Ticket $ticket, User $technician): bool
    {
        if (! $technician->is_enabled || $technician->id === $ticket->reporter_id
            || $ticket->g002_m003_item_management_id || $ticket->assets()->exists()) {
            return false;
        }
        // Authority comes from the ticket's immutable version, never the latest configuration.
        $workflow = $ticket->workOrderApprovals()->with('workflow')->first()?->workflow;

        return $workflow?->dispatch_job_title_id
            && $this->hasActiveTitle($ticket, $technician, (int) $workflow->dispatch_job_title_id);
    }
}
