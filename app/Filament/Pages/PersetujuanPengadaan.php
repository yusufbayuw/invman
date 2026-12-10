<?php

namespace App\Filament\Pages;

use App\Models\WorkOrderMaterialOrder;
use App\Services\WorkOrderMaterialsService;
use Filament\Forms;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class PersetujuanPengadaan extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-shopping-cart';
    protected static ?string $navigationGroup = 'Laporan & Perbaikan';
    protected static ?string $title = 'Persetujuan Pengadaan Material';
    protected static string $view = 'filament.pages.persetujuan-pengadaan';

    public static function canAccess(): bool
    {
        return app(WorkOrderMaterialsService::class)->procurementInbox(auth()->user())->exists();
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function table(Table $table): Table
    {
        return $table->query(app(WorkOrderMaterialsService::class)->procurementInbox(auth()->user())
            ->with(['ticket:id,number', 'currentRevision']))
            ->defaultSort('id')
            ->headerActions([\App\Filament\Actions\ScopedTableExport::action()])
            ->columns([
                Tables\Columns\TextColumn::make('ticket.number')->label('Tiket'),
                Tables\Columns\TextColumn::make('id')->label('Permintaan'),
                Tables\Columns\TextColumn::make('currentRevision.version')->label('Versi'),
                Tables\Columns\TextColumn::make('currentRevision.material_name')->label('Material'),
                Tables\Columns\TextColumn::make('currentRevision.quantity')->label('Jumlah')
                    ->description(fn (WorkOrderMaterialOrder $record): string => $record->currentRevision->unit),
                Tables\Columns\TextColumn::make('currentRevision.estimate_idr')->label('Estimasi (Rp)'),
                Tables\Columns\TextColumn::make('currentRevision.budget_reference')->label('Referensi anggaran')->wrap(),
                Tables\Columns\TextColumn::make('status')->label('Tahap')->badge()
                    ->formatStateUsing(fn (string $state): string => WorkOrderMaterialOrder::PROCUREMENT_STAGES[$state]),
            ])
            ->actions([
                $this->decisionAction('supervisor', 'Keputusan Supervisor'),
                $this->decisionAction('manager', 'Keputusan Manajer'),
            ]);
    }

    private function decisionAction(string $stage, string $label): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('decide_'.$stage)->label($label)->icon('heroicon-o-clipboard-document-check')
            ->visible(fn (WorkOrderMaterialOrder $record): bool => $record->status === $stage.'_review')
            ->fillForm(fn (WorkOrderMaterialOrder $record): array => [
                'revision_id' => $record->currentRevision->id,
                'request' => 'Versi '.$record->currentRevision->version.' · '.$record->currentRevision->material_name.
                    ' · '.$record->currentRevision->quantity.' '.$record->currentRevision->unit."\n".
                    $record->currentRevision->specification."\n".
                    'Rp '.$record->currentRevision->estimate_idr.' · '.$record->currentRevision->budget_reference,
            ])
            ->form([
                Forms\Components\Hidden::make('revision_id')->required(),
                Forms\Components\Textarea::make('request')->label('Rincian versi yang diputuskan')->rows(5)->disabled()->dehydrated(false),
                Forms\Components\Select::make('decision')->label('Keputusan')->options([
                    'approved' => 'Setujui', 'revise' => 'Kembalikan ke staf untuk revisi', 'rejected' => 'Tolak',
                ])->required(),
                Forms\Components\Textarea::make('reason')->label('Alasan keputusan')->required()->minLength(5)->maxLength(2000),
            ])
            ->action(fn (WorkOrderMaterialOrder $record, array $data) => app(WorkOrderMaterialsService::class)->decideProcurement(
                $record, auth()->user(), (int) $data['revision_id'], $stage, $data['decision'], $data['reason'],
            ));
    }
}
