<?php

namespace App\Filament\Resources\G003M006RoomResource\Pages;

use App\Filament\Resources\G003M006RoomResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewG003M006Room extends ViewRecord
{
    protected static string $resource = G003M006RoomResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('downloadQrPdf')
                ->label('Lihat QR A4')
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->visible(fn (): bool => app(\App\Services\ModuleManager::class)->enabled('public_schedule'))
                ->url(fn () => route('public.rooms.qrcode-pdf', [
                    'room' => $this->getRecord()->qr_uuid, 'preview' => 1,
                ])),
            Actions\EditAction::make(),
        ];
    }
}
