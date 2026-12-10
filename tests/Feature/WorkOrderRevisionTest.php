<?php

namespace Tests\Feature;

use App\Models\G001M001Unit;
use App\Models\G002M003ItemManagement;
use App\Models\G003M006Room;
use App\Models\TicketCategory;
use App\Models\User;
use App\Models\WorkOrderAssignment;
use App\Models\WorkOrderJobTitle;
use App\Models\WorkOrderWorkflow;
use App\Services\ModuleManager;
use App\Services\TicketAssetSafetyService;
use App\Services\TicketMaintenanceService;
use App\Services\TicketService;
use App\Services\WorkOrderHandlingService;
use App\Services\WorkOrderIntakeService;
use App\Services\WorkOrderConsultationService;
use App\Services\WorkOrderEstimateService;
use App\Services\WorkOrderRevisionService;
use App\Filament\Pages\PendapatTeknis;
use App\Filament\Resources\TicketResource;
use App\Filament\Resources\TicketResource\Pages\ViewTicket;
use Filament\Facades\Filament;
use Livewire\Livewire;
use App\Services\WorkOrderWorkflowService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WorkOrderRevisionTest extends TestCase
{
    use RefreshDatabase;

    private function setupFlow(bool $configured = true, bool $withAsset = false, bool $ordered = false, bool $requireInitial = false): array
    {
        $this->seed(RoleSeeder::class);
        $unit = G001M001Unit::query()->create(['name' => 'SMA Simulasi WO']);
        $reporter = User::factory()->create(['g001_m001_unit_id' => $unit->id]);
        $reporter->assignRole(config('role.sarpras'));
        $supervisor = User::factory()->create(['g001_m001_unit_id' => $unit->id]);
        $manager = User::factory()->create();
        $manager->assignRole(config('role.fasilitas'));
        $technician = User::factory()->create();
        $technician->assignRole(config('role.fasilitas'));
        $other = User::factory()->create();

        $headTitle = WorkOrderJobTitle::query()->create(['name' => 'Kepala Sarpras']);
        $managerTitle = WorkOrderJobTitle::query()->create(['name' => 'Manager Fasilitas']);
        WorkOrderAssignment::query()->create([
            'user_id' => $reporter->id, 'work_order_job_title_id' => $headTitle->id,
            'g001_m001_unit_id' => $unit->id, 'supervisor_user_id' => $supervisor->id,
        ]);
        $assignment = WorkOrderAssignment::query()->create([
            'user_id' => $manager->id, 'work_order_job_title_id' => $managerTitle->id,
            'g001_m001_unit_id' => $unit->id,
        ]);
        $steps = [
            ['key' => 'supervisor', 'label' => 'Diketahui Atasan', 'checkpoint' => 'start',
                'resolver' => 'reporter_supervisor'],
            ['key' => 'manager', 'label' => 'Pengesahan Manager', 'checkpoint' => 'final',
                'resolver' => 'job_title', 'job_title_id' => $managerTitle->id],
        ];
        if ($ordered) {
            $steps[0]['requires_estimate'] = true;
            array_splice($steps, 1, 0, [[
                'key' => 'manager_start', 'label' => 'Persetujuan Awal Manager', 'checkpoint' => 'start',
                'resolver' => 'job_title', 'job_title_id' => $managerTitle->id,
            ]]);
            $steps[] = ['key' => 'supervisor_final', 'label' => 'Konfirmasi Atasan', 'checkpoint' => 'final',
                'resolver' => 'reporter_supervisor'];
        }
        $workflow = WorkOrderWorkflow::query()->create([
            'g001_m001_unit_id' => $unit->id, 'version' => 1,
            'status' => 'published', 'published_at' => now(), 'created_by' => $manager->id,
            'assign_job_title_id' => $configured ? $managerTitle->id : null,
            'require_initial_assessment' => $requireInitial,
            'close_job_title_id' => $managerTitle->id,
            'steps' => $steps,
        ]);
        $asset = [];
        if ($withAsset) {
            $group = G002M003ItemManagement::query()->create(['name' => 'Pengelola Gedung']);
            $room = G003M006Room::withoutEvents(fn () => G003M006Room::query()->create([
                'name' => 'Ruang 101', 'g001_m001_unit_id' => $unit->id,
                'g002_m003_item_management_id' => $group->id,
                'is_borrowable' => true, 'status' => 'Tersedia',
            ]));
            $asset = ['asset_type' => 'room', 'asset_id' => $room->id];
        }
        $ticket = app(TicketService::class)->open($reporter, [
            'ticket_category_id' => TicketCategory::query()->where('slug', 'maintenance_hvac')->firstOrFail()->id,
            'title' => 'Perbaikan fasilitas ruang sekolah',
            'description' => 'Plafon ruangan rusak dan perlu ditinjau oleh petugas.',
            'location' => 'Gedung SMA Ruang 101',
        ] + $asset);
        return compact('unit', 'reporter', 'supervisor', 'manager', 'technician', 'other',
            'assignment', 'ticket', 'workflow', 'asset');
    }


    private function rejectStart(array $d): \App\Models\WorkOrderApproval
    {
        $step = $d['ticket']->workOrderApprovals()->where('checkpoint', 'start')->firstOrFail();
        app(WorkOrderWorkflowService::class)->decide($step, $d['supervisor'], false, 'Lengkapi keterangan lokasi kerusakan.');
        return $step->fresh();
    }

    private function corrected(array $d): array
    {
        return $d['ticket']->only(['title', 'description', 'location', 'reported_urgency'])
            + []; // retain the original reporting context
    }

    private function resubmit(array $d, int $id): void
    {
        $report = $this->corrected($d);
        $report['description'] = 'Panel plafon lantai dua rusak, terdapat dua sambungan longgar.';
        app(WorkOrderRevisionService::class)->resubmit($d['ticket'], $d['reporter'], $id,
            'Lokasi dan kondisi kerusakan sudah dilengkapi.', $report);
    }

    private function deny(callable $action): void
    {
        try { $action(); $this->fail('Unauthorized or stale mutation accepted'); }
        catch (ValidationException $exception) { $this->assertNotEmpty($exception->errors()); }
    }

    private function finishAndVerify(array $d): void
    {
        $m = app(TicketMaintenanceService::class);
        $m->finish($d['ticket'], $d['technician'], 'Panel plafon longgar', 'Sambungan diganti dan diuji', [], 'complete');
        $m->verify($d['ticket'], $d['reporter'], true, 'Hasil sudah diperiksa.');
    }

    public function test_rejected_report_resubmits_on_same_ticket_and_preserves_decisions_and_workflow(): void
    {
        $d = $this->setupFlow(); $w = app(WorkOrderWorkflowService::class);
        $old = $this->rejectStart($d);
        $this->resubmit($d, $old->id);
        $ticket = $d['ticket']->fresh();
        $this->assertSame('open', $ticket->status);
        $this->assertSame('rejected', $old->fresh()->status);
        $this->assertNotNull($old->fresh()->superseded_at);
        $this->assertSame('Lengkapi keterangan lokasi kerusakan.', $old->fresh()->notes);
        $this->assertSame(4, $ticket->workOrderApprovalHistory()->count());
        $this->assertSame(2, $ticket->workOrderApprovals()->count());
        $this->assertSame(2, $ticket->workOrderApprovals()->min('revision'));
        $revision = $ticket->workOrderRevisions()->firstOrFail();
        $this->assertSame($d['ticket']->description, $revision->before['description']);
        $this->assertSame($ticket->description, $revision->after['description']);
        $this->assertSame($d['workflow']->id, $w->next($ticket, 'start')->work_order_workflow_id);
        $this->deny(fn () => $w->decide($old, $d['supervisor'], true, 'Stale replay'));
        $this->deny(fn () => $this->resubmit($d, $old->id));
        $this->deny(fn () => app(TicketMaintenanceService::class)->approve($ticket, $d['manager'], $d['technician']->id));
        $w->decide($w->next($ticket, 'start'), $d['supervisor'], true, 'Laporan revisi disetujui.');
        $m = app(TicketMaintenanceService::class);
        $m->approve($ticket, $d['manager'], $d['technician']->id);
        $m->accept($ticket, $d['technician']);
        $this->finishAndVerify($d);
        $w->decide($w->next($ticket, 'final'), $d['manager'], true, 'Pengesahan akhir.');
        $m->close($ticket, $d['manager'], true);
        $this->assertSame('closed', $ticket->fresh()->status);
        $this->assertSame(1, $ticket->events()->where('action', 'work_order_revision_submitted')->count());
        $html = view('pdf.tickets.maintenance', ['ticket' => $ticket->fresh()])->render();
        $this->assertStringContainsString('Revisi 1 · Arsip', $html);
        $this->assertStringContainsString('Lengkapi keterangan lokasi kerusakan.', $html);
        $this->assertStringContainsString('Pengiriman ulang revisi 2', $html);
    }

    public function test_revision_rejects_foreign_actor_disabled_stale_identity_and_protected_payload(): void
    {
        $d = $this->setupFlow(); $old = $this->rejectStart($d); $s = app(WorkOrderRevisionService::class);
        $before = $d['ticket']->fresh()->toArray();
        foreach ([$d['other'], $d['supervisor'], $d['manager'], $d['technician']] as $actor) {
            $this->deny(fn () => $s->resubmit($d['ticket'], $actor, $old->id, 'Mencoba mengganti data.', $this->corrected($d)));
        }
        $this->deny(fn () => $s->resubmit($d['ticket'], $d['reporter'], $old->id, 'Mencoba mengganti data.', $this->corrected($d) + ['status' => 'closed']));
        $this->deny(fn () => $s->resubmit($d['ticket'], $d['reporter'], $old->id, 'Tidak mengubah laporan.', $this->corrected($d)));
        User::whereKey($d['reporter']->id)->update(['is_enabled' => false]);
        $this->deny(fn () => $this->resubmit($d, $old->id));
        $this->assertSame($before, $d['ticket']->fresh()->toArray());
        $this->assertSame(0, $d['ticket']->workOrderRevisions()->count());
    }

    public function test_superseded_pending_id_and_revoked_candidates_cannot_decide_or_reassign(): void
    {
        $d = $this->setupFlow(); $oldFinal = $d['ticket']->workOrderApprovals()->where('checkpoint', 'final')->firstOrFail();
        $rejected = $this->rejectStart($d); $this->resubmit($d, $rejected->id);
        $w = app(WorkOrderWorkflowService::class);
        $admin = User::factory()->create(); $admin->assignRole(config('role.admin'));
        $this->deny(fn () => $w->reassign($oldFinal, $admin, $d['manager'], 'Tidak boleh mengubah tahap arsip.'));
        $d['reporter']->workOrderAssignments()->firstOrFail()->update(['is_active' => false]);
        $pending = $w->next($d['ticket'], 'start');
        $this->deny(fn () => $w->decide($pending, $d['supervisor'], true, 'Tidak berwenang lagi.'));
        $this->assertSame('pending', $pending->fresh()->status);
    }

    public function test_final_rejection_requires_rework_new_reporter_verification_and_fresh_signoff(): void
    {
        $d = $this->setupFlow(); $w = app(WorkOrderWorkflowService::class); $m = app(TicketMaintenanceService::class);
        $w->decide($w->next($d['ticket'], 'start'), $d['supervisor'], true, 'Laporan sesuai.');
        $m->approve($d['ticket'], $d['manager'], $d['technician']->id);
        $m->accept($d['ticket'], $d['technician']); $this->finishAndVerify($d);
        $old = $w->next($d['ticket'], 'final');
        $w->decide($old, $d['manager'], false, 'Perbaiki sambungan sebelum disahkan.');
        $s = app(WorkOrderRevisionService::class);
        $this->deny(fn () => $s->resubmit($d['ticket'], $d['reporter'], $old->id, 'Pelapor mencoba melewati pengerjaan.'));
        $s->resubmit($d['ticket'], $d['technician'], $old->id, 'Akan mengganti sambungan sesuai catatan manager.');
        $ticket = $d['ticket']->fresh();
        $this->assertSame('in_progress', $ticket->status);
        $this->assertNull($ticket->maintenance->verified_at);
        $this->assertNull($ticket->maintenance->work_finished_at);
        $this->assertNull($ticket->maintenance->asset_released_at);
        $this->assertSame(1, $ticket->workOrderApprovals()->where('checkpoint', 'start')->where('status', 'approved')->count());
        $this->deny(fn () => $m->close($ticket, $d['manager'], true));
        $this->deny(fn () => $w->decide($w->next($ticket, 'final'), $d['manager'], true, 'Belum diverifikasi ulang.'));
        $this->finishAndVerify($d);
        $w->decide($w->next($ticket, 'final'), $d['manager'], true, 'Revisi hasil sudah sesuai.');
        $m->close($ticket, $d['manager'], true);
        $this->assertSame('closed', $ticket->fresh()->status);
        $this->assertSame('rejected', $old->fresh()->status);
        $this->assertSame(1, $ticket->workOrderRevisions()->count());
    }

    public function test_native_filament_revision_action_revalidates_and_submits_corrected_report(): void
    {
        $d = $this->setupFlow(); $old = $this->rejectStart($d);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($d['reporter']);
        Livewire::test(ViewTicket::class, ['record' => $d['ticket']->id])
            ->assertActionVisible('reviseWorkOrder')
            ->callAction('reviseWorkOrder', array_merge($this->corrected($d), [
                'description' => 'Detail baru sesuai penolakan untuk diperiksa kembali.',
                'rejection_id' => $old->id, 'reason' => 'Melengkapi data sesuai hasil pemeriksaan.',
            ]))->assertHasNoActionErrors();
        $this->assertSame(1, $d['ticket']->workOrderRevisions()->count());
    }

    private function rejectDisposition(string $decision = 'replace', bool $configured = true, bool $withAsset = false): array
    {
        $d = $this->setupFlow($configured, $withAsset);
        $ticket = $d['ticket'];
        $handling = app(WorkOrderHandlingService::class);
        $workflow = app(WorkOrderWorkflowService::class);
        $handling->recordPlan($ticket, $d['manager'], $decision, null, null, null,
            'Panel lama tidak aman digunakan setelah pemeriksaan awal.');
        $handling->acknowledgeNoRepair($ticket, $d['reporter']);
        $start = $workflow->next($ticket, 'start');
        $workflow->decide($start, $d['supervisor'], true, 'Setuju dengan hasil tinjauan awal.');
        $final = $workflow->next($ticket, 'final');
        $workflow->decide($final, $d['manager'], false, 'Dasar penggantian belum cukup.');

        return $d + ['start' => $start->fresh(), 'rejection' => $final->fresh()];
    }

    public function test_administrative_final_rejection_can_be_revised_from_ticket_detail_and_closed_after_renewal(): void
    {
        $d = $this->rejectDisposition(withAsset: true);
        $ticket = $d['ticket']->fresh();
        $handling = app(WorkOrderHandlingService::class);
        $workflow = app(WorkOrderWorkflowService::class);
        $this->assertSame('open', $ticket->status);
        $this->assertNull($ticket->assigned_to);
        $this->assertTrue(app(TicketAssetSafetyService::class)->isBlocked('room', $d['asset']['asset_id']));
        $this->deny(fn () => $handling->recordPlan($ticket, $d['manager'], 'not_repairable', null, null, null,
            'Pemeriksaan struktur memastikan panel tidak dapat diperbaiki.'));
        $this->deny(fn () => app(WorkOrderRevisionService::class)->resubmit($ticket, $d['manager'], $d['rejection']->id,
            'Pengesahan administratif harus direvisi.'));
        $this->deny(fn () => $handling->closeNoRepair($ticket, $d['manager'], 'Penutupan ditolak pada tahap akhir.'));

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($d['manager']);
        Livewire::test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionHidden('reworkRejectedWorkOrder')
            ->assertActionVisible('reviseWorkOrderDisposition')
            ->callAction('reviseWorkOrderDisposition', [
                'rejection_id' => $d['rejection']->id,
                'decision' => 'not_repairable',
                'reason' => 'Pemeriksaan struktur memastikan panel tidak dapat diperbaiki.',
                'revision_reason' => 'Pemeriksaan lanjutan sudah menanggapi catatan penolakan.',
            ])->assertHasNoActionErrors();

        $ticket->refresh();
        $plan = $ticket->handlingPlan;
        $this->assertSame('not_repairable', $plan->decision);
        $this->assertNull($plan->acknowledged_at);
        $this->assertNull($plan->acknowledged_by);
        $this->assertNull($ticket->maintenance->approved_at);
        $this->assertNull($ticket->maintenance->work_finished_at);
        $this->assertNull($ticket->maintenance->verified_at);
        $this->assertNull($ticket->maintenance->asset_released_at);

        $revision = $ticket->workOrderRevisions()->sole();
        $this->assertSame('plan', $revision->target);
        $this->assertSame($d['manager']->id, $revision->actor_id);
        $this->assertSame($d['rejection']->id, $revision->rejected_approval_id);
        $this->assertSame('replace', $revision->before['decision']);
        $this->assertSame($d['reporter']->id, $revision->before['acknowledged_by']);
        $this->assertNotNull($revision->before['acknowledged_at']);
        $this->assertSame('not_repairable', $revision->after['decision']);
        $this->assertNull($revision->after['acknowledged_at']);
        $this->deny(fn () => $revision->update(['reason' => 'Riwayat tidak dapat ditimpa.']));
        $this->assertSame('approved', $d['start']->fresh()->status);
        $this->assertSame('rejected', $d['rejection']->fresh()->status);
        $this->assertNotNull($d['start']->fresh()->superseded_at);
        $this->assertNotNull($d['rejection']->fresh()->superseded_at);

        $start = $workflow->next($ticket, 'start');
        $final = $workflow->next($ticket, 'final');
        $this->assertSame($d['workflow']->id, $start->work_order_workflow_id);
        $this->assertSame(2, $start->revision);
        $this->assertSame(2, $final->revision);
        $this->assertFalse($workflow->canDecide($final, $d['manager']));
        $this->deny(fn () => $workflow->decide($d['start'], $d['supervisor'], true, null));
        $this->deny(fn () => $workflow->decide($d['rejection'], $d['manager'], true, null));
        $workflow->decide($start, $d['supervisor'], true, 'Rencana revisi sesuai.');
        $this->assertFalse($workflow->canDecide($final, $d['manager']));
        $this->deny(fn () => $handling->acknowledgeNoRepair($ticket, $d['reporter'], 1));

        $this->actingAs($d['reporter']);
        Livewire::test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionHidden('reviseWorkOrderDisposition')
            ->assertActionVisible('acknowledgeNoRepair')
            ->callAction('acknowledgeNoRepair', ['plan_version' => $plan->version])->assertHasNoActionErrors();
        $workflow->decide($final, $d['manager'], true, 'Revisi disahkan untuk penutupan.');
        $handling->closeNoRepair($ticket, $d['manager'], 'Penanganan administratif sudah disahkan.');
        $this->assertSame('closed', $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->maintenance->verified_at);
        $this->assertNull($ticket->fresh()->maintenance->asset_released_at);
        $this->assertTrue(app(TicketAssetSafetyService::class)->isBlocked('room', $d['asset']['asset_id']));
    }

    public function test_disposition_revision_requires_current_scoped_authority_and_live_modules(): void
    {
        $d = $this->rejectDisposition('not_repairable');
        $ticket = $d['ticket'];
        $service = app(WorkOrderRevisionService::class);
        $revision = fn (User $actor, ?int $rejectionId = null) => $service->reviseDisposition(
            $ticket, $actor, $rejectionId ?? $d['rejection']->id, 'replace', null, null, null,
            'Penggantian keseluruhan lebih aman setelah inspeksi kedua.', 'Menindaklanjuti catatan pengesahan akhir.',
        );
        $admin = User::factory()->create();
        $admin->assignRole(config('filament-shield.super_admin.name', 'admin'));
        foreach ([$d['reporter'], $d['supervisor'], $d['technician'], $d['other'], $admin] as $actor) {
            $this->deny(fn () => $revision($actor));
        }
        $this->deny(fn () => $revision($d['manager'], $d['start']->id));
        $otherUnit = G001M001Unit::query()->create(['name' => 'Unit di luar cakupan']);
        $otherGroup = G002M003ItemManagement::query()->create(['name' => 'Kelompok di luar cakupan']);
        $d['assignment']->update(['g001_m001_unit_id' => $otherUnit->id]);
        $this->deny(fn () => $revision($d['manager']));
        $d['assignment']->update(['g001_m001_unit_id' => $d['unit']->id, 'g002_m003_item_management_id' => $otherGroup->id]);
        $this->deny(fn () => $revision($d['manager']));
        $d['assignment']->update(['g002_m003_item_management_id' => null, 'is_active' => false]);
        $this->deny(fn () => $revision($d['manager']));
        $d['assignment']->update(['is_active' => true]);
        $d['assignment']->jobTitle()->update(['is_active' => false]);
        $this->deny(fn () => $revision($d['manager']));
        $d['assignment']->jobTitle()->update(['is_active' => true]);
        User::whereKey($d['manager']->id)->update(['is_enabled' => false]);
        $this->deny(fn () => $revision($d['manager']));
        User::whereKey($d['manager']->id)->update(['is_enabled' => true]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($d['manager']);
        $page = Livewire::test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('reviseWorkOrderDisposition');
        $modules = app(ModuleManager::class);
        $modules->save($admin, ['work_orders' => false]);
        $this->assertNull($service->dispositionRejection($ticket->fresh(), $d['manager']));
        $this->deny(fn () => $revision($d['manager']));
        $page->call('$refresh')->assertStatus(404);
        $modules->save($admin, ['work_orders' => true, 'tickets' => false]);
        $this->deny(fn () => $revision($d['manager']));
        $this->assertSame(0, $ticket->workOrderRevisions()->count());
        $this->assertSame(2, $ticket->workOrderApprovalHistory()->count());
        $this->assertNotNull($ticket->fresh()->handlingPlan->acknowledged_at);
    }

    public function test_revision_with_no_configured_disposition_title_fails_closed(): void
    {
        $d = $this->rejectDisposition(configured: false);
        $ticket = $d['ticket'];
        $service = app(WorkOrderRevisionService::class);
        $this->assertNull($service->dispositionRejection($ticket->fresh(), $d['manager']));
        $this->deny(fn () => $service->reviseDisposition(
            $ticket, $d['manager'], $d['rejection']->id, 'defer', null, null, null,
            'Menunggu pemeriksaan struktur lanjutan.', 'Tindak lanjut penolakan pengesahan akhir.',
        ));
        $this->assertFalse($ticket->workOrderRevisions()->exists());
    }

    public function test_repeated_rejection_can_defer_then_resume_through_repair_with_fresh_ids(): void
    {
        $d = $this->rejectDisposition('not_repairable');
        $ticket = $d['ticket'];
        $service = app(WorkOrderRevisionService::class);
        $workflow = app(WorkOrderWorkflowService::class);
        $handling = app(WorkOrderHandlingService::class);
        $revise = fn (int $id, string $decision, string $reason) => $service->reviseDisposition(
            $ticket, $d['manager'], $id, $decision, null, null, null, $reason,
            'Tim menanggapi hasil pemeriksaan pengesahan akhir.',
        );
        $this->deny(fn () => $revise($d['rejection']->id, 'not_repairable', $ticket->fresh()->handlingPlan->reason));
        $this->deny(fn () => $revise($d['rejection']->id, 'repair', 'Perlu menentukan pelaksana perbaikan.'));
        $revise($d['rejection']->id, 'replace', 'Panel pengganti sesuai pengukuran lapangan.');
        $this->deny(fn () => $revise($d['rejection']->id, 'defer', 'Penolakan yang digunakan sudah menjadi arsip.'));
        $this->deny(fn () => $handling->acknowledgeNoRepair($ticket, $d['reporter']));
        $handling->acknowledgeNoRepair($ticket, $d['reporter'], 2);
        $workflow->decide($workflow->next($ticket, 'start'), $d['supervisor'], true, null);
        $second = $workflow->next($ticket, 'final');
        $workflow->decide($second, $d['manager'], false, 'Ketersediaan suku cadang perlu diperiksa.');
        $this->assertSame($second->id, $service->dispositionRejection($ticket->fresh(), $d['manager'])->id);
        $this->deny(fn () => $revise($d['rejection']->id, 'defer', 'Penolakan lama tidak dapat dipakai ulang.'));
        $revise($second->id, 'defer', 'Menunggu penilaian struktur dan suku cadang.');
        $deferred = $workflow->next($ticket, 'start');
        $this->assertNull($ticket->fresh()->handlingPlan->acknowledged_at);
        $this->deny(fn () => $workflow->decide($deferred, $d['supervisor'], true, null));
        $this->deny(fn () => $workflow->decide($deferred, $d['supervisor'], false, 'Rencana masih ditunda.'));
        $this->deny(fn () => $handling->acknowledgeNoRepair($ticket, $d['reporter'], 3));

        $this->deny(fn () => $handling->recordPlan($ticket, $d['manager'], 'repair', 'internal', null, null,
            'Suku cadang tersedia untuk perbaikan internal.', 2));
        $handling->recordPlan($ticket, $d['manager'], 'repair', 'internal', null, null,
            'Suku cadang tersedia untuk perbaikan internal.', 3);
        $this->deny(fn () => $workflow->decide($deferred, $d['supervisor'], true, null));
        $this->assertSame('repair', $ticket->fresh()->handlingPlan->decision);
        $this->assertSame(4, $ticket->fresh()->handlingPlan->version);
        $this->assertSame(2, $ticket->workOrderRevisions()->count());
        $start = $workflow->next($ticket, 'start');
        $this->assertSame(4, $start->revision);
        $workflow->decide($start, $d['supervisor'], true, 'Perbaikan disetujui.');
        $maintenance = app(TicketMaintenanceService::class);
        $maintenance->approve($ticket, $d['manager'], $d['technician']->id);
        $maintenance->accept($ticket, $d['technician']);
        $this->finishAndVerify($d);
        $workflow->decide($workflow->next($ticket, 'final'), $d['manager'], true, null);
        $maintenance->close($ticket, $d['manager'], true);
        $this->assertSame('closed', $ticket->fresh()->status);
    }

    public function test_disposition_revision_renews_every_ordered_step_and_its_estimate_binding(): void
    {
        $d = $this->setupFlow(ordered: true);
        $ticket = $d['ticket'];
        $workflow = app(WorkOrderWorkflowService::class);
        $handling = app(WorkOrderHandlingService::class);
        $estimates = app(WorkOrderEstimateService::class);
        $quote = ['execution_mode' => 'internal', 'diagnosis' => 'Pemeriksaan panel lama.', 'amount' => '50000', 'materials' => []];
        $handling->recordPlan($ticket, $d['manager'], 'replace', null, null, null, 'Panel lama harus diganti secara keseluruhan.');
        $handling->acknowledgeNoRepair($ticket, $d['reporter']);
        $estimates->record($ticket, $d['manager'], $quote, 0);
        $oldEstimate = $estimates->current($ticket);
        $firstStart = $workflow->next($ticket, 'start');
        $workflow->decide($firstStart, $d['supervisor'], true, null, $oldEstimate->id);
        $workflow->decide($workflow->next($ticket, 'start'), $d['manager'], true, null);
        $firstFinal = $workflow->next($ticket, 'final');
        $workflow->decide($firstFinal, $d['manager'], true, null);
        $finalRejection = $workflow->next($ticket, 'final');
        $workflow->decide($finalRejection, $d['supervisor'], false, 'Periksa ulang bahan pengganti.');
        $before = $ticket->workOrderApprovals()->orderBy('sequence')->get();

        app(WorkOrderRevisionService::class)->reviseDisposition(
            $ticket, $d['manager'], $finalRejection->id, 'replace', null, null, null,
            'Bahan pengganti disesuaikan dengan ketebalan panel lama.', 'Dasar penggantian sekarang mencakup hasil pengukuran.',
        );
        $after = $ticket->workOrderApprovals()->orderBy('sequence')->get();
        $this->assertSame($before->pluck('step_key')->all(), $after->pluck('step_key')->all());
        $this->assertSame($before->pluck('candidate_user_ids')->all(), $after->pluck('candidate_user_ids')->all());
        $this->assertSame(['pending', 'pending', 'pending', 'pending'], $after->pluck('status')->all());
        $this->assertSame('approved', $firstFinal->fresh()->status);
        $this->assertSame($oldEstimate->id, $firstStart->fresh()->estimate_id);
        $this->assertNull($after->first()->estimate_id);
        $this->assertNull($estimates->current($ticket));
        $this->deny(fn () => $workflow->decide($after[1], $d['manager'], true, null));
        $this->deny(fn () => $workflow->decide($after[0], $d['supervisor'], true, null, $oldEstimate->id));
        $estimates->record($ticket, $d['manager'], array_replace($quote, ['amount' => '60000']), 1);
        $freshEstimate = $estimates->current($ticket);
        $workflow->decide($after[0], $d['supervisor'], true, null, $freshEstimate->id);
        $workflow->decide($after[1], $d['manager'], true, null);
        $handling->acknowledgeNoRepair($ticket, $d['reporter'], 2);
        $this->deny(fn () => $workflow->decide($after[3], $d['supervisor'], true, null));
        $workflow->decide($after[2], $d['manager'], true, null);
        $workflow->decide($after[3], $d['supervisor'], true, null);
        $this->assertSame(4, $ticket->workOrderApprovals()->where('status', 'approved')->count());
    }

    public function test_required_initial_stages_follow_the_pinned_workflow_and_cannot_be_bypassed(): void
    {
        $d = $this->setupFlow(ordered: true, requireInitial: true);
        $ticket = $d['ticket'];
        $manager = $d['manager'];
        $workflow = app(WorkOrderWorkflowService::class);
        $handling = app(WorkOrderHandlingService::class);
        $estimates = app(WorkOrderEstimateService::class);
        $maintenance = app(TicketMaintenanceService::class);
        $plan = fn () => $handling->recordPlan($ticket, $manager, 'repair', 'internal', null, null,
            'Perbaikan sambungan panel secara internal.', 0);
        $quote = ['execution_mode' => 'internal', 'diagnosis' => 'Panel longgar', 'amount' => '100000', 'materials' => []];
        $first = $workflow->next($ticket, 'start');

        $this->actingAs($manager);
        $this->deny($plan);
        $this->deny(fn () => $estimates->record($ticket, $manager, $quote, 0));
        $this->deny(fn () => $estimates->record($ticket, $manager, $quote, 0, 'Percobaan mendahului tahapan wajib.'));
        $this->deny(fn () => $workflow->decide($first, $d['supervisor'], false, 'Belum ditinjau.'));
        $this->deny(fn () => $maintenance->approve($ticket, $manager, $d['technician']->id, overrideReason: 'Tidak boleh melewati tahapan wajib.'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $page = Livewire::test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('receiveWorkOrder')
            ->assertActionHidden('handlingPlan')
            ->assertActionHidden('recordWorkOrderEstimate')
            ->assertActionHidden('overrideWorkOrderEstimate')
            ->assertActionHidden('overrideApproveMaintenance')
            ->callAction('receiveWorkOrder')->assertHasNoActionErrors()
            ->assertActionVisible('assessWorkOrder')
            ->assertActionHidden('handlingPlan')
            ->callAction('assessWorkOrder', ['expected_version' => 0, 'priority' => 'normal', 'diagnosis' => 'Panel longgar setelah diperiksa.'])
            ->assertHasNoActionErrors()
            ->assertActionVisible('handlingPlan')
            ->assertActionHidden('recordWorkOrderEstimate')
            ->callAction('handlingPlan', ['plan_version' => 0, 'decision' => 'repair', 'execution_mode' => 'internal', 'reason' => 'Perbaikan sambungan panel secara internal.'])
            ->assertHasNoActionErrors()
            ->assertActionVisible('recordWorkOrderEstimate');
        Livewire::actingAs($d['supervisor'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionHidden('workOrderApproval');
        $this->actingAs($manager);
        $page->callAction('recordWorkOrderEstimate', $quote + ['expected_version' => 0])->assertHasNoActionErrors();
        $estimate = $estimates->current($ticket);
        Livewire::actingAs($d['supervisor'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('workOrderApproval')
            ->assertSee($first->label)
            ->callAction('workOrderApproval', ['approval_id' => $first->id, 'estimate_id' => $estimate->id, 'decision' => 'approve', 'notes' => 'Sesuai estimasi.'])
            ->assertHasNoActionErrors();
        $second = $workflow->next($ticket, 'start');
        Livewire::actingAs($manager)->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('workOrderApproval')
            ->assertActionHidden('approveMaintenance')
            ->assertActionHidden('overrideApproveMaintenance')
            ->callAction('workOrderApproval', ['approval_id' => $second->id, 'decision' => 'approve', 'notes' => 'Siap ditugaskan.'])
            ->assertHasNoActionErrors()
            ->assertActionVisible('approveMaintenance');
        $this->assertSame(2, $ticket->workOrderApprovals()->where('checkpoint', 'start')->where('status', 'approved')->count());
    }

    public function test_required_initial_stage_can_be_recovered_without_impersonation_and_skips_optional_estimate(): void
    {
        $d = $this->setupFlow(requireInitial: true);
        $ticket = $d['ticket'];
        $intake = app(WorkOrderIntakeService::class);
        $intake->receive($ticket, $d['manager']);
        $replacement = User::factory()->create();
        $replacement->assignRole(config('role.fasilitas'));
        WorkOrderAssignment::query()->create([
            'user_id' => $replacement->id, 'work_order_job_title_id' => $d['assignment']->work_order_job_title_id,
            'g001_m001_unit_id' => $d['unit']->id,
        ]);
        $assessment = ['priority' => 'normal', 'diagnosis' => 'Temuan pemeriksaan cukup jelas.'];
        $this->deny(fn () => $intake->assess($ticket, $replacement, 0, $assessment));
        $d['assignment']->update(['is_active' => false]);
        $intake->assess($ticket, $replacement, 0, $assessment);
        $this->assertSame($d['manager']->id, $ticket->workOrderIntake()->sole()->received_by);
        $this->assertSame($replacement->id, $ticket->workOrderAssessments()->sole()->recorded_by);
        $this->assertDatabaseHas('ticket_events', ['ticket_id' => $ticket->id, 'actor_id' => $replacement->id, 'action' => 'work_order_assessment_recorded']);
        app(WorkOrderHandlingService::class)->recordPlan($ticket, $replacement, 'repair', 'internal', null, null, 'Perbaikan ringan tanpa estimasi persetujuan.', 0);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::actingAs($replacement)->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionHidden('recordWorkOrderEstimate')->assertActionHidden('overrideWorkOrderEstimate');
        $this->assertFalse(app(WorkOrderEstimateService::class)->canRecord($ticket->fresh(), $replacement));
        $this->assertTrue(app(WorkOrderWorkflowService::class)->canDecide(app(WorkOrderWorkflowService::class)->next($ticket, 'start'), $d['supervisor']));
    }

    public function test_staff_receive_and_assess_in_filament_with_append_only_versions(): void
    {
        $d = $this->setupFlow();
        $ticket = $d['ticket'];
        $service = app(WorkOrderIntakeService::class);
        $report = $ticket->only(['title', 'description', 'location', 'reported_urgency', 'priority', 'status']);
        $data = [
            'priority' => 'high', 'diagnosis' => 'Retak panel terlihat pada dua sambungan.',
            'observations' => 'Zona di bawah plafon telah dibatasi.',
            'estimated_work' => 'Inspeksi struktur sebelum mengganti dua panel.',
        ];
        $this->deny(fn () => $service->assess($ticket, $d['manager'], 0, $data));

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($d['manager']);
        $page = Livewire::test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('receiveWorkOrder')
            ->assertSee('Tindakan tersedia: Terima Laporan Kerusakan.')
            ->assertActionHidden('assessWorkOrder')
            ->callAction('receiveWorkOrder')->assertHasNoActionErrors()
            ->assertActionHidden('receiveWorkOrder')
            ->assertActionVisible('assessWorkOrder')
            ->assertSee('Tindakan tersedia: Catat Penilaian Awal.')
            ->callAction('assessWorkOrder', ['expected_version' => 0] + $data)->assertHasNoActionErrors();
        $receipt = $ticket->workOrderIntake()->sole();
        $first = $ticket->workOrderAssessments()->sole();
        $this->assertSame($d['manager']->id, $receipt->received_by);
        $this->assertTrue($receipt->received_at->equalTo($ticket->maintenance()->firstOrFail()->responded_at));
        $this->assertSame(1, $first->version);
        $this->assertNull($first->estimated_cost);
        $this->assertSame('high', $first->priority);
        $this->deny(fn () => $service->receive($ticket, $d['manager']));
        $this->deny(fn () => $service->assess($ticket, $d['manager'], 0, $data));
        $this->deny(fn () => $service->assess($ticket, $d['manager'], 1, $data + ['estimated_cost' => '-5']));
        $this->deny(fn () => $service->assess($ticket, $d['manager'], 1, array_replace($data, ['diagnosis' => '             '])));
        $page->callAction('assessWorkOrder', ['expected_version' => 1, 'estimated_cost' => '0'] + $data)->assertHasNoActionErrors();
        $this->assertSame(0, $ticket->workOrderAssessments()->where('version', 2)->sole()->estimated_cost);
        $this->assertNull($first->fresh()->estimated_cost);
        $this->assertSame($report, $ticket->fresh()->only(array_keys($report)));
        $this->assertSame(1, $ticket->events()->where('action', 'work_order_intake_received')->count());
        $this->assertSame(2, $ticket->events()->where('action', 'work_order_assessment_recorded')->count());
        $this->deny(fn () => $receipt->delete());
        $this->deny(fn () => $first->update(['priority' => 'normal']));
    }

    public function test_intake_respects_scope_module_flags_and_current_ownership(): void
    {
        $d = $this->setupFlow(withAsset: true);
        $ticket = $d['ticket'];
        $service = app(WorkOrderIntakeService::class);
        $data = ['priority' => 'normal', 'diagnosis' => 'Temuan dari inspeksi lokasi dicatat.'];
        $this->deny(fn () => $service->receive($ticket, $d['reporter']));
        $this->deny(fn () => $service->receive($ticket, $d['technician']));
        $this->deny(fn () => $service->receive($ticket, $d['supervisor']));
        $service->receive($ticket, $d['manager']);

        WorkOrderAssignment::query()->create([
            'user_id' => $d['technician']->id, 'work_order_job_title_id' => $d['assignment']->work_order_job_title_id,
            'g001_m001_unit_id' => $d['unit']->id,
        ]);
        $this->deny(fn () => $service->assess($ticket, $d['technician'], 0, $data));
        $d['assignment']->update(['is_active' => false]);
        $this->deny(fn () => $service->assess($ticket, $d['manager'], 0, $data));
        $d['assignment']->update(['is_active' => true]);

        $admin = User::factory()->create();
        $admin->assignRole(config('filament-shield.super_admin.name', 'admin'));
        app(ModuleManager::class)->save($admin, ['work_orders' => false]);
        $this->deny(fn () => $service->assess($ticket, $d['manager'], 0, $data));
        $this->assertFalse($ticket->workOrderAssessments()->exists());
    }

    public function test_consultation_is_private_to_each_invitation_and_supports_native_answer_and_withdrawal(): void
    {
        $d = $this->setupFlow(withAsset: true);
        $ticket = $d['ticket'];
        $manager = $d['manager'];
        $participant = User::factory()->create(['g001_m001_unit_id' => $d['unit']->id]);
        $second = User::factory()->create(['g001_m001_unit_id' => $d['unit']->id]);
        foreach ([$participant, $second] as $user) {
            $user->itemManagements()->attach($ticket->g002_m003_item_management_id);
        }
        app(WorkOrderIntakeService::class)->receive($ticket, $manager);
        $due = now()->addDay()->format('Y-m-d H:i:s');
        $question = 'Apakah retak struktur harus diperiksa dengan metode nondestruktif?';
        $questionForSecond = 'Berapa batas toleransi lendutan struktur ini?';

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($manager);
        Livewire::test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('requestWorkOrderConsultation')
            ->callAction('requestWorkOrderConsultation', [
                'participant_id' => $participant->id, 'question' => $question, 'due_at' => $due,
            ])->assertHasNoActionErrors();
        $service = app(WorkOrderConsultationService::class);
        $first = $ticket->workOrderConsultations()->sole();
        $this->assertSame('pending', $first->status);
        $this->deny(fn () => $service->request($ticket, $manager, $participant->id, $question, $due));
        $service->request($ticket, $manager, $second->id, $questionForSecond, $due);
        $secondRequest = $ticket->workOrderConsultations()->where('participant_id', $second->id)->sole();
        $this->assertSame(1, $participant->notifications()->count());
        $this->assertSame(1, $second->notifications()->count());

        $this->actingAs($participant);
        $links = collect(app(\App\Filament\Widgets\DashboardShortcuts::class)->shortcuts());
        $this->assertTrue($links->contains(fn ($link) => $link['label'] === 'Jawab Pendapat Teknis' && $link['url'] === PendapatTeknis::getUrl()));
        $this->get(PendapatTeknis::getUrl())->assertOk()->assertSee($question)->assertDontSee($questionForSecond)
            ->assertDontSee($ticket->description);
        $this->get(TicketResource::getUrl('view', ['record' => $ticket]))->assertOk()->assertDontSee($questionForSecond);
        $this->deny(fn () => $service->respond($secondRequest, $participant, 'Menjawab undangan orang lain.', null));
        $inbox = Livewire::test(PendapatTeknis::class)
            ->assertCanSeeTableRecords([$first])
            ->assertCanNotSeeTableRecords([$secondRequest])
            ->callTableAction('exportScopedTable')->assertFileDownloaded('pendapat-teknis.xlsx')
            ->callTableAction('respond', $first->id, [
                'answer' => 'Perlu inspeksi nondestruktif pada ketiga sambungan.',
                'evidence_reference' => 'Catatan lapangan referensi B-12.',
            ])->assertHasNoTableActionErrors();
        $this->assertSame('responded', $first->fresh()->status);
        $this->assertNotContains('Jawab Pendapat Teknis', array_column(app(\App\Filament\Widgets\DashboardShortcuts::class)->shortcuts(), 'label'));
        $this->assertSame('Catatan lapangan referensi B-12.', $first->fresh()->evidence_reference);
        $this->assertSame(1, $manager->notifications()->count());
        $this->deny(fn () => $service->respond($first, $participant, 'Jawaban awal tidak boleh ditimpa.', null));
        $this->deny(fn () => $first->fresh()->forceFill(['status' => 'pending'])->save());
        $this->deny(fn () => $first->delete());
        $this->assertFalse(app(WorkOrderWorkflowService::class)->canPerform($ticket, $participant, 'assign'));

        $this->actingAs($manager);
        Livewire::test(ViewTicket::class, ['record' => $ticket->id])
            ->assertSee('Catatan lapangan referensi B-12.')
            ->assertActionVisible('withdrawWorkOrderConsultation')
            ->callAction('withdrawWorkOrderConsultation', [
                'consultation_id' => $secondRequest->id, 'reason' => 'Pemeriksaan lain sudah mendokumentasikan hasilnya.',
            ])->assertHasNoActionErrors();
        $this->assertSame('withdrawn', $secondRequest->fresh()->status);
        $this->assertNull($secondRequest->fresh()->answer);
        $this->deny(fn () => $service->respond($secondRequest, $second, 'Permintaan sudah tidak aktif.', null));
        $this->assertSame(4, $ticket->events()->where('action', 'like', 'work_order_consultation_%')->count());

        $this->actingAs($participant);
        $participant->itemManagements()->detach($ticket->g002_m003_item_management_id);
        $inbox->call('$refresh')->assertForbidden();
    }

    public function test_consultation_denies_unqualified_inactive_out_of_unit_and_module_off_actors(): void
    {
        $d = $this->setupFlow(withAsset: true);
        $ticket = $d['ticket'];
        $service = app(WorkOrderConsultationService::class);
        app(WorkOrderIntakeService::class)->receive($ticket, $d['manager']);
        $otherUnit = G001M001Unit::query()->create(['name' => 'Unit peserta luar']);
        $outOfUnit = User::factory()->create(['g001_m001_unit_id' => $otherUnit->id]);
        $outOfUnit->itemManagements()->attach($ticket->g002_m003_item_management_id);
        $inactive = User::factory()->create(['g001_m001_unit_id' => $d['unit']->id, 'is_enabled' => false]);
        $inactive->itemManagements()->attach($ticket->g002_m003_item_management_id);
        $eligible = User::factory()->create(['g001_m001_unit_id' => $d['unit']->id]);
        $eligible->itemManagements()->attach($ticket->g002_m003_item_management_id);
        $question = 'Bagaimana langkah pemeriksaan yang aman bagi petugas?';
        $due = now()->addDay()->format('Y-m-d H:i:s');
        foreach ([$d['reporter'], $d['supervisor'], $outOfUnit, $inactive, $d['other']] as $person) {
            $this->deny(fn () => $service->request($ticket, $d['manager'], $person->id, $question, $due));
        }
        $this->deny(fn () => $service->request($ticket, $d['technician'], $eligible->id, $question, $due));
        $this->deny(fn () => $service->request($ticket, $d['manager'], $eligible->id, $question, now()->subDay()->format('Y-m-d H:i:s')));
        $service->request($ticket, $d['manager'], $eligible->id, $question, $due);
        $consultation = $ticket->workOrderConsultations()->sole();
        $eligible->itemManagements()->detach($ticket->g002_m003_item_management_id);
        $this->deny(fn () => $service->respond($consultation, $eligible, 'Periksa lokasi tanpa membongkar sambungan.', null));
        $this->assertFalse($service->inbox($eligible)->exists());
        $eligible->itemManagements()->attach($ticket->g002_m003_item_management_id);
        $this->actingAs($eligible);
        $inbox = Livewire::test(PendapatTeknis::class)->assertCanSeeTableRecords([$consultation]);
        $admin = User::factory()->create();
        $admin->assignRole(config('filament-shield.super_admin.name', 'admin'));
        app(ModuleManager::class)->save($admin, ['work_orders' => false]);
        $inbox->call('$refresh')->assertForbidden();
        $this->deny(fn () => $service->respond($consultation, $eligible, 'Periksa lokasi tanpa membongkar sambungan.', null));
        $this->deny(fn () => $service->withdraw($ticket, $d['manager'], $consultation->id, 'Modul sedang tidak aktif.'));
        $this->assertSame('pending', $consultation->fresh()->status);
    }
}
