<?php

namespace App\Services;

use App\Domain\Maintenance\CashSettlement;
use App\Models\Ticket;
use App\Models\TicketTeamMember;
use App\Models\User;
use App\Models\WorkOrderCashCompletion;
use App\Models\WorkOrderCashEntry;
use App\Models\WorkOrderMaterialOrder;
use App\Models\WorkOrderProcurementRevision;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class WorkOrderCashService
{
    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['cash' => $message]);
    }

    private function text(string $value, int $max = 200, int $min = 3): string
    {
        $value = trim($value);
        if (mb_strlen($value) < $min || mb_strlen($value) > $max) {
            $this->reject('Referensi atau catatan tidak valid.');
        }

        return $value;
    }

    private function idr(mixed $amount): int
    {
        if ((! is_int($amount) && ! is_string($amount)) || ! preg_match('/^[1-9][0-9]{0,11}$/D', (string) $amount)) {
            $this->reject('Nominal wajib rupiah bulat positif.');
        }

        return (int) $amount;
    }

    private function milli(mixed $quantity): int
    {
        if ((! is_int($quantity) && ! is_string($quantity) && ! is_float($quantity))
            || ! preg_match('/^(0|[1-9][0-9]{0,5})(\.[0-9]{1,3})?$/D', (string) $quantity)) {
            $this->reject('Jumlah pembelian tidak valid.');
        }
        $milli = (int) round((float) $quantity * 1000);
        if ($milli < 1) {
            $this->reject('Jumlah pembelian harus positif.');
        }

        return $milli;
    }

    private function rows(WorkOrderProcurementRevision $revision, bool $lock): Collection
    {
        return WorkOrderCashEntry::query()->where('revision_id', $revision->id)->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get();
    }

    private function done(WorkOrderProcurementRevision $revision, bool $lock): bool
    {
        return WorkOrderCashCompletion::query()->where('revision_id', $revision->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first() !== null;
    }

    private function project(WorkOrderProcurementRevision $revision, Collection $rows, bool $done): CashSettlement
    {
        $advances = $rows->where('kind', 'advance')->map(fn ($row) => $row->only(['id', 'amount', 'status']))->values()->all();
        $movements = $rows->where('kind', '!=', 'advance')->map(fn ($row) => $row->only(['id', 'advance_id', 'kind', 'amount', 'status']))->values()->all();
        try {
            return CashSettlement::project($revision->estimate_idr, $advances, $movements, $done);
        } catch (DomainException $exception) {
            $this->reject($exception->getMessage());
        }
    }

    private function confirmedQuantity(Collection $rows): int
    {
        return (int) $rows->where('kind', 'spend')->where('status', 'confirmed')
            ->sum(fn ($row) => $this->milli($row->quantity));
    }

    private function audit(Ticket $ticket, User $actor, string $event, int $id): void
    {
        // Generic ticket activity does not disclose invoice numbers, amounts or private file paths.
        $ticket->events()->create(['actor_id' => $actor->id, 'action' => $event, 'notes' => 'Kas #'.$id]);
    }

    private function context(WorkOrderMaterialOrder $order, User $actor, int $revisionId, string $role): array
    {
        return app(WorkOrderMaterialsService::class)->cashContextForWrite($order, $actor, $revisionId, $role);
    }

    private function create(WorkOrderProcurementRevision $revision, array $data, string $key): WorkOrderCashEntry
    {
        if (! Str::isUuid($key) || WorkOrderCashEntry::query()->where('revision_id', $revision->id)
            ->where('submission_key', strtolower($key))->lockForUpdate()->first()) {
            $this->reject('Pengajuan tidak valid atau sudah tercatat. Muat ulang tabel.');
        }
        $entry = new WorkOrderCashEntry;
        $entry->forceFill($data + [
            'revision_id' => $revision->id, 'submission_key' => strtolower($key),
            'status' => 'pending', 'recorded_at' => now(),
        ])->save();

        return $entry;
    }

    public function advance(WorkOrderMaterialOrder $order, User $staff, int $revisionId, mixed $amount, string $reference, string $key): WorkOrderCashEntry
    {
        $amount = $this->idr($amount);
        $reference = $this->text($reference);

        return DB::transaction(function () use ($order, $staff, $revisionId, $amount, $reference, $key) {
            [$ticket, , , $revision, $actor, $authority] = $this->context($order, $staff, $revisionId, 'staff');
            $recipient = $authority->user($ticket->assigned_to);
            if ($ticket->status === 'resolved' || ! $recipient->is_enabled
                || ! TicketTeamMember::qualifiesFor($ticket, $recipient, $authority)
                || $actor->id === $recipient->id || $this->done($revision, true)) {
                $this->reject('Penerima uang harus petugas aktif yang ditugaskan sebelum belanja selesai.');
            }
            $rows = $this->rows($revision, true);
            $balance = $this->project($revision, $rows, false);
            if ($amount > $balance->availableCap || $rows->where('kind', 'advance')->where('reference', $reference)->isNotEmpty()) {
                $this->reject('Nominal melebihi plafon atau referensi serah terima sudah digunakan.');
            }
            $entry = $this->create($revision, [
                'kind' => 'advance', 'amount' => $amount, 'reference' => $reference,
                'actor_id' => $actor->id, 'custodian_id' => $recipient->id,
            ], $key);
            $this->audit($ticket, $actor, 'work_order_cash_advance_recorded', $entry->id);

            return $entry;
        }, 3);
    }

    /** Only the assigned custodian records spending, with one unique private receipt per entry. */
    public function expense(WorkOrderMaterialOrder $order, User $team, int $revisionId, int $advanceId, mixed $amount,
        mixed $quantity, string $vendor, string $invoice, UploadedFile $file, string $key): WorkOrderCashEntry
    {
        $amount = $this->idr($amount);
        $qty = $this->milli($quantity);
        $vendor = $this->text($vendor, 200, 2);
        $invoice = $this->text($invoice);
        $invoiceKey = hash('sha256', mb_strtolower($vendor).'|'.mb_strtolower($invoice));
        $path = null;
        try {
            return DB::transaction(function () use ($order, $team, $revisionId, $advanceId, $amount, $qty, $vendor, $invoice, $invoiceKey, $file, $key, &$path) {
                [$ticket, , $locked, $revision, $actor] = $this->context($order, $team, $revisionId, 'team');
                if ($locked->status !== 'ordered' || $this->done($revision, true)
                    || mb_strtolower($vendor) !== mb_strtolower((string) $locked->vendor_name)) {
                    $this->reject('Pembelian harus dicatat pada pemasok yang sesuai dan belum dinyatakan selesai.');
                }
                $rows = $this->rows($revision, true);
                $this->assertMovement($revision, $rows, $actor, $advanceId, $amount);
                $reservedQty = $rows->where('kind', 'spend')->where('status', '!=', 'rejected')
                    ->sum(fn ($row) => $this->milli($row->quantity));
                if ($qty > $this->milli($revision->quantity) - $reservedQty
                    || WorkOrderCashEntry::query()->where('invoice_key', $invoiceKey)->first()) {
                    $this->reject('Jumlah melampaui persetujuan atau nota sudah tercatat.');
                }
                $ext = match ($file->getMimeType()) {
                    'image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf',
                    default => null,
                };
                if (! $file->isValid() || ! $ext || $file->getSize() < 1 || $file->getSize() > TicketAttachmentSecurity::MAX_BYTES) {
                    $this->reject('Nota wajib JPG, PNG, atau PDF maksimal 5 MB.');
                }
                // Generate a server-owned path. Never accept an existing path from a browser.
                $name = (string) Str::uuid().'.'.$ext;
                $stored = $file->storeAs(TicketAttachmentSecurity::uploadDirectory($actor).'/cash', $name, ['disk' => 'local', 'visibility' => 'private']);
                if (! is_string($stored)) {
                    $this->reject('Nota tidak dapat disimpan.');
                }
                $path = $stored;
                app(TicketAttachmentSecurity::class)->inspect($path);
                $sha = hash_file('sha256', Storage::disk('local')->path($path));
                if (! $sha || WorkOrderCashEntry::query()->where('evidence_sha256', $sha)->first()) {
                    $this->reject('Bukti pembayaran sudah digunakan atau tidak valid.');
                }
                $entry = $this->create($revision, [
                    'advance_id' => $advanceId, 'kind' => 'spend', 'amount' => $amount,
                    'quantity' => number_format($qty / 1000, 3, '.', ''), 'reference' => $invoice,
                    'vendor' => $vendor, 'invoice_key' => $invoiceKey,
                    'evidence_path' => $path, 'evidence_sha256' => $sha,
                    'actor_id' => $actor->id, 'custodian_id' => $actor->id,
                ], $key);
                $this->audit($ticket, $actor, 'work_order_cash_expense_recorded', $entry->id);

                return $entry;
            });
        } catch (\Throwable $exception) {
            // On rollback, only clean up the unique file created by this attempt.
            // If database reachability is uncertain, preserve the private file for reconciliation.
            if ($path) {
                try {
                    if (! WorkOrderCashEntry::query()->where('evidence_path', $path)->exists()) {
                        Storage::disk('local')->delete($path);
                    }
                } catch (\Throwable) {
                    // Retain private evidence if cleanup cannot be proven safe.
                }
            }
            throw $exception;
        }
    }

    private function assertMovement(WorkOrderProcurementRevision $revision, Collection $rows, User $actor, int $advanceId, int $amount): void
    {
        $advance = $rows->firstWhere('id', $advanceId);
        $balance = $this->project($revision, $rows, false);
        $row = $balance->byAdvance[$advanceId] ?? null;
        if (! $advance || $advance->kind !== 'advance' || $advance->status !== 'confirmed'
            || $advance->custodian_id !== $actor->id || ! $row
            || $amount > $row['outstanding'] - $row['pending_spend'] - $row['pending_return']) {
            $this->reject('Uang belum diterima oleh petugas ini atau saldo tersedia tidak mencukupi.');
        }
    }

    public function returnCash(WorkOrderMaterialOrder $order, User $team, int $revisionId, int $advanceId, mixed $amount, string $reference, string $key): WorkOrderCashEntry
    {
        $amount = $this->idr($amount);
        $reference = $this->text($reference);

        return DB::transaction(function () use ($order, $team, $revisionId, $advanceId, $amount, $reference, $key) {
            [$ticket, , , $revision, $actor] = $this->context($order, $team, $revisionId, 'team');
            $rows = $this->rows($revision, true);
            $this->assertMovement($revision, $rows, $actor, $advanceId, $amount);
            if ($rows->where('kind', 'return')->where('reference', $reference)->isNotEmpty()) {
                $this->reject('Referensi pengembalian sudah digunakan.');
            }
            $entry = $this->create($revision, [
                'advance_id' => $advanceId, 'kind' => 'return', 'amount' => $amount, 'reference' => $reference,
                'actor_id' => $actor->id, 'custodian_id' => $actor->id,
            ], $key);
            $this->audit($ticket, $actor, 'work_order_cash_return_recorded', $entry->id);

            return $entry;
        }, 3);
    }

    public function decide(WorkOrderMaterialOrder $order, User $user, int $revisionId, int $entryId,
        string $role, bool $confirmed, string $reason): void
    {
        $reason = $this->text($reason, 2000, 5);
        DB::transaction(function () use ($order, $user, $revisionId, $entryId, $role, $confirmed, $reason): void {
            [$ticket, , , $revision, $actor] = $this->context($order, $user, $revisionId, $role);
            $rows = $this->rows($revision, true);
            $entry = $rows->firstWhere('id', $entryId);
            if (! $entry || $entry->status !== 'pending' || $entry->actor_id === $actor->id
                || ($entry->kind === 'advance' && ($role !== 'team' || $entry->custodian_id !== $actor->id))
                || ($entry->kind !== 'advance' && $role !== 'staff')) {
                $this->reject('Keputusan tidak diizinkan atau transaksi sudah diputuskan.');
            }
            if ($confirmed && $entry->kind === 'spend') {
                $this->assertEvidence($entry);
            }
            $entry->forceFill([
                'status' => $confirmed ? 'confirmed' : 'rejected',
                'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $reason,
            ])->save();
            $this->project($revision, $this->rows($revision, true), $this->done($revision, true));
            $this->audit($ticket, $actor, $confirmed ? 'work_order_cash_confirmed' : 'work_order_cash_rejected', $entry->id);
        }, 3);
    }

    public function declareDone(WorkOrderMaterialOrder $order, User $team, int $revisionId, string $notes): void
    {
        $notes = $this->text($notes, 2000, 5);
        DB::transaction(function () use ($order, $team, $revisionId, $notes): void {
            [$ticket, , $locked, $revision, $actor] = $this->context($order, $team, $revisionId, 'team');
            $rows = $this->rows($revision, true);
            $balance = $this->project($revision, $rows, false);
            if ($locked->status !== 'ordered' || $this->done($revision, true) || $balance->verifiedSpend < 1
                || $balance->pendingAdvance || $balance->pendingSpend
                || $this->confirmedQuantity($rows) !== $this->milli($revision->quantity)) {
                $this->reject('Semua nota dan jumlah pembelian harus diverifikasi sebelum menyatakan selesai belanja.');
            }
            $record = new WorkOrderCashCompletion;
            $record->forceFill(['revision_id' => $revision->id, 'actor_id' => $actor->id, 'declared_at' => now(), 'notes' => $notes])->save();
            $this->audit($ticket, $actor, 'work_order_cash_purchasing_done', $record->id);
        }, 3);
    }

    /** Invoked under the same ticket/order/revision locks by B's revision and cancellation paths. */
    public function assertRevisionCanChange(WorkOrderProcurementRevision $revision): void
    {
        $rows = $this->rows($revision, true);
        $done = $this->done($revision, true);
        $balance = $this->project($revision, $rows, $done);
        if ($done || $balance->outstanding || $balance->verifiedSpend || $balance->pendingAdvance
            || $balance->pendingSpend || $balance->pendingReturn) {
            $this->reject('Selesaikan komitmen kas sebelum mengubah atau membatalkan pengadaan.');
        }
    }

    public function assertFundingReady(WorkOrderProcurementRevision $revision): void
    {
        $balance = $this->project($revision, $this->rows($revision, true), $this->done($revision, true));
        if ($balance->disbursed < 1 || $balance->outstanding < 1 || $balance->pendingAdvance) {
            $this->reject('Serah terima dana harus dikonfirmasi petugas sebelum pembelian dicatat.');
        }
    }

    /** Called while the ticket is locked; applies only to opt-in new workflow versions. */
    public function assertTicketSettled(Ticket $ticket): void
    {
        if (! $ticket->cashSettlementEnabled()) {
            return;
        }
        foreach ($ticket->materialPurchaseOrders()->orderBy('id')->lockForUpdate()->get() as $order) {
            $revision = $order->revisions()->orderByDesc('version')->lockForUpdate()->first();
            if (in_array($order->status, ['rejected', 'cancelled'], true)) {
                if ($revision) {
                    $this->assertRevisionCanChange($revision);
                }
                continue;
            }
            if ($order->status !== 'ordered' || ! $revision) {
                $this->reject('Pengadaan belum selesai; selesaikan atau batalkan dengan sah.');
            }
            $receipts = $order->receipts()->lockForUpdate()->get();
            if ($receipts->contains(fn ($receipt) => ! $receipt->inspected_at)
                || (int) $receipts->sum(fn ($receipt) => $this->milli($receipt->quantity)) !== $this->milli($order->quantity)) {
                $this->reject('Penerimaan dan QC seluruh kiriman harus tercatat sebelum penutupan.');
            }
            $rows = $this->rows($revision, true);
            $balance = $this->project($revision, $rows, $this->done($revision, true));
            if (! $balance->isSettled() || $balance->verifiedSpend < 1
                || $this->confirmedQuantity($rows) !== $this->milli($revision->quantity)) {
                $this->reject('Penutupan ditolak: masih ada uang sisa, nota tertunda, atau belanja belum selesai.');
            }
        }
    }

    private function readableRevision(WorkOrderMaterialOrder $order, User $actor): ?WorkOrderProcurementRevision
    {
        $order = WorkOrderMaterialOrder::query()->findOrFail($order->id);
        $ticket = $order->ticket()->first();
        $actor = User::query()->find($actor->id);
        $materials = app(WorkOrderMaterialsService::class);
        if (! $ticket || ! $actor || ! in_array($order->status, ['approved', 'ordered'], true)
            || (! $materials->mayUseCash($ticket, $actor, 'staff') && ! $materials->mayUseCash($ticket, $actor, 'team'))) {
            $this->reject('Tidak berwenang membaca pertanggungjawaban kas.');
        }

        return $order->currentRevision()->first();
    }

    public function summary(WorkOrderMaterialOrder $order, User $actor): ?CashSettlement
    {
        $revision = $this->readableRevision($order, $actor);

        return $revision ? $this->project($revision, $this->rows($revision, false), $this->done($revision, false)) : null;
    }

    public function entries(WorkOrderMaterialOrder $order, User $actor): Collection
    {
        $revision = $this->readableRevision($order, $actor);

        return $revision ? $this->rows($revision, false) : collect();
    }

    private function assertEvidence(WorkOrderCashEntry $entry): array
    {
        if (! $entry->evidence_path || ! $entry->evidence_sha256) {
            $this->reject('Bukti pembayaran tidak tersedia.');
        }
        $file = app(TicketAttachmentSecurity::class)->inspect($entry->evidence_path, scan: false);
        if (! hash_equals($entry->evidence_sha256, (string) hash_file('sha256', Storage::disk('local')->path($entry->evidence_path)))) {
            $this->reject('Bukti pembayaran berubah.');
        }

        return $file;
    }

    public function download(WorkOrderMaterialOrder $order, User $actor, int $entryId): StreamedResponse
    {
        return $this->serveEvidence($order, $actor, $entryId, true);
    }

    public function serveEvidence(WorkOrderMaterialOrder $order, User $actor, int $entryId, bool $download): StreamedResponse
    {
        $entry = $this->entries($order, $actor)->firstWhere('id', $entryId);
        if (! $entry || $entry->kind !== 'spend') {
            $this->reject('Nota tidak tersedia.');
        }
        $file = $this->assertEvidence($entry);
        $this->audit($order->ticket, $actor, $download ? 'work_order_cash_receipt_downloaded' : 'work_order_cash_receipt_viewed', $entry->id);

        return Storage::disk('local')->response($entry->evidence_path, 'nota-'.$entry->id.'.'.pathinfo($entry->evidence_path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Type' => $file['mime'], 'Content-Security-Policy' => 'sandbox',
            'X-Frame-Options' => 'SAMEORIGIN', 'Referrer-Policy' => 'no-referrer',
        ], $download ? 'attachment' : 'inline');
    }
}
