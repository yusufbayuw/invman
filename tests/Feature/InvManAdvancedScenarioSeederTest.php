<?php

namespace Tests\Feature;

use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkOrderWorkflow;
use App\Services\WorkOrderCashService;
use Database\Seeders\InvManAdvancedScenarioSeeder;
use Database\Seeders\InvManBusinessScenarioSeeder;
use Database\Seeders\InvManRoleMatrixDemoSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class InvManAdvancedScenarioSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_advanced_demo_creates_real_service_history_and_is_idempotent(): void
    {
        Storage::fake('local');
        config()->set('security.seed_demo_users', true);
        $this->seed([RoleSeeder::class, InvManRoleMatrixDemoSeeder::class, InvManBusinessScenarioSeeder::class]);
        $this->seed(InvManAdvancedScenarioSeeder::class);

        $tickets = Ticket::query()->where('source_key', 'like', 'invman:org-demo:v4:%')->get()
            ->keyBy(fn (Ticket $ticket) => str_replace('invman:org-demo:v4:', '', $ticket->source_key));
        $this->assertCount(9, $tickets);
        $inspector = User::query()->where('username', 'qc.fas')->sole();
        $this->assertFalse($inspector->isFacility());
        $this->assertDatabaseHas('work_order_assignments', ['user_id' => $inspector->id, 'is_active' => true]);
        $this->assertSame(1, WorkOrderWorkflow::query()->where('status', 'published')->count());
        $this->assertSame(5, WorkOrderWorkflow::query()->where('status', 'draft')->count());
        $this->assertNull(Ticket::query()->where('source_key', 'invman:org-demo:ticket:sd-triaged')->value('procurement_workflow_id'));
        $this->assertSame('open', $tickets['external-approval']->status);
        $this->assertSame('open', $tickets['hybrid-approval']->status);
        $this->assertSame('in_progress', $tickets['stock']->status);
        $this->assertSame('resolved', $tickets['qc-pending']->status);
        $this->assertSame(0, $tickets['qc-pending']->executionResults()->sole()->decisions()->count());
        $this->assertSame('closed', $tickets['temporary']->status);
        $this->assertNull($tickets['temporary']->maintenance->asset_released_at);
        $this->assertSame('open', $tickets['temporary']->workOrderBacklogs()->sole()->status);
        $this->assertSame('closed', $tickets['cash-qc']->status);
        $this->assertSame(2, $tickets['cash-qc']->executionResults()->count());
        $order = $tickets['cash-qc']->materialPurchaseOrders()->sole();
        $staff = User::query()->where('username', 'staf.fas')->firstOrFail();
        $this->assertTrue(app(WorkOrderCashService::class)->summary($order, $staff)->isSettled());
        $pendingOrder = $tickets['cash-pending']->materialPurchaseOrders()->sole();
        $this->assertFalse(app(WorkOrderCashService::class)->summary($pendingOrder, $staff)->isSettled());
        $this->assertSame('closed', $tickets['replacement']->status);
        $this->assertSame('open', $tickets['replacement']->workOrderBacklogs()->sole()->status);
        $this->assertSame('manager_review', $tickets['purchase-approval']->materialPurchaseOrders()->sole()->status);
        $counts = [Ticket::query()->count(), User::query()->count(), WorkOrderWorkflow::query()->count(), count(Storage::disk('local')->allFiles())];
        $this->seed(InvManAdvancedScenarioSeeder::class);
        $this->assertSame($counts, [Ticket::query()->count(), User::query()->count(), WorkOrderWorkflow::query()->count(), count(Storage::disk('local')->allFiles())]);
    }

    public function test_advanced_demo_rejects_production(): void
    {
        config()->set('app.env', 'production');
        config()->set('security.seed_demo_users', true);
        $this->expectException(RuntimeException::class);
        $this->seed(InvManAdvancedScenarioSeeder::class);
    }
}
