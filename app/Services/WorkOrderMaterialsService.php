<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketTeamMember;
use App\Models\User;
use App\Models\WorkOrderMaterialLine;
use App\Models\WorkOrderMaterialOrder;
use App\Models\WorkOrderMaterialReceipt;
use App\Models\WorkOrderProcurementRevision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Work-order-specific material ledger. Manually confirmed stock is NOT
 * global inventory stock and must never mutate borrowable asset quantities.
 * All writes serialize on the ticket and line to prevent over-issuing.
 */
final class WorkOrderMaterialsService
{
    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['material' => $message]);
    }

    private function milli(mixed $value, bool $allowZero = false): int
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            $this->reject('Jumlah material tidak valid.');
        }
        $value = (string) $value;
        if (! preg_match('/^(0|[1-9][0-9]{0,5})(\.[0-9]{1,3})?$/D', $value)) {
            $this->reject('Jumlah material maksimal tiga angka desimal dan 999.999.');
        }
        $milli = (int) round((float) $value * 1000);
        if ($milli < 0 || (! $allowZero && $milli === 0)) {
            $this->reject('Jumlah material harus lebih besar dari nol.');
        }
        return $milli;
    }

    private function decimal(int $milli): string
    {
        return number_format($milli / 1000, 3, '.', '');
    }

    private function audit(Ticket $ticket, User $user, string $action, string $notes): void
    {
        $ticket->events()->create([
            'actor_id' => $user->id, 'action' => $action, 'notes' => $notes,
        ]);
    }

    private function materialStage(Ticket $ticket): bool
    {
        return $ticket->usesAdvancedWorkflow() && $ticket->maintenance
            && in_array($ticket->status, ['triaged', 'in_progress', 'waiting_parts'], true)
            && (! $ticket->handlingPlan || $ticket->handlingPlan->decision === 'repair');
    }

    private function procurementActor(Ticket $ticket, User $actor, string $role, ?WorkOrderAuthoritySnapshot $authority = null): bool
    {
        $titles = $ticket->procurementTitles();
        if (! $titles || ! $actor->is_enabled || $ticket->reporter_id === $actor->id || ! $ticket->assigned_to) {
            return false;
        }

        if ($role === 'team') {
            return $ticket->assigned_to === $actor->id && TicketTeamMember::qualifiesFor($ticket, $actor, $authority);
        }

        return $ticket->assigned_to !== $actor->id
            && ($role !== 'staff' || app(TicketVisibility::class)->hasHandlingScope($actor, $ticket))
            && app(WorkOrderWorkflowService::class)->hasActiveTitle($ticket, $actor, $titles[$role], $authority);
    }

    public function mayManage(Ticket $ticket, ?User $actor, bool $manager = false): bool
    {
        if (! app(ModuleManager::class)->enabled('work_orders') || ! $actor?->is_enabled || ! $this->materialStage($ticket)) {
            return false;
        }
        if ($ticket->procurement_workflow_id !== null) {
            return $this->procurementActor($ticket, $actor, $manager ? 'staff' : 'team');
        }
        if (app(WorkOrderWorkflowService::class)->canPerform($ticket, $actor, 'assign')) {
            return true;
        }

        return ! $manager && $ticket->assigned_to === $actor->id
            && TicketTeamMember::qualifiesFor($ticket, $actor);
    }

    private function authorized(Ticket $ticket, User $user, bool $manager = false): void
    {
        if ($ticket->procurement_workflow_id !== null) {
            $this->authorizeProcurement($ticket, $user, $manager ? 'staff' : 'team');

            return;
        }
        app(ModuleManager::class)->assertAdvanced($ticket);
        if (! $this->mayManage($ticket, User::query()->find($user->id), $manager)) {
            $this->reject('Hanya petugas berwenang yang dapat mengelola material tiket ini.');
        }
    }

    private function authorizeProcurement(Ticket $ticket, User $actor, string $role): void
    {
        app(ModuleManager::class)->assertTicketEnabled($ticket);
        if (! $this->materialStage($ticket) || ! $ticket->procurementTitles()) {
            $this->reject('Tahap pekerjaan atau snapshot pengadaan V4 belum siap.');
        }
        $authority = WorkOrderAuthoritySnapshot::lock([$actor->id]);
        if (! $this->procurementActor($ticket, $authority->user($actor->id), $role, $authority)) {
            $this->reject('Kewenangan aktif dalam cakupan tiket diperlukan untuk tahap pengadaan ini.');
        }
    }

    public function mayViewProcurement(Ticket $ticket, ?User $actor): bool
    {
        return $actor && app(ModuleManager::class)->enabled('work_orders')
            && ($this->procurementActor($ticket, $actor, 'staff') || $this->procurementActor($ticket, $actor, 'team'));
    }

    public function mayViewProcurementFinance(Ticket $ticket, ?User $actor): bool
    {
        return $actor && app(ModuleManager::class)->enabled('work_orders') && $this->procurementActor($ticket, $actor, 'staff');
    }

    /** Cash authority extends only to settlement of already assigned, accepted V4 work. */
    public function mayUseCash(Ticket $ticket, ?User $actor, string $role): bool
    {
        return $actor && in_array($role, ['staff', 'team'], true)
            && $ticket->cashSettlementEnabled()
            && app(ModuleManager::class)->ticketEnabled($ticket)
            && app(TicketVisibility::class)->canView($actor, $ticket)
            && $this->procurementActor($ticket, $actor, $role);
    }

    /** Caller must own the transaction; preserve B's ticket/line/order/revision lock order. */
    public function cashContextForWrite(WorkOrderMaterialOrder $order, User $actor, int $expectedRevisionId, string $role): array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Cash ledger requires a transaction.');
        }
        [$ticket, $line] = $this->lineForWrite($order->line);
        app(ModuleManager::class)->assertTicketEnabled($ticket);
        $locked = $line->orders()->where('ticket_id', $ticket->id)->lockForUpdate()->findOrFail($order->id);
        $revision = $locked->revisions()->orderByDesc('version')->lockForUpdate()->first();
        $this->assertRevision($revision, $expectedRevisionId);
        $this->assertApprovedRevision($ticket, $line, $locked, $revision);
        if (! $ticket->usesAdvancedWorkflow() || ! $ticket->maintenance?->accepted_at
            || ! in_array($ticket->status, ['in_progress', 'waiting_parts', 'resolved'], true)
            || ($ticket->handlingPlan && $ticket->handlingPlan->decision !== 'repair')
            || ! in_array($locked->status, ['approved', 'ordered'], true)
            || $locked->requested_quantity === null
            || ($locked->status === 'ordered' && (! $locked->ordered_at || $locked->amount !== $revision->estimate_idr))) {
            $this->reject('Tahap pengadaan atau pekerjaan tidak siap untuk kas.');
        }
        $authority = WorkOrderAuthoritySnapshot::lock([$actor->id, $ticket->assigned_to]);
        $fresh = $authority->user($actor->id);
        if (! $this->mayUseCash($ticket, $fresh, $role)
            || ! $this->procurementActor($ticket, $fresh, $role, $authority)) {
            $this->reject('Kewenangan kas aktif dalam cakupan tiket diperlukan.');
        }

        return [$ticket, $line, $locked, $revision, $fresh, $authority];
    }

    private function lineForWrite(WorkOrderMaterialLine $line): array
    {
        $ticket = Ticket::query()->lockForUpdate()->findOrFail($line->ticket_id);
        $locked = WorkOrderMaterialLine::query()->where('ticket_id', $ticket->id)
            ->lockForUpdate()->findOrFail($line->id);
        return [$ticket, $locked];
    }

    /** @return array{ready:int,issued:int,needed:int,committed:int,shortage:int} */
    private function totals(WorkOrderMaterialLine $line, bool $forWrite = false, ?int $excludingOrder = null): array
    {
        $accepted = 0;
        $committed = 0;
        $orders = $line->orders()->when($forWrite, fn ($query) => $query->lockForUpdate())
            ->with(['receipts' => fn ($query) => $query->when($forWrite, fn ($receipts) => $receipts->lockForUpdate())])->get();
        foreach ($orders as $order) {
            $delivered = 0;
            foreach ($order->receipts as $receipt) {
                if ($receipt->inspected_at) {
                    $accepted += $this->milli($receipt->accepted_quantity, true);
                    $delivered += $this->milli($receipt->quantity, true);
                }
            }
            if ($order->id !== $excludingOrder && in_array($order->status, [
                'requested', 'staff_review', 'supervisor_review', 'manager_review', 'revision_requested', 'approved', 'ordered',
            ], true)) {
                $committed += max(0, $this->milli($order->quantity) - $delivered);
            }
        }
        $required = $this->milli($line->required_quantity);
        $ready = $this->milli($line->stock_allocated_quantity ?? '0', true) + $accepted;
        return [
            'ready' => $ready, 'issued' => $this->milli($line->issued_quantity ?? '0', true),
            'needed' => $required, 'committed' => $committed,
            'shortage' => max(0, $required - $ready - $committed),
        ];
    }

    /** @return array{required:string,ready:string,issued:string,outstanding:string,shortage:string} */
    public function summary(WorkOrderMaterialLine $line): array
    {
        // UI/tests may hold a model created before DB defaults were hydrated.
        $t = $this->totals($line->fresh() ?? $line);
        return [
            'required' => $this->decimal($t['needed']),
            'ready' => $this->decimal($t['ready']),
            'issued' => $this->decimal($t['issued']),
            'outstanding' => $this->decimal($t['committed']),
            'shortage' => $this->decimal($t['shortage']),
        ];
    }

    public function addRequirement(Ticket $ticket, User $user, string $name, string $unit, mixed $quantity): WorkOrderMaterialLine
    {
        $name = trim($name);
        $unit = trim($unit);
        $qty = $this->milli($quantity);
        if ($name === '' || mb_strlen($name) > 200 || $unit === '' || mb_strlen($unit) > 25) {
            $this->reject('Nama material dan satuan wajib diisi.');
        }
        return DB::transaction(function () use ($ticket, $user, $name, $unit, $qty): WorkOrderMaterialLine {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            $this->authorized($locked, $user);
            if ($locked->workOrderMaterials()->count() >= 30) {
                $this->reject('Satu pekerjaan maksimal 30 kebutuhan material.');
            }
            if ($locked->no_material_at) {
                $locked->forceFill(['no_material_at' => null, 'no_material_by' => null])->save();
                $this->audit($locked, $user, 'work_order_no_material_superseded', 'Kebutuhan material baru dicatat.');
            }
            $line = $locked->workOrderMaterials()->create([
                'name' => $name, 'unit' => $unit,
                'required_quantity' => $this->decimal($qty), 'created_by' => $user->id,
            ]);
            $this->audit($locked, $user, 'work_order_material_required',
                $name.' '.$line->required_quantity.' '.$unit);
            return $line;
        }, 3);
    }

    public function declareNoMaterial(Ticket $ticket, User $actor): void
    {
        DB::transaction(function () use ($ticket, $actor): void {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            $this->authorizeProcurement($locked, $actor, 'team');
            if ($locked->no_material_at || $locked->workOrderMaterials()->lockForUpdate()->first()) {
                $this->reject('Kebutuhan atau konfirmasi material sudah tercatat.');
            }
            $locked->forceFill(['no_material_by' => $actor->id, 'no_material_at' => now()])->save();
            $this->audit($locked, $actor, 'work_order_no_material_required', 'Pekerjaan tidak memerlukan material.');
        }, 3);
    }

    public function allocateStock(WorkOrderMaterialLine $line, User $user, mixed $quantity, ?string $source = null): void
    {
        $qty = $this->milli($quantity, true);
        DB::transaction(function () use ($line, $user, $qty, $source): void {
            [$ticket, $locked] = $this->lineForWrite($line);
            $this->authorized($ticket, $user, true);
            $allocated = $this->milli($locked->stock_allocated_quantity, true);
            $increment = $qty;
            if ($ticket->procurement_workflow_id !== null) {
                $source = $this->text($source ?? '', 3, 200, 'Sumber stok fisik');
                if ($locked->stock_source && $locked->stock_source !== $source) {
                    $this->reject('Konfirmasi berikutnya harus memakai sumber stok yang sama.');
                }
                $increment = $qty - $allocated;
                if ($increment < 0) {
                    $this->reject('Total stok tidak boleh lebih kecil dari konfirmasi yang sudah tercatat.');
                }
                if ($increment === 0 && $locked->stock_source && $locked->stock_confirmed_at) {
                    return;
                }
                $locked->stock_source = $source;
            } elseif ($qty === 0) {
                $this->reject('Jumlah material harus lebih besar dari nol.');
            }
            $totals = $this->totals($locked, forWrite: true);
            if ($increment > $totals['shortage']) {
                $this->reject('Alokasi stok melebihi kebutuhan yang belum dipenuhi atau sudah dipesan.');
            }
            $locked->forceFill([
                'stock_allocated_quantity' => $this->decimal($allocated + $increment),
                'stock_confirmed_by' => $user->id, 'stock_confirmed_at' => now(),
            ])->save();
            $this->audit($ticket, $user, 'work_order_material_stock_allocated',
                $locked->name.' '.$this->decimal($increment).' '.$locked->unit.' (dikonfirmasi manual)'.($locked->stock_source ? ' · '.$locked->stock_source : ''));
        }, 3);
    }

    public function requestPurchase(WorkOrderMaterialLine $line, User $user, mixed $quantity, string $reason): WorkOrderMaterialOrder
    {
        return $this->submitRequest($line, $user, $quantity, $reason, null);
    }

    public function submitShortage(
        WorkOrderMaterialLine $line, User $user, mixed $quantity, string $reason, string $submissionKey,
    ): WorkOrderMaterialOrder {
        if (! Str::isUuid($submissionKey)) {
            $this->reject('Identitas pengajuan tidak valid. Buka kembali formulir pengajuan.');
        }

        return $this->submitRequest($line, $user, $quantity, $reason, strtolower($submissionKey));
    }

    private function submitRequest(WorkOrderMaterialLine $line, User $user, mixed $quantity, string $reason, ?string $submissionKey): WorkOrderMaterialOrder
    {
        $qty = $this->milli($quantity);
        if (mb_strlen(trim($reason)) < 5 || mb_strlen($reason) > 2000) {
            $this->reject('Alasan pembelian minimal lima karakter.');
        }
        $reason = trim($reason);
        return DB::transaction(function () use ($line, $user, $qty, $reason, $submissionKey): WorkOrderMaterialOrder {
            [$ticket, $locked] = $this->lineForWrite($line);
            $this->authorized($ticket, $user);
            $procurement = $submissionKey !== null;
            if ($procurement !== ($ticket->procurement_workflow_id !== null)) {
                $this->reject('Gunakan jalur pengajuan yang sesuai dengan snapshot tiket.');
            }
            if ($procurement) {
                $submitted = $locked->orders()->where('submission_key', $submissionKey)->lockForUpdate()->first();
                if ($submitted) {
                    if ($submitted->requested_by !== $user->id || $submitted->requested_quantity !== $this->decimal($qty)
                        || $submitted->reason !== $reason) {
                        $this->reject('Identitas pengajuan sudah digunakan untuk rincian yang berbeda.');
                    }

                    return $submitted;
                }
                if (! $locked->stock_confirmed_at || ! $locked->stock_source) {
                    $this->reject('Staf harus mengonfirmasi sumber dan jumlah stok sebelum pengajuan kekurangan.');
                }
            }
            if ($qty > $this->totals($locked, forWrite: true)['shortage']) {
                $this->reject('Permintaan melebihi kekurangan setelah memperhitungkan stok dan pembelian aktif.');
            }
            $order = $locked->orders()->make([
                'ticket_id' => $ticket->id,
                'quantity' => $this->decimal($qty), 'status' => $procurement ? 'staff_review' : 'requested',
                'reason' => $reason, 'requested_by' => $user->id,
            ]);
            if ($procurement) {
                $order->forceFill(['requested_quantity' => $order->quantity, 'submission_key' => $submissionKey]);
            }
            $order->save();
            $this->audit($ticket, $user, 'work_order_material_purchase_requested',
                'Permintaan #'.$order->id.': '.$locked->name.' '.$order->quantity.' '.$locked->unit);
            return $order;
        }, 3);
    }

    public function approvePurchase(WorkOrderMaterialOrder $order, User $user, bool $approve, string $notes): void
    {
        if (mb_strlen(trim($notes)) < 5 || mb_strlen($notes) > 2000) {
            $this->reject('Catatan keputusan pembelian minimal lima karakter.');
        }
        DB::transaction(function () use ($order, $user, $approve, $notes): void {
            [$ticket, $line] = $this->lineForWrite($order->line);
            $this->authorized($ticket, $user, true);
            $locked = $line->orders()->lockForUpdate()->findOrFail($order->id);
            if ($ticket->procurement_workflow_id !== null || $locked->requested_quantity !== null
                || $locked->status !== 'requested' || $locked->requested_by === $user->id) {
                $this->reject('Permintaan tidak aktif atau penyetuju sama dengan pemohon.');
            }
            $locked->forceFill([
                'status' => $approve ? 'approved' : 'rejected',
                'approved_by' => $user->id, 'approved_at' => now(),
            ])->save();
            $this->audit($ticket, $user, 'work_order_material_purchase_decided',
                'Permintaan #'.$locked->id.' '.($approve ? 'disetujui' : 'ditolak').': '.trim($notes));
        }, 3);
    }

    public function placeOrder(WorkOrderMaterialOrder $order, User $user, string $vendor, string $reference, mixed $amount): void
    {
        $vendor = $this->text($vendor, 2, 200, 'Pemasok');
        $reference = $this->text($reference, 3, 200, 'Referensi pesanan');
        $amount = $this->rupiah(is_scalar($amount) ? (string) $amount : $amount, allowZero: true);
        DB::transaction(function () use ($order, $user, $vendor, $reference, $amount): void {
            [$ticket, $line] = $this->lineForWrite($order->line);
            $this->authorized($ticket, $user, true);
            $locked = $line->orders()->lockForUpdate()->findOrFail($order->id);
            if ($ticket->procurement_workflow_id !== null || $locked->requested_quantity !== null
                || $locked->status !== 'approved' || ! $locked->approved_at) {
                $this->reject('Gunakan jalur pencatatan pembelian yang sesuai dengan persetujuan aktif.');
            }
            $this->recordOrder($ticket, $locked, $user, $vendor, $reference, $amount);
        }, 3);
    }

    private function recordOrder(Ticket $ticket, WorkOrderMaterialOrder $order, User $actor, string $vendor, string $reference, string $amount): void
    {
        $order->forceFill([
            'status' => 'ordered', 'vendor_name' => $vendor,
            'order_reference' => $reference, 'amount' => $amount,
            'ordered_by' => $actor->id, 'ordered_at' => now(),
        ])->save();
        $this->audit($ticket, $actor, 'work_order_material_ordered',
            'Pesanan #'.$order->id.($order->requested_quantity === null ? ': '.$reference.' / '.$vendor.' / Rp '.$amount : ' · pengadaan V4'));
    }

    private function text(string $value, int $minimum, int $maximum, string $label): string
    {
        $value = trim($value);
        if (mb_strlen($value) < $minimum || mb_strlen($value) > $maximum) {
            $this->reject($label.' harus '.$minimum.'–'.$maximum.' karakter.');
        }

        return $value;
    }

    private function rupiah(mixed $amount, bool $allowZero = false): string
    {
        if ((! is_string($amount) && ! is_int($amount))
            || ! preg_match('/^(0|[1-9][0-9]{0,11})$/D', (string) $amount)
            || (! $allowZero && (string) $amount === '0')) {
            $this->reject('Nominal harus berupa rupiah bulat yang valid.');
        }

        return (string) $amount;
    }

    private function procurementForWrite(WorkOrderMaterialOrder $order, User $actor, string $role): array
    {
        [$ticket, $line] = $this->lineForWrite($order->line);
        $this->authorizeProcurement($ticket, $actor, $role);
        $locked = $line->orders()->where('ticket_id', $ticket->id)->lockForUpdate()->findOrFail($order->id);
        if ($locked->requested_quantity === null) {
            $this->reject('Permintaan ini bukan pengadaan V4.');
        }
        $revision = $locked->revisions()->orderByDesc('version')->lockForUpdate()->first();

        return [$ticket, $line, $locked, $revision];
    }

    private function assertRevision(?WorkOrderProcurementRevision $revision, ?int $expectedRevisionId): void
    {
        if ($revision?->id !== $expectedRevisionId) {
            $this->reject('Versi permintaan berubah. Buka kembali pengajuan terkini.');
        }
    }

    public function reviewShortage(
        WorkOrderMaterialOrder $order, User $actor, ?int $expectedRevisionId, mixed $quantity,
        string $specification, mixed $estimate, string $budget, string $notes,
    ): WorkOrderProcurementRevision {
        $qty = $this->milli($quantity);
        $specification = $this->text($specification, 5, 2000, 'Spesifikasi');
        $estimate = $this->rupiah($estimate);
        $budget = $this->text($budget, 3, 200, 'Referensi anggaran');
        $notes = $this->text($notes, 5, 2000, 'Catatan tinjauan atau alasan perubahan');

        return DB::transaction(function () use ($order, $actor, $expectedRevisionId, $qty, $specification, $estimate, $budget, $notes): WorkOrderProcurementRevision {
            [$ticket, $line, $locked, $previous] = $this->procurementForWrite($order, $actor, 'staff');
            $this->assertRevision($previous, $expectedRevisionId);
            if ($previous && $ticket->cashSettlementEnabled()) {
                app(WorkOrderCashService::class)->assertRevisionCanChange($previous);
            }
            if (! in_array($locked->status, ['staff_review', 'revision_requested', 'approved'], true)
                || $locked->requested_by === $actor->id) {
                $this->reject('Tinjauan harus dilakukan staf selain pemohon dan hanya pada tahap yang sesuai.');
            }
            if (! $line->stock_confirmed_at || ! $line->stock_source
                || $qty > min($this->milli($locked->requested_quantity), $this->totals($line, forWrite: true, excludingOrder: $locked->id)['shortage'])) {
                $this->reject('Jumlah tinjauan melebihi pengajuan tim atau kekurangan aktual.');
            }
            $revision = $locked->revisions()->create([
                'version' => ($previous?->version ?? 0) + 1, 'material_name' => $line->name, 'unit' => $line->unit,
                'quantity' => $this->decimal($qty), 'specification' => $specification, 'estimate_idr' => $estimate,
                'budget_reference' => $budget, 'reviewed_by' => $actor->id, 'reviewed_at' => now(),
            ]);
            $this->recordDecision($ticket, $locked, $revision, $actor, 'staff', 'submitted', $notes);
            $locked->forceFill([
                'quantity' => $revision->quantity, 'status' => 'supervisor_review', 'approved_by' => null, 'approved_at' => null,
            ])->save();

            return $revision;
        }, 3);
    }

    public function decideProcurement(
        WorkOrderMaterialOrder $order, User $actor, int $expectedRevisionId, string $stage, string $decision, string $reason,
    ): void {
        $reason = $this->text($reason, 5, 2000, 'Alasan keputusan');
        if (! in_array($stage, ['supervisor', 'manager'], true) || ! in_array($decision, ['approved', 'revise', 'rejected'], true)) {
            $this->reject('Tahap atau keputusan pengadaan tidak valid.');
        }
        DB::transaction(function () use ($order, $actor, $expectedRevisionId, $stage, $decision, $reason): void {
            [$ticket, $line, $locked, $revision] = $this->procurementForWrite($order, $actor, $stage);
            $this->assertRevision($revision, $expectedRevisionId);
            $supervisor = $revision->decisions()->where('stage', 'supervisor')->lockForUpdate()->first();
            if ($locked->status !== $stage.'_review' || $locked->requested_by === $actor->id
                || $revision->reviewed_by === $actor->id || ! $this->matchesRevision($line, $locked, $revision)
                || ($stage === 'manager' && ($supervisor?->decision !== 'approved' || $supervisor->actor_id === $actor->id))) {
                $this->reject('Tahap berubah, isi tidak cocok, atau penyetuju memiliki konflik.');
            }
            $this->recordDecision($ticket, $locked, $revision, $actor, $stage, $decision, $reason);
            $next = match ($decision) {
                'revise' => 'revision_requested',
                'rejected' => 'rejected',
                'approved' => $stage === 'supervisor' ? 'manager_review' : 'approved',
            };
            $locked->forceFill([
                'status' => $next, 'approved_by' => $next === 'approved' ? $actor->id : null,
                'approved_at' => $next === 'approved' ? now() : null,
            ])->save();
        }, 3);
    }

    public function cancelProcurement(WorkOrderMaterialOrder $order, User $actor, ?int $expectedRevisionId, string $reason): void
    {
        $reason = $this->text($reason, 5, 2000, 'Alasan pembatalan');
        DB::transaction(function () use ($order, $actor, $expectedRevisionId, $reason): void {
            [$ticket, , $locked, $revision] = $this->procurementForWrite($order, $actor, 'staff');
            $this->assertRevision($revision, $expectedRevisionId);
            if ($revision && $ticket->cashSettlementEnabled()) {
                app(WorkOrderCashService::class)->assertRevisionCanChange($revision);
            }
            if (! in_array($locked->status, ['staff_review', 'supervisor_review', 'manager_review', 'revision_requested', 'approved'], true)) {
                $this->reject('Pembatalan hanya berlaku sebelum pembelian dicatat.');
            }
            $locked->forceFill(['status' => 'cancelled', 'approved_by' => null, 'approved_at' => null])->save();
            $this->audit($ticket, $actor, 'work_order_procurement_cancelled', 'Pengadaan #'.$locked->id.' · v'.($revision?->version ?? 0).' · '.$reason);
        }, 3);
    }

    private function recordDecision(
        Ticket $ticket, WorkOrderMaterialOrder $order, WorkOrderProcurementRevision $revision,
        User $actor, string $stage, string $decision, string $reason,
    ): void {
        $revision->decisions()->create([
            'stage' => $stage, 'decision' => $decision, 'reason' => $reason,
            'actor_id' => $actor->id, 'job_title_id' => $ticket->procurementTitles()[$stage], 'decided_at' => now(),
        ]);
        $this->audit($ticket, $actor, 'work_order_procurement_decision',
            'Pengadaan #'.$order->id.' · v'.$revision->version.' · '.$stage.' · '.$decision);
    }

    private function matchesRevision(WorkOrderMaterialLine $line, WorkOrderMaterialOrder $order, WorkOrderProcurementRevision $revision): bool
    {
        return $order->quantity === $revision->quantity && $line->name === $revision->material_name && $line->unit === $revision->unit
            && $this->milli($revision->quantity) <= $this->milli($order->requested_quantity);
    }

    /** The approved revision is the immutable quantity, specification, budget reference and whole-IDR cap. */
    private function assertApprovedRevision(
        Ticket $ticket, WorkOrderMaterialLine $line, WorkOrderMaterialOrder $order, ?WorkOrderProcurementRevision $revision,
    ): void {
        $titles = $ticket->procurementTitles();
        $decisions = $revision?->decisions()->whereIn('stage', ['supervisor', 'manager'])->lockForUpdate()->get()->keyBy('stage');
        $supervisor = $decisions?->get('supervisor');
        $manager = $decisions?->get('manager');
        if (! $titles || ! $revision || ! $this->matchesRevision($line, $order, $revision)
            || ! $order->approved_at || $manager?->actor_id !== $order->approved_by
            || $supervisor?->decision !== 'approved' || $manager?->decision !== 'approved'
            || $supervisor->job_title_id !== $titles['supervisor'] || $manager->job_title_id !== $titles['manager']
            || $supervisor->actor_id === $manager->actor_id
            || in_array($order->requested_by, [$supervisor->actor_id, $manager->actor_id], true)
            || in_array($revision->reviewed_by, [$supervisor->actor_id, $manager->actor_id], true)) {
            $this->reject('Pembelian memerlukan dua keputusan aktif dan sesuai untuk versi pengadaan yang sama.');
        }
    }

    public function placeProcurementOrder(
        WorkOrderMaterialOrder $order, User $actor, int $expectedRevisionId, string $vendor, string $reference, mixed $amount,
    ): void {
        $vendor = $this->text($vendor, 2, 200, 'Pemasok');
        $reference = $this->text($reference, 3, 200, 'Referensi pesanan');
        $amount = $this->rupiah($amount);
        DB::transaction(function () use ($order, $actor, $expectedRevisionId, $vendor, $reference, $amount): void {
            [$ticket, $line, $locked, $revision] = $this->procurementForWrite($order, $actor, 'staff');
            $this->assertRevision($revision, $expectedRevisionId);
            $this->assertApprovedRevision($ticket, $line, $locked, $revision);
            if ($locked->status !== 'approved' || $amount !== $revision->estimate_idr
                || $this->milli($revision->quantity) > $this->totals($line, forWrite: true, excludingOrder: $locked->id)['shortage']) {
                $this->reject('Jumlah, nominal, atau tahap pembelian berubah. Ajukan tinjauan dan persetujuan ulang.');
            }
            if ($ticket->cashSettlementEnabled()) {
                app(WorkOrderCashService::class)->assertFundingReady($revision);
            }
            $this->recordOrder($ticket, $locked, $actor, $vendor, $reference, $amount);
        }, 3);
    }

    public function procurementInbox(?User $actor): Builder
    {
        $query = WorkOrderMaterialOrder::query();
        if (! $actor?->is_enabled || ! app(ModuleManager::class)->enabled('work_orders')) {
            return $query->whereRaw('1=0');
        }

        return $query->whereNotNull('requested_quantity')->where('requested_by', '!=', $actor->id)
            ->whereHas('currentRevision', fn (Builder $revision) => $revision->where('reviewed_by', '!=', $actor->id))
            ->whereHas('ticket', fn (Builder $ticket) => $ticket
                ->whereNotNull('assigned_to')->where('assigned_to', '!=', $actor->id)
                ->where(fn (Builder $reporter) => $reporter->whereNull('reporter_id')->orWhere('reporter_id', '!=', $actor->id))
                ->whereIn('status', ['triaged', 'in_progress', 'waiting_parts'])
                ->where(fn (Builder $mode) => $mode->whereNull('workflow_mode')->orWhere('workflow_mode', 'advanced'))
                ->whereHas('maintenance')
                ->whereDoesntHave('handlingPlan', fn (Builder $plan) => $plan->where('decision', '!=', 'repair')))
            ->whereExists(function ($scope) use ($actor): void {
                $scope->selectRaw('1')->from('tickets')
                    ->join('work_order_workflows as profile', 'profile.id', '=', 'tickets.procurement_workflow_id')
                    ->join('work_order_assignments as authority', fn ($join) => $join->where('authority.user_id', $actor->id))
                    ->join('work_order_job_titles as title', 'title.id', '=', 'authority.work_order_job_title_id')
                    ->join('users as approver', 'approver.id', '=', 'authority.user_id')
                    ->where('approver.is_enabled', true)
                    ->whereColumn('tickets.id', 'work_order_material_orders.ticket_id')
                    ->where('profile.status', 'published')->where('profile.material_procurement_v4', true)
                    ->whereNotNull('profile.assign_job_title_id')->whereNotNull('profile.purchase_supervisor_title_id')
                    ->whereNotNull('profile.purchase_manager_title_id')
                    ->whereColumn('profile.assign_job_title_id', '!=', 'profile.purchase_supervisor_title_id')
                    ->whereColumn('profile.assign_job_title_id', '!=', 'profile.purchase_manager_title_id')
                    ->whereColumn('profile.purchase_supervisor_title_id', '!=', 'profile.purchase_manager_title_id')
                    ->where(fn ($unit) => $unit->whereNull('profile.g001_m001_unit_id')
                        ->orWhereColumn('profile.g001_m001_unit_id', 'tickets.g001_m001_unit_id'))
                    ->where(fn ($group) => $group->whereNull('profile.g002_m003_item_management_id')
                        ->orWhereColumn('profile.g002_m003_item_management_id', 'tickets.g002_m003_item_management_id'))
                    ->where('authority.is_active', true)->where('title.is_active', true)
                    ->where(fn ($unit) => $unit->whereNull('authority.g001_m001_unit_id')
                        ->orWhereColumn('authority.g001_m001_unit_id', 'tickets.g001_m001_unit_id'))
                    ->where(fn ($group) => $group->whereNull('authority.g002_m003_item_management_id')
                        ->orWhereColumn('authority.g002_m003_item_management_id', 'tickets.g002_m003_item_management_id'))
                    ->where(fn ($stage) => $stage
                        ->where(fn ($supervisor) => $supervisor->where('work_order_material_orders.status', 'supervisor_review')
                            ->whereColumn('authority.work_order_job_title_id', 'profile.purchase_supervisor_title_id'))
                        ->orWhere(fn ($manager) => $manager->where('work_order_material_orders.status', 'manager_review')
                            ->whereColumn('authority.work_order_job_title_id', 'profile.purchase_manager_title_id')));
            })
            ->where(fn (Builder $stage) => $stage->where('status', 'supervisor_review')
                ->orWhereHas('currentRevision.decisions', fn (Builder $decision) => $decision
                    ->where('stage', 'supervisor')->where('decision', 'approved')->where('actor_id', '!=', $actor->id)));
    }

    public function receive(WorkOrderMaterialOrder $order, User $user, mixed $quantity, string $reference): WorkOrderMaterialReceipt
    {
        $qty = $this->milli($quantity);
        if (mb_strlen(trim($reference)) < 3 || mb_strlen($reference) > 200) {
            $this->reject('Referensi penerimaan barang wajib diisi.');
        }
        return DB::transaction(function () use ($order, $user, $qty, $reference): WorkOrderMaterialReceipt {
            [$ticket, $line] = $this->lineForWrite($order->line);
            $this->authorized($ticket, $user, true);
            $locked = $line->orders()->lockForUpdate()->findOrFail($order->id);
            if ($ticket->procurement_workflow_id !== null || $locked->requested_quantity !== null) {
                $revision = $locked->revisions()->orderByDesc('version')->lockForUpdate()->first();
                $this->assertApprovedRevision($ticket, $line, $locked, $revision);
                if ($locked->amount !== $revision->estimate_idr || ! $locked->ordered_at) {
                    $this->reject('Catatan pembelian tidak sesuai dengan persetujuan.');
                }
            }
            $received = 0;
            foreach ($locked->receipts()->lockForUpdate()->get() as $receipt) {
                $received += $this->milli($receipt->quantity);
            }
            if ($locked->status !== 'ordered' || $qty + $received > $this->milli($locked->quantity)) {
                $this->reject('Penerimaan tidak sesuai jumlah pesanan yang belum diterima.');
            }
            $receipt = $locked->receipts()->create([
                'quantity' => $this->decimal($qty), 'reference' => trim($reference),
                'status' => 'pending', 'received_by' => $user->id,
            ]);
            $this->audit($ticket, $user, 'work_order_material_received',
                'Penerimaan #'.$receipt->id.' dari pesanan #'.$locked->id.'; menunggu pemeriksaan.');
            return $receipt;
        }, 3);
    }

    public function inspect(WorkOrderMaterialReceipt $receipt, User $user, mixed $accepted, string $notes): void
    {
        $qty = $this->milli($accepted, true);
        if (mb_strlen(trim($notes)) < 5 || mb_strlen($notes) > 2000) {
            $this->reject('Hasil pemeriksaan dan alasan minimal lima karakter.');
        }
        DB::transaction(function () use ($receipt, $user, $qty, $notes): void {
            [$ticket, $line] = $this->lineForWrite($receipt->order->line);
            $this->authorized($ticket, $user, true);
            $order = $line->orders()->lockForUpdate()->findOrFail($receipt->work_order_material_order_id);
            $locked = $order->receipts()->lockForUpdate()->findOrFail($receipt->id);
            if ($locked->status !== 'pending' || $locked->received_by === $user->id
                || $qty > $this->milli($locked->quantity)) {
                $this->reject('Pemeriksa harus berbeda dari penerima dan jumlah diterima tidak boleh melebihi kiriman.');
            }
            $locked->forceFill([
                'status' => $qty === 0 ? 'rejected'
                    : ($qty === $this->milli($locked->quantity) ? 'accepted' : 'partial'),
                'accepted_quantity' => $this->decimal($qty), 'inspection_notes' => trim($notes),
                'inspected_by' => $user->id, 'inspected_at' => now(),
            ])->save();
            $this->audit($ticket, $user, 'work_order_material_inspected',
                'QC #'.$locked->id.': diterima '.$this->decimal($qty).' dari '.$locked->quantity.
                ' '.$line->unit.'; '.trim($notes));
        }, 3);
    }

    public function issue(WorkOrderMaterialLine $line, User $user, mixed $quantity): void
    {
        $qty = $this->milli($quantity);
        DB::transaction(function () use ($line, $user, $qty): void {
            [$ticket, $locked] = $this->lineForWrite($line);
            $this->authorized($ticket, $user, true);
            $totals = $this->totals($locked, forWrite: true);
            if ($totals['issued'] + $qty > min($totals['needed'], $totals['ready'])) {
                $this->reject('Material tidak dapat diserahkan melebihi jumlah siap pakai dan kebutuhan.');
            }
            $locked->forceFill(['issued_quantity' => $this->decimal($totals['issued'] + $qty)])->save();
            $this->audit($ticket, $user, 'work_order_material_issued',
                $locked->name.' '.$this->decimal($qty).' '.$locked->unit.' diserahkan untuk pekerjaan.');
        }, 3);
    }

    public function assertAllIssued(Ticket $ticket): void
    {
        $lines = $ticket->workOrderMaterials()->lockForUpdate()->get();
        if ($ticket->procurement_workflow_id !== null && $lines->isEmpty() && ! $ticket->no_material_at) {
            $this->reject('Tim harus mencatat kebutuhan atau mengonfirmasi bahwa pekerjaan tidak membutuhkan material.');
        }
        foreach ($lines as $line) {
            if ($this->milli($line->issued_quantity, true) < $this->milli($line->required_quantity)) {
                $this->reject('Material wajib belum seluruhnya diserahkan: '.$line->name.'.');
            }
        }
    }

    public function allIssued(Ticket $ticket): bool
    {
        $lines = $ticket->workOrderMaterials()->get();
        if ($ticket->procurement_workflow_id !== null && $lines->isEmpty() && ! $ticket->no_material_at) {
            return false;
        }

        return $lines->every(fn (WorkOrderMaterialLine $line): bool =>
            $this->milli($line->issued_quantity, true) >= $this->milli($line->required_quantity));
    }
}
