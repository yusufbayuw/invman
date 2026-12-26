<?php

namespace App\Filament\Resources;

use App\Models\WorkOrderWorkflow;
use App\Services\WorkOrderWorkflowService;
use Filament\Forms;
use Filament\Forms\Form;
use App\Filament\Support\ModuleResource as Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class WorkOrderWorkflowResource extends Resource
{
    protected static string $moduleKey = 'work_orders';

    protected static ?string $model = WorkOrderWorkflow::class;
    protected static ?string $navigationGroup = 'Pengaturan';
    protected static ?int $navigationSort = 8;
    protected static ?string $navigationLabel = 'Alur Persetujuan Work Order';
    protected static ?string $navigationIcon = 'heroicon-o-adjustments-horizontal';
    protected static ?string $slug = 'work-order-workflows';

    public static function canViewAny(): bool { return static::moduleVisible() && (auth()->user()?->isAdmin() ?? false); }
    public static function canCreate(): bool { return static::moduleEnabled() && (static::canViewAny()); }
    public static function canEdit(Model $record): bool { return static::canViewAny() && $record->status === 'draft'; }
    public static function canDelete(Model $record): bool { return false; }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('g001_m001_unit_id')
                ->label('Unit (kosong = template semua unit)')
                ->relationship('unit', 'name')->searchable()->preload()->live()
                ->helperText('Kosong = seluruh unit. Cakupan unit dan pengelola tidak dapat diubah setelah dibuat.')
                ->disabled(fn (?WorkOrderWorkflow $record): bool => $record?->exists ?? false),
            Forms\Components\Select::make('g002_m003_item_management_id')
                ->label('Pengelola (opsional)')
                ->relationship('management', 'name')->searchable()->preload()->live()
                ->exists('g002_m003_item_management', 'id')
                ->helperText('Kosong = workflow umum. Workflow khusus pengelola diprioritaskan untuk tiket yang dirutekan ke kelompok tersebut, kemudian cakupan unit, lalu template umum. Anggota pengelola dan jabatan penugasan/pengesahan harus sesuai.')
                ->disabled(fn (?WorkOrderWorkflow $record): bool => $record?->exists ?? false),
            Forms\Components\Placeholder::make('workflow_scope_impact')
                ->label('Dampak cakupan')
                ->content(fn (Forms\Get $get): string => 'Tiket baru · '.($get('g001_m001_unit_id') ? 'Unit terpilih' : 'Semua unit').' · '.($get('g002_m003_item_management_id') ? 'Pengelola terpilih' : 'Workflow umum').'. Tiket existing tidak berubah.'),
            Forms\Components\Placeholder::make('version_info')
                ->label('Versi')
                ->content(fn (?WorkOrderWorkflow $record): string => $record ? 'Versi '.$record->version.' · '.$record->status : 'Draft versi baru (belum berlaku)'),
            Forms\Components\Select::make('assign_job_title_id')->label('Jabatan untuk persetujuan & penugasan teknisi')
                ->relationship('assignTitle', 'name', fn ($query) => $query->where('is_active', true))->searchable()->preload()
                ->helperText('Pejabat yang boleh menyetujui dan menugaskan teknisi. Jika kosong, gunakan kewenangan Fasilitas existing. Pemegang jabatan harus aktif dan sesuai cakupan.')->live(),
            Forms\Components\Toggle::make('require_initial_assessment')
                ->label('Wajibkan penerimaan dan penilaian awal')
                ->default(false)
                ->visible(fn (Forms\Get $get): bool => filled($get('assign_job_title_id')))
                ->dehydratedWhenHidden()
                ->dehydrateStateUsing(fn ($state, Forms\Get $get): bool => filled($get('assign_job_title_id')) && (bool) $state)
                ->helperText('Jika aktif, pengelola yang berwenang wajib menerima, menilai, dan menentukan penanganan sebelum persetujuan atau penugasan. Berlaku untuk tiket baru setelah publikasi.'),
            Forms\Components\Select::make('close_job_title_id')->label('Jabatan pengesahan akhir')
                ->relationship('closeTitle', 'name', fn ($query) => $query->where('is_active', true))->searchable()->preload()
                ->helperText('Jabatan untuk pengesahan penyelesaian. Kosong mempertahankan kewenangan Fasilitas existing; tidak membuat pekerjaan otomatis disetujui.')->live(),
            Forms\Components\Select::make('dispatch_job_title_id')->label('Jabatan teknisi lintas unit untuk laporan tanpa aset')
                ->relationship('dispatchTitle', 'name', fn ($query) => $query->where('is_active', true))->searchable()->preload()
                ->helperText('Khusus laporan tanpa aset: mengizinkan teknisi lintas unit bila masih anggota tim aktif dan mempunyai jabatan yang sesuai. Kosong = batas unit existing.')->live(),
            Forms\Components\Toggle::make('material_procurement_v4')->label('Aktifkan pengadaan material V4')
                ->default(false)->live()
                ->helperText('Berlaku pada tiket baru setelah publikasi manual. Atur tahap awal supervisor lalu manajer dengan jabatan yang sama seperti pengadaan.'),
            Forms\Components\Toggle::make('cash_settlement_v4')->label('Wajibkan pertanggungjawaban uang belanja V4')
                ->default(false)->live()
                ->visible(fn (Forms\Get $get): bool => (bool) $get('material_procurement_v4'))
                ->helperText('Tiket baru memakai versi ini. Pembelian tunai harus dipertanggungjawabkan sebelum penutupan.'),
            Forms\Components\Toggle::make('execution_qc_v4')->label('Aktifkan pelaksanaan dan QC hasil V4')
                ->default(false)->live()
                ->visible(fn (Forms\Get $get): bool => (bool) $get('material_procurement_v4') && (bool) $get('cash_settlement_v4'))
                ->helperText('Hasil berversi, bukti wajib, rekonsiliasi material, QC staf dan pelapor, diketahui supervisor lalu manajer.'),
            Forms\Components\Toggle::make('budget_backlog_v4')->label('Aktifkan pemeriksaan anggaran dan backlog RKA V4')
                ->default(false)
                ->visible(fn (Forms\Get $get): bool => (bool) $get('execution_qc_v4')
                    && (bool) $get('material_procurement_v4') && (bool) $get('cash_settlement_v4'))
                ->helperText('Wajibkan tindak lanjut untuk keputusan tanpa perbaikan atau penutupan tanpa kelayakan aset. Referensi RKA dicatat manual, bukan alokasi otomatis.'),
            Forms\Components\Select::make('purchase_supervisor_title_id')->label('Jabatan supervisor pengadaan')
                ->relationship('purchaseSupervisorTitle', 'name', fn ($query) => $query->where('is_active', true))->searchable()
                ->visible(fn (Forms\Get $get): bool => (bool) $get('material_procurement_v4'))
                ->required(fn (Forms\Get $get): bool => (bool) $get('material_procurement_v4')),
            Forms\Components\Select::make('purchase_manager_title_id')->label('Jabatan manajer pengadaan')
                ->relationship('purchaseManagerTitle', 'name', fn ($query) => $query->where('is_active', true))->searchable()
                ->visible(fn (Forms\Get $get): bool => (bool) $get('material_procurement_v4'))
                ->required(fn (Forms\Get $get): bool => (bool) $get('material_procurement_v4')),
            Forms\Components\Placeholder::make('workflow_authority_impact')
                ->label('Dampak pembagian kewenangan')
                ->content(fn (Forms\Get $get): string =>
                    ($get('assign_job_title_id') ? 'Penugasan teknisi mensyaratkan jabatan yang dipilih. ' : 'Penugasan teknisi mengikuti hak Fasilitas existing. ')
                    .($get('close_job_title_id') ? 'Pengesahan akhir mensyaratkan jabatan khusus. ' : 'Pengesahan akhir mengikuti hak Fasilitas existing. ')
                    .($get('dispatch_job_title_id') ? 'Dispatch teknisi lintas unit untuk laporan tanpa aset dapat diizinkan hanya untuk pemegang jabatan yang sesuai.' : 'Tidak ada kewenangan dispatch lintas unit tambahan.')),
            Forms\Components\Repeater::make('steps')->label('Tahapan persetujuan')
                ->schema([
                    // Identity is generated once for a new stage and retained on edit/reorder.
                    Forms\Components\Hidden::make('key')
                        ->default(fn (): string => 'step_'.str_replace('-', '_', (string) \Illuminate\Support\Str::uuid()))
                        ->dehydrateStateUsing(fn ($state): string => filled($state)
                            ? (string) $state : 'step_'.str_replace('-', '_', (string) \Illuminate\Support\Str::uuid())),
                    Forms\Components\TextInput::make('label')->label('Nama tahap')->required()->maxLength(150)
                        ->helperText('Label keputusan yang dibaca approver dan dicatat pada riwayat tiket.'),
                    Forms\Components\Toggle::make('requires_estimate')->label('Menyetujui vendor & nominal estimasi')->live()
                        ->helperText('Hanya untuk tahap sebelum penugasan. Jika aktif, approver menyetujui estimasi vendor/biaya terkini; pencatat tidak boleh menyetujui sendiri.'),
                    Forms\Components\Select::make('checkpoint')->label('Waktu persetujuan')->options([
                        'start' => 'Sebelum teknisi ditugaskan', 'final' => 'Sebelum pengesahan akhir',
                    ])->required()->live()->helperText('Tahap start menghalangi penugasan; final harus diselesaikan sebelum pengesahan akhir. Semua start wajib mendahului final.'),
                    Forms\Components\Select::make('resolver')->label('Siapa yang menyetujui?')->options([
                        'reporter_supervisor' => 'Atasan pelapor', 'job_title' => 'Pemegang jabatan tertentu',
                    ])->required()->live()->helperText('Atasan pelapor ditentukan dari Penugasan Jabatan; pemegang jabatan dipilih dari penugasan aktif sesuai unit/pengelola.'),
                    Forms\Components\Select::make('job_title_id')->label('Jabatan approver')
                        ->options(fn (): array => \App\Models\WorkOrderJobTitle::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()->live()
                        ->required(fn (Forms\Get $get): bool => $get('resolver') === 'job_title')
                        ->visible(fn (Forms\Get $get): bool => $get('resolver') === 'job_title')
                        ->helperText('Hanya pegawai dengan jabatan dan penugasan aktif serta cakupan sesuai yang memenuhi syarat menyetujui.'),
                    Forms\Components\Placeholder::make('workflow_step_impact')
                        ->label('Dampak tahap')
                        ->content(fn (Forms\Get $get): string =>
                            ($get('checkpoint') === 'final'
                                ? 'Tahap akhir: keputusan ini diperlukan sebelum pengesahan penyelesaian. '
                                : 'Tahap awal: keputusan ini diperlukan sebelum teknisi ditugaskan. ')
                            .($get('resolver') === 'job_title'
                                ? 'Approver dipilih dari pemegang jabatan yang ditentukan sesuai cakupan.'
                                : 'Approver ditentukan dari atasan aktif pelapor.')
                            .($get('requires_estimate') ? ' Versi estimasi vendor/biaya terbaru juga wajib disetujui.' : ''))
                        ->columnSpanFull(),
                ])->columns(2)->minItems(1)->maxItems(12)->reorderable()
                ->addActionLabel('Tambah tahap persetujuan')
                ->itemLabel(fn (array $state): string => filled($state['label'] ?? null) ? $state['label'] : 'Tahap baru')
                ->collapsible()
                ->helperText('Urutan tahap menentukan urutan keputusan. Semua tahap wajib disetujui sesuai checkpoint; perubahan baru berlaku setelah versi draft dipublikasikan.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        $table->headerActions(\App\Filament\Actions\ResourceDataActions::make(static::class));

        return $table->columns([
            Tables\Columns\TextColumn::make('unit.name')->label('Unit')->placeholder('Semua unit'),
            Tables\Columns\TextColumn::make('management.name')->label('Pengelola')->placeholder('Umum'),
            Tables\Columns\TextColumn::make('version')->label('Versi')->sortable(),
            Tables\Columns\TextColumn::make('status')->label('Status')->badge(),
            Tables\Columns\TextColumn::make('published_at')->label('Terbit')->dateTime(),
        ])->actions([
            Tables\Actions\EditAction::make()->visible(fn (WorkOrderWorkflow $record): bool => $record->status === 'draft'),
            Tables\Actions\Action::make('publish')->label('Publikasikan')->icon('heroicon-o-check-circle')
                ->color('success')->requiresConfirmation()
                ->modalHeading('Publikasikan aturan Work Order?')
                ->modalDescription(fn (WorkOrderWorkflow $record): string =>
                    'Unit: '.($record->unit?->name ?? 'SEMUA UNIT (template global)').'. '
                    .'Pengelola: '.($record->management?->name ?? 'UMUM').'. '
                    .'Versi: '.$record->version.'. '
                    .'Jumlah tahap: '.count($record->steps ?? []).'. '
                    .'Versi ini menjadi aturan untuk tiket BARU dan tidak dapat diedit atau dihapus. '
                    .'Tiket lama tetap menggunakan snapshot workflow sebelumnya. '
                    .'Pastikan jabatan, cakupan, dan approver aktif sudah diperiksa.')
                ->modalSubmitActionLabel('Ya, publikasikan')
                ->visible(fn (WorkOrderWorkflow $record): bool => $record->status === 'draft')
                ->action(fn (WorkOrderWorkflow $record) => app(WorkOrderWorkflowService::class)->publish($record, auth()->user())),
        ])->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => WorkOrderWorkflowResource\Pages\ListWorkflows::route('/'),
            'create' => WorkOrderWorkflowResource\Pages\CreateWorkflow::route('/create'),
            'edit' => WorkOrderWorkflowResource\Pages\EditWorkflow::route('/{record}/edit'),
        ];
    }
    public static function getRelations(): array
    {
        return [\App\Filament\Resources\RelationManagers\WorkOrderWorkflowApprovalsRelationManager::class];
    }
}
