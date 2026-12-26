<?php

namespace App\Services;

use App\Models\ItemManagementMembership;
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
        $workOrdersEnabled = $modules->enabled('work_orders');
        if (! $workOrdersEnabled) {
            $query->where(fn (Builder $visible) => $visible->whereDoesntHave('maintenance')->orWhere('workflow_mode', 'simple'));
        }
        if ($user->isFacility()) {
            return $query;
        }

        $managementIds = $user->itemManagements()->pluck('g002_m003_item_management.id');
        $descendantIds = TicketTeamMember::descendantsOf($user);

        return $query->where(function (Builder $visible) use ($user, $managementIds, $descendantIds, $workOrdersEnabled): void {
            $visible->where('reporter_id', $user->id)
                ->orWhere('assigned_to', $user->id);

            if ($descendantIds !== []) {
                $visible->orWhereIn('assigned_to', $descendantIds);
            }

            if ($workOrdersEnabled) {
                $workflow = app(WorkOrderWorkflowService::class);
                $visible->orWhereHas('workOrderApprovals', fn (Builder $approvals) =>
                    $workflow->scopeEligibleCandidates($approvals, $user));
                $visible->orWhere(fn (Builder $tickets) => $workflow->scopeClosingAuthority($tickets, $user));
            }

            if ($managementIds->isNotEmpty()) {
                $visible->orWhereIn('g002_m003_item_management_id', $managementIds);
            }
        });
    }

    public function canView(?User $user, Ticket $ticket): bool
    {
        return $user !== null && $this->query($user)->whereKey($ticket->id)->exists();
    }

    /** Scope for normal handling; configured approval roles remain independent. */
    public function hasHandlingScope(?User $user, Ticket $ticket): bool
    {
        return $user && $user->is_enabled && (! $ticket->handling_scoped || $user->isAdmin()
            || ($ticket->g002_m003_item_management_id
                && ItemManagementMembership::containsCurrent($user->id, $ticket->g002_m003_item_management_id)));
    }

    public function canOverride(?User $actor, ?User $subject, Ticket $ticket): bool
    {
        return $actor && $this->hasHandlingScope($actor, $ticket)
            && app(HierarchyOverrideService::class)->can($actor, $subject,
                $ticket->g001_m001_unit_id, $ticket->g002_m003_item_management_id);
    }

    public function authorizeOverride(User $actor, ?User $subject, Ticket $ticket): void
    {
        if (! $this->canOverride($actor, $subject, $ticket)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['override' => 'Tidak berwenang menggantikan petugas pada pengelola tiket ini.']);
        }
    }

    public function canManage(?User $user, Ticket $ticket): bool
    {
        if (! $user || ! $user->is_enabled || ! $this->canView($user, $ticket)) {
            return false;
        }
        return ($user->isFacility() && $this->hasHandlingScope($user, $ticket))
            || ($ticket->assigned_to === $user->id && (! $ticket->handling_scoped || TicketTeamMember::qualifiesFor($ticket, $user)))
            || (filled($ticket->g002_m003_item_management_id)
                && ItemManagementMembership::containsCurrent($user->id, $ticket->g002_m003_item_management_id));
    }
}
