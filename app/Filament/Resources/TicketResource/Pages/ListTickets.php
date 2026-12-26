<?php

namespace App\Filament\Resources\TicketResource\Pages;

use App\Filament\Resources\TicketResource;
use App\Models\TicketTeamMember;
use App\Services\WorkOrderWorkflowService;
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

    public function mount(): void
    {
        parent::mount();
        $this->normalizeActiveTab();
    }

    public function hydrate(): void
    {
        $this->authorizeAccess();
        $this->normalizeActiveTab();
    }

    public function updatedActiveTab(): void
    {
        // Recompute the tabs for a new selection or changed authority.
        unset($this->cachedTabs);
        $this->normalizeActiveTab();
        $this->resetPage();
    }

    private function normalizeActiveTab(): void
    {
        if (! array_key_exists($this->activeTab ?? '', $this->getCachedTabs())) {
            $this->activeTab = 'all';
        }
    }

    public function getDefaultActiveTab(): string
    {
        $tabs = $this->getCachedTabs();
        $user = auth()->user();

        return match (true) {
            isset($tabs['approval']) => 'approval',
            isset($tabs['mine']) && $user?->ticketTeamMember()->where('is_active', true)->exists() => 'mine',
            isset($tabs['my_approvals']) => 'my_approvals',
            isset($tabs['reported']) => 'reported',
            default => 'all',
        };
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
        $tabs = ['all' => Tab::make('Semua Tiket')];
        $user = auth()->user();

        if (! $user?->is_enabled || ! TicketResource::canViewAny()) {
            return $tabs;
        }

        $visible = TicketResource::getEloquentQuery();
        if (TicketResource::canCreate() || (clone $visible)->where('reporter_id', $user->id)->exists()) {
            $tabs['reported'] = Tab::make('Laporan Saya')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('reporter_id', $user->id));
        }
        if ($user->ticketTeamMember()->where('is_active', true)->exists()
            || (clone $visible)->where('assigned_to', $user->id)->exists()) {
            $tabs['mine'] = Tab::make('Tugas Saya')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('assigned_to', $user->id));
        }
        // An explicit approval inbox link can remain empty after the last decision;
        // never turn it into a broader list on revocation or completion.
        $actionable = fn (Builder $approvals) => app(WorkOrderWorkflowService::class)
            ->scopeActionableCandidates($approvals, $user);
        if ($this->activeTab === 'my_approvals' || (clone $visible)->whereHas('workOrderApprovals', $actionable)->exists()) {
            $tabs['my_approvals'] = Tab::make('Persetujuan Saya')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('workOrderApprovals', $actionable));
        }
        $tabs['progress'] = Tab::make('Dalam Penanganan')
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->whereIn('status', ['triaged', 'in_progress', 'waiting_parts', 'waiting_requester']));
        $tabs['verification'] = Tab::make('Menunggu Penyelesaian')
            ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'resolved'));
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
