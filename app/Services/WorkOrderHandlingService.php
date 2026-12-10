<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkOrderHandlingPlan;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A handling decision is not a technician's completion report.
 * No-repair decisions use separate acknowledgement and final authorization;
 * they never fabricate work_finished_at, verified_at or material usage.
 */
final class WorkOrderHandlingService
{
    public const NON_REPAIR = ['replace', 'not_repairable'];

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['handling' => $message]);
    }

    private function authorizeManager(Ticket $ticket, User $actor, string $action = 'assign'): void
    {
        if (! app(WorkOrderWorkflowService::class)->canPerform($ticket, $actor, $action)) {
            $this->reject('Anda tidak berwenang mengambil keputusan penanganan tiket ini.');
        }
    }

    private function audit(Ticket $ticket, User $actor, string $event, ?string $from, ?string $to, ?string $notes): void
    {
        $ticket->events()->create([
            'actor_id' => $actor->id, 'action' => $event,
            'from_value' => $from, 'to_value' => $to, 'notes' => $notes,
        ]);
    }

    public function recordPlan(
        Ticket $ticket, User $actor, string $decision, ?string $mode, ?string $vendorName,
        ?string $vendorScope, string $reason, ?int $expectedVersion = null,
    ): WorkOrderHandlingPlan {
        $values = $this->planValues($decision, $mode, $vendorName, $vendorScope, $reason);

        return DB::transaction(function () use ($ticket, $actor, $decision, $values, $expectedVersion): WorkOrderHandlingPlan {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertAdvanced($locked);
            $steps = $locked->workOrderApprovals()->lockForUpdate()->get();
            $locked->setRelation('maintenance', $locked->maintenance()->lockForUpdate()->first());
            $plan = $locked->handlingPlan()->lockForUpdate()->first();
            $locked->setRelation('handlingPlan', $plan);
            $authority = WorkOrderAuthoritySnapshot::lock([$actor->id]);
            $actor = $authority->user($actor->id);
            $revised = $this->hasDispositionRevision($locked, lock: true);

            if (! $this->mayRecordPlan($locked, $actor, $steps, $revised, $authority)) {
                $this->reject('Rencana terkunci atau Anda tidak berwenang mengubahnya.');
            }
            $version = $plan?->version ?? 0;
            if (($expectedVersion !== null || $revised) && $expectedVersion !== $version) {
                $this->reject('Rencana telah berubah. Muat ulang keputusan penanganan.');
            }
            if ($revised) {
                if ($decision === 'defer') {
                    $this->reject('Pilih tindak lanjut untuk rencana yang ditunda.');
                }
                // The deferred revision is already archived. Its pending approval IDs
                // cannot be used for the decision that resumes the work order.
                app(WorkOrderWorkflowService::class)->renewApprovals($locked, $steps);
            }
            $from = $plan?->decision;
            $plan ??= new WorkOrderHandlingPlan(['ticket_id' => $locked->id]);
            $plan->forceFill($values + [
                'version' => $version + 1, 'recorded_by' => $actor->id, 'recorded_at' => now(),
            ])->save();
            app(WorkOrderBacklogService::class)->reconcileAfterChange($locked, $actor, 'Versi keputusan penanganan berubah.');
            $this->audit($locked, $actor, 'work_order_handling_decided', $from, $decision,
                $values['reason'].'; pelaksana: '.($values['execution_mode'] ?? 'tidak ada'));

            return $plan;
        }, 3);
    }

    public function canRecordPlan(Ticket $ticket, User $actor): bool
    {
        if (! app(ModuleManager::class)->enabled('work_orders') || ! $ticket->usesAdvancedWorkflow()) {
            return false;
        }

        return $this->mayRecordPlan($ticket, $actor, $ticket->workOrderApprovals()->get(), $this->hasDispositionRevision($ticket));
    }

    private function hasDispositionRevision(Ticket $ticket, bool $lock = false): bool
    {
        return $ticket->workOrderRevisions()->where('target', 'plan')
            ->when($lock, fn ($query) => $query->lockForUpdate())->first(['id']) !== null;
    }

    private function mayRecordPlan(
        Ticket $ticket, User $actor, Collection $steps, bool $revised, ?WorkOrderAuthoritySnapshot $authority = null,
    ): bool
    {
        if (! app(ModuleManager::class)->enabled('work_orders') || ! $ticket->usesAdvancedWorkflow()
            || ! app(WorkOrderWorkflowService::class)->initialAssessmentReady($ticket)
            || $ticket->status !== 'open' || ! $ticket->maintenance || $ticket->maintenance->approved_at
            || $ticket->handlingPlan?->acknowledged_at
            || $steps->where('checkpoint', 'start')->contains('status', 'approved')) {
            return false;
        }
        if ($revised && ($ticket->handlingPlan?->decision !== 'defer'
            || ! app(TicketVisibility::class)->canView($actor, $ticket)
            || $steps->contains(fn ($step): bool => $step->status !== 'pending'))) {
            return false;
        }

        return app(WorkOrderWorkflowService::class)->canPerform($ticket, $actor, 'assign', $authority, requireConfigured: $revised);
    }

    public function planValues(
        string $decision, ?string $mode, ?string $vendorName, ?string $vendorScope, string $reason,
    ): array {
        $reason = trim($reason);
        $vendorName = trim((string) $vendorName);
        $vendorScope = trim((string) $vendorScope);
        if (! in_array($decision, ['repair', 'replace', 'not_repairable', 'defer'], true)
            || mb_strlen($reason) < 10 || mb_strlen($reason) > 2000) {
            $this->reject('Keputusan dan alasan minimal sepuluh karakter wajib diisi.');
        }
        if ($decision === 'repair' && ! in_array($mode, ['internal', 'external', 'hybrid'], true)) {
            $this->reject('Pilih pelaksanaan oleh tim internal, vendor, atau gabungan.');
        }
        if ($decision === 'repair' && in_array($mode, ['external', 'hybrid'], true)
            && (mb_strlen($vendorName) < 2 || mb_strlen($vendorName) > 200
                || mb_strlen($vendorScope) < 10 || mb_strlen($vendorScope) > 5000)) {
            $this->reject('Nama vendor dan lingkup servis yang jelas wajib diisi.');
        }

        return [
            'decision' => $decision,
            'execution_mode' => $decision === 'repair' ? $mode : null,
            'vendor_name' => $decision === 'repair' && $mode !== 'internal' ? $vendorName : null,
            'vendor_scope' => $decision === 'repair' && $mode !== 'internal' ? $vendorScope : null,
            'reason' => $reason,
        ];
    }

    public function acknowledgeNoRepair(Ticket $ticket, User $reporter, ?int $expectedVersion = null): void
    {
        DB::transaction(function () use ($ticket, $reporter, $expectedVersion): void {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertAdvanced($locked);
            $reporter = User::query()->lockForUpdate()->findOrFail($reporter->id);
            $plan = WorkOrderHandlingPlan::query()->whereKey($locked->id)->lockForUpdate()->first();
            if (! $reporter->is_enabled || $locked->status !== 'open'
                || (int) $locked->reporter_id !== (int) $reporter->id
                || ! $plan || ! in_array($plan->decision, self::NON_REPAIR, true)
                || $plan->acknowledged_at) {
                $this->reject('Konfirmasi hanya untuk pelapor tiket yang diputuskan tidak diperbaiki.');
            }
            if (($expectedVersion !== null && $expectedVersion !== $plan->version)
                || ($expectedVersion === null && $this->hasDispositionRevision($locked, lock: true))) {
                $this->reject('Keputusan penanganan telah berubah. Baca versi terbaru sebelum mengonfirmasi.');
            }
            app(WorkOrderBacklogService::class)->assertPlanReady($locked);
            $plan->forceFill(['acknowledged_by' => $reporter->id, 'acknowledged_at' => now()])->save();
            $this->audit($locked, $reporter, 'work_order_no_repair_acknowledged', (string) $plan->version, $plan->decision,
                'Pelapor mengetahui keputusan; bukan verifikasi pekerjaan selesai.');
        }, 3);
    }

    public function closeNoRepair(Ticket $ticket, User $manager, string $notes): void
    {
        if (mb_strlen(trim($notes)) < 10 || mb_strlen($notes) > 2000) {
            $this->reject('Alasan penutupan administratif minimal sepuluh karakter.');
        }
        DB::transaction(function () use ($ticket, $manager, $notes): void {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertAdvanced($locked);
            $this->authorizeManager($locked, $manager, 'close');
            $plan = WorkOrderHandlingPlan::query()->whereKey($locked->id)->lockForUpdate()->first();
            if ($locked->status !== 'open' || $locked->assigned_to || ! $locked->maintenance
                || $locked->maintenance->approved_at || ! $plan
                || ! in_array($plan->decision, self::NON_REPAIR, true) || ! $plan->acknowledged_at) {
                $this->reject('Penutupan tanpa perbaikan harus disetujui pelapor dan belum menjadi pekerjaan teknisi.');
            }
            $workflow = app(WorkOrderWorkflowService::class);
            $workflow->assertReady($locked, 'start');
            $workflow->assertReady($locked, 'final');
            app(WorkOrderBacklogService::class)->assertPlanReady($locked);
            app(WorkOrderCashService::class)->assertTicketSettled($locked);
            $locked->maintenance->forceFill([
                'outcome' => 'unrepairable',
                'closure_notes' => trim($notes),
                'final_approved_by' => $manager->id,
                'final_approved_at' => now(),
            ])->save();
            $locked->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
            // An attached asset stays held: no safety clearance was performed.
            $this->audit($locked, $manager, 'work_order_closed_without_repair',
                'open', 'closed', $plan->decision.'; '.trim($notes));
        }, 3);
    }

    public function dispatchVendor(Ticket $ticket, User $actor, string $reference): void
    {
        if (mb_strlen(trim($reference)) < 5 || mb_strlen($reference) > 200) {
            $this->reject('Nomor referensi servis minimal lima karakter.');
        }
        DB::transaction(function () use ($ticket, $actor, $reference): void {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertAdvanced($locked);
            $this->authorizeManager($locked, $actor);
            $plan = WorkOrderHandlingPlan::query()->whereKey($locked->id)->lockForUpdate()->first();
            if (! $plan || $plan->decision !== 'repair'
                || ! in_array($plan->execution_mode, ['external', 'hybrid'], true)
                || ! $locked->maintenance?->approved_at
                || ! in_array($locked->status, ['triaged', 'in_progress', 'waiting_parts'], true)
                || $plan->vendor_dispatched_at) {
                $this->reject('Penyerahan pekerjaan ke vendor tidak sesuai rencana atau tahap saat ini.');
            }
            $plan->forceFill([
                'vendor_reference' => trim($reference),
                'vendor_dispatched_at' => now(), 'vendor_dispatched_by' => $actor->id,
            ])->save();
            $this->audit($locked, $actor, 'work_order_vendor_dispatched', null, trim($reference), $plan->vendor_name);
        }, 3);
    }

    public function vendorResult(Ticket $ticket, User $actor, string $result, string $evidence): void
    {
        if (mb_strlen(trim($result)) < 10 || mb_strlen($result) > 5000
            || mb_strlen(trim($evidence)) < 5 || mb_strlen($evidence) > 2000) {
            $this->reject('Hasil servis dan referensi bukti wajib terisi dengan jelas.');
        }
        DB::transaction(function () use ($ticket, $actor, $result, $evidence): void {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertAdvanced($locked);
            $this->authorizeManager($locked, $actor);
            $plan = WorkOrderHandlingPlan::query()->whereKey($locked->id)->lockForUpdate()->first();
            if (! $plan?->vendor_dispatched_at
                || ! in_array($locked->status, ['triaged', 'in_progress', 'waiting_parts'], true)
                || ($plan->vendor_completed_at && $plan->vendor_accepted)) {
                $this->reject('Belum ada servis yang dapat dicatat atau servis telah diterima.');
            }
            $plan->forceFill([
                'vendor_result' => trim($result), 'vendor_evidence' => trim($evidence),
                'vendor_completed_at' => now(), 'vendor_completed_by' => $actor->id,
                'vendor_accepted' => null, 'vendor_inspection_notes' => null,
                'vendor_inspected_at' => null, 'vendor_inspected_by' => null,
            ])->save();
            $this->audit($locked, $actor, 'work_order_vendor_result_submitted',
                $plan->vendor_reference, 'needs_inspection', trim($result));
        }, 3);
    }

    public function inspectVendor(Ticket $ticket, User $actor, bool $accepted, string $notes): void
    {
        if (mb_strlen(trim($notes)) < 10 || mb_strlen($notes) > 2000) {
            $this->reject('Catatan pemeriksaan servis minimal sepuluh karakter.');
        }
        DB::transaction(function () use ($ticket, $actor, $accepted, $notes): void {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertAdvanced($locked);
            $this->authorizeManager($locked, $actor);
            $plan = WorkOrderHandlingPlan::query()->whereKey($locked->id)->lockForUpdate()->first();
            if (! $plan?->vendor_completed_at || $plan->vendor_inspected_at
                || $plan->vendor_completed_by === $actor->id
                || ! in_array($locked->status, ['triaged', 'in_progress', 'waiting_parts'], true)) {
                $this->reject('Pemeriksaan harus oleh petugas berbeda setelah hasil servis diserahkan.');
            }
            $plan->forceFill([
                'vendor_accepted' => $accepted, 'vendor_inspection_notes' => trim($notes),
                'vendor_inspected_by' => $actor->id, 'vendor_inspected_at' => now(),
            ])->save();
            $this->audit($locked, $actor, 'work_order_vendor_inspected',
                'needs_inspection', $accepted ? 'accepted' : 'rejected', trim($notes));
        }, 3);
    }

    public function assertReadyForCompletion(Ticket $ticket): void
    {
        $plan = $ticket->handlingPlan;
        if ($plan && $plan->decision !== 'repair') {
            $this->reject('Keputusan penanganan bukan perbaikan. Gunakan alur tindak lanjut administratif.');
        }
        if ($plan && in_array($plan->execution_mode, ['external', 'hybrid'], true)
            && (! $plan->vendor_dispatched_at || ! $plan->vendor_inspected_at || ! $plan->vendor_accepted)) {
            $this->reject('Hasil pekerjaan vendor belum diserahkan dan lolos pemeriksaan.');
        }
    }
}
