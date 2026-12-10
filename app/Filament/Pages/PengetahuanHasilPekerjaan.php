<?php

namespace App\Filament\Pages;

use App\Models\WorkOrderExecutionResult;
use App\Services\WorkOrderExecutionService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

class PengetahuanHasilPekerjaan extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';
    protected static ?string $navigationGroup = 'Laporan & Perbaikan';
    protected static ?string $title = 'Pengetahuan Hasil Pekerjaan';
    protected static string $view = 'filament.pages.pengetahuan-hasil-pekerjaan';

    public static function canAccess(): bool
    {
        return app(WorkOrderExecutionService::class)->acknowledgementInbox(auth()->user())->exists();
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function table(Table $table): Table
    {
        return $table->query(app(WorkOrderExecutionService::class)->acknowledgementInbox(auth()->user())
            ->with(['ticket:id,number', 'decisions.actor']))
            ->description('Hasil telah diverifikasi staf dan pelapor. Pencatatan diketahui bukan persetujuan pembelian, verifikasi fisik, atau penutupan administratif.')
            ->defaultSort('submitted_at')
            ->headerActions([\App\Filament\Actions\ScopedTableExport::action()])
            ->columns([
                Tables\Columns\TextColumn::make('ticket.number')->label('Work Order')->searchable(),
                Tables\Columns\TextColumn::make('version')->label('Versi'),
                Tables\Columns\TextColumn::make('outcome')->label('Hasil')->badge(),
                Tables\Columns\TextColumn::make('submitted_at')->label('Diserahkan')->dateTime(),
                Tables\Columns\TextColumn::make('awareness_stage')->label('Tahap')->badge()
                    ->state(fn (WorkOrderExecutionResult $record) => WorkOrderExecutionService::STAGES[app(WorkOrderExecutionService::class)->stage($record, $record->decisions)] ?? '-'),
            ])->actions([
                Tables\Actions\Action::make('acknowledge')->label('Catat Diketahui')
                    ->icon('heroicon-o-check-circle')
                    ->fillForm(fn (WorkOrderExecutionResult $record) => [
                        'stage' => app(WorkOrderExecutionService::class)->stage($record, $record->decisions),
                        'summary' => 'Versi '.$record->version.' · '.$record->outcome."\n".$record->diagnosis."\n".$record->actions,
                        'qc' => $record->decisions->map(fn ($d) => WorkOrderExecutionService::STAGES[$d->stage].' · '.$d->decision.
                            ' · '.($d->actor?->name ?? '#'.$d->actor_id)."\n".$d->notes)->implode("\n\n"),
                    ])
                    ->form([
                        Forms\Components\Hidden::make('stage')->required(),
                        Forms\Components\Textarea::make('summary')->label('Ringkasan hasil')->rows(6)->disabled()->dehydrated(false),
                        Forms\Components\Textarea::make('qc')->label('Pemeriksaan terdahulu')->rows(6)->disabled()->dehydrated(false),
                        Forms\Components\Textarea::make('notes')->label('Catatan pengetahuan hasil')->required()->minLength(5)->maxLength(2000),
                    ])
                    ->action(function (WorkOrderExecutionResult $record, array $data): void {
                        if (! in_array($data['stage'], ['supervisor', 'manager'], true)) {
                            throw ValidationException::withMessages(['stage' => 'Tahap pengetahuan tidak valid.']);
                        }
                        app(WorkOrderExecutionService::class)->decide($record->ticket()->firstOrFail(), auth()->user(), $record->id, $data['stage'], true, $data['notes']);
                        Notification::make()->title('Hasil tercatat telah diketahui')->success()->send();
                    }),
            ])->bulkActions([]);
    }
}
