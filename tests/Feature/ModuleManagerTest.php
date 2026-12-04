<?php

namespace Tests\Feature;

use App\Filament\Pages\ManajemenModul;
use App\Models\User;
use App\Services\ApplicationSettings;
use App\Services\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ModuleManagerTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::factory()->create(['is_enabled' => true]);
        $user->assignRole(Role::findOrCreate(config('filament-shield.super_admin.name'), 'web'));

        return $user;
    }

    public function test_defaults_and_existing_chat_setting(): void
    {
        $manager = app(ModuleManager::class);
        foreach (array_keys($manager->definitions()) as $module) {
            $this->assertTrue($manager->enabled($module));
        }
        app(ApplicationSettings::class)->setChatEnabled(false);
        $this->assertFalse($manager->enabled('chat'));
        $manager->save($this->admin(), ['chat' => true]);
        $this->assertTrue(app(ApplicationSettings::class)->chatEnabled());
    }

    public function test_dependency_preserves_child_preference_and_audits_changes(): void
    {
        $manager = app(ModuleManager::class);
        $actor = $this->admin();
        $manager->save($actor, ['vehicles' => false]);
        $this->assertFalse($manager->loanTypeEnabled('vehicle'));
        $this->assertTrue($manager->requested('loans_vehicle'));
        $this->assertTrue($manager->loanTypeEnabled('room'));
        $manager->save($actor, ['vehicles' => true]);
        $this->assertTrue($manager->loanTypeEnabled('vehicle'));
        $this->assertDatabaseCount('module_setting_audits', 2);
        $manager->save($actor, ['vehicles' => true]);
        $this->assertDatabaseCount('module_setting_audits', 2);
    }

    public function test_disabled_master_and_public_schedule_are_not_accessible_even_to_super_admin(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        $manager = app(ModuleManager::class);
        $room = \App\Models\G003M006Room::create(['name' => 'Ruangan yang dirahasiakan']);
        $manager->save($admin, ['inventory' => false, 'rooms' => false, 'public_schedule' => false, 'reports' => false]);

        $this->assertFalse(\App\Filament\Resources\G002M007ItemResource::canCreate());
        $this->assertFalse(\App\Filament\Resources\G003M006RoomResource::canViewAny());
        $this->assertFalse(\App\Filament\Resources\G003M006RoomResource::shouldRegisterNavigation());
        $this->assertFalse(\App\Filament\Resources\G003M006RoomResource::canGloballySearch());
        $this->assertFalse(\App\Filament\Pages\RingkasanPeminjaman::canAccess());
        $this->assertFalse(\App\Filament\Public\Widgets\RoomLoanSchedule::canView());
        $this->assertFalse(\App\Filament\Public\Widgets\LoanScheduleStats::canView());
        $this->get($room->publicScheduleUrl())->assertNotFound();
        $this->get($room->qrCodePdfUrl())->assertNotFound();
        $this->get($room->qrCodePdfUrl().'?preview=1')->assertNotFound();
        $this->get('/')->assertOk()->assertDontSee('Ruangan yang dirahasiakan');

        $this->assertTrue(ManajemenModul::canAccess());
        $manager->save($admin, ['rooms' => true, 'public_schedule' => true]);
        $this->assertTrue(\App\Filament\Public\Widgets\RoomLoanSchedule::canView());
        $this->get($room->publicScheduleUrl())->assertOk();
    }

    public function test_module_page_saves_and_rejects_non_super_admin_livewire_access(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        $this->get(ManajemenModul::getUrl())->assertOk();
        \Livewire\Livewire::test(ManajemenModul::class)
            ->set('data.loans', false)
            ->set('data.chat', false)
            ->call('save')
            ->assertHasNoErrors();
        $this->assertFalse(app(ModuleManager::class)->enabled('loans'));
        $this->assertFalse(app(ApplicationSettings::class)->chatEnabled());
        $this->assertDatabaseHas('module_setting_audits', ['actor_id' => $admin->id, 'module' => 'loans', 'enabled' => false]);
        $this->actingAs(User::factory()->create(['is_enabled' => true]));
        \Livewire\Livewire::test(ManajemenModul::class)->assertForbidden();
    }

    public function test_two_module_page_snapshots_cannot_overwrite_a_newer_save(): void
    {
        $firstAdmin = $this->admin();
        $secondAdmin = $this->admin();
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));

        $this->actingAs($firstAdmin);
        $firstTab = \Livewire\Livewire::test(ManajemenModul::class)
            ->assertSet('data.loans', true)
            ->set('data.loans', false);

        $this->actingAs($secondAdmin);
        $secondTab = \Livewire\Livewire::test(ManajemenModul::class)
            ->assertSet('data.loans', true)
            ->set('data.inventory', false);

        $this->actingAs($firstAdmin);
        $firstTab->call('save')->assertHasNoErrors();

        $this->actingAs($secondAdmin);
        $secondTab->call('save');

        $manager = app(ModuleManager::class);
        $this->assertFalse($manager->requested('loans'), 'A stale form must not re-enable the other administrator’s module.');
        $this->assertTrue($manager->requested('inventory'), 'A stale save must apply none of its changes.');
        $this->assertDatabaseCount('module_setting_audits', 1);
        $this->assertDatabaseHas('module_setting_audits', [
            'actor_id' => $firstAdmin->id, 'module' => 'loans', 'previous_enabled' => true, 'enabled' => false,
        ]);
        $secondTab->assertHasErrors(['module'])->assertSee('Muat ulang halaman');

        \Livewire\Livewire::test(ManajemenModul::class)
            ->assertSet('data.loans', false)
            ->set('data.inventory', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFalse($manager->requested('loans'));
        $this->assertFalse($manager->requested('inventory'));
        $this->assertDatabaseCount('module_setting_audits', 2);
        $this->assertDatabaseHas('module_setting_audits', [
            'actor_id' => $secondAdmin->id, 'module' => 'inventory', 'previous_enabled' => true, 'enabled' => false,
        ]);
    }

    public function test_all_loan_children_disabled_blocks_new_event_and_activity(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $manager = app(ModuleManager::class);
        $manager->save($admin, ['loans_item' => false, 'loans_room' => false, 'loans_vehicle' => false]);
        $this->assertFalse($manager->anyLoanTypeEnabled());
        $this->assertFalse(\App\Filament\Pages\AjukanPeminjaman::canAccess());
        $this->assertFalse(app(\App\Services\DataExchange\ResourceDataExchange::class)->canUseImport(\App\Filament\Resources\G004M008ActivityResource::class));
        try {
            \App\Models\LoanEvent::create(['name' => 'No active loan type']);
            $this->fail('Unexpected new event');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('module', $e->errors());
        }
        $this->assertDatabaseCount('loan_events', 0);
    }

    public function test_all_modules_off_removes_navigation_and_direct_access_for_super_admin(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        $manager = app(ModuleManager::class);
        $manager->save($admin, array_fill_keys(array_keys($manager->definitions()), false));

        foreach ([
            \App\Filament\Resources\G002M007ItemResource::class,
            \App\Filament\Resources\G003M006RoomResource::class,
            \App\Filament\Resources\G008M017VehicleResource::class,
            \App\Filament\Resources\G004M008ActivityResource::class,
            \App\Filament\Resources\G005M009ItemReservationResource::class,
            \App\Filament\Resources\G005M010RoomReservationResource::class,
            \App\Filament\Resources\G005M019VehicleReservationResource::class,
            \App\Filament\Resources\G007M013ItemHistoryResource::class,
            \App\Filament\Resources\G007M014RoomHistoryResource::class,
            \App\Filament\Resources\G007M021VehicleHistoryResource::class,
            \App\Filament\Resources\TicketResource::class,
            \App\Filament\Resources\RecurringAssetScheduleResource::class,
            \App\Filament\Resources\WorkOrderWorkflowResource::class,
            \App\Filament\Resources\LoanEventResource::class,
        ] as $resource) {
            $this->assertFalse($resource::shouldRegisterNavigation(), $resource);
            $this->assertFalse($resource::canViewAny(), $resource);
            $this->assertFalse($resource::canGloballySearch(), $resource);
            $this->get($resource::getUrl())->assertForbidden();
        }

        foreach ([
            \App\Filament\Pages\AjukanPeminjaman::class,
            \App\Filament\Pages\PeminjamanSaya::class,
            \App\Filament\Pages\PeminjamanCepat::class,
            \App\Filament\Pages\PeminjamanSerahTerima::class,
            \App\Filament\Pages\TugasTeknisi::class,
            \App\Filament\Pages\RingkasanPeminjaman::class,
            \App\Filament\Pages\RekapanPenggunaan::class,
        ] as $page) {
            $this->assertFalse($page::canAccess(), $page);
            $this->get($page::getUrl())->assertForbidden();
        }

        foreach ([
            \App\Filament\Widgets\QuickActionsWidget::class,
            \App\Filament\Widgets\TicketAttentionWidget::class,
            \App\Filament\Widgets\TechnicianTaskStats::class,
            \App\Filament\Widgets\LoanOperationsStats::class,
            \App\Filament\Widgets\LoanStatusChart::class,
            \App\Filament\Widgets\LoanUsageTrendChart::class,
            \App\Filament\Widgets\RecentLoanRequests::class,
            \App\Filament\Widgets\CalendarWidget::class,
            \App\Filament\Widgets\OperationalPriorityWidget::class,
        ] as $widget) {
            $this->assertFalse($widget::canView(), $widget);
        }

        $this->assertSame(0, app(\App\Services\LoanRequestService::class)->expireStaleHolds());
        $this->assertSame(0, app(\App\Services\LoanRequestService::class)->notifyOverdueLoans());
        $this->assertSame(0, app(\App\Services\TicketSlaService::class)->escalateOverdue());
        $this->assertTrue(ManajemenModul::canAccess());
        $this->get(ManajemenModul::getUrl())->assertOk();

        $manager->save($admin, ['inventory' => true]);
        $this->assertTrue(\App\Filament\Resources\G002M007ItemResource::canViewAny());
        $this->assertFalse(\App\Filament\Resources\G003M006RoomResource::canViewAny());
        $this->assertFalse($manager->loanTypeEnabled('item'));
    }

    public function test_non_admin_cannot_manage_even_if_authenticated(): void
    {
        $user = User::factory()->create(['is_enabled' => true]);
        $this->actingAs($user);
        $this->assertFalse(ManajemenModul::canAccess());
        try {
            app(ModuleManager::class)->save($user, ['loans' => false]);
            $this->fail('Expected forbidden');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertTrue(app(ModuleManager::class)->enabled('loans'));
        $this->assertSame(0, DB::table('module_setting_audits')->count());
    }
}
