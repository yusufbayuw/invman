<?php

namespace App\Filament\Resources\RelationManagers;

use App\Models\Ticket;
use Illuminate\Database\Eloquent\Model;

class TicketAssetsRelationManager extends ReadOnlyRelationManager
{
    protected static string $relationship = 'visibleAssets';

    protected static ?string $title = 'Aset Terkait';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Ticket
            && parent::canViewForRecord($ownerRecord, $pageClass)
            && $ownerRecord->visibleAssets()->exists();
    }
}
