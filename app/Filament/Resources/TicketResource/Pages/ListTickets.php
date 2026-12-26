<?php

namespace App\Filament\Resources\TicketResource\Pages;

use App\Filament\Resources\TicketResource;
use App\Models\TicketTeamMember;
use Filament\Actions;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListTickets extends ListRecords
{
    protected static string $resource = TicketResource::class;

    protected function authorizeAccess(): void
    {
        abort_unless(TicketResource::canViewAny(), 403);
    }

    public function hydrate(): void
    {
        $this->authorizeAccess();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('Buat Laporan Kerusakan')
                ->visible(fn (): bool => TicketResource::canCreate()),
        ];
    }

    public function getTabs(): array
    {
        $tabs = [
            'all' => Tab::make('Semua Tiket'),
            'reported' => Tab::make('Laporan Saya')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('reporter_id', auth()->id())),
            'mine' => Tab::make('Tugas Saya')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('assigned_to', auth()->id())),
            'progress' => Tab::make('Dalam Penanganan')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->whereIn('status', ['triaged', 'in_progress', 'waiting_parts', 'waiting_requester'])),
            'verification' => Tab::make('Menunggu Penyelesaian')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'resolved')),
        ];

        $user = auth()->user();
        if ($user?->is_enabled) {
            $tabs['my_approvals'] = Tab::make('Persetujuan Saya')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->whereHas('workOrderApprovals', fn (Builder $approvals) =>
                        app(\App\Services\WorkOrderWorkflowService::class)
                            ->scopeActionableCandidates($approvals, $user)));
        }
        $subordinates = $user ? TicketTeamMember::descendantsOf($user) : [];
        if ($subordinates !== []) {
            $tabs['team'] = Tab::make('Tugas Tim Saya')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('assigned_to', $subordinates));
        }
        if ($user?->isFacility() || $user?->isAssetManager()) {
            $tabs['approval'] = Tab::make('Tiket Perlu Ditinjau')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'open')
                    ->when(! $user->isAdmin(), fn (Builder $q) => $q->where(fn (Builder $scope) => $scope
                        ->when($user->isFacility(), fn (Builder $legacy) => $legacy->where('handling_scoped', false))
                        ->orWhereIn('g002_m003_item_management_id', $user->itemManagements()->pluck('g002_m003_item_management.id')))));
        }

        return $tabs;
    }
}
