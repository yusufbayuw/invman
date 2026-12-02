<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketTeamMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class TicketVisibility
{
    public function query(?User $user): Builder
    {
        $query = Ticket::query();

        $modules = app(ModuleManager::class);
        if (! $user || ! $user->is_enabled || ! $modules->enabled('tickets')) {
            return $query->whereRaw('1=0');
        }
        // Do not reinterpret historical advanced maintenance as simple.
        if (! $modules->enabled('work_orders')) {
            $query->where(fn (Builder $visible) => $visible->whereDoesntHave('maintenance')->orWhere('workflow_mode', 'simple'));
        }
        if ($user->isFacility()) {
            return $query;
        }

        $managementIds = $user->itemManagements()->pluck('g002_m003_item_management.id');
        $descendantIds = TicketTeamMember::descendantsOf($user);

        return $query->where(function (Builder $visible) use ($user, $managementIds, $descendantIds): void {
            $visible->where('reporter_id', $user->id)
                ->orWhere('assigned_to', $user->id);

            if ($descendantIds !== []) {
                $visible->orWhereIn('assigned_to', $descendantIds);
            }

            $visible->orWhereHas('workOrderApprovals', fn (Builder $approvals) => $approvals
                ->tap(fn (Builder $query) => app(WorkOrderWorkflowService::class)->scopeEligibleCandidates($query, $user)));

            if ($managementIds->isNotEmpty()) {
                $visible->orWhereIn('g002_m003_item_management_id', $managementIds);
            }
        });
    }

    public function canView(?User $user, Ticket $ticket): bool
    {
        return $user !== null && $this->query($user)->whereKey($ticket->id)->exists();
    }

    public function canManage(?User $user, Ticket $ticket): bool
    {
        if (! $user || ! $user->is_enabled || ! $this->canView($user, $ticket)) {
            return false;
        }
        return $user->isFacility()
            || $ticket->assigned_to === $user->id
            || (filled($ticket->g002_m003_item_management_id)
                && $user->itemManagements()->whereKey($ticket->g002_m003_item_management_id)->exists());
    }
}
