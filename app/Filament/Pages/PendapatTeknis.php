<?php

namespace App\Filament\Pages;

use App\Models\WorkOrderConsultation;
use App\Services\WorkOrderConsultationService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class PendapatTeknis extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-chat-bubble-left-right';
    protected static ?string $navigationGroup = 'Laporan & Perbaikan';
    protected static ?string $title = 'Pendapat Teknis';
    protected static string $view = 'filament.pages.pendapat-teknis';

    public static function canAccess(): bool
    {
        return app(WorkOrderConsultationService::class)->inbox(auth()->user())->exists();
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function table(Table $table): Table
    {
        return $table->query(app(WorkOrderConsultationService::class)->inbox(auth()->user())
            ->withExists(['ticket as ticket_open' => fn ($ticket) => $ticket->where('status', 'open')]))
            ->defaultSort('due_at')
            ->headerActions([\App\Filament\Actions\ScopedTableExport::action()])
            ->columns([
                Tables\Columns\TextColumn::make('question')->label('Pertanyaan')->wrap(),
                Tables\Columns\TextColumn::make('due_at')->label('Tenggat')->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => WorkOrderConsultation::STATUS_LABELS[$state]),
                Tables\Columns\TextColumn::make('answer')->label('Jawaban Anda')->wrap()->placeholder('-'),
                Tables\Columns\TextColumn::make('withdrawal_reason')->label('Alasan ditarik')->wrap()->placeholder('-')->toggleable(),
            ])
            ->actions([
                Tables\Actions\Action::make('respond')->label('Jawab')->icon('heroicon-o-chat-bubble-left')
                    ->visible(fn (WorkOrderConsultation $record): bool => $record->status === 'pending' && $record->ticket_open)
                    ->fillForm(fn (WorkOrderConsultation $record): array => ['question' => $record->question])
                    ->form([
                        Forms\Components\Textarea::make('question')->label('Pertanyaan')->disabled()->dehydrated(false),
                        Forms\Components\Textarea::make('answer')->label('Pendapat teknis')->required()->minLength(10)->maxLength(5000),
                        Forms\Components\Textarea::make('evidence_reference')->label('Referensi bukti teknis')->maxLength(2000),
                    ])
                    ->action(function (WorkOrderConsultation $record, array $data): void {
                        app(WorkOrderConsultationService::class)->respond($record, auth()->user(), $data['answer'], $data['evidence_reference'] ?? null);
                        Notification::make()->title('Pendapat teknis dikirim')->success()->send();
                    }),
            ]);
    }
}
