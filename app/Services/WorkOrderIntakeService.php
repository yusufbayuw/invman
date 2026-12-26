<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class WorkOrderIntakeService
{
    public const PRIORITIES = ['low' => 'Rendah', 'normal' => 'Normal', 'high' => 'Tinggi', 'critical' => 'Kritis'];

    private function canHandle(Ticket $ticket, User $actor, ?WorkOrderAuthoritySnapshot $authority): bool
    {
        return app(ModuleManager::class)->enabled('work_orders')
            && $ticket->usesAdvancedWorkflow()
            && $ticket->status === 'open' && $ticket->assigned_to === null
            && $ticket->maintenance !== null && ! $ticket->maintenance->approved_at
            && ! $ticket->workOrderApprovals->where('checkpoint', 'start')->contains('status', 'approved')
            && app(WorkOrderWorkflowService::class)->canPerform($ticket, $actor, 'assign', $authority, requireConfigured: true)
            && app(TicketVisibility::class)->canView($actor, $ticket);
    }

    public function canReceive(Ticket $ticket, User $actor, ?WorkOrderAuthoritySnapshot $authority = null): bool
    {
        return ! $ticket->workOrderIntake && $this->canHandle($ticket, $actor, $authority);
    }

    public function canAssess(Ticket $ticket, User $actor, ?WorkOrderAuthoritySnapshot $authority = null): bool
    {
        $receiverId = $ticket->workOrderIntake?->received_by;
        if (! $receiverId || ! $this->canHandle($ticket, $actor, $authority)) {
            return false;
        }
        if ((int) $receiverId === (int) $actor->id) {
            return true;
        }
        // A mandatory stage must not be orphaned when its original receiver
        // loses authority. Keep the immutable receipt and record the actual assessor.
        if (! app(WorkOrderWorkflowService::class)->requiresInitialAssessment($ticket)) {
            return false;
        }

        $receiver = $authority ? $authority->user($receiverId) : User::query()->findOrFail($receiverId);

        return ! $this->canHandle($ticket, $receiver, $authority);

    }

    public function receive(Ticket $ticket, User $actor): void
    {
        DB::transaction(function () use ($ticket, $actor): void {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertAdvanced($locked);
            $this->lockIntakeContext($locked);
            $authority = WorkOrderAuthoritySnapshot::lock([$actor->id]);
            $actor = $authority->user($actor->id);
            if (! $this->canReceive($locked, $actor, $authority)) {
                throw ValidationException::withMessages(['intake' => 'Laporan sudah diterima atau Anda tidak berwenang menerima laporan ini.']);
            }

            $now = now();
            $locked->workOrderIntake()->create(['received_by' => $actor->id, 'received_at' => $now]);
            $case = $locked->maintenance;
            if ($case->responded_at === null) {
                $case->forceFill(['responded_at' => $now])->save();
            }
            $locked->events()->create([
                'actor_id' => $actor->id, 'action' => 'work_order_intake_received',
            ]);
        }, 3);
    }

    public function assess(Ticket $ticket, User $actor, int $expectedVersion, array $data): void
    {
        $data = array_map(fn ($value) => is_string($value) ? trim($value) : $value, $data);
        $values = Validator::make($data, [
            'priority' => 'required|in:'.implode(',', array_keys(self::PRIORITIES)),
            'diagnosis' => 'required|string|min:10|max:10000',
            'observations' => 'nullable|string|max:10000',
            'estimated_work' => 'nullable|string|max:2000',
            'estimated_cost' => ['nullable', 'regex:/^(0|[1-9][0-9]{0,11})$/D'],
        ])->validate();

        DB::transaction(function () use ($ticket, $actor, $expectedVersion, $values): void {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertAdvanced($locked);
            $this->lockIntakeContext($locked);
            $authority = WorkOrderAuthoritySnapshot::lock([$actor->id, $locked->workOrderIntake?->received_by]);
            $actor = $authority->user($actor->id);
            if (! $this->canAssess($locked, $actor, $authority)) {
                throw ValidationException::withMessages(['assessment' => 'Penilaian hanya dapat dicatat oleh penerima laporan atau pengganti yang masih berwenang.']);
            }
            $latest = $locked->workOrderAssessments()->orderByDesc('version')->lockForUpdate()->first();
            if (($latest?->version ?? 0) !== $expectedVersion) {
                throw ValidationException::withMessages(['assessment' => 'Penilaian sudah berubah. Muat ulang sebelum menyimpan.']);
            }
            $next = $expectedVersion + 1;
            $locked->workOrderAssessments()->create($values + [
                'version' => $next, 'recorded_by' => $actor->id, 'recorded_at' => now(),
            ]);
            $locked->events()->create([
                'actor_id' => $actor->id, 'action' => 'work_order_assessment_recorded',
                'from_value' => $latest ? (string) $latest->version : null, 'to_value' => (string) $next,
                'notes' => $locked->workOrderIntake->received_by !== $actor->id ? 'Penilaian oleh pengganti berwenang; penerima awal tidak lagi berwenang.' : null,
            ]);
        }, 3);
    }

    private function lockIntakeContext(Ticket $ticket): void
    {
        $ticket->setRelation('workOrderApprovals', $ticket->workOrderApprovals()->lockForUpdate()->get());
        $ticket->setRelation('maintenance', $ticket->maintenance()->lockForUpdate()->first());
        $ticket->setRelation('workOrderIntake', $ticket->workOrderIntake()->lockForUpdate()->first());
    }
}
