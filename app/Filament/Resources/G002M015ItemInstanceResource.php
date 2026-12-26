<?php

namespace App\Filament\Resources;

use App\Filament\Resources\G002M015ItemInstanceResource\Pages;
use App\Filament\Resources\G002M015ItemInstanceResource\RelationManagers\ItemChecklistRelationManager;
use App\Filament\Resources\G002M015ItemInstanceResource\RelationManagers\ItemHistoryRelationManager;
use App\Filament\Resources\G002M015ItemInstanceResource\RelationManagers\ItemReservationDetailRelationManager;
use App\Filament\Resources\G002M015ItemInstanceResource\RelationManagers\ItemReviewRelationManager;
use App\Models\G002M015ItemInstance;
use Filament\Forms;
use Filament\Forms\Form;
use App\Filament\Support\ModuleResource as Resource;
use Filament\Tables;
use Filament\Tables\Table;

class G002M015ItemInstanceResource extends Resource
{
    protected static string $moduleKey = 'inventory';

    protected static ?string $model = G002M015ItemInstance::class;

    protected static ?string $navigationGroup = 'Data Aset';

    protected static ?int $navigationSort = -30;

    protected static ?string $navigationIcon = 'heroicon-o-check-circle';

    protected static ?string $slug = 'item-instance';

    protected static ?string $modelLabel = 'Barang Satuan';

    protected static ?string $navigationLabel = 'Barang Satuan';

    public static function infolist(\Filament\Infolists\Infolist $infolist): \Filament\Infolists\Infolist
    {
        return $infolist
            ->schema([
                \Filament\Infolists\Components\Split::make([
                    \Filament\Infolists\Components\Section::make([
                        \Filament\Infolists\Components\TextEntry::make('name')
                            ->label('Nama Barang')
                            ->weight('bold')
                            ->size('md')
                            ->inlineLabel(),
                        \Filament\Infolists\Components\TextEntry::make('item.name')
                            ->label('Grup Barang')
                            ->inlineLabel(),
                        \Filament\Infolists\Components\TextEntry::make('code')
                            ->label('Kode Barang Satuan')
                            ->badge()
                            ->inlineLabel(),
                        \Filament\Infolists\Components\TextEntry::make('status')
                            ->label('Status Barang')
                            ->badge()
                            ->inlineLabel(),
                        \Filament\Infolists\Components\IconEntry::make('is_available')
                            ->label('Tersedia')
                            ->boolean()
                            ->inlineLabel(),
                        \Filament\Infolists\Components\IconEntry::make('is_borrowable')
                            ->label('Dapat Dipinjam')
                            ->boolean()
                            ->inlineLabel(),
                    ]),
                    \Filament\Infolists\Components\Section::make([
                        \Filament\Infolists\Components\TextEntry::make('unit.name')
                            ->label('Unit')
                            ->placeholder('-')
                            ->inlineLabel(),
                        \Filament\Infolists\Components\TextEntry::make('room.name')
                            ->label('Ruangan')
                            ->placeholder('-')
                            ->inlineLabel(),
                        \Filament\Infolists\Components\TextEntry::make('created_at')
                            ->label('Dibuat pada')
                            ->dateTime(),
                        \Filament\Infolists\Components\TextEntry::make('updated_at')
                            ->label('Diperbarui pada')
                            ->dateTime(),
                    ]),
                ])->from('md')->columnSpanFull(),
            ]);
    }


    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $query = parent::getEloquentQuery();
        $user = auth()->user();
        if ($user?->isFacility()) {
            return $query;
        }
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        $unitId = $user->isSarpras() ? $user->g001_m001_unit_id : null;
        $managementIds = ! $user->isSarpras() && $user->hasRole(config('role.pengelola_barang'))
            ? $user->itemManagements()->pluck('g002_m003_item_management.id')
            : collect();

        if ($unitId === null && $managementIds->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('item', function (\Illuminate\Database\Eloquent\Builder $item) use ($unitId, $managementIds): void {
            $item->where(function (\Illuminate\Database\Eloquent\Builder $scope) use ($unitId, $managementIds): void {
                if ($unitId !== null) {
                    $scope->orWhere('g001_m001_unit_id', $unitId);
                }
                if ($managementIds->isNotEmpty()) {
                    $scope->orWhereIn('g002_m003_item_management_id', $managementIds);
                }
            });
        });
    }

