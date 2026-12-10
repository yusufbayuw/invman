<?php

namespace App\Filament\Resources\RelationManagers;

use App\Filament\Resources\TicketResource;
use App\Models\Ticket;
use App\Models\WorkOrderMaterialLine;
use App\Services\WorkOrderMaterialsService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class TicketWorkOrderMaterialsRelationManager extends RelationManager
{
    protected static string $relationship = 'workOrderMaterials';
    protected static ?string $title = 'Kebutuhan Material';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Ticket && $ownerRecord->usesAdvancedWorkflow() && $ownerRecord->maintenance !== null
            && TicketResource::canView($ownerRecord);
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

    private function mayManage(bool $manager = false): bool
    {
        return app(WorkOrderMaterialsService::class)->mayManage($this->getOwnerRecord(), auth()->user(), $manager);
    }

    private function v4(): bool
    {
        return $this->getOwnerRecord()->procurement_workflow_id !== null;
    }

    private function nextAction(): string
    {
        if (! $this->v4()) {
            return 'Jumlah stok dikonfirmasi manual oleh petugas, tidak mengubah stok inventaris secara otomatis. '.
                'Pembelian, QC dan penyerahan material dicatat terpisah.';
        }

        return $this->getOwnerRecord()->procurementTitles()
            ? 'Tim mencatat kebutuhan. Staf mengonfirmasi sumber dan jumlah stok sebelum tim mengajukan kekurangan.'
            : 'Konfigurasi pengadaan V4 pada snapshot tiket belum lengkap. Hubungi administrator.';
    }

    private function executionEnabled(): bool
    {
        return $this->getOwnerRecord()->executionQcEnabled();
    }

    private function dispositionAction(string $kind, string $label): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('execution_material_'.$kind)->label($label)
            ->icon($kind === 'use' ? 'heroicon-o-wrench' : 'heroicon-o-arrow-uturn-left')
            ->visible(fn (WorkOrderMaterialLine $record) => $this->executionEnabled()
                && app(\App\Services\WorkOrderExecutionService::class)->mayWork($this->getOwnerRecord(), auth()->user())
                && (float) app(\App\Services\WorkOrderExecutionService::class)->materialSummary($record)['available'] > 0)
            ->fillForm(fn () => [
                'execution_version' => app(\App\Services\WorkOrderExecutionService::class)->version($this->getOwnerRecord()),
                'submission_key' => (string) \Illuminate\Support\Str::uuid(),
            ])
            ->form([
                Forms\Components\Hidden::make('execution_version')->required(),
                Forms\Components\Hidden::make('submission_key')->required(),
                Forms\Components\TextInput::make('quantity')->label('Jumlah')->required()->numeric()->gt(0),
                Forms\Components\TextInput::make('destination')->label('Lokasi / penerima pengembalian')
                    ->visible($kind === 'return')->required($kind === 'return')->maxLength(200),
                Forms\Components\Textarea::make('notes')->label('Keterangan')->required()->minLength(5)->maxLength(2000),
            ])
            ->action(fn (WorkOrderMaterialLine $record, array $data) => app(\App\Services\WorkOrderExecutionService::class)->recordMaterial(
                $record, auth()->user(), (int) $data['execution_version'], $kind, $data['quantity'],
                $data['notes'], $data['destination'] ?? null, $data['submission_key']));
    }

    public function table(Table $table): Table
    {
        return $table->description(fn (): string => $this->nextAction())->columns([
            Tables\Columns\TextColumn::make('name')->label('Material')->searchable()
                ->description(fn (WorkOrderMaterialLine $record) => 'Satuan: '.$record->unit),
            Tables\Columns\TextColumn::make('required_quantity')->label('Butuh')->numeric(decimalPlaces: 3),
            Tables\Columns\TextColumn::make('stock_allocated_quantity')->label('Stok dialokasikan')->numeric(decimalPlaces: 3),
            Tables\Columns\TextColumn::make('stock_source')->label('Sumber stok fisik')->visible(fn () => $this->v4())->placeholder('Belum dikonfirmasi'),
            Tables\Columns\TextColumn::make('ready')->label('Lolos & tersedia')
                ->state(fn (WorkOrderMaterialLine $record) => app(WorkOrderMaterialsService::class)->summary($record)['ready']),
            Tables\Columns\TextColumn::make('shortage')->label('Kurang')
                ->state(fn (WorkOrderMaterialLine $record) => app(WorkOrderMaterialsService::class)->summary($record)['shortage'])
                ->badge()->color(fn ($state) => (float) $state > 0 ? 'warning' : 'success'),
            Tables\Columns\TextColumn::make('issued_quantity')->label('Diserahkan')->numeric(decimalPlaces: 3),
            Tables\Columns\TextColumn::make('used_quantity')->label('Terpakai')
                ->visible(fn () => $this->executionEnabled())
                ->state(fn (WorkOrderMaterialLine $record) => app(\App\Services\WorkOrderExecutionService::class)->materialSummary($record)['used']),
            Tables\Columns\TextColumn::make('returned_quantity')->label('Kembali terkonfirmasi')
                ->visible(fn () => $this->executionEnabled())
                ->state(fn (WorkOrderMaterialLine $record) => app(\App\Services\WorkOrderExecutionService::class)->materialSummary($record)['returned']),
            Tables\Columns\TextColumn::make('unaccounted_quantity')->label('Belum dipertanggungjawabkan')
                ->visible(fn () => $this->executionEnabled())
                ->state(fn (WorkOrderMaterialLine $record) => app(\App\Services\WorkOrderExecutionService::class)->materialSummary($record)['unaccounted'])
                ->badge()->color(fn ($state) => (float) $state > 0 ? 'warning' : 'success'),
        ])->emptyStateHeading(fn (): string => $this->getOwnerRecord()->no_material_at
            ? 'Tim mengonfirmasi pekerjaan tanpa material'
            : 'Belum ada catatan kebutuhan material')
        ->headerActions([
                \App\Filament\Actions\ScopedTableExport::action(),
            Tables\Actions\Action::make('no_material')->label('Tidak Perlu Material')
                ->visible(fn (): bool => $this->v4() && $this->mayManage() && ! $this->getOwnerRecord()->no_material_at
                    && ! $this->getOwnerRecord()->workOrderMaterials()->exists())
                ->requiresConfirmation()
                ->action(fn () => app(WorkOrderMaterialsService::class)->declareNoMaterial($this->getOwnerRecord(), auth()->user())),
            Tables\Actions\Action::make('add_requirement')->label('Tambah Kebutuhan')
                ->icon('heroicon-o-plus')->visible(fn () => $this->mayManage())
                ->form([
                    Forms\Components\TextInput::make('name')->label('Nama material')->required()->maxLength(200),
                    Forms\Components\TextInput::make('quantity')->label('Jumlah diperlukan')->required()->numeric()->gt(0),
                    Forms\Components\TextInput::make('unit')->label('Satuan')->default('pcs')->required()->maxLength(25),
                ])
                ->action(function (array $data): void {
                    app(WorkOrderMaterialsService::class)->addRequirement(
                        $this->getOwnerRecord(), auth()->user(), $data['name'], $data['unit'], $data['quantity'],
                    );
                    Notification::make()->title('Kebutuhan material dicatat')->success()->send();
                }),
        ])->actions([
            Tables\Actions\Action::make('allocate_stock')->label('Konfirmasi Stok')
                ->icon('heroicon-o-cube')->visible(fn (): bool => $this->mayManage(true))
                ->fillForm(fn (WorkOrderMaterialLine $record): array => $this->v4()
                    ? ['quantity' => $record->stock_allocated_quantity, 'source' => $record->stock_source] : [])
                ->form([
                    Forms\Components\TextInput::make('quantity')->label('Jumlah stok fisik yang dialokasikan')
                        ->helperText(fn (): string => $this->v4() ? 'Isi total stok teralokasi untuk baris ini. Gunakan 0 jika sumber telah diperiksa dan stok kosong.' : 'Cek stok secara fisik sebelum alokasi.')
                        ->required()->numeric()->minValue(fn (): float => $this->v4() ? 0 : 0.001),
                    Forms\Components\TextInput::make('source')->label('Sumber stok fisik')
                        ->visible(fn () => $this->v4())->required(fn () => $this->v4())->minLength(3)->maxLength(200),
                ])
                ->action(fn (WorkOrderMaterialLine $record, array $data) =>
                    app(WorkOrderMaterialsService::class)->allocateStock($record, auth()->user(), $data['quantity'], $data['source'] ?? null)),
            Tables\Actions\Action::make('request_purchase')->label('Ajukan Pembelian')
                ->icon('heroicon-o-shopping-cart')->color('warning')->visible(fn (): bool => ! $this->v4() && $this->mayManage())
                ->form([
                    Forms\Components\TextInput::make('quantity')->label('Jumlah dibeli')->required()->numeric()->gt(0),
                    Forms\Components\Textarea::make('reason')->label('Alasan kebutuhan')->required()->minLength(5),
                ])
                ->action(fn (WorkOrderMaterialLine $record, array $data) =>
                    app(WorkOrderMaterialsService::class)->requestPurchase($record, auth()->user(), $data['quantity'], $data['reason']))
                ->after(fn () => $this->dispatch('ticket-material-changed')),
            Tables\Actions\Action::make('submit_shortage')->label('Ajukan Kekurangan')
                ->icon('heroicon-o-shopping-cart')->color('warning')
                ->visible(fn (WorkOrderMaterialLine $record): bool => $this->v4() && $this->mayManage()
                    && $record->stock_confirmed_at && (float) app(WorkOrderMaterialsService::class)->summary($record)['shortage'] > 0)
                ->fillForm(fn (): array => ['submission_key' => (string) Str::uuid()])
                ->form([
                    Forms\Components\Hidden::make('submission_key')->required(),
                    Forms\Components\TextInput::make('quantity')->label('Jumlah yang diajukan')->required()->numeric()->gt(0),
                    Forms\Components\Textarea::make('reason')->label('Alasan kebutuhan')->required()->minLength(5)->maxLength(2000),
                ])
                ->action(fn (WorkOrderMaterialLine $record, array $data) => app(WorkOrderMaterialsService::class)
                    ->submitShortage($record, auth()->user(), $data['quantity'], $data['reason'], $data['submission_key']))
                ->after(fn () => $this->dispatch('ticket-material-changed')),
            Tables\Actions\ActionGroup::make([
                $this->dispositionAction('use', 'Catat Material Terpakai'),
                $this->dispositionAction('return', 'Kembalikan Sisa Material'),
                Tables\Actions\Action::make('confirm_execution_return')->label('Periksa Pengembalian')
                    ->visible(fn (WorkOrderMaterialLine $record) => $this->executionEnabled()
                        && app(\App\Services\WorkOrderExecutionService::class)->mayReconcile($this->getOwnerRecord(), auth()->user())
                        && $record->dispositions()->where('kind', 'return')->where('status', 'pending')->exists())
                    ->form([
                        Forms\Components\Select::make('entry_id')->label('Serah terima yang diperiksa')->required()
                            ->options(fn (WorkOrderMaterialLine $record) => $record->dispositions()->where('kind', 'return')
                                ->where('status', 'pending')->get()->mapWithKeys(fn ($row) => [
                                    $row->id => '#'.$row->id.' · '.$row->quantity.' '.$record->unit.' · '.$row->destination,
                                ])->all()),
                        Forms\Components\Radio::make('decision')->label('Keputusan')->options(['confirmed' => 'Sisa material diterima', 'rejected' => 'Belum diterima / tidak sesuai'])->required(),
                        Forms\Components\Textarea::make('notes')->label('Catatan pemeriksaan')->required()->minLength(5)->maxLength(2000),
                    ])
                    ->action(fn (WorkOrderMaterialLine $record, array $data) => app(\App\Services\WorkOrderExecutionService::class)->decideReturn(
                        $record, auth()->user(), (int) $data['entry_id'], $data['decision'] === 'confirmed', $data['notes'])),
                Tables\Actions\Action::make('execution_material_history')->label('Riwayat Pemakaian & Pengembalian')
                    ->modalSubmitAction(false)
                    ->fillForm(fn (WorkOrderMaterialLine $record) => ['history' => $record->dispositions()->orderBy('id')->get()
                        ->map(fn ($row) => 'Siklus '.$row->attempt.' · '.$row->kind.' · '.$row->quantity.' '.$record->unit.' · '.$row->status.
                            ' · PIC #'.$row->actor_id.' · '.$row->recorded_at->format('d M Y H:i')."\n".$row->notes.
                            ($row->destination ? ' · Tujuan: '.$row->destination : '').
                            ($row->decided_by ? "\n".'Staf #'.$row->decided_by.' · '.$row->decision_notes : ''))->implode("\n\n") ?: 'Belum ada catatan'])
                    ->form([Forms\Components\Textarea::make('history')->label('Riwayat material')->rows(12)->disabled()->dehydrated(false)]),
            ])->label('Pemakaian Material')->button()->icon('heroicon-o-clipboard-document-list')->visible(fn () => $this->executionEnabled()),
            Tables\Actions\Action::make('issue')->label('Serahkan ke Petugas')
                ->icon('heroicon-o-arrow-right-circle')->color('success')
                ->visible(fn (WorkOrderMaterialLine $record): bool => $this->mayManage(true)
                    && (float) app(WorkOrderMaterialsService::class)->summary($record)['ready']
                        > (float) $record->issued_quantity)
                ->form([
                    Forms\Components\TextInput::make('quantity')->label('Jumlah diserahkan')->required()->numeric()->gt(0),
                ])
                ->action(fn (WorkOrderMaterialLine $record, array $data) =>
                    app(WorkOrderMaterialsService::class)->issue($record, auth()->user(), $data['quantity'])),
        ])->bulkActions([]);
    }
}
