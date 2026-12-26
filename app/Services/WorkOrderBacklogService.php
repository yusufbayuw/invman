<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkOrderBacklog;
use App\Models\WorkOrderBacklogEvent;
use App\Models\WorkOrderBudgetReview;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Manual RKA evidence and recommendation tracking; never a budget reservation or asset release. */
final class WorkOrderBacklogService
{
    public const AVAILABILITY = [
        'available' => 'Tersedia', 'partial' => 'Tersedia sebagian',
        'unavailable' => 'Tidak tersedia', 'unknown' => 'Belum terkonfirmasi',
    ];

    public const REASONS = [
        'replace' => 'Penggantian', 'not_repairable' => 'Tidak dapat diperbaiki',
        'defer' => 'Ditunda', 'temporary' => 'Perbaikan sementara',
        'unrepairable' => 'Hasil tidak dapat diperbaiki', 'complete' => 'Belum dinyatakan layak',
        'pending' => 'Pekerjaan belum selesai',
    ];

    public const RISKS = ['low' => 'Rendah', 'moderate' => 'Sedang', 'high' => 'Tinggi', 'critical' => 'Kritis'];

    public const STATUSES = [
        'open' => 'Usulan tindak lanjut', 'submitted' => 'Diajukan ke RKA (manual)',
        'review_required' => 'Rekonsiliasi usulan eksternal',
        'superseded' => 'Sumber berubah / usulan ditarik', 'resolved' => 'Tindak lanjut tercatat selesai',
    ];

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['backlog' => $message]);
    }

    private function modulesEnabled(): bool
    {
        return app(ModuleManager::class)->enabled('tickets') && app(ModuleManager::class)->enabled('work_orders');
    }

    private function snapshot(Ticket $ticket): array
    {
        return [
            'number' => $ticket->number,
            'title' => $ticket->title,
            'location' => $ticket->location,
            'unit_id' => $ticket->g001_m001_unit_id,
            'unit' => $ticket->unit()->value('name'),
            'management_id' => $ticket->g002_m003_item_management_id,
            'management' => $ticket->management()->value('name'),
            'assets' => $ticket->assets()->orderBy('asset_type')->orderBy('asset_id')->get()->map(fn ($link) => [
                'type' => $link->asset_type, 'id' => (string) $link->asset_id, 'name' => $link->asset_name,
            ])->all(),
        ];
    }

    /** Current source is read from the database, never from a cached relation or user payload. */
    public function source(Ticket $ticket): ?array
    {
        if (! $ticket->budgetBacklogEnabled() || ! $ticket->usesAdvancedWorkflow() || ! $ticket->procurementTitles()
            || $ticket->status === 'cancelled') {
            return null;
        }
        $case = $ticket->maintenance()->first();
        if (! $case || $case->asset_released_at) {
            return null;
        }
        $plan = $ticket->handlingPlan()->first();
        $result = $ticket->executionResults()->orderByDesc('version')->first();
        if ($plan && in_array($plan->decision, ['replace', 'not_repairable', 'defer'], true)
            && in_array($ticket->status, ['open', 'closed'], true) && ! $ticket->assigned_to) {
            [$kind, $reason, $version] = ['plan', $plan->decision, $plan->version];
        } elseif ($result && $case->work_finished_at && in_array($ticket->status, ['resolved', 'closed'], true)) {
            [$kind, $reason, $version] = ['result', $result->outcome, $result->version];
        } elseif (in_array($ticket->status, ['open', 'triaged', 'in_progress', 'waiting_parts'], true)
            && ($ticket->status === 'waiting_parts' || $case->resolution_due_at?->isPast())) {
            [$kind, $reason, $version] = ['pending', 'pending', $result?->version ?? 0];
        } else {
            return null;
        }
        $snapshot = $this->snapshot($ticket);
        $identity = [
            $kind, $reason, $version, $plan?->version ?? 0, $ticket->title, $ticket->description,
            $ticket->location, $ticket->g001_m001_unit_id, $ticket->g002_m003_item_management_id,
            array_map(fn ($asset) => [$asset['type'], $asset['id']], $snapshot['assets']),
        ];

        return [
            'key' => hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)),
            'kind' => $kind, 'reason' => $reason, 'version' => $version, 'snapshot' => $snapshot,
        ];
    }

    private function hasRole(Ticket $ticket, ?User $actor, string $role, ?WorkOrderAuthoritySnapshot $authority = null): bool
    {
        $title = $ticket->procurementTitles()[$role] ?? null;

        return (bool) ($actor?->is_enabled && $this->modulesEnabled() && $ticket->budgetBacklogEnabled()
            && $ticket->usesAdvancedWorkflow() && $title
            && ($role !== 'staff' || app(TicketVisibility::class)->hasHandlingScope($actor, $ticket))
            && (int) $actor->id !== (int) $ticket->reporter_id
            && (int) $actor->id !== (int) $ticket->assigned_to
            && app(WorkOrderWorkflowService::class)->hasActiveTitle($ticket, $actor, $title, $authority));
    }

    /** Scope is based on the published profile AND current unit/group title assignment.
     * This scoped recommendation view does not grant general ticket/attachment access.
     */
    public function query(?User $actor): Builder
    {
        $query = WorkOrderBacklog::query();
        if (! $actor?->is_enabled || ! $this->modulesEnabled()) {
            return $query->whereRaw('1=0');
        }

        return $query->whereExists(function ($scope) use ($actor): void {
            $scope->selectRaw('1')->from('tickets')
                ->join('work_order_workflows as profile', 'profile.id', '=', 'tickets.procurement_workflow_id')
                ->join('work_order_assignments as authority', fn ($join) => $join->where('authority.user_id', $actor->id))
                ->join('work_order_job_titles as title', 'title.id', '=', 'authority.work_order_job_title_id')
                ->join('users as reviewer', 'reviewer.id', '=', 'authority.user_id')
                ->whereColumn('tickets.id', 'work_order_backlogs.ticket_id')
                ->where(fn ($mode) => $mode->whereNull('tickets.workflow_mode')->orWhere('tickets.workflow_mode', '!=', 'simple'))
                ->where('profile.status', 'published')->where('profile.budget_backlog_v4', true)
                ->where('profile.material_procurement_v4', true)->where('profile.cash_settlement_v4', true)
                ->where('profile.execution_qc_v4', true)
                ->where('reviewer.is_enabled', true)->where('authority.is_active', true)->where('title.is_active', true)
                ->where('tickets.reporter_id', '!=', $actor->id)
                ->where(fn ($assignee) => $assignee->whereNull('tickets.assigned_to')->orWhere('tickets.assigned_to', '!=', $actor->id))
                ->where(fn ($unit) => $unit->whereNull('profile.g001_m001_unit_id')->orWhereColumn('profile.g001_m001_unit_id', 'tickets.g001_m001_unit_id'))
                ->where(fn ($group) => $group->whereNull('profile.g002_m003_item_management_id')->orWhereColumn('profile.g002_m003_item_management_id', 'tickets.g002_m003_item_management_id'))
                ->where(fn ($unit) => $unit->whereNull('authority.g001_m001_unit_id')->orWhereColumn('authority.g001_m001_unit_id', 'tickets.g001_m001_unit_id'))
                ->where(fn ($group) => $group->whereNull('authority.g002_m003_item_management_id')->orWhereColumn('authority.g002_m003_item_management_id', 'tickets.g002_m003_item_management_id'))
                ->where(fn ($role) => $role->where(fn ($staff) => $staff
                    ->whereColumn('authority.work_order_job_title_id', 'profile.assign_job_title_id')
                    ->when(! $actor->isAdmin(), fn ($q) => $q->where(fn ($handling) => $handling
                        ->where('tickets.handling_scoped', false)
                        ->orWhereExists(fn ($members) => $members->selectRaw('1')->from('g002_m003_item_management_user as member')
                            ->where('member.user_id', $actor->id)
                            ->whereColumn('member.g002_m003_item_management_id', 'tickets.g002_m003_item_management_id')))))
                    ->orWhereColumn('authority.work_order_job_title_id', 'profile.purchase_supervisor_title_id')
                    ->orWhereColumn('authority.work_order_job_title_id', 'profile.purchase_manager_title_id'));
        });
    }

    private function lockedTicket(string $ticketId): Ticket
    {
        $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticketId);
        app(ModuleManager::class)->assertAdvanced($ticket);
        if (! $ticket->budgetBacklogEnabled() || ! $ticket->procurementTitles()) {
            $this->reject('Tiket tidak memakai profil RKA V4 yang valid.');
        }

        return $ticket;
    }

    private function planLocked(Ticket $ticket): bool
    {
        $plan = $ticket->handlingPlan()->first();
        return (bool) ($ticket->status !== 'closed' && $plan && in_array($plan->decision, ['replace', 'not_repairable', 'defer'], true)
            && ($plan->acknowledged_at || $ticket->workOrderApprovals()->where('checkpoint', 'start')->where('status', 'approved')->exists()));
    }

    public function mayRecord(Ticket $ticket, ?User $actor): bool
    {
        if (! $this->hasRole($ticket, $actor, 'staff') || ! app(TicketVisibility::class)->canView($actor, $ticket)) {
            return false;
        }
        $source = $this->source($ticket);
        if (! $source) {
            return false;
        }
        $entry = $ticket->workOrderBacklogs()->where('source_key', $source['key'])->first();

        return (! $entry || (in_array($entry->status, ['open', 'superseded'], true) && $entry->owner_id === (int) $actor->id))
            && ! ($source['kind'] === 'plan' && $this->planLocked($ticket));
    }

    public function canRead(Ticket $ticket, ?User $actor): bool
    {
        return $this->query($actor)->where('ticket_id', $ticket->id)->exists();
    }

    public function formData(Ticket $ticket): array
    {
        $source = $this->source($ticket);
        if (! $source) {
            return [];
        }
        $entry = $ticket->workOrderBacklogs()->where('source_key', $source['key'])->with('budgetReview')->first();
        $review = $entry?->budgetReview;
        return [
            'source_key' => $source['key'], 'expected_version' => $entry?->version ?? 0,
            'budget_year' => $review?->budget_year ?? now()->year,
            'availability' => $review?->availability ?? 'unknown',
            'estimate_idr' => $review?->estimate_idr, 'available_idr' => $review?->available_idr,
            'reference' => $review?->reference, 'budget_notes' => $review?->notes,
            'target_year' => $entry?->target_year ?? (now()->year + 1),
            'risk' => $entry?->risk ?? 'moderate', 'recommendation' => $entry?->recommendation,
            'due_on' => $entry?->due_on?->toDateString() ?? now()->addDays(30)->toDateString(),
        ];
    }

    private function money(mixed $value, bool $positive = false): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ((! is_int($value) && ! is_string($value)) || ! preg_match('/^(0|[1-9][0-9]{0,11})$/D', (string) $value)
            || ($positive && (int) $value === 0)) {
            $this->reject('Nominal anggaran harus berupa rupiah bulat; estimasi wajib positif jika diisi.');
        }

        return (int) $value;
    }

    private function planData(array $data): array
    {
        $clean = Validator::make($data, [
            'budget_year' => ['required', 'integer', 'min:'.now()->year, 'max:'.(now()->year + 10)],
            'availability' => ['required', Rule::in(array_keys(self::AVAILABILITY))],
            'reference' => ['nullable', 'string', 'max:255'],
            'budget_notes' => ['required', 'string', 'min:10', 'max:2000'],
            'target_year' => ['required', 'integer', 'min:'.now()->year, 'max:'.(now()->year + 10)],
            'risk' => ['required', Rule::in(array_keys(self::RISKS))],
            'recommendation' => ['required', 'string', 'min:10', 'max:5000'],
            'due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ])->validate();
        $estimate = $this->money($data['estimate_idr'] ?? null, true);
        $available = $this->money($data['available_idr'] ?? null);
        $reference = trim((string) ($clean['reference'] ?? ''));
        $availability = $clean['availability'];
        if (mb_strlen(trim($clean['budget_notes'])) < 10 || mb_strlen(trim($clean['recommendation'])) < 10
            || (int) $clean['target_year'] < (int) $clean['budget_year']
            || $clean['due_on'] > $clean['target_year'].'-12-31') {
            $this->reject('Catatan, tahun target dan tanggal tinjauan tidak sesuai.');
        }
        $consistent = match ($availability) {
            'unknown' => $available === null,
            'available' => $estimate !== null && $available !== null && $available >= $estimate && mb_strlen($reference) >= 3,
            'partial' => $estimate !== null && $available !== null && $available > 0 && $available < $estimate && mb_strlen($reference) >= 3,
            'unavailable' => $estimate !== null && $available === 0 && mb_strlen($reference) >= 3,
        };
        if (! $consistent) {
            $this->reject('Status anggaran harus konsisten dengan estimasi, jumlah tersedia, dan referensi pemeriksaan manual.');
        }
        return [
            'budget_year' => (int) $clean['budget_year'], 'availability' => $availability,
            'estimate_idr' => $estimate, 'available_idr' => $available, 'reference' => $reference ?: null,
            'budget_notes' => trim($clean['budget_notes']), 'target_year' => (int) $clean['target_year'],
            'risk' => $clean['risk'], 'recommendation' => trim($clean['recommendation']), 'due_on' => $clean['due_on'],
        ];
    }

    private function event(WorkOrderBacklog $entry, User $actor, string $action, string $notes, ?array $before): void
    {
        $event = new WorkOrderBacklogEvent;
        $event->forceFill([
            'backlog_id' => $entry->id, 'version' => $entry->version, 'action' => $action,
            'actor_id' => $actor->id, 'notes' => $notes, 'before' => $before, 'after' => $entry->attributesToArray(), 'recorded_at' => now(),
        ])->save();
    }

    private function change(WorkOrderBacklog $entry, User $actor, string $action, string $notes, array $values): void
    {
        $before = $entry->attributesToArray();
        $entry->forceFill($values + ['version' => $entry->version + 1])->save();
        $this->event($entry, $actor, $action, $notes, $before);
    }

    public function record(Ticket $ticket, User $staff, string $expectedSource, int $expectedVersion, array $data): WorkOrderBacklog
    {
        $data = $this->planData($data);

        return DB::transaction(function () use ($ticket, $staff, $expectedSource, $expectedVersion, $data): WorkOrderBacklog {
            $locked = $this->lockedTicket($ticket->id);
            $authority = WorkOrderAuthoritySnapshot::lock([$staff->id]);
            $actor = $authority->user($staff->id);
            $source = $this->source($locked);
            if (! $source || ! hash_equals($source['key'], $expectedSource)
                || ! $this->hasRole($locked, $actor, 'staff', $authority)
                || ! app(TicketVisibility::class)->canView($actor, $locked)
                || ($source['kind'] === 'plan' && $this->planLocked($locked))) {
                $this->reject('Sumber berubah, rencana telah diketahui/disetujui, atau kewenangan staf tidak sesuai.');
            }
            $this->reconcileAfterChange($locked, $actor, 'Pemeriksaan terhadap sumber aktif.');
            $entry = $locked->workOrderBacklogs()->where('source_key', $source['key'])->lockForUpdate()->first();
            if (($entry?->version ?? 0) !== $expectedVersion
                || ($entry && (! in_array($entry->status, ['open', 'superseded'], true) || $entry->owner_id !== (int) $actor->id))) {
                $this->reject('Versi berubah, usulan memerlukan rekonsiliasi, atau bukan tanggung jawab Anda.');
            }
            $latestReview = $locked->budgetReviews()->where('source_key', $source['key'])->orderByDesc('version')->lockForUpdate()->first();
            $review = new WorkOrderBudgetReview;
            $review->forceFill([
                'ticket_id' => $locked->id, 'source_key' => $source['key'], 'version' => ($latestReview?->version ?? 0) + 1,
                'budget_year' => $data['budget_year'], 'availability' => $data['availability'],
                'estimate_idr' => $data['estimate_idr'], 'available_idr' => $data['available_idr'],
                'reference' => $data['reference'], 'notes' => $data['budget_notes'], 'actor_id' => $actor->id, 'checked_at' => now(),
            ])->save();
            $values = [
                'budget_review_id' => $review->id, 'target_year' => $data['target_year'],
                'risk' => $data['risk'], 'recommendation' => $data['recommendation'], 'owner_id' => $actor->id,
                'due_on' => $data['due_on'], 'status' => 'open', 'external_reference' => null, 'resolution_reference' => null,
            ];
            if ($entry) {
                $this->change($entry, $actor, 'budget_rechecked', $data['budget_notes'], $values);
            } else {
                $entry = new WorkOrderBacklog;
                $entry->forceFill($values + [
                    'ticket_id' => $locked->id, 'source_key' => $source['key'], 'source_kind' => $source['kind'],
                    'source_reason' => $source['reason'], 'source_version' => $source['version'],
                    'ticket_snapshot' => $source['snapshot'], 'version' => 1,
                ])->save();
                $this->event($entry, $actor, 'created', $data['budget_notes'], null);
            }
            $locked->events()->create(['actor_id' => $actor->id, 'action' => 'work_order_rka_backlog_recorded',
                'notes' => 'Tindak lanjut #'.$entry->id.' · versi '.$entry->version]);

            return $entry;
        }, 3);
    }

    /** Called under the ticket lock by existing workflow mutations. Never silently discard an external submission. */
    public function reconcileAfterChange(Ticket $ticket, User $actor, string $reason): void
    {
        if (! $ticket->budgetBacklogEnabled()) {
            return;
        }
        $source = $this->source($ticket);
        foreach ($ticket->workOrderBacklogs()->whereIn('status', ['open', 'submitted'])->orderBy('id')->lockForUpdate()->get() as $entry) {
            if ($source && hash_equals($entry->source_key, $source['key'])) {
                continue;
            }
            $status = $entry->status === 'submitted' ? 'review_required' : 'superseded';
            $this->change($entry, $actor, 'source_changed', $reason, ['status' => $status]);
        }
    }

    private function assertReady(Ticket $ticket, string $kind): void
    {
        $source = $this->source($ticket);
        if (! $source || $source['kind'] !== $kind) {
            $this->reject('Tidak ditemukan sumber tindak lanjut RKA yang aktif.');
        }
        $entry = $ticket->workOrderBacklogs()->where('source_key', $source['key'])->lockForUpdate()->first();
        $review = $entry ? $entry->budgetReview()->first() : null;
        if (! $entry || ! in_array($entry->status, ['open', 'submitted'], true)
            || ! $review || $review->ticket_id !== $ticket->id || $review->source_key !== $source['key']) {
            $this->reject('Staf wajib mencatat pemeriksaan anggaran dan rencana tindak lanjut untuk sumber yang aktif.');
        }
    }

    public function assertPlanReady(Ticket $ticket): void
    {
        if ($ticket->budgetBacklogEnabled() && in_array($ticket->handlingPlan()->value('decision'), ['replace', 'not_repairable', 'defer'], true)) {
            $this->assertReady($ticket, 'plan');
        }
    }

    public function assertUnresolvedReady(Ticket $ticket): void
    {
        if ($ticket->budgetBacklogEnabled()) {
            $this->assertReady($ticket, 'result');
        }
    }

    public function assertCanLinkAsset(Ticket $ticket): void
    {
        if ($ticket->budgetBacklogEnabled() && ($ticket->status === 'resolved' || $this->planLocked($ticket))) {
            $this->reject('Identitas aset terkunci setelah hasil atau keputusan penanganan diketahui/disetujui.');
        }
    }

    public function canTransition(WorkOrderBacklog $entry, ?User $actor, string $action): bool
    {
        $ticket = $entry->ticket;
        $source = $this->source($ticket);
        $current = $source && hash_equals($entry->source_key, $source['key']);
        if ($action === 'complete') {
            return $current && $ticket->status === 'closed' && in_array($entry->status, ['open', 'submitted'], true)
                && $this->hasRole($ticket, $actor, 'manager') && $entry->owner_id !== (int) $actor?->id;
        }
        if (! $this->hasRole($ticket, $actor, 'staff')) {
            return false;
        }

        if ($action === 'takeover') {
            return in_array($entry->status, ['open', 'submitted', 'review_required', 'superseded'], true)
                && $entry->owner_id !== (int) $actor->id;
        }
        if ($entry->owner_id !== (int) $actor->id) {
            return false;
        }

        return match ($action) {
            'submit', 'carry' => $current && $entry->status === 'open',
            'withdraw' => in_array($entry->status, ['submitted', 'review_required'], true),
            default => false,
        };
    }

    public function transition(WorkOrderBacklog $entry, User $user, int $expectedVersion, string $action, array $data): void
    {
        $notes = trim((string) ($data['notes'] ?? ''));
        $reference = trim((string) ($data['reference'] ?? ''));
        if (mb_strlen($notes) < 10 || mb_strlen($notes) > 2000 || mb_strlen($reference) > 255) {
            $this->reject('Catatan tindak lanjut wajib 10–2.000 karakter; referensi maksimal 255 karakter.');
        }
        DB::transaction(function () use ($entry, $user, $expectedVersion, $action, $data, $notes, $reference): void {
            $ticket = $this->lockedTicket($entry->ticket_id);
            $record = $ticket->workOrderBacklogs()->lockForUpdate()->findOrFail($entry->id);
            $record->setRelation('ticket', $ticket);
            $authority = WorkOrderAuthoritySnapshot::lock([$user->id]);
            $actor = $authority->user($user->id);
            $role = $action === 'complete' ? 'manager' : 'staff';
            if ($record->version !== $expectedVersion || ! $this->hasRole($ticket, $actor, $role, $authority)
                || ! $this->canTransition($record, $actor, $action)) {
                $this->reject('Versi usang, status atau kewenangan tindak lanjut tidak sesuai.');
            }
            if (in_array($action, ['submit', 'withdraw', 'complete'], true) && mb_strlen($reference) < 3) {
                $this->reject('Referensi dokumen eksternal wajib dicatat.');
            }
            $source = $this->source($ticket);
            $current = $source && hash_equals($record->source_key, $source['key']);
            $values = match ($action) {
                'takeover' => ['owner_id' => $actor->id],
                'submit' => ['status' => 'submitted', 'external_reference' => $reference],
                'withdraw' => ['status' => $current ? 'open' : 'superseded',
                    'external_reference' => null, 'resolution_reference' => $reference],
                'complete' => ['status' => 'resolved', 'resolution_reference' => $reference],
                'carry' => $this->carryData($record, $data),
                default => $this->reject('Tindakan tidak dikenal.'),
            };
            $this->change($record, $actor, $action, $notes, $values);
            $ticket->events()->create(['actor_id' => $actor->id, 'action' => 'work_order_rka_backlog_updated',
                'notes' => 'Tindak lanjut #'.$record->id.' · '.$action.' · versi '.$record->version]);
        }, 3);
    }

    private function carryData(WorkOrderBacklog $entry, array $data): array
    {
        $clean = Validator::make($data, [
            'target_year' => ['required', 'integer', 'min:'.max(now()->year, $entry->target_year + 1), 'max:'.(now()->year + 10)],
            'due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ])->validate();
        if ($clean['due_on'] > $clean['target_year'].'-12-31') {
            $this->reject('Tanggal tinjauan tidak boleh melampaui tahun usulan.');
        }

        return ['target_year' => (int) $clean['target_year'], 'due_on' => $clean['due_on']];
    }

    /** Export is a manual recommendation handoff, never a submission/approval or accounting write. */
    public function export(User $actor, int $year): StreamedResponse
    {
        if ($year < 2000 || $year > now()->year + 10 || ! $this->query($actor)->exists()) {
            abort(403);
        }

        $columns = ['ID usulan', 'Work Order', 'Unit', 'Pengelola', 'Lokasi', 'Aset', 'Sumber', 'Versi sumber',
            'Tahun anggaran diperiksa', 'Ketersediaan', 'Estimasi (Rp)', 'Tersedia (Rp)', 'Referensi anggaran',
            'Tahun usulan', 'Risiko', 'Rekomendasi', 'PIC', 'Batas tinjauan', 'Status', 'Referensi pengajuan'];
        $rows = (function () use ($actor, $year): \Generator {
            foreach ($this->query($actor)->where('target_year', $year)->whereIn('status', ['open', 'submitted'])
                ->with(['ticket', 'owner', 'budgetReview'])->lazyById(100) as $entry) {
                $source = $this->source($entry->ticket);
                if (! $source || ! hash_equals($entry->source_key, $source['key'])) {
                    continue;
                }
                $s = $entry->ticket_snapshot;
                $r = $entry->budgetReview;
                yield [$entry->id, $s['number'], $s['unit'], $s['management'], $s['location'],
                    implode('; ', array_map(fn ($a) => $a['type'].':'.$a['id'].' '.$a['name'], $s['assets'])),
                    self::REASONS[$entry->source_reason] ?? $entry->source_reason, $entry->source_version,
                    $r->budget_year, self::AVAILABILITY[$r->availability], (int) $r->estimate_idr, $r->available_idr === null ? null : (int) $r->available_idr,
                    $r->reference, $entry->target_year, self::RISKS[$entry->risk], $entry->recommendation,
                    $entry->owner?->name, $entry->due_on->toDateString(), self::STATUSES[$entry->status], $entry->external_reference];
            }
        })();

        return app(\App\Services\DataExchange\XlsxDataFile::class)->download('rekomendasi-rka-'.$year.'.xlsx', $columns, $rows);
    }
}
