<?php

namespace App\Http\Controllers;

use App\Models\Ticket;
use App\Services\TicketVisibility;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TicketMaintenancePdfController extends Controller
{
    public function __invoke(Request $request, Ticket $ticket, TicketVisibility $access): Response
    {
        abort_unless($access->canView($request->user(), $ticket) && $ticket->maintenance()->exists(), 404);
        $ticket->load(['maintenance.approver', 'maintenance.technician', 'maintenance.verifier',
            'maintenance.finalApprover', 'operationalOverrides.actor', 'operationalOverrides.subject', 'workOrderApprovals.decisionMaker', 'workOrderApprovals.workflow',
            'workOrderApprovalHistory.decisionMaker', 'workOrderRevisions.actor', 'reporter', 'unit', 'category',
            'visibleAssets', 'assignee', 'management', 'workOrderIntake.receiver', 'workOrderAssessments.recorder',
            'handlingPlan.recorder', 'handlingPlan.acknowledger', 'workOrderEstimates', 'workOrderMaterials',
            'currentExecutionResult.decisions.actor', 'currentExecutionResult.submitter']);

        $pdf = Pdf::loadView('pdf.tickets.maintenance', ['ticket' => $ticket])
            ->setPaper('a4', 'portrait')
            ->setOption('isRemoteEnabled', false);

        $filename = 'perawatan-'.$ticket->number.'.pdf';

        // The same authorization applies to both in-page preview and download.
        return ($request->boolean('preview') ? $pdf->stream($filename) : $pdf->download($filename))
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Frame-Options', 'SAMEORIGIN');
    }
}
