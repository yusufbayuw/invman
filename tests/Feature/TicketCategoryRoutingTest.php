<?php

namespace Tests\Feature;

use App\Filament\Resources\TicketCategoryResource\Pages\EditTicketCategory;
use App\Filament\Resources\TicketResource\Pages\ListTickets;
use App\Filament\Resources\TicketResource\Pages\ViewTicket;
use App\Filament\Resources\WorkOrderWorkflowResource\Pages\CreateWorkflow;
use App\Models\G001M001Unit;
use App\Models\G002M003ItemManagement;
use App\Models\G003M006Room;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\TicketTeamMember;
use App\Models\User;
use App\Models\WorkOrderAssignment;
use App\Models\WorkOrderJobTitle;
use App\Models\WorkOrderWorkflow;
use App\Services\TicketMaintenanceService;
use App\Services\TicketService;
use App\Services\TicketVisibility;
use App\Services\WorkOrderWorkflowService;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class TicketCategoryRoutingTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $this->seed(RoleSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $unit = G001M001Unit::create(['name' => 'Unit QA']);
        $reporter = User::factory()->create(['g001_m001_unit_id' => $unit->id]);
        $reporter->assignRole(config('role.sarpras'));
        $admin = User::factory()->create();
        $admin->assignRole(config('role.admin'));
        $facility = User::factory()->create();
        $facility->assignRole(config('role.fasilitas'));
        $it = User::factory()->create();
        $technician = User::factory()->create();
        $library = User::factory()->create();
        $itGroup = G002M003ItemManagement::create(['name' => 'Tim IT QA']);
        $libraryGroup = G002M003ItemManagement::create(['name' => 'Tim Perpustakaan QA']);
        $itGroup->users()->attach([$it->id, $technician->id]);
        $libraryGroup->users()->attach($library);
        $category = TicketCategory::where('slug', 'maintenance_equipment')->firstOrFail();
        $room = G003M006Room::create([
            'name' => 'Ruang perpustakaan QA', 'g001_m001_unit_id' => $unit->id,
            'g002_m003_item_management_id' => $libraryGroup->id, 'is_borrowable' => true,
        ]);

        return compact('unit', 'reporter', 'admin', 'facility', 'it', 'technician', 'library', 'itGroup', 'libraryGroup', 'category', 'room');
    }

    private function open(array $d, array $extra = []): Ticket
    {
        return app(TicketService::class)->open($d['reporter'], array_replace([
            'ticket_category_id' => $d['category']->id, 'location' => 'Ruang QA',
            'description' => 'Perangkat tidak berfungsi dan perlu pemeriksaan.',
        ], $extra));
    }

    private function denied(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Out-of-scope mutation accepted.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    public function test_category_mapping_routes_new_reports_and_preserves_existing_ticket_scope(): void
    {
        $d = $this->fixture();
        $old = $this->open($d);
        $this->assertNull($old->g002_m003_item_management_id);
        $this->assertFalse((bool) $old->fresh()->handling_scoped);
        Livewire::actingAs($d['admin'])->test(EditTicketCategory::class, ['record' => $d['category']->id])
            ->fillForm(['default_management_id' => $d['itGroup']->id])
            ->call('save')->assertHasNoFormErrors();
        $ticket = $this->open($d)->fresh();
        $this->assertTrue($ticket->handling_scoped);
        $this->assertSame($d['itGroup']->id, $ticket->g002_m003_item_management_id);
        $this->assertDatabaseHas('ticket_events', ['ticket_id' => $ticket->id, 'action' => 'handling_routed', 'to_value' => (string) $d['itGroup']->id]);
        $linked = $this->open($d, ['asset_type' => 'room', 'asset_id' => $d['room']->id])->fresh();
        $this->assertTrue($linked->handling_scoped);
        $this->assertSame($d['libraryGroup']->id, $linked->g002_m003_item_management_id);
        $this->denied(fn () => app(TicketService::class)->linkAsset($ticket, $d['admin'], 'room', $d['room']->id));
        $this->assertFalse($ticket->assets()->exists());
        $d['category']->update(['default_management_id' => $d['libraryGroup']->id]);
        $this->assertSame($d['libraryGroup']->id, $this->open($d)->g002_m003_item_management_id);
        $this->assertSame($d['itGroup']->id, $ticket->fresh()->g002_m003_item_management_id);
        $this->assertNull($old->fresh()->g002_m003_item_management_id);
        $this->assertFalse($old->fresh()->handling_scoped);
    }

    public function test_mapped_handler_can_process_and_facility_outside_group_can_only_monitor(): void
    {
        $d = $this->fixture();
        $d['category']->update(['default_management_id' => $d['itGroup']->id]);
        $ticket = $this->open($d)->fresh();
        $visibility = app(TicketVisibility::class);
        $workflow = app(WorkOrderWorkflowService::class);
        $maintenance = app(TicketMaintenanceService::class);
        $this->assertTrue($visibility->canView($d['facility'], $ticket));
        $this->assertFalse($visibility->canManage($d['facility'], $ticket));
        $this->assertFalse($visibility->canView($d['library'], $ticket));
        $this->assertTrue($visibility->canManage($d['it'], $ticket));
        $this->assertTrue($workflow->canPerform($ticket, $d['it'], 'assign'));
        $this->assertFalse($workflow->canPerform($ticket, $d['facility'], 'assign'));
        $this->assertFalse(TicketTeamMember::qualifiesFor($ticket, $d['facility']));
        $this->actingAs($d['facility']);
        $this->denied(fn () => $maintenance->approve($ticket, $d['facility'], $d['technician']->id));
        $this->denied(fn () => $maintenance->approve($ticket, $d['facility'], $d['technician']->id, overrideReason: 'Mencoba penugasan di luar pengelola.'));
        $this->denied(fn () => $maintenance->cancel($ticket, $d['facility'], 'Pembatalan lintas kelompok.'));
        Livewire::test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionHidden('approveMaintenance')->assertActionHidden('overrideApproveMaintenance')
            ->assertActionHidden('cancelMaintenance')->assertActionHidden('handlingPlan');
        Livewire::test(ListTickets::class)->set('activeTab', 'approval')->assertCanNotSeeTableRecords([$ticket]);
        Livewire::actingAs($d['it'])->test(ListTickets::class)->set('activeTab', 'approval')->assertCanSeeTableRecords([$ticket]);
        Livewire::actingAs($d['it'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('approveMaintenance');
        $this->denied(fn () => $maintenance->approve($ticket, $d['it'], $d['library']->id));
        $maintenance->approve($ticket, $d['it'], $d['technician']->id);
        $this->assertFalse($maintenance->canDelegate($ticket->fresh(), $d['facility']));
        $maintenance->accept($ticket, $d['technician']);
        $maintenance->finish($ticket, $d['technician'], 'Konektor bermasalah', 'Konektor diperbaiki dan diuji', [], 'complete');
        $maintenance->verify($ticket, $d['reporter'], true, 'Sudah berfungsi.');
        $this->denied(fn () => $maintenance->close($ticket, $d['facility'], false, 'Pengelola berbeda.'));
        $maintenance->close($ticket, $d['it'], false, 'Selesai dan diverifikasi.');
        $this->assertSame('closed', $ticket->fresh()->status);
    }

    public function test_group_workflows_use_independent_versions_and_pinned_precedence(): void
    {
        $d = $this->fixture();
        $d['category']->update(['default_management_id' => $d['itGroup']->id]);
        $workflow = app(WorkOrderWorkflowService::class);
        $handlerTitle = WorkOrderJobTitle::create(['name' => 'Koordinator IT QA']);
        $approverTitle = WorkOrderJobTitle::create(['name' => 'Persetujuan pusat QA']);
        $central = User::factory()->create();
        WorkOrderAssignment::create(['user_id' => $d['it']->id, 'work_order_job_title_id' => $handlerTitle->id, 'g002_m003_item_management_id' => $d['itGroup']->id]);
        WorkOrderAssignment::create(['user_id' => $central->id, 'work_order_job_title_id' => $approverTitle->id]);
        $steps = [['key' => 'start', 'label' => 'Persetujuan pusat', 'checkpoint' => 'start', 'resolver' => 'job_title', 'job_title_id' => $approverTitle->id]];
        $this->actingAs($d['admin']);
        $make = function (?int $unit, ?int $group, int $version, array $extra = []) use ($d, $workflow, $steps) {
            $draft = WorkOrderWorkflow::create(array_replace([
                'g001_m001_unit_id' => $unit, 'g002_m003_item_management_id' => $group, 'version' => $version,
                'status' => 'draft', 'created_by' => $d['admin']->id, 'steps' => $steps,
            ], $extra));
            $workflow->publish($draft, $d['admin']);

            return $draft->fresh();
        };
        $global = $make(null, null, 1);
        $unit = $make($d['unit']->id, null, 1);
        $this->assertSame($unit->id, $workflow->current($d['unit']->id, $d['itGroup']->id)->id);
        $itWorkflow = $make(null, $d['itGroup']->id, 1, [
            'assign_job_title_id' => $handlerTitle->id, 'close_job_title_id' => $handlerTitle->id,
        ]);
        $this->assertSame($itWorkflow->id, $workflow->current($d['unit']->id, $d['itGroup']->id)->id);
        $pinned = $this->open($d);
        $this->assertSame($itWorkflow->id, $pinned->workOrderApprovals()->sole()->work_order_workflow_id);
        $this->assertTrue($workflow->canPerform($pinned->fresh(), $d['it'], 'assign'));
        $this->assertTrue($workflow->canDecide($pinned->workOrderApprovals()->sole(), $central));
        $this->assertTrue(app(TicketVisibility::class)->canView($central, $pinned));
        $this->assertFalse($workflow->canPerform($pinned->fresh(), $central, 'assign'));
        $specific = $make($d['unit']->id, $d['itGroup']->id, 1, [
            'assign_job_title_id' => $handlerTitle->id, 'close_job_title_id' => $handlerTitle->id,
        ]);
        $this->assertSame($specific->id, $workflow->current($d['unit']->id, $d['itGroup']->id)->id);
        $this->assertSame($specific->id, $this->open($d)->workOrderApprovals()->sole()->work_order_workflow_id);
        $this->assertSame($itWorkflow->id, $pinned->workOrderApprovals()->sole()->work_order_workflow_id);
        $this->assertSame($unit->id, $workflow->current($d['unit']->id, $d['libraryGroup']->id)->id);
        $this->assertSame($global->id, $workflow->current(null, $d['libraryGroup']->id)->id);
        $d['itGroup']->users()->detach($d['it']->id);
        $this->assertFalse($workflow->canPerform($pinned->fresh(), $d['it']->fresh(), 'assign'));
    }

    public function test_group_workflow_publication_rejects_handler_without_membership_and_drafts_are_separate(): void
    {
        $d = $this->fixture();
        $title = WorkOrderJobTitle::create(['name' => 'Jabatan umum QA']);
        WorkOrderAssignment::create(['user_id' => $d['facility']->id, 'work_order_job_title_id' => $title->id]);
        $steps = [['key' => 'approve', 'label' => 'Persetujuan', 'checkpoint' => 'start', 'resolver' => 'job_title', 'job_title_id' => $title->id]];
        $this->actingAs($d['admin']);
        foreach ([null, $d['itGroup']->id, $d['libraryGroup']->id] as $group) {
            Livewire::test(CreateWorkflow::class)->fillForm([
                'g001_m001_unit_id' => $d['unit']->id, 'g002_m003_item_management_id' => $group,
                'assign_job_title_id' => $title->id, 'steps' => $steps,
            ])->call('create')->assertHasNoFormErrors();
        }
        $this->assertSame(3, WorkOrderWorkflow::where('g001_m001_unit_id', $d['unit']->id)->where('version', 1)->count());
        $draft = WorkOrderWorkflow::forScope($d['unit']->id, $d['itGroup']->id)->sole();
        $this->denied(fn () => app(WorkOrderWorkflowService::class)->publish($draft, $d['admin']));
        $this->assertSame('draft', $draft->fresh()->status);
        $this->denied(fn () => $draft->update(['g002_m003_item_management_id' => $d['libraryGroup']->id]));
    }
}
