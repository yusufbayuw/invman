<?php

namespace App\Filament\Pages;

use App\Filament\Resources\TicketResource;
use App\Filament\Support\WorkOrderBacklogForms;
use App\Models\WorkOrderBacklog;
use App\Services\WorkOrderBacklogService;
use App\Services\TicketVisibility;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class BacklogRka extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';
    protected static ?string $navigationGroup = 'Laporan';
    protected static ?int $navigationSort = 20;
    protected static ?string $title = 'Backlog RKA';
    protected static string $view = 'filament.pages.backlog-rka';

    public static function canAccess(): bool
    {
        return app(WorkOrderBacklogService::class)->query(auth()->user())->exists();
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function table(Table $table): Table
    {
        return $table->query(app(WorkOrderBacklogService::class)->query(auth()->user())
                ->with(['ticket:id,number,status,reporter_id,assigned_to,g001_m001_unit_id,g002_m003_item_management_id,procurement_workflow_id,workflow_mode,title,description,location', 'budgetReview', 'owner']))
            ->description('Tindak lanjut tetap aktif meskipun tiket ditutup. Status diajukan atau selesai merupakan catatan manual, bukan alokasi RKA atau pelepasan aset.')
            ->defaultSort('due_on')
            ->columns([
                Tables\Columns\TextColumn::make('ticket.number')->label('Work Order')->searchable()
                    ->description(fn (WorkOrderBacklog $record) => $record->ticket_snapshot['title'] ?? ''),
                Tables\Columns\TextColumn::make('unit_snapshot')->label('Unit')
                    ->state(fn (WorkOrderBacklog $record) => $record->ticket_snapshot['unit'] ?? '-'),
                Tables\Columns\TextColumn::make('source_reason')->label('Sumber')->badge()
                    ->formatStateUsing(fn ($state) => WorkOrderBacklogService::REASONS[$state] ?? $state),
                Tables\Columns\TextColumn::make('budgetReview.availability')->label('Anggaran')->badge()
                    ->formatStateUsing(fn ($state) => WorkOrderBacklogService::AVAILABILITY[$state] ?? $state),
                Tables\Columns\TextColumn::make('budgetReview.estimate_idr')->label('Estimasi (Rp)')
                    ->numeric(decimalPlaces: 0)->placeholder('Belum diketahui')->sortable(),
                Tables\Columns\TextColumn::make('target_year')->label('Tahun usulan')->sortable(),
                Tables\Columns\TextColumn::make('risk')->label('Risiko')->badge()
                    ->formatStateUsing(fn ($state) => WorkOrderBacklogService::RISKS[$state] ?? $state)
                    ->color(fn ($state) => in_array($state, ['high', 'critical'], true) ? 'danger' : ($state === 'moderate' ? 'warning' : 'gray')),
                Tables\Columns\TextColumn::make('owner.name')->label('PIC'),
                Tables\Columns\TextColumn::make('due_on')->label('Tinjau sebelum')->date('d M Y')->sortable()
                    ->color(fn (WorkOrderBacklog $record) => $record->due_on->isBefore(today())
                        && in_array($record->status, ['open', 'submitted', 'review_required'], true) ? 'danger' : 'gray'),
                Tables\Columns\TextColumn::make('status')->label('Tindak lanjut')->badge()
                    ->formatStateUsing(fn ($state) => WorkOrderBacklogService::STATUSES[$state] ?? $state),
                Tables\Columns\TextColumn::make('ticket.status')->label('Status tiket')->badge()->toggleable(),
            ])->filters([
                Tables\Filters\SelectFilter::make('target_year')->label('Tahun usulan')
                    ->options(fn () => app(WorkOrderBacklogService::class)->query(auth()->user())
                        ->distinct()->orderByDesc('target_year')->pluck('target_year', 'target_year')->all()),
                Tables\Filters\SelectFilter::make('status')->options(WorkOrderBacklogService::STATUSES),
                Tables\Filters\SelectFilter::make('risk')->options(WorkOrderBacklogService::RISKS),
                Tables\Filters\Filter::make('overdue')->label('Lewat batas tinjauan')
                    ->query(fn ($query) => $query->whereIn('status', ['open', 'submitted', 'review_required'])->whereDate('due_on', '<', today())),
            ])->headerActions([
                Tables\Actions\Action::make('export_rka')->label('Ekspor Rekomendasi RKA (.xlsx)')->icon('heroicon-o-arrow-down-tray')
                    ->form([
                        Forms\Components\Select::make('year')->label('Tahun usulan')->required()
                            ->options(fn () => app(WorkOrderBacklogService::class)->query(auth()->user())
                                ->whereIn('status', ['open', 'submitted'])->distinct()->orderByDesc('target_year')->pluck('target_year', 'target_year')->all()),
                    ])
                    ->modalDescription('Mengekspor usulan aktif dalam cakupan jabatan Anda untuk tahun pilihan, bukan mengirimnya ke sistem RKA. Usulan lama yang memerlukan rekonsiliasi tidak ikut diekspor.')
                    ->action(fn (array $data) => app(WorkOrderBacklogService::class)->export(auth()->user(), (int) $data['year'])),
            ])->actions([
                Tables\Actions\Action::make('ticket')->label('Buka Tiket')->icon('heroicon-o-arrow-top-right-on-square')
                    ->visible(fn (WorkOrderBacklog $record) => app(TicketVisibility::class)->canView(auth()->user(), $record->ticket))
                    ->url(fn (WorkOrderBacklog $record) => TicketResource::getUrl('view', ['record' => $record->ticket_id])),
                Tables\Actions\Action::make('detail')->label('Rincian & Histori')->icon('heroicon-o-document-text')
                    ->modalSubmitAction(false)
                    ->fillForm(function (WorkOrderBacklog $record): array {
                        $snapshot = $record->ticket_snapshot;
                        $r = $record->budgetReview;
                        return [
                            'identity' => ($snapshot['number'] ?? '').' · '.($snapshot['title'] ?? '')."\n".
                                ($snapshot['unit'] ?? '-').' · '.($snapshot['location'] ?? '-')."\n".
                                collect($snapshot['assets'] ?? [])->map(fn ($a) => $a['type'].':'.$a['id'].' · '.$a['name'])->implode("\n"),
                            'budget' => 'Tahun '.$r->budget_year.' · '.WorkOrderBacklogService::AVAILABILITY[$r->availability].
                                "\nEstimasi Rp ".($r->estimate_idr ?? 'belum diketahui').' · Tersedia Rp '.($r->available_idr ?? 'belum diketahui').
                                "\nReferensi ".($r->reference ?? '-')."\n".$r->notes,
                            'recommendation' => $record->recommendation,
                            'history' => $record->events()->orderByDesc('version')->get()->map(fn ($event) =>
                                'v'.$event->version.' · '.$event->action.' · '.$event->recorded_at->format('d M Y H:i').' · Pelaku #'.$event->actor_id.
                                "\n".($event->before['status'] ?? '-').' → '.($event->after['status'] ?? '-').
                                ' · Tahun '.($event->before['target_year'] ?? '-').' → '.($event->after['target_year'] ?? '-').
                                "\n".$event->notes.
                                (filled($event->after['external_reference'] ?? null) ? "\nPengajuan: ".$event->after['external_reference'] : '').
                                (filled($event->after['resolution_reference'] ?? null) ? "\nBukti tindak lanjut: ".$event->after['resolution_reference'] : ''))->implode("\n\n"),
                        ];
                    })
                    ->form([
                        Forms\Components\Textarea::make('identity')->label('Identitas sumber')->disabled()->dehydrated(false),
                        Forms\Components\Textarea::make('budget')->label('Hasil pemeriksaan terbaru')->rows(5)->disabled()->dehydrated(false),
                        Forms\Components\Textarea::make('recommendation')->label('Rekomendasi')->disabled()->dehydrated(false),
                        Forms\Components\Textarea::make('history')->label('Histori versi tindak lanjut')->rows(10)->disabled()->dehydrated(false),
                    ]),
                Tables\Actions\ActionGroup::make([
                    $this->transitionAction('submit', 'Catat Pengajuan RKA'),
                    $this->transitionAction('withdraw', 'Rekonsiliasi / Tarik Usulan'),
                    $this->transitionAction('carry', 'Bawa ke Tahun Berikutnya'),
                    $this->transitionAction('takeover', 'Ambil Tanggung Jawab'),
                    $this->transitionAction('complete', 'Catat Tindak Lanjut Selesai'),
                ])->label('Tindak Lanjut')->button()->icon('heroicon-o-arrow-path'),
            ])->bulkActions([])
            ->emptyStateHeading('Tidak ada tindak lanjut pada filter ini');
    }

    private function transitionAction(string $action, string $label): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('backlog_'.$action)->label($label)
            ->visible(fn (WorkOrderBacklog $record) => app(WorkOrderBacklogService::class)->canTransition($record, auth()->user(), $action))
            ->fillForm(fn (WorkOrderBacklog $record) => ['expected_version' => $record->version]
                + ($action === 'carry' ? ['target_year' => max(now()->year, $record->target_year + 1), 'due_on' => now()->addDays(30)->toDateString()] : []))
            ->form(WorkOrderBacklogForms::transition($action))
            ->modalDescription(match ($action) {
                'submit' => 'Gunakan referensi pengajuan yang benar-benar sudah dilakukan. Tidak ada pengiriman otomatis.',
                'withdraw' => 'Catat bukti rekonsiliasi atau penarikan usulan di luar aplikasi, sebelum meninjau ulang.',
                'carry' => 'Usulan terbuka dipindahkan ke tahun target baru dengan histori tetap utuh. Pengajuan eksternal harus direkonsiliasi dulu.',
                'takeover' => 'Anda menjadi PIC aktif berikutnya. Pemilik sebelumnya tetap tercatat dalam histori.',
                'complete' => 'Manajer mencatat bukti tindak lanjut nyata setelah tiket ditutup. Tidak melepaskan blokir aset atau menyatakan pembayaran lunas.',
            })
            ->action(function (WorkOrderBacklog $record, array $data) use ($action): void {
                app(WorkOrderBacklogService::class)->transition($record, auth()->user(), (int) $data['expected_version'], $action, $data);
                Notification::make()->title('Tindak lanjut diperbarui')->success()->send();
            });
    }
}
