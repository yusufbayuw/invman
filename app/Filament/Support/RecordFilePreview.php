<?php

namespace App\Filament\Support;

use Filament\Forms\Components\Actions\Action;
use Illuminate\Database\Eloquent\Model;

final class RecordFilePreview
{
    public static function hint(string $kind, string $attribute): Action
    {
        return Action::make('previewStoredFile')
            ->label('Lihat file tersimpan')
            ->icon('heroicon-o-eye')
            ->visible(fn (?Model $record): bool => $record?->exists && filled($record->getAttribute($attribute)))
            ->url(fn (?Model $record): ?string => $record?->exists && filled($record->getAttribute($attribute))
                ? route('files.record', ['kind' => $kind, 'id' => $record->getKey()]) : null);
    }
}
