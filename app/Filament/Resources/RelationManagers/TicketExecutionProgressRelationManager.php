<?php

namespace App\Filament\Resources\RelationManagers;

use App\Filament\Resources\TicketResource;
use App\Models\Ticket;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class TicketExecutionProgressRelationManager extends RelationManager
{
    protected static string $relationship = 'executionProgress';
    protected static ?string $title = 'Riwayat Progres';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Ticket && $ownerRecord->executionQcEnabled() && TicketResource::canView($ownerRecord);
    }

    public function mount(): void
    {
        abort_unless(static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()), 403);
        parent::mount();
    }

    public function hydrate(): void
    {
        abort_unless(static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()), 403);
    }

    public function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->columns([
            Tables\Columns\TextColumn::make('attempt')->label('Siklus'),
            Tables\Columns\TextColumn::make('percent')->label('Progres')->suffix('%')->badge(),
            Tables\Columns\TextColumn::make('notes')->label('Catatan')->wrap(),
            Tables\Columns\TextColumn::make('actor_id')->label('ID PIC'),
            Tables\Columns\TextColumn::make('recorded_at')->label('Waktu')->dateTime(),
        ])->headerActions([\App\Filament\Actions\ScopedTableExport::action()])->actions([])->bulkActions([]);
    }
}
