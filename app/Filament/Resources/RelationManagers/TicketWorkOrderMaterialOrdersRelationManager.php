<?php

namespace App\Filament\Resources\RelationManagers;

use App\Filament\Resources\TicketResource;
use App\Models\Ticket;
use App\Models\WorkOrderMaterialOrder;
use App\Models\WorkOrderMaterialReceipt;
use App\Models\WorkOrderProcurementDecision;
use App\Models\WorkOrderProcurementRevision;
use App\Services\WorkOrderMaterialsService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class TicketWorkOrderMaterialOrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'materialPurchaseOrders';
    protected static ?string $title = 'Pembelian dan Pemeriksaan Material';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Ticket && $ownerRecord->usesAdvancedWorkflow() && $ownerRecord->maintenance !== null
            && TicketResource::canView($ownerRecord)
            && ($ownerRecord->procurement_workflow_id === null
                || app(WorkOrderMaterialsService::class)->mayViewProcurement($ownerRecord, auth()->user()));
    }

    public function mount(): void
    {
        abort_unless(static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()), 403);
        parent::mount();
    }

    public function hydrate(): void
    {
        abort_unless(static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()), 403);
    }

    private function mayManage(): bool
    {
        return app(WorkOrderMaterialsService::class)->mayManage($this->getOwnerRecord(), auth()->user(), true);
    }

    private function v4(): bool
    {
        return $this->getOwnerRecord()->procurement_workflow_id !== null;
    }

    private function revisionForm(WorkOrderMaterialOrder $record): array
    {
        return ['revision_id' => $record->currentRevision?->id];
    }

    private function procurementStage(WorkOrderMaterialOrder $order): string
    {
        if ($order->status !== 'ordered') {
            return WorkOrderMaterialOrder::PROCUREMENT_STAGES[$order->status] ?? $order->status;
        }
        if ($order->receipts->contains('status', 'pending')) {
            return 'QC: periksa kiriman';
        }
        if ((float) $order->receipts->sum('quantity') < (float) $order->quantity) {
            return 'Staf: catat penerimaan';
        }

        return $order->receipts->every(fn (WorkOrderMaterialReceipt $receipt): bool => $receipt->status === 'accepted')
            ? 'Barang lolos QC' : 'QC selesai · ada barang ditolak';
    }

    public function table(Table $table): Table
    {
        return $table->description(
            'Penerimaan tidak otomatis menjadi stok siap pakai. Pemeriksa harus berbeda dari petugas penerima.'
        )->modifyQueryUsing(fn ($query) => $this->v4() ? $query->with(['line', 'currentRevision', 'receipts']) : $query)
        ->columns([
            Tables\Columns\TextColumn::make('id')->label('Permintaan')->sortable(),
            Tables\Columns\TextColumn::make('line.name')->label('Material'),
            Tables\Columns\TextColumn::make('quantity')->label('Jumlah')->numeric(decimalPlaces: 3)
                ->description(fn (WorkOrderMaterialOrder $record) => $record->line?->unit),
            Tables\Columns\TextColumn::make('status')->label('Tahap')->badge()
                ->formatStateUsing(fn (string $state, WorkOrderMaterialOrder $record) => $this->v4() ? $this->procurementStage($record) : match ($state) {
                    'requested' => 'Menunggu persetujuan',
                    'approved' => 'Disetujui',
                    'ordered' => 'Dipesan',
                    'rejected' => 'Ditolak',
                    default => $state,
                }),
            Tables\Columns\TextColumn::make('currentRevision.version')->label('Versi')->visible(fn () => $this->v4())->placeholder('-'),
            Tables\Columns\TextColumn::make('currentRevision.estimate_idr')->label('Estimasi (Rp)')
                ->visible(fn () => $this->v4() && $this->mayManage())->placeholder('-'),
            Tables\Columns\TextColumn::make('vendor_name')->label('Pemasok')->placeholder('-'),
            Tables\Columns\TextColumn::make('order_reference')->label('Referensi')->placeholder('-'),
            Tables\Columns\TextColumn::make('receipts_count')->counts('receipts')->label('Kiriman'),
        ])->actions([
            Tables\Actions\Action::make('approve_purchase')->label('Setujui')
                ->icon('heroicon-o-check')->color('success')
                ->visible(fn (WorkOrderMaterialOrder $record): bool => ! $this->v4() && $this->mayManage()
                    && $record->status === 'requested' && $record->requested_by !== auth()->id())
                ->form([
                    Forms\Components\Textarea::make('notes')->label('Catatan')->required()->minLength(5),
                ])
                ->action(fn (WorkOrderMaterialOrder $record, array $data) =>
                    app(WorkOrderMaterialsService::class)->approvePurchase($record, auth()->user(), true, $data['notes'])),
            Tables\Actions\Action::make('reject_purchase')->label('Tolak')
                ->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn (WorkOrderMaterialOrder $record): bool => ! $this->v4() && $this->mayManage()
                    && $record->status === 'requested' && $record->requested_by !== auth()->id())
                ->form([
                    Forms\Components\Textarea::make('notes')->label('Alasan penolakan')->required()->minLength(5),
                ])
                ->action(fn (WorkOrderMaterialOrder $record, array $data) =>
                    app(WorkOrderMaterialsService::class)->approvePurchase($record, auth()->user(), false, $data['notes'])),
            Tables\Actions\Action::make('place_order')->label('Catat Pembelian')
                ->icon('heroicon-o-shopping-bag')->color('primary')
                ->visible(fn (WorkOrderMaterialOrder $record): bool => ! $this->v4() && $this->mayManage()
                    && $record->status === 'approved')
                ->form([
                    Forms\Components\TextInput::make('vendor')->label('Pemasok')->required()->maxLength(200),
                    Forms\Components\TextInput::make('reference')->label('Referensi pesanan/nota')->required()->maxLength(200),
                    Forms\Components\TextInput::make('amount')->label('Nominal rupiah')
                        ->required()->regex('/^(0|[1-9][0-9]{0,11})$/D'),
                ])
                ->action(fn (WorkOrderMaterialOrder $record, array $data) =>
                    app(WorkOrderMaterialsService::class)->placeOrder($record, auth()->user(),
                        $data['vendor'], $data['reference'], $data['amount'])),
            Tables\Actions\Action::make('review_shortage')->label('Tinjau Pengadaan')
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (WorkOrderMaterialOrder $record): bool => $this->v4() && $this->mayManage()
                    && in_array($record->status, ['staff_review', 'revision_requested', 'approved'], true))
                ->fillForm(fn (WorkOrderMaterialOrder $record): array => $this->revisionForm($record) + [
                    'quantity' => $record->quantity, 'specification' => $record->currentRevision?->specification,
                    'estimate' => $record->currentRevision?->estimate_idr, 'budget' => $record->currentRevision?->budget_reference,
                    'return_reason' => $record->status === 'revision_requested'
                        ? $record->currentRevision?->decisions()->where('decision', 'revise')->value('reason') : null,
                ])
                ->modalDescription(fn (WorkOrderMaterialOrder $record): string => 'Jumlah pengajuan tim: '.$record->requested_quantity.
                    ' '.$record->line->unit.' · '.$record->reason)
                ->form([
                    Forms\Components\Hidden::make('revision_id'),
                    Forms\Components\Textarea::make('return_reason')->label('Alasan dikembalikan')
                        ->visible(fn (WorkOrderMaterialOrder $record): bool => $record->status === 'revision_requested')
                        ->disabled()->dehydrated(false),
                    Forms\Components\TextInput::make('quantity')->label('Jumlah yang ditinjau')->required()->numeric()->gt(0),
                    Forms\Components\Textarea::make('specification')->label('Spesifikasi material')->required()->minLength(5)->maxLength(2000),
                    Forms\Components\TextInput::make('estimate')->label('Estimasi total rupiah')->required()->regex('/^[1-9][0-9]{0,11}$/D'),
                    Forms\Components\TextInput::make('budget')->label('Referensi anggaran')->required()->minLength(3)->maxLength(200),
                    Forms\Components\Textarea::make('notes')->label('Catatan tinjauan atau alasan perubahan')->required()->minLength(5)->maxLength(2000),
                ])
                ->action(fn (WorkOrderMaterialOrder $record, array $data) => app(WorkOrderMaterialsService::class)->reviewShortage(
                    $record, auth()->user(), filled($data['revision_id'] ?? null) ? (int) $data['revision_id'] : null,
                    $data['quantity'], $data['specification'], $data['estimate'], $data['budget'], $data['notes'],
                )),
            Tables\Actions\Action::make('place_procurement_order')->label('Catat Pembelian V4')
                ->icon('heroicon-o-shopping-bag')
                ->visible(fn (WorkOrderMaterialOrder $record): bool => $this->v4() && $this->mayManage() && $record->status === 'approved')
                ->fillForm(fn (WorkOrderMaterialOrder $record): array => $this->revisionForm($record) + [
                    'amount' => $record->currentRevision?->estimate_idr,
                    'approved_material' => $record->currentRevision?->quantity.' '.$record->currentRevision?->unit.
                        ' · '.$record->currentRevision?->material_name."\n".$record->currentRevision?->specification.
                        "\n".'Anggaran: '.$record->currentRevision?->budget_reference,
                ])
                ->modalDescription(fn (WorkOrderMaterialOrder $record): string => 'Gunakan jumlah, spesifikasi, dan nominal pada versi '.
                    $record->currentRevision?->version.' yang telah disetujui. Perubahan memerlukan tinjauan dan persetujuan ulang.')
                ->form([
                    Forms\Components\Hidden::make('revision_id')->required(),
                    Forms\Components\Textarea::make('approved_material')->label('Rincian yang disetujui')->disabled()->dehydrated(false),
                    Forms\Components\TextInput::make('vendor')->label('Pemasok')->required()->minLength(2)->maxLength(200),
                    Forms\Components\TextInput::make('reference')->label('Referensi pesanan/nota')->required()->minLength(3)->maxLength(200),
                    Forms\Components\TextInput::make('amount')->label('Nominal disetujui (Rp)')->readOnly()->required(),
                ])
                ->action(fn (WorkOrderMaterialOrder $record, array $data) => app(WorkOrderMaterialsService::class)->placeProcurementOrder(
                    $record, auth()->user(), (int) $data['revision_id'], $data['vendor'], $data['reference'], $data['amount'],
                )),
            Tables\Actions\Action::make('cancel_procurement')->label('Batalkan Pengajuan')
                ->color('danger')->icon('heroicon-o-x-circle')
                ->visible(fn (WorkOrderMaterialOrder $record): bool => $this->v4() && $this->mayManage()
                    && in_array($record->status, ['staff_review', 'supervisor_review', 'manager_review', 'revision_requested', 'approved'], true))
                ->fillForm(fn (WorkOrderMaterialOrder $record): array => $this->revisionForm($record))
                ->form([
                    Forms\Components\Hidden::make('revision_id'),
                    Forms\Components\Textarea::make('reason')->label('Alasan pembatalan')->required()->minLength(5)->maxLength(2000),
                ])
                ->action(fn (WorkOrderMaterialOrder $record, array $data) => app(WorkOrderMaterialsService::class)->cancelProcurement(
                    $record, auth()->user(), filled($data['revision_id'] ?? null) ? (int) $data['revision_id'] : null, $data['reason'],
                )),
            Tables\Actions\Action::make('procurement_history')->label('Riwayat Pengadaan')
                ->icon('heroicon-o-queue-list')
                ->visible(fn (WorkOrderMaterialOrder $record): bool => $this->v4() && $record->currentRevision !== null
                    && app(WorkOrderMaterialsService::class)->mayViewProcurementFinance($this->getOwnerRecord(), auth()->user()))
                ->modalSubmitAction(false)
                ->form([
                    Forms\Components\Textarea::make('history')->label('Versi dan keputusan')->rows(10)->disabled()->dehydrated(false),
                ])
                ->fillForm(fn (WorkOrderMaterialOrder $record): array => [
                    'history' => $record->revisions()->with('decisions')->orderByDesc('version')->get()
                        ->map(fn (WorkOrderProcurementRevision $revision): string =>
                            'v'.$revision->version.' · '.$revision->quantity.' '.$revision->unit.' · '.$revision->specification.
                            ' · Rp '.$revision->estimate_idr.' · '.$revision->budget_reference."\n".
                            $revision->decisions->sortBy('id')->map(fn (WorkOrderProcurementDecision $decision): string =>
                                $decision->stage.' · '.$decision->decision.' · #'.$decision->actor_id.' · '.
                                $decision->decided_at->format('Y-m-d H:i:s T').' · '.$decision->reason)->implode("\n"))
                        ->implode("\n\n"),
                ]),
            Tables\Actions\Action::make('receive')->label('Terima Barang')
                ->icon('heroicon-o-inbox-arrow-down')->color('info')
                ->visible(fn (WorkOrderMaterialOrder $record): bool => $this->mayManage()
                    && $record->status === 'ordered'
                    && (! $this->v4() || (float) $record->receipts->sum('quantity') < (float) $record->quantity))
                ->form([
                    Forms\Components\TextInput::make('quantity')->label('Jumlah datang')->required()->numeric()->gt(0),
                    Forms\Components\TextInput::make('reference')->label('Surat jalan/bukti')->required()->minLength(3),
                ])
                ->action(fn (WorkOrderMaterialOrder $record, array $data) =>
                    app(WorkOrderMaterialsService::class)->receive($record, auth()->user(), $data['quantity'], $data['reference'])),
            Tables\Actions\Action::make('inspect')->label('Periksa Kesesuaian')
                ->icon('heroicon-o-clipboard-document-check')->color('success')
                ->visible(fn (WorkOrderMaterialOrder $record): bool => $this->mayManage()
                    && $record->receipts()->where('status', 'pending')
                        ->where('received_by', '!=', auth()->id())->exists())
                ->form([
                    Forms\Components\Select::make('receipt_id')->label('Kiriman yang diperiksa')
                        ->options(fn (WorkOrderMaterialOrder $record): array => $record->receipts()
                            ->where('status', 'pending')->where('received_by', '!=', auth()->id())->get()
                            ->mapWithKeys(fn (WorkOrderMaterialReceipt $receipt) => [
                                $receipt->id => '#'.$receipt->id.' · '.$receipt->quantity.' '.$record->line->unit.' · '.$receipt->reference,
                            ])->all())->required(),
                    Forms\Components\TextInput::make('accepted')->label('Jumlah sesuai (0 jika ditolak)')
                        ->required()->numeric()->minValue(0),
                    Forms\Components\Textarea::make('notes')->label('Hasil pemeriksaan')->required()->minLength(5),
                ])
                ->action(function (WorkOrderMaterialOrder $record, array $data): void {
                    $receipt = $record->receipts()->findOrFail($data['receipt_id']);
                    app(WorkOrderMaterialsService::class)->inspect($receipt, auth()->user(),
                        $data['accepted'], $data['notes']);
                    Notification::make()->title('Pemeriksaan material tersimpan')->success()->send();
                }),
            Tables\Actions\Action::make('history')->label('Riwayat QC')
                ->icon('heroicon-o-queue-list')
                ->form([
                    Forms\Components\Placeholder::make('history')->label('Kiriman dan hasil pemeriksaan')
                        ->content(fn (WorkOrderMaterialOrder $record): string => $record->receipts
                            ->map(fn (WorkOrderMaterialReceipt $receipt): string =>
                                '#'.$receipt->id.' · '.$receipt->quantity.' · '.$receipt->status.
                                ' · sesuai: '.($receipt->accepted_quantity ?? '-').' · '.
                                ($receipt->inspection_notes ?? 'Belum diperiksa'))
                            ->implode("\n") ?: 'Belum ada kiriman'),
                ]),
        ])->bulkActions([]);
    }
}
