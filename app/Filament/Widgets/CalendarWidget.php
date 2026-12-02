<?php

namespace App\Filament\Widgets;

use App\Models\G004M008Activity;
use App\Services\LoanVisibility;
use Illuminate\Database\Eloquent\Model;
use Saade\FilamentFullCalendar\Actions\ViewAction;
use Saade\FilamentFullCalendar\Widgets\FullCalendarWidget;

class CalendarWidget extends FullCalendarWidget
{
    protected static ?int $sort = -60;

    public Model | string | null $model = G004M008Activity::class;

    protected function headerActions(): array
    {
        return [
            //
        ];
    }


    protected function modalActions(): array
    {
        return [
            //
        ];
    }

    // change record atribute in modal
    public function getRecordTitle(): string
    {
        return $this->record->name ?? 'Kegiatan';
    }

    protected function viewAction(): ViewAction
    {
        return ViewAction::make('view')
            ->label('Lihat Kegiatan')
            ->icon('heroicon-o-eye')
            ->color('primary')
            ->modalHeading(fn() => 'Kegiatan: ' . $this->record->name)
            ->authorize(fn (): bool => $this->record instanceof G004M008Activity
                && app(LoanVisibility::class)->canViewActivity(auth()->user(), $this->record))
            ->modalWidth('2xl')
            ->infolist([
                \Filament\Infolists\Components\Section::make([
                    \Filament\Infolists\Components\TextEntry::make('name')
                        ->label('Nama Kegiatan: ')
                        ->weight('bold')
                        ->alignCenter()
                        ->size('md'),
                    \Filament\Infolists\Components\TextEntry::make('description')
                        ->label('Deskripsi')
                        ->size('sm')
                        ->visible(fn (): bool => $this->canViewFullEvent()),
                ])
                    ->columnSpanFull()
                    ->compact(),
            \Filament\Infolists\Components\Split::make([
                \Filament\Infolists\Components\Section::make([
                    \Filament\Infolists\Components\TextEntry::make('start_time')
                        ->label('Mulai')
                        ->dateTime()
                        ->inlineLabel(),
                    \Filament\Infolists\Components\TextEntry::make('end_time')
                        ->label('Selesai')
                        ->dateTime()
                        ->inlineLabel(),
                ]),
                \Filament\Infolists\Components\Section::make([
                    \Filament\Infolists\Components\TextEntry::make('user.name')
                        ->label('Diajukan Oleh')
                        ->inlineLabel(),
                    \Filament\Infolists\Components\TextEntry::make('unit.name')
                        ->label('Unit')
                        ->inlineLabel(),
                    \Filament\Infolists\Components\TextEntry::make('attachment')
                        ->label('Lampiran')
                        ->inlineLabel()
                        ->visible(fn (): bool => $this->canViewFullEvent()),
                ]), 
            ])->from('md'),
                \Filament\Infolists\Components\Tabs::make('Tabs')
                    ->tabs([
                        \Filament\Infolists\Components\Tabs\Tab::make('reservasi_barang')
                            ->label('Reservasi Barang')
                            ->badge(fn() => $this->record->item_reservation->count() ?? 0)
                            ->icon('heroicon-o-cube')
                            ->schema([
                                \Filament\Infolists\Components\RepeatableEntry::make('item_reservation')
                                    ->label('')
                                    ->schema([
                                        \Filament\Infolists\Components\TextEntry::make('item.name')
                                            ->label('Nama')
                                            ->inlineLabel(),
                                        \Filament\Infolists\Components\TextEntry::make('quantity')
                                            ->label('Jumlah')
                                            ->inlineLabel(),
                                        \Filament\Infolists\Components\TextEntry::make('status')
                                            ->label('Status')
                                            ->badge()
                                            ->inlineLabel(),
                                    ]),
                            ]),
                        \Filament\Infolists\Components\Tabs\Tab::make('reservasi_ruangan')
                            ->label('Reservasi Ruangan')
                            ->badge(function ($record) {
                                return ($record->room_reservation?->count() ?? 0);
                            })
                            ->icon('heroicon-o-map-pin')
                            ->schema([
                                \Filament\Infolists\Components\RepeatableEntry::make('room_reservation')
                                    ->label('')
                                    ->schema([
                                        \Filament\Infolists\Components\TextEntry::make('room.name')
                                            ->label('Nama')
                                            ->inlineLabel(),
                                        \Filament\Infolists\Components\TextEntry::make('status')
                                            ->label('Status')
                                            ->badge()
                                            ->inlineLabel(),
                                    ]),
                            ]),
                    ])->columnSpanFull()->visible(fn (): bool => $this->canViewFullEvent()),
            ])
            ->action(fn() => $this->record);
    }

    private function canViewFullEvent(): bool
    {
        $user = auth()->user();
        $record = $this->record;

        return $record instanceof G004M008Activity
            && $user
            && ($user->isFacility() || $user->belongsToUnit($record->g001_m001_unit_id));
    }

    public function fetchEvents(array $fetchInfo): array
    {
        if (! static::canView()) {
            return [];
        }
        $query = app(LoanVisibility::class)->activities(G004M008Activity::query(), auth()->user());

        return $query->where('start_time', '<', $fetchInfo['end'])
            ->where('end_time', '>', $fetchInfo['start'])
            ->get()
            ->map(function (G004M008Activity $task) {
                return [
                    'id'    => $task->id,
                    'title' => $task->name,
                    'start' => $task->start_time,
                    'end'   => $task->end_time,
                ];
            })
            ->toArray();
    }

    public static function canView(): bool
    {
        $user = auth()->user();

        return app(\App\Services\ModuleManager::class)->enabled('reports') && app(\App\Services\ModuleManager::class)->anyLoanTypeEnabled() && $user !== null && ($user->isFacility() || $user->isSarpras() || $user->isAssetManager());
    }
}
