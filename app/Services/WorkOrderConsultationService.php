<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkOrderConsultation;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class WorkOrderConsultationService
{
    public function canManage(Ticket $ticket, User $actor, ?WorkOrderAuthoritySnapshot $authority = null): bool
    {
        return app(ModuleManager::class)->enabled('work_orders') && $ticket->usesAdvancedWorkflow()
            && $ticket->workOrderIntake?->received_by === $actor->id
            && app(WorkOrderWorkflowService::class)->canPerform($ticket, $actor, 'assign', $authority, requireConfigured: true)
            && app(TicketVisibility::class)->canView($actor, $ticket);
    }

    public function canRequest(Ticket $ticket, User $actor): bool
    {
        return $ticket->status === 'open' && $ticket->g001_m001_unit_id && $ticket->g002_m003_item_management_id
            && $this->canManage($ticket, $actor);
    }

    public function eligibleParticipants(Ticket $ticket, User $actor): Builder
    {
        $query = User::query();
        if (! $this->canRequest($ticket, $actor)) {
            return $query->whereRaw('1=0');
        }

        return $query->where('is_enabled', true)->where('g001_m001_unit_id', $ticket->g001_m001_unit_id)
            ->whereKeyNot([$actor->id, $ticket->reporter_id])
            ->whereHas('itemManagements', fn (Builder $groups) => $groups->whereKey($ticket->g002_m003_item_management_id));
    }

    public function inbox(?User $user): Builder
    {
        $query = WorkOrderConsultation::query();
        if (! $user || ! app(ModuleManager::class)->enabled('work_orders')) {
            return $query->whereRaw('1=0');
        }

        return $query->where('participant_id', $user->id)
            ->whereHas('participant', fn (Builder $participants) => $participants->where('is_enabled', true)
                ->whereColumn('users.g001_m001_unit_id', 'work_order_consultations.unit_id')
                ->whereHas('itemManagements', fn (Builder $groups) => $groups
                    ->whereColumn('g002_m003_item_management.id', 'work_order_consultations.management_id')))
            ->whereHas('ticket', fn (Builder $tickets) => $tickets
                ->whereColumn('tickets.g001_m001_unit_id', 'work_order_consultations.unit_id')
                ->whereColumn('tickets.g002_m003_item_management_id', 'work_order_consultations.management_id'));
    }

    public function request(Ticket $ticket, User $actor, int $participantId, string $question, string $dueAt): void
    {
        $data = Validator::make(['question' => trim($question), 'due_at' => $dueAt], [
            'question' => 'required|string|min:10|max:2000',
            'due_at' => 'required|date_format:Y-m-d H:i:s|after:now',
        ])->validate();

        DB::transaction(function () use ($ticket, $actor, $participantId, $data): void {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertAdvanced($locked);
            $authority = WorkOrderAuthoritySnapshot::lock([$actor->id, $participantId]);
            $actor = $authority->user($actor->id);
            if ($locked->status !== 'open' || ! $this->canManage($locked, $actor, $authority)
                || $participantId === $actor->id || $participantId === (int) $locked->reporter_id) {
                $this->reject('Anda tidak berwenang meminta pendapat untuk laporan ini.');
            }
            $participant = User::query()->lockForUpdate()->find($participantId);
            if (! $participant || ! $this->inScope($locked, $participant)) {
                $this->reject('Peserta harus aktif dan mengelola aset dalam unit yang sama.');
            }
            if ($locked->workOrderConsultations()->where('participant_id', $participantId)->where('status', 'pending')
                ->lockForUpdate()->first(['id'])) {
                $this->reject('Peserta masih memiliki permintaan yang menunggu jawaban.');
            }
            $consultation = $locked->workOrderConsultations()->create($data + [
                'unit_id' => $locked->g001_m001_unit_id, 'management_id' => $locked->g002_m003_item_management_id,
                'requested_by' => $actor->id, 'participant_id' => $participantId,
            ]);
            $this->audit($locked, $actor, $consultation, 'work_order_consultation_requested');
            $this->notify($participantId, 'Permintaan pendapat teknis baru', 'Buka Pendapat Teknis untuk membaca pertanyaan dan tenggat.');
        }, 3);
    }

    public function respond(WorkOrderConsultation $consultation, User $actor, string $answer, ?string $evidence): void
    {
        $data = Validator::make(['answer' => trim($answer), 'evidence_reference' => trim((string) $evidence) ?: null], [
            'answer' => 'required|string|min:10|max:5000',
            'evidence_reference' => 'nullable|string|max:2000',
        ])->validate();

        DB::transaction(function () use ($consultation, $actor, $data): void {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($consultation->ticket_id);
            app(ModuleManager::class)->assertAdvanced($ticket);
            $locked = $ticket->workOrderConsultations()->lockForUpdate()->findOrFail($consultation->id);
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            if ($locked->participant_id !== $actor->id || $locked->status !== 'pending' || $ticket->status !== 'open'
                || (int) $ticket->g001_m001_unit_id !== $locked->unit_id
                || (int) $ticket->g002_m003_item_management_id !== $locked->management_id
                || ! $this->inScope($ticket, $actor)) {
                $this->reject('Permintaan telah berubah atau Anda tidak berwenang menjawabnya.');
            }
            $locked->forceFill($data + ['status' => 'responded', 'responded_at' => now()])->save();
            $this->audit($ticket, $actor, $locked, 'work_order_consultation_responded');
            $this->notify($locked->requested_by, 'Pendapat teknis sudah dijawab', 'Buka laporan untuk meninjau jawabannya.');
        }, 3);
    }

    public function withdraw(Ticket $ticket, User $actor, int $consultationId, string $reason): void
    {
        $reason = trim($reason);
        Validator::make(['reason' => $reason], ['reason' => 'required|string|min:10|max:2000'])->validate();

        DB::transaction(function () use ($ticket, $actor, $consultationId, $reason): void {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            app(ModuleManager::class)->assertAdvanced($locked);
            $authority = WorkOrderAuthoritySnapshot::lock([$actor->id]);
            $actor = $authority->user($actor->id);
            $consultation = $locked->workOrderConsultations()->where('status', 'pending')->lockForUpdate()->find($consultationId);
            if (! $consultation || ! $this->canManage($locked, $actor, $authority)) {
                $this->reject('Permintaan telah berubah atau Anda tidak berwenang menariknya.');
            }
            $consultation->forceFill([
                'status' => 'withdrawn', 'withdrawn_by' => $actor->id, 'withdrawal_reason' => $reason, 'withdrawn_at' => now(),
            ])->save();
            $this->audit($locked, $actor, $consultation, 'work_order_consultation_withdrawn');
            $this->notify($consultation->participant_id, 'Permintaan pendapat teknis ditarik', 'Buka Pendapat Teknis untuk melihat status terbaru.');
        }, 3);
    }

    private function inScope(Ticket $ticket, User $participant): bool
    {
        return $participant->is_enabled && $ticket->g001_m001_unit_id && $ticket->g002_m003_item_management_id
            && (int) $participant->g001_m001_unit_id === (int) $ticket->g001_m001_unit_id
            && DB::table('g002_m003_item_management_user')->where('user_id', $participant->id)
                ->where('g002_m003_item_management_id', $ticket->g002_m003_item_management_id)->lockForUpdate()->first() !== null;
    }

    private function audit(Ticket $ticket, User $actor, WorkOrderConsultation $consultation, string $action): void
    {
        $ticket->events()->create([
            'actor_id' => $actor->id, 'action' => $action,
            'from_value' => (string) $consultation->id, 'to_value' => $consultation->status,
        ]);
    }

    private function notify(int $recipientId, string $title, string $body): void
    {
        DB::afterCommit(function () use ($recipientId, $title, $body): void {
            $recipient = User::query()->where('is_enabled', true)->find($recipientId);
            if ($recipient) {
                Notification::make()->title($title)->body($body)->sendToDatabase($recipient);
            }
        });
    }

    private function reject(string $text): never
    {
        throw ValidationException::withMessages(['consultation' => $text]);
    }
}
