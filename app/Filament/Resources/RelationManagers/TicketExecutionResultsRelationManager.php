<?php

namespace App\Filament\Resources\RelationManagers;

use App\Filament\Resources\TicketResource;
use App\Models\Ticket;
use App\Models\WorkOrderExecutionResult;
use App\Services\WorkOrderExecutionService;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class TicketExecutionResultsRelationManager extends RelationManager
{
    protected static string $relationship = 'executionResults';
    protected static ?string $title = 'Hasil Pekerjaan V4';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Ticket && $ownerRecord->executionQcEnabled() && TicketResource::canView($ownerRecord);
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

    public function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn ($query) => $query->with(['submitter', 'decisions.actor']))
            ->defaultSort('version', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('version')->label('Versi'),
                Tables\Columns\TextColumn::make('submitter.name')->label('PIC'),
                Tables\Columns\TextColumn::make('outcome')->label('Hasil')->badge()
                    ->formatStateUsing(fn ($state) => ['complete' => 'Selesai sempurna', 'temporary' => 'Sementara', 'unrepairable' => 'Tidak dapat diperbaiki'][$state] ?? $state),
                Tables\Columns\TextColumn::make('submitted_at')->label('Dikirim')->dateTime(),
                Tables\Columns\TextColumn::make('review_stage')->label('QC')->state(function (WorkOrderExecutionResult $record): string {
                    $stage = app(WorkOrderExecutionService::class)->stage($record, $record->decisions);
                    return $stage ? WorkOrderExecutionService::STAGES[$stage]
                        : ($record->decisions->contains('decision', 'rejected') ? 'Dikembalikan' : 'Lengkap');
                })->badge(),
            ])->headerActions([\App\Filament\Actions\ScopedTableExport::action()])->actions([
                Tables\Actions\Action::make('result_history')->label('Rincian & Pemeriksaan')
                    ->icon('heroicon-o-clipboard-document-list')->modalSubmitAction(false)
                    ->fillForm(fn (WorkOrderExecutionResult $record) => [
                        'diagnosis' => $record->diagnosis, 'actions' => $record->actions,
                        'material' => collect($record->material_snapshot)->map(fn ($line) => $line['name'].' · '. $line['unit'].
                            ' · Diserahkan '.$line['issued'].' · Terpakai '.$line['used'].' · Kembali '.$line['returned'])->implode("\n") ?: 'Tanpa material',
                        'decisions' => $record->decisions->map(fn ($d) => WorkOrderExecutionService::STAGES[$d->stage].' · '.$d->decision.
                            ' · '.($d->actor?->name ?? '#'.$d->actor_id).' · '.$d->decided_at->format('d M Y H:i')."\n".$d->notes)->implode("\n\n") ?: 'Belum diperiksa',
                    ])
                    ->form([
                        Forms\Components\Textarea::make('diagnosis')->label('Diagnosis')->disabled()->dehydrated(false),
                        Forms\Components\Textarea::make('actions')->label('Hasil tindakan')->disabled()->dehydrated(false),
                        Forms\Components\Textarea::make('material')->label('Snapshot pertanggungjawaban material')->rows(5)->disabled()->dehydrated(false),
                        Forms\Components\Textarea::make('decisions')->label('Riwayat pemeriksaan dan pengetahuan')->rows(8)->disabled()->dehydrated(false),
                    ]),
                Tables\Actions\Action::make('export_qc')->label('Ekspor Rincian QC (.xlsx)')->icon('heroicon-o-arrow-down-tray')
                    ->authorize(fn (): bool => static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()))
                    ->action(function (WorkOrderExecutionResult $record) {
                        abort_unless(static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()), 403);
                        return app(\App\Services\DataExchange\XlsxDataFile::class)->download(
                            'qc-hasil-'.$record->id.'.xlsx',
                            ['Versi hasil', 'Tahap', 'Keputusan', 'Pemeriksa', 'Waktu', 'Catatan'],
                            $record->decisions()->with('actor')->get()->map(fn ($decision) => [
                                $record->version, WorkOrderExecutionService::STAGES[$decision->stage] ?? $decision->stage,
                                $decision->decision, $decision->actor?->name, $decision->decided_at?->format('Y-m-d H:i:s'), $decision->notes,
                            ]),
                        );
                    }),
                Tables\Actions\Action::make('proof')->label('Lihat Bukti')->icon('heroicon-o-paper-clip')
                    ->form([
                        Forms\Components\Select::make('attachment')->label('Bukti hasil versi ini')->required()
                            ->options(fn (WorkOrderExecutionResult $record) => collect($record->evidence)->mapWithKeys(fn ($entry, $i) => [$entry['id'] => 'Bukti '.($i + 1)])->all()),
                    ])
                    ->action(function (WorkOrderExecutionResult $record, array $data) {
                        abort_unless(static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()), 403);
                        abort_unless(collect($record->evidence)->contains('id', $data['attachment']), 404);
                        $attachment = $this->getOwnerRecord()->attachments()->where('ticket_comment_id', $record->evidence_comment_id)->findOrFail($data['attachment']);
                        $this->dispatch('file-preview:open', url: $attachment->preview_url, name: $attachment->original_name);
                    }),
            ])->bulkActions([]);
    }
}
