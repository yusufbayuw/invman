<?php

namespace App\Filament\Resources\G002M015ItemInstanceResource\RelationManagers;

use App\Filament\Resources\G002M015ItemInstanceResource;
use App\Models\AssetRelation;
use App\Models\G002M015ItemInstance;
use App\Services\AssetRelationService;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AssetRelationsRelationManager extends RelationManager
{
    protected static string $relationship = 'childRelations';
    protected static ?string $title = 'Hubungan dan Komponen Aset';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return (bool) auth()->user()?->is_enabled && G002M015ItemInstanceResource::canView($ownerRecord);
    }

    public function mount(): void
    {
        $this->hydrate();
        parent::mount();
    }

    public function hydrate(): void
    {
        abort_unless(static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()), 403);
    }

    public function form(\Filament\Forms\Form $form): \Filament\Forms\Form
    {
        return $form->schema([
            Forms\Components\Placeholder::make('parent')->label('Aset Induk')->content(fn (AssetRelation $record) => $record->parentInstance?->name ?? '—'),
            Forms\Components\Placeholder::make('child')->label('Aset Terkait')->content(fn (AssetRelation $record) => $record->childInstance?->name ?? '—'),
            Forms\Components\Select::make('relation_type')->label('Jenis Hubungan')->options([
                'component' => 'Komponen / Bagian dari', 'contained' => 'Berada di dalam aset', 'installed' => 'Terpasang pada aset', 'bundle' => 'Anggota paket',
            ]),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->whereIn(
                'child_instance_id', G002M015ItemInstanceResource::getEloquentQuery()->select('id'),
            ))
            ->recordTitleAttribute('id')
            ->columns([
                Tables\Columns\TextColumn::make('childInstance.code')->label('Kode Aset')->searchable(),
                Tables\Columns\TextColumn::make('childInstance.name')->label('Aset Terkait'),
                Tables\Columns\TextColumn::make('relation_type')->label('Hubungan')->badge(),
                Tables\Columns\TextColumn::make('childInstance.unit.name')->label('Unit')->placeholder('Tanpa Unit'),
                Tables\Columns\TextColumn::make('created_at')->label('Dibuat pada')->dateTime()->toggleable(),
                Tables\Columns\TextColumn::make('updated_at')->label('Diperbarui pada')->dateTime()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                Tables\Actions\Action::make('connect')
                    ->label('Hubungkan Aset')
                    ->authorize(fn () => !$this->isReadOnly() && (auth()->user()?->can('update', $this->getOwnerRecord()) ?? false))
                    ->form([
                        Forms\Components\Select::make('relation_type')
                            ->label('Jenis Hubungan')
                            ->options([
                                'component' => 'Komponen / Bagian dari',
                                'contained' => 'Berada di dalam aset',
                                'installed' => 'Terpasang pada aset',
                                'bundle' => 'Anggota paket',
                            ])->required(),
                        Forms\Components\Select::make('child_instance_id')
                            ->label('Pilih Aset Satuan')
                            ->getSearchResultsUsing(function (string $search): array {
                                $query = $this->relatedAssetChoices();
                                if ($search !== '') {
                                    $query->where(fn (Builder $matches) => $matches
                                        ->whereLike('name', '%'.$search.'%')
                                        ->orWhereLike('code', '%'.$search.'%'));
                                }

                                return $query->orderBy('name')->orderBy('id')->limit(50)->get()
                                    ->mapWithKeys(fn (G002M015ItemInstance $asset) => [$asset->id => $this->assetLabel($asset)])
                                    ->all();
                            })
                            ->getOptionLabelUsing(function ($value): ?string {
                                $asset = $this->relatedAssetChoices()->find($value);

                                return $asset ? $this->assetLabel($asset) : null;
                            })
                            ->searchable()->preload()->required(),
                    ])
                    ->action(function (array $data): void {
                        app(AssetRelationService::class)->connect(
                            (int) $this->getOwnerRecord()->id,
                            (int) $data['child_instance_id'],
                            $data['relation_type'], auth()->user(),
                        );
                    }),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->label('Lihat'),
                Tables\Actions\Action::make('edit')->label('Ubah Jenis Hubungan')->icon('heroicon-o-pencil-square')
                    ->authorize(fn (AssetRelation $record) => !$this->isReadOnly() && (auth()->user()?->can('update', $record->parentInstance) ?? false))
                    ->fillForm(fn (AssetRelation $record) => ['relation_type' => $record->relation_type])
                    ->form([Forms\Components\Select::make('relation_type')->label('Jenis Hubungan')->required()
                        ->options(['component' => 'Komponen / Bagian dari', 'contained' => 'Berada di dalam aset', 'installed' => 'Terpasang pada aset', 'bundle' => 'Anggota paket'])])
                    ->action(fn (AssetRelation $record, array $data) => app(AssetRelationService::class)->changeType($record, $data['relation_type'], auth()->user())),
                Tables\Actions\Action::make('unlink')
                    ->label('Lepaskan Relasi')->color('danger')->requiresConfirmation()
                    ->authorize(fn (AssetRelation $record) => !$this->isReadOnly() && (auth()->user()?->can('update', $record->parentInstance) ?? false))
                    ->action(fn (AssetRelation $record) => app(AssetRelationService::class)->disconnect($record, auth()->user())),
            ]);
    }

    private function relatedAssetChoices(): Builder
    {
        /** @var G002M015ItemInstance $parent */
        $parent = $this->getOwnerRecord();

        return G002M015ItemInstanceResource::getEloquentQuery()
            ->whereKeyNot($parent->id)
            ->where('g001_m001_unit_id', $parent->g001_m001_unit_id)
            ->whereHas('item', fn (Builder $item) => $item
                ->where('g001_m001_unit_id', $parent->item?->g001_m001_unit_id)
                ->where('g002_m003_item_management_id', $parent->item?->g002_m003_item_management_id));
    }

    private function assetLabel(G002M015ItemInstance $asset): string
    {
        return ($asset->code ?: $asset->id).' - '.$asset->name;
    }
}
