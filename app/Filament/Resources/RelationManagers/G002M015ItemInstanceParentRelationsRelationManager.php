<?php

namespace App\Filament\Resources\RelationManagers;

use App\Filament\Resources\G002M015ItemInstanceResource;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class G002M015ItemInstanceParentRelationsRelationManager extends ReadOnlyRelationManager
{
    protected static string $relationship = 'parentRelations';

    protected static ?string $title = 'Aset Induk dan Wadah';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return parent::canViewForRecord($ownerRecord, $pageClass) && G002M015ItemInstanceResource::canView($ownerRecord);
    }

    public function table(Table $table): Table
    {
        return parent::table($table)->modifyQueryUsing(fn (Builder $query) => $query->whereIn(
            'parent_instance_id', G002M015ItemInstanceResource::getEloquentQuery()->select('id'),
        ));
    }
}