    public static function getGlobalSearchEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return static::getEloquentQuery()->with(['item', 'room', 'unit']);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('g002_m007_item_id')
                    ->relationship('item', 'name', modifyQueryUsing: function (\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder {
                        $user = auth()->user();
                        $query->where('tracking_mode', 'individual');
                        if ($user?->isFacility()) {
                            return $query;
                        }
                        if ($user?->isSarpras()) {
                            return $query->where('g001_m001_unit_id', $user->g001_m001_unit_id);
                        }
                        return $query->whereIn('g002_m003_item_management_id',
                            $user?->itemManagements()->pluck('g002_m003_item_management.id') ?? []);
                    })
                    ->label('Barang Induk')
                    ->searchable()
                    ->required(),
                Forms\Components\Select::make('g001_m001_unit_id')
                    ->relationship('unit', 'name', modifyQueryUsing: fn (\Illuminate\Database\Eloquent\Builder $query) =>
                        auth()->user()?->isSarpras() && ! auth()->user()?->isFacility()
                            ? $query->whereKey(auth()->user()->g001_m001_unit_id)
                            : $query)
                    ->label('Unit Pemilik')
                    ->default(fn () => auth()->user()?->isSarpras() && ! auth()->user()?->isFacility()
                        ? auth()->user()->g001_m001_unit_id : null)
                    ->helperText('Mengikuti unit Barang Induk; tidak mengubah kepemilikan.')
                    ->searchable()
                    ->preload(),
                Forms\Components\Select::make('g003_m006_room_id')
                    ->relationship('room', 'name', modifyQueryUsing: function (\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder {
                        $user = auth()->user();
                        if ($user?->isSarpras() && ! $user->isFacility()) {
                            $query->where(fn (\Illuminate\Database\Eloquent\Builder $rooms) =>
                                $rooms->where('g001_m001_unit_id', $user->g001_m001_unit_id)
                                    ->orWhereNull('g001_m001_unit_id'));
                        }
                        return $query;
                    })
                    ->label('Ruangan Penempatan')
                    ->helperText('Ruangan Tanpa Unit dapat dipilih sebagai lokasi, bukan sebagai unit pemilik.')
                    ->searchable()
                    ->preload(),
                Forms\Components\TextInput::make('name')->label('Nama Barang Satuan')->required(),
                Forms\Components\TextInput::make('code')->label('Kode')->required()->unique(ignoreRecord: true),
                Forms\Components\TextInput::make('status')->label('Status'),
                Forms\Components\Toggle::make('is_available')
                    ->label('Tersedia')
                    ->default(true),
                Forms\Components\Toggle::make('is_borrowable')
                    ->label('Dapat Dipinjam')
                    ->default(true),
            ]);
    }

    public static function table(Table $table): Table
    {
        $table->headerActions(\App\Filament\Actions\ResourceDataActions::make(static::class));

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->label('Nama Barang')
                    ->sortable(),
                Tables\Columns\TextColumn::make('item.name')
                    ->searchable()
                    ->label('Grup Barang')
                    ->sortable(),
                Tables\Columns\TextColumn::make('unit.name')
                    ->label('Unit')
                    ->placeholder('-')
                    ->sortable(),
                Tables\Columns\TextColumn::make('room.name')
                    ->label('Ruangan')
                    ->placeholder('-')
                    ->sortable(),
                Tables\Columns\TextColumn::make('code')
                    ->label('Kode Barang Satuan')
                    ->badge()
                    ->searchable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status Barang')
                    ->badge()
                    ->searchable(),
                Tables\Columns\IconColumn::make('is_available')
                    ->label('Tersedia')
                    ->boolean(),
                Tables\Columns\IconColumn::make('is_borrowable')
                    ->label('Dapat Dipinjam')
                    ->boolean(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->actions([
                Tables\Actions\Action::make('laporkanKerusakan')
                    ->label('Laporkan Kerusakan')
                    ->icon('heroicon-o-ticket')
                    ->url(fn (G002M015ItemInstance $record): string =>
                        \App\Filament\Resources\TicketResource::getUrl('create', [
                            'asset_type' => 'item_instance', 'asset_id' => $record->id,
                            'location' => $record->room?->name ?: $record->name,
                        ]))
                    ->visible(fn (G002M015ItemInstance $record): bool =>
                        \App\Filament\Resources\TicketResource::canCreate()
                        && app(\App\Services\TicketService::class)->assetOptionLabel('item_instance', $record->id) !== null),
                Tables\Actions\Action::make('qrKerusakan')
                    ->label('QR Laporan')
                    ->icon('heroicon-o-qr-code')
                    ->url(fn (G002M015ItemInstance $record): string =>
                        route('tickets.report.item.qr', ['item' => $record->id]))
                    ->openUrlInNewTab()
                    ->visible(fn (G002M015ItemInstance $record): bool =>
                        \App\Filament\Resources\TicketResource::canCreate()
                        && app(\App\Services\TicketService::class)->assetOptionLabel('item_instance', $record->id) !== null),
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                // Histori barang satuan dipertahankan; nonaktifkan status pinjam untuk memensiunkan aset.
            ]);
    }

    public static function getRelations(): array
    {
        return [
            \App\Filament\Resources\RelationManagers\G002M015ItemInstanceParentRelationsRelationManager::class,
            ItemHistoryRelationManager::class,
            \App\Filament\Resources\G002M015ItemInstanceResource\RelationManagers\AssetRelationsRelationManager::class,
            ItemReservationDetailRelationManager::class,
            ItemReviewRelationManager::class,
            ItemChecklistRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListG002M015ItemInstances::route('/'),
            'create' => Pages\CreateG002M015ItemInstance::route('/create'),
            'view' => Pages\ViewG002M015ItemInstance::route('/{record}'),
            'edit' => Pages\EditG002M015ItemInstance::route('/{record}/edit'),
        ];
    }
}
