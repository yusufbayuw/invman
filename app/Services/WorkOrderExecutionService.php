<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketMaintenanceCase;
use App\Models\TicketTeamMember;
use App\Models\User;
use App\Models\WorkOrderExecutionDecision;
use App\Models\WorkOrderExecutionProgress;
use App\Models\WorkOrderExecutionResult;
use App\Models\WorkOrderMaterialDisposition;
use App\Models\WorkOrderMaterialLine;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * V4 execution is an opt-in snapshot of the published procurement profile.
 * Ticket lock serializes progress, material reconciliation, result versions and
 * every QC/awareness decision, including legacy workflow rework and closure.
 */
final class WorkOrderExecutionService
{
    public const STAGES = [
        'staff' => 'QC Staf Fasilitas',
        'reporter' => 'Verifikasi Pelapor',
        'supervisor' => 'Diketahui Supervisor',
        'manager' => 'Diketahui Manajer',
    ];

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['execution' => $message]);
    }

    private function notes(string $value, int $max = 2000): string
    {
        $value = trim($value);
        if (mb_strlen($value) < 5 || mb_strlen($value) > $max) {
            $this->reject('Catatan wajib berisi 5 sampai '.$max.' karakter.');
        }

        return $value;
    }

    private function milli(mixed $value, bool $allowZero = false): int
    {
        if ((! is_string($value) && ! is_int($value) && ! is_float($value))
            || ! preg_match('/^(0|[1-9][0-9]{0,5})(\.[0-9]{1,3})?$/D', (string) $value)) {
            $this->reject('Jumlah material maksimal tiga desimal dan 999.999.');
        }
        $milli = (int) round((float) $value * 1000);
        if ($milli < 0 || (! $allowZero && $milli === 0)) {
            $this->reject('Jumlah material harus positif.');
        }

        return $milli;
    }

    private function decimal(int $value): string
    {
        return number_format($value / 1000, 3, '.', '');
    }

    private function audit(Ticket $ticket, User $actor, string $event, string $note): void
    {
        $ticket->events()->create(['actor_id' => $actor->id, 'action' => $event, 'notes' => $note]);
    }

    private function locked(Ticket $ticket): Ticket
    {
        $record = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
        app(ModuleManager::class)->assertTicketEnabled($record);
        if (! $record->usesAdvancedWorkflow() || ! $record->executionQcEnabled() || ! $record->procurementTitles()) {
            $this->reject('Tiket tidak memakai profil pelaksanaan dan QC V4 yang valid.');
        }
        $record->setRelation('maintenance', $record->maintenance()->lockForUpdate()->first());

        return $record;
    }

    private function latest(Ticket $ticket, bool $lock = false): ?WorkOrderExecutionResult
    {
        return $ticket->executionResults()->orderByDesc('version')->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    public function version(Ticket $ticket): int
    {
        return $this->latest($ticket)?->version ?? 0;
    }

    public function mayWork(Ticket $ticket, ?User $actor, ?WorkOrderAuthoritySnapshot $authority = null): bool
    {
        return $actor && $actor->is_enabled && $ticket->executionQcEnabled()
            && $ticket->procurementTitles() && app(ModuleManager::class)->ticketEnabled($ticket)
            && $ticket->maintenance?->accepted_at
            && in_array($ticket->status, ['in_progress', 'waiting_parts'], true)
            && (! $ticket->handlingPlan || $ticket->handlingPlan->decision === 'repair')
            && (int) $ticket->assigned_to === (int) $actor->id
            && (int) $ticket->reporter_id !== (int) $actor->id
            && TicketTeamMember::qualifiesFor($ticket, $actor, $authority);
    }

    private function hasTitle(Ticket $ticket, User $actor, string $stage, ?WorkOrderAuthoritySnapshot $authority = null): bool
    {
        $title = $ticket->procurementTitles()[$stage] ?? null;

        return $title && $actor->is_enabled
            && ($stage !== 'staff' || app(TicketVisibility::class)->hasHandlingScope($actor, $ticket))
            && ($authority ? $authority->hasTitle($ticket, $actor, $title)
                : app(WorkOrderWorkflowService::class)->hasActiveTitle($ticket, $actor, $title));
    }

    public function mayReconcile(Ticket $ticket, ?User $actor, ?WorkOrderAuthoritySnapshot $authority = null): bool
    {
        return $actor && $ticket->executionQcEnabled() && app(ModuleManager::class)->ticketEnabled($ticket)
            && $ticket->maintenance?->accepted_at && in_array($ticket->status, ['in_progress', 'waiting_parts'], true)
            && (int) $ticket->assigned_to !== (int) $actor->id
            && (int) $ticket->reporter_id !== (int) $actor->id
            && $this->hasTitle($ticket, $actor, 'staff', $authority)
            && app(TicketVisibility::class)->canView($actor, $ticket);
    }

    public function progress(Ticket $ticket, User $actor, int $expectedVersion, mixed $percent, string $notes, string $key): void
    {
        $notes = $this->notes($notes);
        if ((! is_int($percent) && ! is_string($percent)) || ! preg_match('/^(0|[1-9][0-9]?)$/D', (string) $percent)
            || ! Str::isUuid($key)) {
            $this->reject('Progres harus berupa angka bulat 0–99; gunakan hasil pekerjaan untuk penyelesaian.');
        }
        $percent = (int) $percent;
        DB::transaction(function () use ($ticket, $actor, $expectedVersion, $percent, $notes, $key): void {
            $locked = $this->locked($ticket);
            $authority = WorkOrderAuthoritySnapshot::lock([$actor->id]);
            $actor = $authority->user($actor->id);
            $version = $this->latest($locked, true)?->version ?? 0;
            if (! $this->mayWork($locked, $actor, $authority) || $version !== $expectedVersion) {
                $this->reject('Versi pekerjaan berubah atau Anda bukan PIC aktif.');
            }
            if ($locked->executionProgress()->where('submission_key', strtolower($key))->lockForUpdate()->first()) {
                $this->reject('Progres ini sudah tercatat.');
            }
            $previous = $locked->executionProgress()->where('attempt', $version + 1)->orderByDesc('id')->lockForUpdate()->first();
            if ($previous && $percent < $previous->percent) {
                $this->reject('Progres tidak boleh turun dalam satu siklus pengerjaan; revisi hasil memulai siklus baru.');
            }
            $entry = new WorkOrderExecutionProgress;
            $entry->forceFill(['ticket_id' => $locked->id, 'attempt' => $version + 1, 'percent' => $percent,
                'notes' => $notes, 'actor_id' => $actor->id, 'recorded_at' => now(), 'submission_key' => strtolower($key)])->save();
            $this->audit($locked, $actor, 'work_order_execution_progress', 'Siklus '.($version + 1).' · '.$percent.'%');
        }, 3);
    }

    private function materialTotals(WorkOrderMaterialLine $line, bool $lock = false): array
    {
        $used = $returned = $pending = 0;
        $rows = $line->dispositions()->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        foreach ($rows as $row) {
            $qty = $this->milli($row->quantity);
            if ($row->kind === 'use' && $row->status === 'confirmed') {
                $used += $qty;
            } elseif ($row->kind === 'return') {
                match ($row->status) {
                    'pending' => $pending += $qty,
                    'confirmed' => $returned += $qty,
                    'rejected' => null,
                    default => $this->reject('Status pengembalian material tidak valid.'),
                };
            } else {
                $this->reject('Riwayat material tidak valid.');
            }
        }
        $issued = $this->milli($line->issued_quantity ?? '0', true);
        if ($used + $returned + $pending > $issued) {
            $this->reject('Ledger material melampaui jumlah yang diserahkan.');
        }

        return ['issued' => $issued, 'used' => $used, 'returned' => $returned, 'pending_return' => $pending,
            'unaccounted' => $issued - $used - $returned, 'available' => $issued - $used - $returned - $pending];
    }

    public function materialSummary(WorkOrderMaterialLine $line): array
    {
        return array_map($this->decimal(...), $this->materialTotals($line));
    }

    public function recordMaterial(WorkOrderMaterialLine $line, User $actor, int $expectedVersion, string $kind,
        mixed $quantity, string $notes, ?string $destination, string $key): WorkOrderMaterialDisposition
    {
        $qty = $this->milli($quantity);
        $notes = $this->notes($notes);
        $destination = trim((string) $destination);
        if (! in_array($kind, ['use', 'return'], true) || ! Str::isUuid($key)
            || ($kind === 'return' && (mb_strlen($destination) < 3 || mb_strlen($destination) > 200))) {
            $this->reject('Jenis, tujuan pengembalian, atau identitas catatan material tidak valid.');
        }

        return DB::transaction(function () use ($line, $actor, $expectedVersion, $kind, $qty, $notes, $destination, $key): WorkOrderMaterialDisposition {
            $ticket = $this->locked($line->ticket);
            $record = $ticket->workOrderMaterials()->lockForUpdate()->findOrFail($line->id);
            $authority = WorkOrderAuthoritySnapshot::lock([$actor->id]);
            $actor = $authority->user($actor->id);
            $version = $this->latest($ticket, true)?->version ?? 0;
            if (! $this->mayWork($ticket, $actor, $authority) || $version !== $expectedVersion) {
                $this->reject('Versi pekerjaan atau kewenangan PIC berubah.');
            }
            $balance = $this->materialTotals($record, true);
            if ($qty > $balance['available'] || $record->dispositions()->where('submission_key', strtolower($key))->lockForUpdate()->first()) {
                $this->reject('Jumlah melebihi sisa material di tangan petugas atau catatan sudah dikirim.');
            }
            $entry = new WorkOrderMaterialDisposition;
            $entry->forceFill([
                'line_id' => $record->id, 'attempt' => $version + 1, 'kind' => $kind, 'quantity' => $this->decimal($qty),
                'status' => $kind === 'use' ? 'confirmed' : 'pending', 'notes' => $notes,
                'destination' => $kind === 'return' ? $destination : null,
                'actor_id' => $actor->id, 'recorded_at' => now(), 'submission_key' => strtolower($key),
            ])->save();
            $this->audit($ticket, $actor, 'work_order_material_disposition_recorded', 'Material #'.$record->id.' · '.$kind.' · '.$this->decimal($qty));

            return $entry;
        }, 3);
    }

    public function decideReturn(WorkOrderMaterialLine $line, User $staff, int $entryId, bool $accept, string $notes): void
    {
        $notes = $this->notes($notes);
        DB::transaction(function () use ($line, $staff, $entryId, $accept, $notes): void {
            $ticket = $this->locked($line->ticket);
            $record = $ticket->workOrderMaterials()->lockForUpdate()->findOrFail($line->id);
            $authority = WorkOrderAuthoritySnapshot::lock([$staff->id]);
            $actor = $authority->user($staff->id);
            $entry = $record->dispositions()->lockForUpdate()->find($entryId);
            if (! $this->mayReconcile($ticket, $actor, $authority) || ! $entry
                || $entry->kind !== 'return' || $entry->status !== 'pending' || $entry->actor_id === $actor->id) {
                $this->reject('Hanya staf berwenang dapat memutuskan pengembalian material yang tertunda.');
            }
            $entry->forceFill(['status' => $accept ? 'confirmed' : 'rejected', 'decided_by' => $actor->id,
                'decided_at' => now(), 'decision_notes' => $notes])->save();
            $this->materialTotals($record, true);
            $this->audit($ticket, $actor, 'work_order_material_return_decided', 'Pengembalian #'.$entry->id.' · '.$entry->status);
        }, 3);
    }

    /** The ticket row is already locked. Reconcile the physical work-order ledger, not global stock. */
    private function materialSnapshot(Ticket $ticket): array
    {
        $snapshot = [];
        $lines = $ticket->workOrderMaterials()->orderBy('id')->lockForUpdate()->get();
        if ($lines->isEmpty() && ! $ticket->no_material_at) {
            $this->reject('Nyatakan tidak memerlukan material atau catat kebutuhan terlebih dahulu.');
        }
        foreach ($lines as $line) {
            $balance = $this->materialTotals($line, true);
            if ($balance['unaccounted'] !== 0 || $balance['pending_return'] !== 0) {
                $this->reject('Material '.$line->name.' belum seluruhnya dipakai atau dikembalikan dan dikonfirmasi.');
            }
            $snapshot[] = ['line_id' => $line->id, 'name' => $line->name, 'unit' => $line->unit,
                'required' => $line->required_quantity, 'issued' => $this->decimal($balance['issued']),
                'used' => $this->decimal($balance['used']), 'returned' => $this->decimal($balance['returned'])];
        }

        return $snapshot;
    }

    public static function evidenceDirectory(User $actor): string
    {
        return TicketAttachmentSecurity::uploadDirectory($actor).'/execution';
    }

    /** Called only from TicketMaintenanceService::finish with the ticket and case locked. */
    public function submitResult(Ticket $ticket, TicketMaintenanceCase $case, User $actor, int $expectedVersion,
        string $diagnosis, string $actions, string $outcome, array $paths): array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Execution results require a locked ticket transaction.');
        }
        $ticket->setRelation('maintenance', $case);
        $authority = WorkOrderAuthoritySnapshot::lock([$actor->id]);
        $actor = $authority->user($actor->id);
        $previous = $this->latest($ticket, true);
        if (! $this->mayWork($ticket, $actor, $authority) || ($previous?->version ?? 0) !== $expectedVersion
            || $case->work_finished_at || ! in_array($outcome, ['complete', 'temporary', 'unrepairable'], true)) {
            $this->reject('Versi hasil atau penugasan berubah. Muat ulang pekerjaan.');
        }
        if (count($paths) < 1 || count($paths) > 3) {
            $this->reject('Lampirkan satu sampai tiga bukti hasil pekerjaan (JPG, PNG, PDF).');
        }
        $material = $this->materialSnapshot($ticket);
        $priorHashes = [];
        foreach ($ticket->executionResults()->orderBy('id')->lockForUpdate()->get() as $old) {
            foreach ($old->evidence as $item) {
                $priorHashes[] = $item['sha256'];
            }
        }
        $hashes = [];
        foreach ($paths as $path) {
            if (! is_string($path) || ! str_starts_with($path, self::evidenceDirectory($actor).'/')
                || isset($hashes[$path]) || TicketAttachment::query()->where('path', $path)->first()) {
                $this->reject('Gunakan berkas bukti baru yang diunggah oleh PIC pada formulir hasil.');
            }
            app(TicketAttachmentSecurity::class)->inspect($path);
            $sha = hash_file('sha256', Storage::disk('local')->path($path));
            if (! $sha || in_array($sha, $priorHashes, true) || in_array($sha, $hashes, true)) {
                $this->reject('Bukti hasil duplikat. Unggah bukti baru sesuai siklus pekerjaan.');
            }
            $hashes[$path] = $sha;
        }
        $version = $expectedVersion + 1;
        $comment = app(TicketService::class)->comment($ticket, $actor, 'Bukti hasil pekerjaan V4 · versi '.$version, false, array_values($paths));
        $evidence = $comment->attachments()->orderBy('id')->get()->map(fn (TicketAttachment $attachment) => [
            'id' => $attachment->id, 'sha256' => $hashes[$attachment->path],
        ])->all();
        if (count($evidence) !== count($paths)) {
            $this->reject('Bukti hasil belum terhubung dengan versi pekerjaan.');
        }
        $result = new WorkOrderExecutionResult;
        $result->forceFill([
            'ticket_id' => $ticket->id, 'version' => $version, 'submitted_by' => $actor->id, 'submitted_at' => now(),
            'diagnosis' => $diagnosis, 'actions' => $actions, 'outcome' => $outcome,
            'material_snapshot' => $material, 'evidence_comment_id' => $comment->id, 'evidence' => $evidence,
        ])->save();
        $this->audit($ticket, $actor, 'work_order_execution_result_submitted', 'Hasil versi '.$version);
        $this->notifyNext($ticket, 'staff');

        return collect($material)->filter(fn ($line) => $this->milli($line['used'], true) > 0)
            ->map(fn ($line) => ['name' => $line['name'], 'unit' => $line['unit'], 'quantity' => (float) $line['used']])
            ->values()->all();
    }

    private function assertEvidence(Ticket $ticket, WorkOrderExecutionResult $result): void
    {
        if (! is_array($result->evidence) || count($result->evidence) < 1 || count($result->evidence) > 3) {
            $this->reject('Bukti hasil tidak lengkap.');
        }
        foreach ($result->evidence as $item) {
            $attachment = $ticket->attachments()->where('ticket_comment_id', $result->evidence_comment_id)->find($item['id']);
            if (! $attachment || $attachment->disk !== 'local' || (int) $attachment->uploaded_by !== $result->submitted_by
                || ! str_starts_with($attachment->path, 'tickets/attachments/uploader-'.$result->submitted_by.'/execution/')) {
                $this->reject('Bukti hasil tidak sesuai versi dan pelaksana.');
            }
            app(TicketAttachmentSecurity::class)->inspect($attachment->path, scan: false);
            if (! hash_equals($item['sha256'], (string) hash_file('sha256', Storage::disk('local')->path($attachment->path)))) {
                $this->reject('Bukti hasil berubah sejak diserahkan.');
            }
        }
    }

    public function stage(WorkOrderExecutionResult $result, ?Collection $decisions = null): ?string
    {
        $decisions ??= $result->decisions()->get();
        foreach (array_keys(self::STAGES) as $stage) {
            $decision = $decisions->firstWhere('stage', $stage);
            if (! $decision) {
                return $stage;
            }
            $expected = in_array($stage, ['staff', 'reporter'], true) ? 'accepted' : 'acknowledged';
            if ($decision->decision !== $expected) {
                return null;
            }
        }

        return null;
    }

    public function mayDecide(Ticket $ticket, WorkOrderExecutionResult $result, ?User $actor, string $stage,
        ?Collection $decisions = null, ?WorkOrderAuthoritySnapshot $authority = null): bool
    {
        $decisions ??= $result->decisions()->get();
        if (! $actor || ! $actor->is_enabled || ! $ticket->executionQcEnabled()
            || ! $ticket->procurementTitles() || ! app(ModuleManager::class)->ticketEnabled($ticket)
            || $ticket->status !== 'resolved' || ! $ticket->maintenance?->work_finished_at
            || $result->ticket_id !== $ticket->id || $this->stage($result, $decisions) !== $stage
            || (int) $actor->id === $result->submitted_by || (int) $actor->id === (int) $ticket->assigned_to
            || $decisions->contains(fn ($d) => $d->actor_id === (int) $actor->id)) {
            return false;
        }
        if ($stage === 'reporter') {
            return (int) $actor->id === (int) $ticket->reporter_id
                && app(TicketVisibility::class)->canView($actor, $ticket);
        }
        if ((int) $actor->id === (int) $ticket->reporter_id || ! $this->hasTitle($ticket, $actor, $stage, $authority)) {
            return false;
        }

        // Managerial inbox exposes only a scoped result summary, never broad ticket/file access.
        return $stage !== 'staff' || app(TicketVisibility::class)->canView($actor, $ticket);
    }

    public function canReview(Ticket $ticket, ?User $actor): bool
    {
        $result = $this->latest($ticket);
        $stage = $result ? $this->stage($result) : null;

        return $result && in_array($stage, ['staff', 'reporter'], true) && $this->mayDecide($ticket, $result, $actor, $stage);
    }

    public function decide(Ticket $ticket, User $actor, int $resultId, string $stage, bool $accept, string $notes): void
    {
        $notes = $this->notes($notes);
        if (! array_key_exists($stage, self::STAGES) || (! $accept && in_array($stage, ['supervisor', 'manager'], true))) {
            $this->reject('Supervisor dan manajer hanya mencatat bahwa hasil telah diketahui. Gunakan QC untuk penolakan hasil.');
        }
        DB::transaction(function () use ($ticket, $actor, $resultId, $stage, $accept, $notes): void {
            $locked = $this->locked($ticket);
            $case = $locked->maintenance;
            $result = $this->latest($locked, true);
            if (! $result || $result->id !== $resultId) {
                $this->reject('Hasil pekerjaan telah berganti versi.');
            }
            $decisions = $result->decisions()->orderBy('id')->lockForUpdate()->get();
            $authority = WorkOrderAuthoritySnapshot::lock([$actor->id]);
            $actor = $authority->user($actor->id);
            if (! $this->mayDecide($locked, $result, $actor, $stage, $decisions, $authority)) {
                $this->reject('Tahap pemeriksaan berubah, konflik peran, atau kewenangan tidak sesuai.');
            }
            // A missing/corrupted proof must not be accepted, but a physical QC rejection must remain possible.
            if ($accept) {
                $this->assertEvidence($locked, $result);
            }
            $decision = new WorkOrderExecutionDecision;
            $decision->forceFill([
                'result_id' => $result->id, 'stage' => $stage,
                'decision' => $accept ? (in_array($stage, ['staff', 'reporter'], true) ? 'accepted' : 'acknowledged') : 'rejected',
                'actor_id' => $actor->id, 'job_title_id' => $stage === 'reporter' ? null : $locked->procurementTitles()[$stage],
                'decided_at' => now(), 'notes' => $notes,
            ])->save();
            $this->audit($locked, $actor, 'work_order_execution_decision', 'v'.$result->version.' · '.$stage.' · '.$decision->decision);
            if (! $accept) {
                $case->forceFill(['work_finished_at' => null, 'verified_by' => null, 'verified_at' => null,
                    'execution_acknowledged_at' => null, 'final_approved_by' => null, 'final_approved_at' => null])->save();
                $locked->forceFill(['status' => 'in_progress', 'resolved_at' => null])->save();
                app(WorkOrderBacklogService::class)->reconcileAfterChange($locked, $actor, 'QC menolak hasil; pekerjaan kembali ke PIC.');
                $final = $locked->workOrderApprovals()->where('checkpoint', 'final')->orderBy('id')->lockForUpdate()->get();
                if ($final->isNotEmpty()) {
                    app(WorkOrderWorkflowService::class)->renewApprovals($locked, $final);
                }
                $this->notifyNext($locked, 'team');

                return;
            }
            if ($stage === 'reporter') {
                $case->forceFill(['verified_by' => $actor->id, 'verified_at' => $decision->decided_at])->save();
            }
            if ($stage === 'manager') {
                $case->forceFill(['execution_acknowledged_at' => $decision->decided_at])->save();
                $this->notifyNext($locked, 'complete');
            } else {
                $this->notifyNext($locked, match ($stage) {
                    'staff' => 'reporter', 'reporter' => 'supervisor', 'supervisor' => 'manager',
                });
            }
        }, 3);
    }

    /** Only authorized staff, actual reporter, and the two distinct managerial roles can complete this checkpoint. */
    public function assertClosure(Ticket $ticket, TicketMaintenanceCase $case): void
    {
        if (! $ticket->executionQcEnabled()) {
            return;
        }
        $result = $this->latest($ticket, true);
        if (! $result || ! $case->execution_acknowledged_at || ! $case->verified_at
            || $result->outcome !== $case->outcome || $result->submitted_by !== (int) $ticket->assigned_to
            || $result->diagnosis !== $case->diagnosis || $result->actions !== $case->repair_actions) {
            $this->reject('Hasil pekerjaan V4 belum lengkap dan diketahui seluruh pihak.');
        }
        $decisions = $result->decisions()->orderBy('id')->lockForUpdate()->get()->keyBy('stage');
        if ($decisions->count() !== 4 || $decisions->pluck('actor_id')->unique()->count() !== 4
            || $decisions->pluck('actor_id')->contains($result->submitted_by)) {
            $this->reject('QC dan pengetahuan manajerial memerlukan empat pihak berbeda selain PIC.');
        }
        $titles = $ticket->procurementTitles();
        foreach (self::STAGES as $stage => $label) {
            $d = $decisions->get($stage);
            $valid = $stage === 'reporter'
                ? $d && $d->decision === 'accepted' && $d->actor_id === (int) $ticket->reporter_id
                    && $d->actor_id === (int) $case->verified_by && $d->job_title_id === null
                : $d && $titles && $d->job_title_id === $titles[$stage]
                    && $d->actor_id !== (int) $ticket->reporter_id
                    && $d->decision === ($stage === 'staff' ? 'accepted' : 'acknowledged');
            if (! $valid) {
                $this->reject($label.' belum tercatat untuk hasil aktif.');
            }
        }
        if ($this->materialSnapshot($ticket) != $result->material_snapshot) {
            $this->reject('Rekonsiliasi material berubah setelah hasil diserahkan.');
        }
        $this->assertEvidence($ticket, $result);
    }

    /** SQL scope for managerial acknowledgement only. No implied access to unrelated ticket contents. */
    public function acknowledgementInbox(?User $actor): Builder
    {
        $query = WorkOrderExecutionResult::query();
        if (! $actor?->is_enabled || ! app(ModuleManager::class)->enabled('tickets') || ! app(ModuleManager::class)->enabled('work_orders')) {
            return $query->whereRaw('1=0');
        }

        return $query->where('submitted_by', '!=', $actor->id)
            ->whereHas('ticket', fn (Builder $q) => $q->where('status', 'resolved')
                ->whereNotNull('assigned_to')->where('assigned_to', '!=', $actor->id)
                ->where('reporter_id', '!=', $actor->id)
                ->whereHas('maintenance', fn (Builder $m) => $m->whereNotNull('work_finished_at')->whereNotNull('verified_at')))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('work_order_execution_results as newer')
                ->whereColumn('newer.ticket_id', 'work_order_execution_results.ticket_id')
                ->whereColumn('newer.version', '>', 'work_order_execution_results.version'))
            ->whereHas('decisions', fn (Builder $d) => $d->where('stage', 'staff')->where('decision', 'accepted'))
            ->whereHas('decisions', fn (Builder $d) => $d->where('stage', 'reporter')->where('decision', 'accepted'))
            ->whereDoesntHave('decisions', fn (Builder $d) => $d->where('actor_id', $actor->id)->orWhere('stage', 'manager'))
            ->whereExists(function ($scope) use ($actor): void {
                $scope->selectRaw('1')->from('tickets')
                    ->join('work_order_workflows as profile', 'profile.id', '=', 'tickets.procurement_workflow_id')
                    ->join('work_order_assignments as authority', fn ($join) => $join->where('authority.user_id', $actor->id))
                    ->join('work_order_job_titles as title', 'title.id', '=', 'authority.work_order_job_title_id')
                    ->join('users as reviewer', 'reviewer.id', '=', 'authority.user_id')
                    ->where('reviewer.is_enabled', true)->where('authority.is_active', true)->where('title.is_active', true)
                    ->whereColumn('tickets.id', 'work_order_execution_results.ticket_id')
                    ->where('profile.status', 'published')->where('profile.execution_qc_v4', true)
                    ->where('profile.material_procurement_v4', true)->where('profile.cash_settlement_v4', true)
                    ->where(fn ($unit) => $unit->whereNull('profile.g001_m001_unit_id')->orWhereColumn('profile.g001_m001_unit_id', 'tickets.g001_m001_unit_id'))
                    ->where(fn ($group) => $group->whereNull('profile.g002_m003_item_management_id')->orWhereColumn('profile.g002_m003_item_management_id', 'tickets.g002_m003_item_management_id'))
                    ->where(fn ($unit) => $unit->whereNull('authority.g001_m001_unit_id')->orWhereColumn('authority.g001_m001_unit_id', 'tickets.g001_m001_unit_id'))
                    ->where(fn ($group) => $group->whereNull('authority.g002_m003_item_management_id')->orWhereColumn('authority.g002_m003_item_management_id', 'tickets.g002_m003_item_management_id'))
                    ->where(function ($stage): void {
                        $stage->where(function ($supervisor): void {
                            $supervisor->whereColumn('authority.work_order_job_title_id', 'profile.purchase_supervisor_title_id')
                                ->whereNotExists(fn ($d) => $d->selectRaw('1')->from('work_order_execution_decisions as decision')
                                    ->whereColumn('decision.result_id', 'work_order_execution_results.id')->where('decision.stage', 'supervisor'));
                        })->orWhere(function ($manager): void {
                            $manager->whereColumn('authority.work_order_job_title_id', 'profile.purchase_manager_title_id')
                                ->whereExists(fn ($d) => $d->selectRaw('1')->from('work_order_execution_decisions as decision')
                                    ->whereColumn('decision.result_id', 'work_order_execution_results.id')
                                    ->where('decision.stage', 'supervisor')->where('decision.decision', 'acknowledged'));
                        });
                    });
            });
    }

    public function summary(Ticket $ticket): string
    {
        $result = $this->latest($ticket);
        if (in_array($ticket->status, ['in_progress', 'waiting_parts'], true)) {
            $attempt = ($result?->version ?? 0) + 1;
            $progress = $ticket->executionProgress()->where('attempt', $attempt)->orderByDesc('id')->first();
            return 'Siklus '.$attempt.' · '.($progress?->percent ?? 0).'% · '.($progress?->notes ?? 'Belum ada progres baru.');
        }
        if (! $result) {
            return 'Menunggu hasil pekerjaan.';
        }
        $stage = $this->stage($result);

        return 'Hasil v'.$result->version.' · '.($stage ? self::STAGES[$stage] : ($result->decisions()->where('decision', 'rejected')->exists() ? 'Perlu perbaikan' : 'QC dan pengetahuan manajerial lengkap'));
    }

    private function notifyNext(Ticket $ticket, string $stage): void
    {
        // Notifications are hints; no new authority and no sensitive contents in the message.
        DB::afterCommit(function () use ($ticket, $stage): void {
            $fresh = Ticket::query()->find($ticket->id);
            if (! $fresh || ! app(ModuleManager::class)->ticketEnabled($fresh)) {
                return;
            }
            if ($stage === 'team' || $stage === 'reporter') {
                $id = $stage === 'team' ? $fresh->assigned_to : $fresh->reporter_id;
                $users = User::query()->whereKey($id)->where('is_enabled', true)->get();
                $message = $stage === 'team' ? 'Hasil perlu diperbaiki; periksa riwayat pemeriksaan.' : 'Hasil telah diperiksa staf; silakan verifikasi.';
            } else {
                $role = $stage === 'complete' ? 'staff' : $stage;
                $title = $fresh->procurementTitles()[$role] ?? null;
                if (! $title) {
                    return;
                }
                $ids = \App\Models\WorkOrderAssignment::query()->where('work_order_job_title_id', $title)
                    ->where('is_active', true)->pluck('user_id')->unique()->all();
                $result = $this->latest($fresh);
                $users = User::query()->whereKey($ids)->where('is_enabled', true)->get()->filter(
                    fn (User $user) => $stage === 'complete'
                        ? $this->hasTitle($fresh, $user, 'staff') && app(TicketVisibility::class)->canView($user, $fresh)
                        : $result && $this->mayDecide($fresh, $result, $user, $stage));
                $message = $stage === 'complete' ? 'QC lengkap. Periksa syarat penutupan dan pertanggungjawaban.' : 'Ada hasil pekerjaan menunggu '.self::STAGES[$stage].'.';
            }
            if ($users->isNotEmpty()) {
                Notification::make()->title('Work Order '.$fresh->number)->body($message)->info()->sendToDatabase($users);
            }
        });
    }
}
