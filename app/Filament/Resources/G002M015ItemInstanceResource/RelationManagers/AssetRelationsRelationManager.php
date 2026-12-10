<?php

namespace App\Filament\Resources\G002M015ItemInstanceResource\RelationManagers;

use App\Filament\Resources\G002M015ItemInstanceResource;
use App\Models\AssetRelation;
use App\Models\G002M015ItemInstance;
use App\Services\AssetRelationService;
use App\Services\DataExchange\XlsxDataFile;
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
                Tables\Actions\Action::make('exportScopedTable')->label('Ekspor Excel (.xlsx)')->icon('heroicon-o-arrow-down-tray')
                    ->authorize(fn (): bool => static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()))
                    ->action(fn () => $this->relationWorkbook()),
                Tables\Actions\Action::make('downloadTemplate')->label('Unduh Template')->icon('heroicon-o-document-arrow-down')
                    ->authorize(fn (): bool => $this->mayImportRelations())
                    ->action(fn () => $this->relationWorkbook(true)),
                Tables\Actions\Action::make('importData')->label('Impor Data')->icon('heroicon-o-arrow-up-tray')
                    ->authorize(fn (): bool => $this->mayImportRelations())
                    ->modalDescription('ID kosong menambah hubungan baru; ID terisi mengubah jenis hubungan pada aset induk ini. Gunakan ID Barang Satuan pada child_instance_id. Penghapusan tetap melalui tindakan Lepaskan Relasi.')
                    ->form([
                        Forms\Components\FileUpload::make('file')->label('Berkas Excel (.xlsx)')->required()
                            ->storeFiles(false)->acceptedFileTypes([XlsxDataFile::MIME_TYPE])->maxSize(5120),
                    ])->action(function (array $data): void {
                        abort_unless($data['file'] instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile, 422);
                        try {
                            $count = $this->importRelations($data['file']->getRealPath());
                        } catch (\Illuminate\Validation\ValidationException $exception) {
                            \Filament\Notifications\Notification::make()->title('Impor dibatalkan; tidak ada data yang disimpan')
                                ->body(implode('<br>', array_map('e', array_merge(...array_values($exception->errors())))))
                                ->danger()->persistent()->send();

                            return;
                        }
                        \Filament\Notifications\Notification::make()->title('Impor selesai')->body($count.' hubungan diproses.')->success()->send();
                        $this->resetTable();
                    }),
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


    private function mayImportRelations(): bool
    {
        return ! $this->isReadOnly()
            && static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass())
            && G002M015ItemInstanceResource::canEdit($this->getOwnerRecord());
    }

    private function relationWorkbook(bool $template = false): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless(static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()), 403);
        abort_if($template && ! $this->mayImportRelations(), 403);
        $rows = (function (): \Generator {
            foreach ($this->getFilteredSortedTableQuery()->with('childInstance')->lazy(200) as $record) {
                if (! $record->childInstance || ! G002M015ItemInstanceResource::canView($record->childInstance)) {
                    continue;
                }
                yield [$record->id, $record->child_instance_id, $record->relation_type, $record->childInstance?->code, $record->childInstance?->name];
            }
        })();

        return app(XlsxDataFile::class)->download(($template ? 'template-' : 'export-').'relasi-aset.xlsx',
            ['id', 'child_instance_id', 'relation_type', 'child_code', 'child_name'], $template ? [] : $rows);
    }

    private function importRelations(string $path): int
    {
        abort_unless($this->mayImportRelations(), 403);
        $rows = app(XlsxDataFile::class)->readRows($path, ['id', 'child_instance_id', 'relation_type', 'child_code', 'child_name']);

        return \Illuminate\Support\Facades\DB::transaction(function () use ($rows): int {
            $owner = $this->getOwnerRecord()->newQuery()->findOrFail($this->getOwnerRecord()->id);
            abort_unless(G002M015ItemInstanceResource::canEdit($owner), 403);
            $service = app(AssetRelationService::class);
            $seen = [];
            foreach ($rows as $line => $row) {
                try {
                    $data = \Illuminate\Support\Facades\Validator::make($row, [
                        'id' => 'nullable|integer|min:1',
                        'child_instance_id' => 'nullable|integer|min:1|required_without:id',
                        'relation_type' => 'required|in:component,contained,installed,bundle',
                    ])->validate();
                    if (filled($data['id'] ?? null)) {
                        if (isset($seen[$data['id']])) {
                            throw \Illuminate\Validation\ValidationException::withMessages(['id' => 'ID relasi duplikat.']);
                        }
                        $seen[$data['id']] = true;
                        $record = $owner->childRelations()->whereKey($data['id'])->first();
                        if (! $record || (filled($data['child_instance_id'] ?? null)
                            && (int) $data['child_instance_id'] !== (int) $record->child_instance_id)) {
                            throw \Illuminate\Validation\ValidationException::withMessages(['id' => 'Hubungan tidak ditemukan pada aset ini atau aset terkait berubah.']);
                        }
                        abort_unless(G002M015ItemInstanceResource::canView($record->childInstance), 403);
                        if ($record->relation_type !== $data['relation_type']) {
                            $service->changeType($record, $data['relation_type'], auth()->user());
                        }
                    } else {
                        $child = $this->relatedAssetChoices()->find($data['child_instance_id']);
                        if (! $child || ! G002M015ItemInstanceResource::canView($child)) {
                            throw \Illuminate\Validation\ValidationException::withMessages(['child_instance_id' => 'Aset terkait tidak tersedia dalam cakupan Anda.']);
                        }
                        $service->connect((int) $owner->id, (int) $child->id, $data['relation_type'], auth()->user());
                    }
                } catch (\Illuminate\Validation\ValidationException $exception) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'file' => 'Baris '.$line.': '.implode(' ', array_merge(...array_values($exception->errors()))),
                    ]);
                }
            }

            return count($rows);
        });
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
