<?php

namespace App\Filament\Resources;

use App\Filament\Resources\G003M006RoomResource\Pages;
use App\Filament\Resources\G003M006RoomResource\RelationManagers\ItemRelationManager;
use App\Filament\Resources\G003M006RoomResource\RelationManagers\RoomHistoryRelationManager;
use App\Filament\Resources\G003M006RoomResource\RelationManagers\RoomReservationRelationManager;
use App\Models\G003M006Room;
use App\Services\RoomQrCodeService;
use Filament\Forms;
use Filament\Forms\Form;
use App\Filament\Support\ModuleResource as Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class G003M006RoomResource extends Resource
{
    protected static string $moduleKey = 'rooms';

    protected static ?string $model = G003M006Room::class;

    protected static ?string $navigationGroup = 'Data Aset';

    protected static ?int $navigationSort = -20;

    protected static ?string $navigationIcon = 'heroicon-o-map-pin';

    protected static ?string $slug = 'room';

    protected static ?string $modelLabel = 'Ruangan';

    protected static ?string $navigationLabel = 'Ruangan';

    protected static ?string $recordTitleAttribute = 'name';

    protected static int $globalSearchResultsLimit = 15;

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'status', 'unit.name', 'floor.name', 'floor.building.name'];
    }

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        return [
            'Unit' => $record->unit?->name ?? 'Tanpa Unit (Fasilitas)',
            'Lokasi' => collect([$record->floor?->building?->name, $record->floor?->name])->filter()->implode(' · ') ?: '-',
            'Kapasitas' => $record->capacity ? number_format($record->capacity).' orang' : '-',
            'Status' => $record->status ?? '-',
        ];
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with(['unit', 'floor.building']);
    }

    public static function infolist(\Filament\Infolists\Infolist $infolist): \Filament\Infolists\Infolist
    {
        return $infolist
            ->schema([
                \Filament\Infolists\Components\Split::make([
                    \Filament\Infolists\Components\Section::make([
                        \Filament\Infolists\Components\TextEntry::make('floor.building.name')
                            ->label('Gedung')
                            ->weight('bold')
                            ->size('lg'),
                        \Filament\Infolists\Components\TextEntry::make('floor.name')
                            ->label('Lantai')
                            ->size('md'),
                        \Filament\Infolists\Components\TextEntry::make('unit.name')
                            ->label('Unit')
                            ->placeholder('Tanpa Unit (Fasilitas)'),
                        \Filament\Infolists\Components\TextEntry::make('name')
                            ->label('Nama Ruangan'),
                        \Filament\Infolists\Components\TextEntry::make('photo')
                            ->label('Foto ruangan')->formatStateUsing(fn (): string => 'Lihat foto')
                            ->url(fn (G003M006Room $record): ?string => filled($record->photo) ? route('files.record', ['kind' => 'room', 'id' => $record->id]) : null),
                        \Filament\Infolists\Components\ImageEntry::make('qrcode')
                            ->label('QR Code Jadwal')
                            ->disk('public')
                            ->getStateUsing(fn (G003M006Room $record): string => app(RoomQrCodeService::class)->ensure($record))
                            ->height(280),
                        \Filament\Infolists\Components\TextEntry::make('public_schedule_url')
                            ->label('Halaman Jadwal Publik')
                            ->getStateUsing(fn (G003M006Room $record): string => $record->publicScheduleUrl())
                            ->url(fn (G003M006Room $record): string => $record->publicScheduleUrl())
                            ->openUrlInNewTab()
                            ->columnSpanFull(),
                    ]),
                    \Filament\Infolists\Components\Section::make([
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

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('g003_m005_floor_id')
                    ->label('Gedung & Lantai')
                    ->searchable()
                    ->options(function () {
                        // Ambil data lantai beserta relasi gedung
                        return \App\Models\G003M005Floor::with('building')->get()->groupBy(function ($floor) {
                            // Group berdasarkan nama gedung
                            return $floor->building->name ?? 'Tanpa Gedung';
                        })->mapWithKeys(function ($floors, $buildingName) {
                            // Setiap group gedung, mapping lantai
                            return [
                                $buildingName => $floors->pluck('name', 'id')->toArray(),
                            ];
                        })->toArray();
                    }),
                Forms\Components\Select::make('g001_m001_unit_id')
                    ->relationship('unit', 'name')
                    ->label('Unit')
                    ->placeholder('Tanpa Unit')
                    ->live()
                    ->helperText('Kosong berarti Ruangan Tanpa Unit dan dikelola Fasilitas; bukan otomatis Ruangan Bersama atau bebas dipinjam.'),
                Forms\Components\Select::make('g002_m003_item_management_id')
                    ->label('Pengelola')
                    ->relationship('item_management', 'name')
                    ->searchable()
                    ->preload()
                    ->required(fn (Forms\Get $get): bool => filled($get('g001_m001_unit_id')))
                    ->helperText('Kelompok pengelola wajib untuk ruangan ber-unit. Ruangan Tanpa Unit tetap dikelola Fasilitas; kelompok tidak memberi hak persetujuan.'),
                Forms\Components\TextInput::make('name')
                    ->label('Nama Ruangan'),
                Forms\Components\Toggle::make('is_borrowable')
                    ->label('Dapat Dipinjam')
                    ->inlineLabel(),
                Forms\Components\TextInput::make('capacity')
                    ->label('Kapasitas')
                    ->numeric(),
                Forms\Components\Select::make('status')
                    ->label('Status Ruangan')
                    ->options([
                        'Tersedia' => 'Tersedia',
                        'Tidak Tersedia' => 'Tidak Tersedia',
                        'Dalam Perbaikan' => 'Dalam Perbaikan',
                    ])
                    ->default('Tersedia'),
                Forms\Components\FileUpload::make('photo')
                    ->directory('room-photos')
                    ->hintAction(\App\Filament\Support\RecordFilePreview::hint('room', 'photo'))
                    ->label('Foto Ruangan')
                    ->image()
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        $table->headerActions(\App\Filament\Actions\ResourceDataActions::make(static::class));

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->label('Nama Ruangan'),
                Tables\Columns\TextColumn::make('unit.name')
                    ->label('Unit')
                    ->badge()
                    ->placeholder('Tanpa Unit (Fasilitas)')
                    ->sortable(),
                Tables\Columns\TextColumn::make('item_management.name')
                    ->label('Pengelola')
                    ->badge()
                    ->placeholder('Belum ditetapkan'),
                Tables\Columns\TextColumn::make('floor.name')
                    ->label('Lantai')
                    ->sortable(),
                Tables\Columns\TextColumn::make('floor.building.name')
                    ->label('Gedung')
                    ->sortable(),
                Tables\Columns\IconColumn::make('is_borrowable')
                    ->label('Dapat Dipinjam')
                    ->boolean(),
                Tables\Columns\TextColumn::make('capacity')
                    ->label('Kapasitas')
                    ->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->searchable()
                    ->badge(),
                Tables\Columns\TextColumn::make('photo')
                    ->label('Foto Ruangan')
                    ->searchable(),
                Tables\Columns\ImageColumn::make('qrcode')
                    ->label('QR Code')
                    ->disk('public')
                    ->getStateUsing(fn (G003M006Room $record): string => app(RoomQrCodeService::class)->ensure($record))
                    ->height(72)
                    ->width(72),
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
                Tables\Actions\Action::make('publicSchedule')
                    ->label('Jadwal Publik')
                    ->icon('heroicon-o-qr-code')
                    ->visible(fn (): bool => app(\App\Services\ModuleManager::class)->enabled('public_schedule'))
                    ->url(fn (G003M006Room $record): string => $record->publicScheduleUrl())
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('downloadQrPdf')
                    ->label('Lihat QR A4')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->visible(fn (): bool => app(\App\Services\ModuleManager::class)->enabled('public_schedule'))
                    ->url(fn (G003M006Room $record) => route('public.rooms.qrcode-pdf', [
                        'room' => $record->qr_uuid, 'preview' => 1,
                    ])),
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([]);
    }

    public static function getRelations(): array
    {
        return [
            \App\Filament\Resources\RelationManagers\G003M006RoomItemInstancesRelationManager::class,
            \App\Filament\Resources\RelationManagers\G003M006RoomRoomChecklistsRelationManager::class,
            \App\Filament\Resources\RelationManagers\G003M006RoomRoomReviewsRelationManager::class,
            \App\Filament\Resources\RelationManagers\RecurringSchedulesRelationManager::class,
            ItemRelationManager::class,
            RoomHistoryRelationManager::class,
            RoomReservationRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListG003M006Rooms::route('/'),
            'create' => Pages\CreateG003M006Room::route('/create'),
            'view' => Pages\ViewG003M006Room::route('/{record}'),
            'edit' => Pages\EditG003M006Room::route('/{record}/edit'),
        ];
    }
}
