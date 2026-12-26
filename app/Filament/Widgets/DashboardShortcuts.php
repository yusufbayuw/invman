<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\AjukanPeminjaman;
use App\Filament\Pages\PeminjamanCepat;
use App\Filament\Pages\PeminjamanSaya;
use App\Filament\Pages\PendapatTeknis;
use App\Filament\Pages\PengetahuanHasilPekerjaan;
use App\Filament\Pages\PersetujuanPengadaan;
use App\Filament\Pages\TugasTeknisi;
use App\Filament\Resources\G004M008ActivityResource;
use App\Filament\Resources\TicketResource;
use App\Models\TicketTeamMember;
use App\Services\ModuleManager;
use App\Services\WorkOrderConsultationService;
use App\Services\WorkOrderWorkflowService;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;

class DashboardShortcuts extends Widget
{
    protected static string $view = 'filament.widgets.dashboard-shortcuts';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    public function shortcuts(): array
    {
        $user = auth()->user();
        $modules = app(ModuleManager::class);
        $canCreateTicket = TicketResource::canCreate();
        $canViewLoans = PeminjamanSaya::canAccess();
        $links = [];
        if (PeminjamanCepat::canAccess()) {
            $links[] = $this->link('Ajukan Peminjaman', 'Satu jenis aset, formulir ringkas. Opsi multi-aset tersedia.', 'heroicon-o-bolt', PeminjamanCepat::getUrl(), 'action');
        }
        if (AjukanPeminjaman::canAccess()) {
            $links[] = $this->link('Pengajuan Multi-aset', 'Pengajuan lengkap untuk beberapa kebutuhan atau draf.', 'heroicon-o-squares-plus', AjukanPeminjaman::getUrl(), 'secondary');
        }
        if ($canCreateTicket) {
            $links[] = $this->link('Laporan Kerusakan', 'Laporkan kerusakan dan pantau penanganannya.', 'heroicon-o-wrench-screwdriver', TicketResource::getUrl('create'), 'action');
        }
        // Each shortcut reuses the corresponding inbox's existing scope.
        // A procurement approver may not have general access to the ticket.
        if ($user?->is_enabled) {
            if (PersetujuanPengadaan::canAccess()) {
                $links[] = $this->link('Putuskan Pengadaan', 'Permintaan material menunggu keputusan Anda.', 'heroicon-o-shopping-cart', PersetujuanPengadaan::getUrl(), 'queue');
            }
            if (PengetahuanHasilPekerjaan::canAccess()) {
                $links[] = $this->link('Ketahui Hasil Pekerjaan', 'Hasil QC menunggu pencatatan diketahui oleh Anda.', 'heroicon-o-check-circle', PengetahuanHasilPekerjaan::getUrl(), 'queue');
            }
            if (app(WorkOrderConsultationService::class)->inbox($user)
                ->where('status', 'pending')->whereHas('ticket', fn (Builder $ticket) => $ticket->where('status', 'open'))->exists()) {
                $links[] = $this->link('Jawab Pendapat Teknis', 'Ada pertanyaan teknis yang menunggu jawaban Anda.', 'heroicon-o-chat-bubble-left-right', PendapatTeknis::getUrl(), 'queue');
            }
        }
        if ($user && TicketResource::canViewAny()) {
            if (TicketResource::getEloquentQuery()->whereHas('workOrderApprovals', fn (Builder $approvals) =>
                app(WorkOrderWorkflowService::class)->scopeActionableCandidates($approvals, $user))->exists()) {
                $links[] = $this->link('Persetujuan Saya', 'Buka tahap Work Order yang menunggu keputusan Anda.', 'heroicon-o-clipboard-document-check', TicketResource::getUrl(parameters: ['activeTab' => 'my_approvals']), 'queue');
            }
            if (TicketTeamMember::descendantsOf($user) !== []) {
                $links[] = $this->link('Tugas Tim Saya', 'Pantau tiket yang ditugaskan kepada anggota tim Anda.', 'heroicon-o-user-group', TicketResource::getUrl(parameters: ['activeTab' => 'team']));
            }
            if ($user->isFacility() || $user->isAssetManager()) {
                $links[] = $this->link('Tiket Perlu Ditinjau', 'Buka antrean triase dalam kewenangan Anda.', 'heroicon-o-inbox-stack', TicketResource::getUrl(parameters: ['activeTab' => 'approval']), 'queue');
            }
            $reporterOnly = $user->isSarpras() && ! $user->isFacility() && ! $user->isAssetManager()
                && ! $user->ticketTeamMember()->where('is_active', true)->exists();
            $links[] = $this->link($canCreateTicket ? 'Pantau Laporan' : 'Buka Tiket', 'Lihat status, percakapan, dan riwayat penanganan.', 'heroicon-o-ticket', TicketResource::getUrl(parameters: ['activeTab' => $reporterOnly ? 'reported' : 'all']));
        }
        if ($user?->isFacility() && G004M008ActivityResource::canViewAny()
            && $modules->anyLoanTypeEnabled()) {
            $links[] = $this->link('Tinjau Pengajuan', 'Periksa kebutuhan dan persetujuan.', 'heroicon-o-inbox-stack', G004M008ActivityResource::getUrl(), 'queue');
        }
        if ($canViewLoans) {
            $links[] = $this->link(PeminjamanSaya::getNavigationLabel(), 'Lihat status dan tindak lanjut pinjaman.', 'heroicon-o-clipboard-document-list', PeminjamanSaya::getUrl());
        }
        if (TugasTeknisi::hasActiveTasks()) {
            $links[] = $this->link('Tugas Saya', 'Dokumentasikan pekerjaan dan kirim hasil.', 'heroicon-o-wrench-screwdriver', TugasTeknisi::getUrl(), 'queue');
        }
        if ($canViewLoans && $modules->enabled('public_schedule')) {
            $links[] = $this->link('Lihat Jadwal', 'Cek jadwal peminjaman aset.', 'heroicon-o-calendar-days', url('/'));
        }

        return $links;
    }

    public function prioritizesQueue(): bool
    {
        $user = auth()->user();

        return $user && ($user->isFacility() || $user->isAssetManager()
            || ! $user->isSarpras());
    }

    private function link(string $label, string $description, string $icon, string $url, string $group = 'monitor'): array
    {
        $featured = $group === 'action';

        return compact('label', 'description', 'icon', 'url', 'group', 'featured');
    }
}
