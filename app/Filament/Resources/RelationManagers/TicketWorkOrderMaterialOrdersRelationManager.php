<?php

namespace App\Filament\Resources\RelationManagers;

use App\Filament\Resources\TicketResource;
use App\Models\Ticket;
use App\Models\WorkOrderMaterialOrder;
use App\Models\WorkOrderMaterialReceipt;
use App\Models\WorkOrderProcurementDecision;
use App\Models\WorkOrderProcurementRevision;
use App\Services\WorkOrderMaterialsService;
use App\Services\WorkOrderCashService;
use App\Models\WorkOrderCashEntry;
use Illuminate\Support\Str;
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

    private function mayCash(WorkOrderMaterialOrder $record, string $role, bool $write = true): bool
    {
        $ticket = $this->getOwnerRecord();
        return in_array($record->status, ['approved', 'ordered'], true) && $record->currentRevision !== null
            && app(WorkOrderMaterialsService::class)->mayUseCash($ticket, auth()->user(), $role)
            && (! $write || ($ticket->maintenance?->accepted_at
                && in_array($ticket->status, ['in_progress', 'waiting_parts', 'resolved'], true)));
    }

    private function mayReadCash(WorkOrderMaterialOrder $record): bool
    {
        return $this->mayCash($record, 'staff', false) || $this->mayCash($record, 'team', false);
    }

    private function mayContinueCash(WorkOrderMaterialOrder $record, string $role): bool
    {
        if (! $this->mayCash($record, $role)) {
            return false;
        }
        $balance = app(WorkOrderCashService::class)->summary($record, auth()->user());

        return $balance && ! $balance->purchasingDone
            && ($role !== 'staff' || $balance->availableCap > 0);
    }

    private function cashOptions(WorkOrderMaterialOrder $record, array $kinds, ?string $status = null, ?int $custodian = null): array
    {
        if (! $this->mayReadCash($record)) {
            return [];
        }
        $cash = app(WorkOrderCashService::class);
        // Confirmed advances used in the spending/return forms must still have
        // money available after reserving any transactions awaiting verification.
        $balance = $kinds === ['advance'] && $status === 'confirmed'
            ? $cash->summary($record, auth()->user()) : null;

        return $cash->entries($record, auth()->user())
            ->filter(function (WorkOrderCashEntry $entry) use ($balance): bool {
                if (! $balance) {
                    return true;
                }
                $row = $balance->byAdvance[$entry->id] ?? null;

                return $row && $row['outstanding'] > $row['pending_spend'] + $row['pending_return'];
            })
            ->filter(fn (WorkOrderCashEntry $entry) => in_array($entry->kind, $kinds, true)
                && ($status === null || $entry->status === $status)
                && ($custodian === null || $entry->custodian_id === $custodian))
            ->mapWithKeys(fn (WorkOrderCashEntry $entry) => [
                $entry->id => '#'.$entry->id.' · '.$entry->reference.' · Rp '.number_format($entry->amount, 0, ',', '.').' · '.$entry->status,
            ])->all();
    }

    private function cashForm(WorkOrderMaterialOrder $record): array
    {
        return $this->revisionForm($record) + ['submission_key' => (string) Str::uuid()];
    }

    private function cashSummary(WorkOrderMaterialOrder $record): string
    {
        if (! $this->mayReadCash($record)) {
            return '-';
        }
        $balance = app(WorkOrderCashService::class)->summary($record, auth()->user());
        if (! $balance) {
            return '-';
        }
        $labels = [
            'settled' => 'Selesai', 'outstanding' => 'Uang sisa belum diterima',
            'pending_confirmation' => 'Menunggu konfirmasi', 'awaiting_purchase_completion' => 'Belanja belum dinyatakan selesai',
        ];
        return ($labels[$balance->status] ?? $balance->status).' · Sisa Rp '.number_format($balance->outstanding, 0, ',', '.');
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
            Tables\Columns\TextColumn::make('cash_state')->label('Pertanggungjawaban Kas')
                ->visible(fn () => $this->getOwnerRecord()->cashSettlementEnabled())
                ->getStateUsing(fn (WorkOrderMaterialOrder $record) => $this->cashSummary($record))->wrap(),
            Tables\Columns\TextColumn::make('vendor_name')->label('Pemasok')->placeholder('-'),
            Tables\Columns\TextColumn::make('order_reference')->label('Referensi')->placeholder('-'),
            Tables\Columns\TextColumn::make('receipts_count')->counts('receipts')->label('Kiriman'),
        ])->headerActions([\App\Filament\Actions\ScopedTableExport::action()])->actions([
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
            Tables\Actions\Action::make('export_procurement_detail')->label('Ekspor Rincian Pengadaan & QC')->icon('heroicon-o-arrow-down-tray')
                ->authorize(fn (): bool => static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()))
                ->action(function (WorkOrderMaterialOrder $record) {
                    abort_unless(static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()), 403);
                    $rows = [];
                    if ($this->v4() && app(WorkOrderMaterialsService::class)->mayViewProcurementFinance($this->getOwnerRecord(), auth()->user())) {
                        foreach ($record->revisions()->with('decisions')->orderBy('version')->get() as $revision) {
                            $rows[] = ['Revisi', $revision->version, $revision->quantity, $revision->unit, null,
                                (int) $revision->estimate_idr, $revision->budget_reference, null, null, $revision->specification];
                            foreach ($revision->decisions->sortBy('id') as $decision) {
                                $rows[] = ['Keputusan: '.$decision->stage, $revision->version, null, null, $decision->decision,
                                    null, null, $decision->actor_id, $decision->decided_at->format('Y-m-d H:i:s'), $decision->reason];
                            }
                        }
                    }
                    // The receipt QC history is already visible to all readers of this relation.
                    foreach ($record->receipts()->orderBy('id')->get() as $receipt) {
                        $rows[] = ['Kiriman/QC', $receipt->id, $receipt->quantity, $record->line?->unit,
                            $receipt->status, null, null, null, null,
                            'Jumlah sesuai: '.($receipt->accepted_quantity ?? '-').'. '.($receipt->inspection_notes ?? 'Belum diperiksa')];
                    }

                    return app(\App\Services\DataExchange\XlsxDataFile::class)->download(
                        'rincian-pengadaan-'.$record->id.'.xlsx',
                        ['Jenis catatan', 'Versi/ID', 'Jumlah', 'Satuan', 'Status', 'Estimasi (Rp)', 'Referensi anggaran', 'ID pelaku', 'Waktu', 'Catatan'],
                        $rows,
                    );
                }),
            Tables\Actions\ActionGroup::make([
                Tables\Actions\Action::make('cash_advance')->label('Serahkan Uang Belanja')
                    ->icon('heroicon-o-banknotes')
                    ->visible(fn (WorkOrderMaterialOrder $record) => $this->mayContinueCash($record, 'staff') && $this->getOwnerRecord()->status !== 'resolved')
                    ->fillForm(fn (WorkOrderMaterialOrder $record) => $this->cashForm($record))
                    ->form([
                        Forms\Components\Hidden::make('revision_id')->required(),
                        Forms\Components\Hidden::make('submission_key')->required(),
                        Forms\Components\TextInput::make('amount')->label('Nominal yang diserahkan (Rp)')->required()->regex('/^[1-9][0-9]{0,11}$/D'),
                        Forms\Components\TextInput::make('reference')->label('Referensi serah terima')->required()->minLength(3)->maxLength(200),
                    ])
                    ->modalDescription('Catat serah terima nyata. Petugas yang ditugaskan harus mengonfirmasi penerimaan.')
                    ->action(fn (WorkOrderMaterialOrder $record, array $data) => app(WorkOrderCashService::class)->advance(
                        $record, auth()->user(), (int) $data['revision_id'], $data['amount'], $data['reference'], $data['submission_key'])),
                Tables\Actions\Action::make('cash_acknowledge')->label('Konfirmasi Uang Diterima')
                    ->visible(fn (WorkOrderMaterialOrder $record) => $this->mayCash($record, 'team')
                        && $this->cashOptions($record, ['advance'], 'pending', auth()->id()) !== [])
                    ->fillForm(fn (WorkOrderMaterialOrder $record) => $this->revisionForm($record))
                    ->form([
                        Forms\Components\Hidden::make('revision_id')->required(),
                        Forms\Components\Select::make('entry_id')->label('Serah terima')->required()
                            ->options(fn (WorkOrderMaterialOrder $record) => $this->cashOptions($record, ['advance'], 'pending', auth()->id())),
                        Forms\Components\Radio::make('decision')->label('Keputusan')->options(['confirmed' => 'Uang diterima sesuai nominal', 'rejected' => 'Uang belum diterima / tidak sesuai'])->required(),
                        Forms\Components\Textarea::make('reason')->label('Catatan')->required()->minLength(5)->maxLength(2000),
                    ])
                    ->action(fn (WorkOrderMaterialOrder $record, array $data) => app(WorkOrderCashService::class)->decide(
                        $record, auth()->user(), (int) $data['revision_id'], (int) $data['entry_id'], 'team', $data['decision'] === 'confirmed', $data['reason'])),
                Tables\Actions\Action::make('cash_expense')->label('Catat Belanja dan Unggah Nota')
                    ->icon('heroicon-o-receipt-percent')
                    ->visible(fn (WorkOrderMaterialOrder $record) => $record->status === 'ordered' && $this->mayContinueCash($record, 'team')
                        && $this->cashOptions($record, ['advance'], 'confirmed', auth()->id()) !== [])
                    ->fillForm(fn (WorkOrderMaterialOrder $record) => $this->cashForm($record) + ['vendor' => $record->vendor_name])
                    ->form([
                        Forms\Components\Hidden::make('revision_id')->required(),
                        Forms\Components\Hidden::make('submission_key')->required(),
                        Forms\Components\Select::make('advance_id')->label('Sumber uang belanja')->required()
                            ->options(fn (WorkOrderMaterialOrder $record) => $this->cashOptions($record, ['advance'], 'confirmed', auth()->id())),
                        Forms\Components\TextInput::make('amount')->label('Realisasi belanja (Rp)')->required()->regex('/^[1-9][0-9]{0,11}$/D'),
                        Forms\Components\TextInput::make('quantity')->label('Jumlah material yang dibeli')->required()->numeric()->gt(0),
                        Forms\Components\TextInput::make('vendor')->label('Pemasok')->required()->minLength(2)->maxLength(200),
                        Forms\Components\TextInput::make('invoice')->label('Nomor nota')->required()->minLength(3)->maxLength(200),
                        Forms\Components\FileUpload::make('invoice_file')->label('Bukti pembayaran (JPG, PNG, PDF)')
                            ->storeFiles(false)->maxSize(5120)->acceptedFileTypes(['image/jpeg', 'image/png', 'application/pdf'])->required(),
                    ])
                    ->action(fn (WorkOrderMaterialOrder $record, array $data) => app(WorkOrderCashService::class)->expense(
                        $record, auth()->user(), (int) $data['revision_id'], (int) $data['advance_id'], $data['amount'],
                        $data['quantity'], $data['vendor'], $data['invoice'], $data['invoice_file'], $data['submission_key'])),
                Tables\Actions\Action::make('cash_return')->label('Catat Pengembalian Uang')
                    ->visible(fn (WorkOrderMaterialOrder $record) => $this->mayCash($record, 'team')
                        && $this->cashOptions($record, ['advance'], 'confirmed', auth()->id()) !== [])
                    ->fillForm(fn (WorkOrderMaterialOrder $record) => $this->cashForm($record))
                    ->form([
                        Forms\Components\Hidden::make('revision_id')->required(),
                        Forms\Components\Hidden::make('submission_key')->required(),
                        Forms\Components\Select::make('advance_id')->label('Sumber uang')->required()
                            ->options(fn (WorkOrderMaterialOrder $record) => $this->cashOptions($record, ['advance'], 'confirmed', auth()->id())),
                        Forms\Components\TextInput::make('amount')->label('Uang dikembalikan (Rp)')->required()->regex('/^[1-9][0-9]{0,11}$/D'),
                        Forms\Components\TextInput::make('reference')->label('Referensi pengembalian')->required()->minLength(3)->maxLength(200),
                    ])
                    ->action(fn (WorkOrderMaterialOrder $record, array $data) => app(WorkOrderCashService::class)->returnCash(
                        $record, auth()->user(), (int) $data['revision_id'], (int) $data['advance_id'], $data['amount'], $data['reference'], $data['submission_key'])),
                Tables\Actions\Action::make('cash_verify')->label('Verifikasi Nota / Terima Uang Sisa')
                    ->icon('heroicon-o-clipboard-document-check')
                    ->visible(fn (WorkOrderMaterialOrder $record) => $this->mayCash($record, 'staff')
                        && $this->cashOptions($record, ['spend', 'return'], 'pending') !== [])
                    ->fillForm(fn (WorkOrderMaterialOrder $record) => $this->revisionForm($record))
                    ->form([
                        Forms\Components\Hidden::make('revision_id')->required(),
                        Forms\Components\Select::make('entry_id')->label('Transaksi')->required()
                            ->options(fn (WorkOrderMaterialOrder $record) => $this->cashOptions($record, ['spend', 'return'], 'pending')),
                        Forms\Components\Radio::make('decision')->label('Keputusan')->options(['confirmed' => 'Nota sesuai / uang diterima', 'rejected' => 'Tolak dengan alasan'])->required(),
                        Forms\Components\Textarea::make('reason')->label('Catatan verifikasi')->required()->minLength(5)->maxLength(2000),
                    ])
                    ->modalDescription('Periksa bukti dan spesifikasi material, atau pastikan uang sisa benar-benar diterima sebelum mengonfirmasi.')
                    ->action(fn (WorkOrderMaterialOrder $record, array $data) => app(WorkOrderCashService::class)->decide(
                        $record, auth()->user(), (int) $data['revision_id'], (int) $data['entry_id'], 'staff', $data['decision'] === 'confirmed', $data['reason'])),
                Tables\Actions\Action::make('cash_purchasing_done')->label('Belanja Sudah Selesai')
                    ->visible(fn (WorkOrderMaterialOrder $record) => $record->status === 'ordered' && $this->mayContinueCash($record, 'team'))
                    ->fillForm(fn (WorkOrderMaterialOrder $record) => $this->revisionForm($record))
                    ->form([
                        Forms\Components\Hidden::make('revision_id')->required(),
                        Forms\Components\Textarea::make('notes')->label('Pernyataan tidak ada belanja lanjutan')->required()->minLength(5)->maxLength(2000),
                    ])
                    ->action(fn (WorkOrderMaterialOrder $record, array $data) => app(WorkOrderCashService::class)->declareDone(
                        $record, auth()->user(), (int) $data['revision_id'], $data['notes'])),
                Tables\Actions\Action::make('cash_history')->label('Riwayat dan Saldo Kas')
                    ->visible(fn (WorkOrderMaterialOrder $record) => $this->mayReadCash($record))
                    ->modalSubmitAction(false)
                    ->form([Forms\Components\Textarea::make('history')->label('Rincian transaksi')->rows(14)->disabled()->dehydrated(false)])
                    ->fillForm(function (WorkOrderMaterialOrder $record): array {
                        $cash = app(WorkOrderCashService::class);
                        $b = $cash->summary($record, auth()->user());
                        $rp = fn (int $n) => 'Rp '.number_format($n, 0, ',', '.');
                        $history = $cash->entries($record, auth()->user())->map(fn (WorkOrderCashEntry $entry) =>
                            '#'.$entry->id.' · '.$entry->kind.' · '.$rp($entry->amount).' · '.$entry->reference.' · '.$entry->status.
                            ' · Pemegang #'.$entry->custodian_id.' · '.$entry->recorded_at->format('Y-m-d H:i').
                            ($entry->decided_by ? ' · Konfirmasi #'.$entry->decided_by.' · '.$entry->decision_note : ''))->implode("\n");
                        return ['history' => 'Plafon '.$rp($b->approvedCap)."\n".'Uang diterima '.$rp($b->disbursed).
                            ' · Belanja terverifikasi '.$rp($b->verifiedSpend).' · Kembali '.$rp($b->confirmedReturns).
                            "\n".'Sisa '.$rp($b->outstanding).' · Menunggu penerimaan '.$rp($b->pendingAdvance).
                            ' · Nota tertunda '.$rp($b->pendingSpend).' · Pengembalian tertunda '.$rp($b->pendingReturn).
                            "\n\n".$history];
                    }),
                Tables\Actions\Action::make('export_cash')->label('Ekspor Riwayat Kas (.xlsx)')->icon('heroicon-o-arrow-down-tray')
                    ->authorize(fn (WorkOrderMaterialOrder $record) => $this->mayReadCash($record))
                    ->action(function (WorkOrderMaterialOrder $record) {
                        abort_unless(static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass())
                            && $this->mayReadCash($record), 403);
                        $entries = app(WorkOrderCashService::class)->entries($record, auth()->user());
                        return app(\App\Services\DataExchange\XlsxDataFile::class)->download(
                            'kas-material-'.$record->id.'.xlsx',
                            ['ID', 'Jenis', 'Jumlah (Rp)', 'Referensi', 'Status', 'ID pemegang', 'Waktu dicatat', 'ID pemeriksa', 'Catatan pemeriksaan'],
                            $entries->map(fn (WorkOrderCashEntry $entry) => [$entry->id, $entry->kind, $entry->amount, $entry->reference,
                                $entry->status, $entry->custodian_id, $entry->recorded_at->format('Y-m-d H:i:s'), $entry->decided_by, $entry->decision_note]),
                        );
                    }),
                Tables\Actions\Action::make('cash_download_invoice')->label('Lihat Nota')
                    ->visible(fn (WorkOrderMaterialOrder $record) => $this->mayReadCash($record) && $this->cashOptions($record, ['spend']) !== [])
                    ->form([
                        Forms\Components\Select::make('entry_id')->label('Nota')->required()
                            ->options(fn (WorkOrderMaterialOrder $record) => $this->cashOptions($record, ['spend'])),
                    ])
                    ->action(function (WorkOrderMaterialOrder $record, array $data): void {
                        abort_unless($this->mayReadCash($record)
                            && array_key_exists((int) $data['entry_id'], $this->cashOptions($record, ['spend'])), 404);
                        $this->dispatch('file-preview:open', url: route('files.cash', ['order' => $record->id, 'entry' => $data['entry_id']]), name: 'Nota pembelian');
                    }),
            ])->label('Kas Belanja')->button()->icon('heroicon-o-banknotes')
                ->visible(fn (WorkOrderMaterialOrder $record) => $this->mayReadCash($record)),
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
