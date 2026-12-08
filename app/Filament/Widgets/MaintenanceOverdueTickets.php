<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\RingkasanPerawatan;
use App\Filament\Resources\TicketResource;
use App\Models\Ticket;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget;

class MaintenanceOverdueTickets extends TableWidget
{
    use InteractsWithPageFilters;

    protected int|string|array $columnSpan = 'full';
    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return RingkasanPerawatan::canAccess();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Pekerjaan yang Melewati Tenggat')
            ->description('Termasuk laporan dari periode sebelumnya. Buka tiket untuk melihat tindakan yang tersedia.')
            ->query(RingkasanPerawatan::overdueQuery($this->filters ?? [])
                ->with(['maintenance', 'unit', 'assignee']))
            ->defaultSort('created_at', 'asc')
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('Tiket')->searchable()
                    ->description(fn (Ticket $record): string => $record->title)->wrap(),
                Tables\Columns\TextColumn::make('unit.name')->label('Unit pelapor')->placeholder('Tanpa unit'),
                Tables\Columns\TextColumn::make('status')->label('Tahap')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'open' => 'Perlu ditinjau', 'triaged' => 'Ditugaskan', 'in_progress' => 'Dikerjakan',
                        'waiting_parts' => 'Menunggu material', 'waiting_requester' => 'Menunggu pelapor',
                        'reopened' => 'Dibuka kembali', 'resolved' => 'Menunggu verifikasi',
                        default => ucfirst(str_replace('_', ' ', $state)),
                    }),
                Tables\Columns\TextColumn::make('assignee.name')->label('Petugas')->placeholder('Belum ditugaskan'),
                Tables\Columns\TextColumn::make('maintenance.resolution_due_at')->label('Tenggat hasil')
                    ->dateTime('d M Y H:i')->color('danger')->sortable(),
            ])
            ->recordUrl(fn (Ticket $record): string => TicketResource::getUrl('view', ['record' => $record]))
            ->actions([
                Tables\Actions\Action::make('openTicket')->label('Buka Tiket')->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (Ticket $record): string => TicketResource::getUrl('view', ['record' => $record])),
            ])
            ->paginated([5, 10, 25])->defaultPaginationPageOption(5)
            ->emptyStateHeading('Tidak ada pekerjaan melewati tenggat')->emptyStateIcon('heroicon-o-check-circle');
    }
}
