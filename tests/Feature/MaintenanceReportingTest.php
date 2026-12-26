<?php

namespace Tests\Feature;

use App\Filament\Pages\RingkasanPerawatan;
use App\Filament\Widgets\MaintenanceOverdueTickets;
use App\Models\G001M001Unit;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\User;
use App\Services\ModuleManager;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class MaintenanceReportingTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_keeps_legacy_overdue_work_visible_and_respects_existing_ticket_scope(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(10, 0));
        $this->seed(RoleSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $unit = G001M001Unit::query()->create(['name' => 'Unit A']);
        $otherUnit = G001M001Unit::query()->create(['name' => 'Unit B']);
        $admin = User::factory()->create();
        $admin->assignRole(config('role.admin'));
        $reporter = User::factory()->create(['g001_m001_unit_id' => $unit->id]);
        $reporter->assignRole(config('role.sarpras'));
        $other = User::factory()->create(['g001_m001_unit_id' => $otherUnit->id]);
        $other->assignRole(config('role.sarpras'));

        $closed = $this->ticket($reporter, 'closed', '2026-12-01', '2026-12-04', '2026-12-03');
        $this->ticket($reporter, 'resolved', '2026-12-02', '2026-12-04', '2026-12-06');
        $this->ticket($reporter, 'cancelled', '2026-12-02', '2026-12-04');
        $old = $this->ticket($reporter, 'waiting_parts', '2026-11-01', '2026-11-07');
        $foreign = $this->ticket($other, 'in_progress', '2026-12-01', '2026-12-04');
        $filters = ['start_date' => '2026-12-01', 'end_date' => '2026-12-31'];

        $this->actingAs($admin);
        $this->assertSame([
            'reported' => 4, 'closed' => 1, 'active' => 3, 'overdue' => 2,
            'sla_measured' => 2, 'sla_on_time' => 1,
        ], RingkasanPerawatan::summary($filters));
        $this->assertSame(3, RingkasanPerawatan::summary($filters + ['unit_id' => $unit->id])['reported']);
        $this->assertSame(RingkasanPerawatan::summary($filters), RingkasanPerawatan::summary([
            'start_date' => '2026-12-01 00:00:00', 'end_date' => '2026-12-31 00:00:00',
        ]));
        $this->get(RingkasanPerawatan::getUrl())->assertOk()->assertSee('Laporan Masuk')
            ->assertSee('Pekerjaan Terlambat')->assertSee('Pekerjaan yang Melewati Tenggat')
            ->assertSee('Periode dipilih')->assertSee('Saat ini · semua periode')->assertSee('Ekspor tiket (periode dipilih)');
        Livewire::test(MaintenanceOverdueTickets::class, ['filters' => $filters])
            ->assertCanSeeTableRecords([$old, $foreign])->assertCanNotSeeTableRecords([$closed]);

        $this->actingAs($reporter);
        $this->assertSame([
            'reported' => 3, 'closed' => 1, 'active' => 2, 'overdue' => 1,
            'sla_measured' => 2, 'sla_on_time' => 1,
        ], RingkasanPerawatan::summary($filters + ['unit_id' => $otherUnit->id]));
        Livewire::test(MaintenanceOverdueTickets::class, ['filters' => $filters + ['unit_id' => $otherUnit->id]])
            ->assertCanSeeTableRecords([$old])->assertCanNotSeeTableRecords([$foreign, $closed]);

        $this->actingAs($admin);
        app(ModuleManager::class)->save($admin, ['reports' => false]);
        $this->get(RingkasanPerawatan::getUrl())->assertForbidden();
        $this->assertFalse(MaintenanceOverdueTickets::canView());
    }

    private function ticket(User $reporter, string $status, string $created, string $due, ?string $finished = null): Ticket
    {
        $ticket = new Ticket([
            'number' => 'RPT-'.Str::ulid(),
            'ticket_category_id' => TicketCategory::query()->firstOrFail()->id,
            'reporter_id' => $reporter->id,
            'g001_m001_unit_id' => $reporter->g001_m001_unit_id,
            'title' => 'Laporan uji '.$status, 'description' => 'Data sintetis reporting',
            'status' => $status, 'priority' => 'normal',
        ]);
        $ticket->forceFill(['created_at' => $created.' 08:00:00', 'workflow_mode' => 'simple'])->save();
        $ticket->maintenance()->create(['resolution_due_at' => $due.' 15:00:00'])
            ->forceFill(['work_finished_at' => $finished ? $finished.' 12:00:00' : null])->save();

        return $ticket;
    }
}
