<?php

namespace App\Filament\Resources\G009M022ItemInstanceChecklistResource\Pages;

use App\Filament\Resources\G009M022ItemInstanceChecklistResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewG009M022ItemInstanceChecklist extends ViewRecord
{
    protected static string $resource = G009M022ItemInstanceChecklistResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('previewStoredPhoto')->label('Lihat foto')->icon('heroicon-o-eye')
                ->visible(fn (): bool => filled($this->getRecord()->photo))
                ->url(fn (): string => route('files.record', ['kind' => 'item-checklist', 'id' => $this->getRecord()->id])),
            Actions\EditAction::make(),
        ];
    }
}
