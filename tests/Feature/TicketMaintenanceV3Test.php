<?php

namespace Tests\Feature;

use App\Enums\ReservationStatus;
use App\Filament\Resources\TicketResource\Pages\ViewTicket;
use App\Models\G001M001Unit;
use App\Models\G002M003ItemManagement;
use App\Models\G002M007Item;
use App\Models\G003M006Room;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\User;
use App\Services\LoanAvailabilityService;
use App\Services\LoanCheckoutService;
use App\Services\LoanRequestService;
use App\Services\TicketAssetSafetyService;
use App\Services\TicketMaintenanceService;
use App\Services\TicketService;
use App\Services\TicketSlaService;
use Carbon\Carbon;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class TicketMaintenanceV3Test extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $this->seed(RoleSeeder::class);
        $unit = G001M001Unit::query()->create(['name' => 'Kampus Perawatan']);
        $reporter = User::factory()->create(['g001_m001_unit_id' => $unit->id]);
        $reporter->assignRole(config('role.sarpras'));
        $facility = User::factory()->create();
        $facility->assignRole(config('role.fasilitas'));
        $managerTeam = G002M003ItemManagement::query()->create(['name' => 'Teknisi Gedung']);
        $technician = User::factory()->create();
        $managerTeam->users()->attach($technician);
        $outsider = User::factory()->create();
        $room = G003M006Room::withoutEvents(fn () => G003M006Room::query()->create([
            'name' => 'Ruang Kelas', 'g001_m001_unit_id' => $unit->id,
            'g002_m003_item_management_id' => $managerTeam->id, 'is_borrowable' => true,
            'status' => 'Tersedia',
        ]));
        $category = TicketCategory::query()->where('slug', 'maintenance_hvac')->firstOrFail();
        $ticket = app(TicketService::class)->open($reporter, [
            'ticket_category_id' => $category->id,
            'title' => 'AC kelas bocor',
            'description' => 'Pipa AC menetes ke lantai kelas sejak pagi.',
            'location' => 'Gedung A Lantai Dua',
            'reported_urgency' => 'urgent',
            'asset_type' => 'room', 'asset_id' => $room->id,
        ]);
        return compact('unit', 'reporter', 'facility', 'managerTeam', 'technician', 'outsider', 'room', 'ticket');
    }

    public function test_work_order_mode_is_immutable_and_basic_maintenance_survives_module_disable(): void
    {
        $d = $this->context();
        $admin = User::factory()->create(['is_enabled' => true]);
        $admin->assignRole(config('role.admin'));
        $modules = app(\App\Services\ModuleManager::class);
        $this->assertSame('advanced', $d['ticket']->workflow_mode);
        $modules->save($admin, ['work_orders' => false]);

        $room = G003M006Room::withoutEvents(fn () => G003M006Room::query()->create([
            'name' => 'Ruang kedua', 'g001_m001_unit_id' => $d['unit']->id,
            'g002_m003_item_management_id' => $d['managerTeam']->id, 'is_borrowable' => true,
            'status' => 'Tersedia',
        ]));
        $data = [
            'ticket_category_id' => $d['ticket']->ticket_category_id,
            'title' => 'AC rusak di ruang kedua',
            'description' => 'AC mengeluarkan air dan perlu diperbaiki.',
            'asset_type' => 'room', 'asset_id' => $room->id,
        ];
        $simple = app(TicketService::class)->open($d['reporter'], $data);
        $this->assertSame('simple', $simple->workflow_mode);
        $this->assertNotNull($simple->maintenance);
        $this->assertFalse($simple->workOrderApprovals()->exists());
        $handling = app(\App\Services\WorkOrderHandlingService::class);
        $this->actingAs($admin);
        $this->assertFalse(\App\Filament\Resources\TicketResource::canView($d['ticket']));
        $this->assertTrue(\App\Filament\Resources\TicketResource::canView($simple));
        try {
            $handling->recordPlan($d['ticket'], $d['facility'], 'repair', 'internal', null, null, 'Perbaikan internal saat modul mati.');
            $this->fail('Disabled advanced workflow accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('module', $exception->errors());
        }
        $this->assertFalse($d['ticket']->handlingPlan()->exists());
        try {
            $handling->recordPlan($simple, $d['facility'], 'repair', 'internal', null, null, 'Percobaan Work Order sederhana.');
            $this->fail('Advanced action accepted on simple ticket');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('module', $exception->errors());
        }
        $this->assertFalse($simple->handlingPlan()->exists());

        $modules->save($admin, ['tickets' => false]);
        $this->assertSame('inactive', $modules->state('tickets'));
        $this->assertFalse(app(TicketService::class)->canCreate($d['reporter']));
        try {
            app(TicketService::class)->open($d['reporter'], $data);
            $this->fail('Manual ticket creation accepted while disabled');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('module', $exception->errors());
        }
        $this->assertTrue(app(TicketAssetSafetyService::class)->isBlocked('room', $room->id));
        $this->actingAs($d['reporter']);
        $this->assertFalse(\App\Filament\Resources\TicketResource::canViewAny());
        $this->actingAs($admin);
        $this->assertFalse(\App\Filament\Resources\TicketResource::shouldRegisterNavigation());
        $this->assertFalse(\App\Filament\Resources\TicketResource::canView($simple));
        $maintenance = app(TicketMaintenanceService::class);
        try {
            $maintenance->approve($simple, $d['facility'], $d['technician']->id);
            $this->fail('Disabled ticket maintenance accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('module', $exception->errors());
        }
        $this->assertSame('open', $simple->fresh()->status);
        $this->assertTrue(app(TicketAssetSafetyService::class)->isBlocked('room', $room->id));
        $modules->save($admin, ['tickets' => true]);
        $maintenance->approve($simple, $d['facility'], $d['technician']->id);
        $maintenance->accept($simple, $d['technician']);
        $maintenance->finish($simple, $d['technician'], 'Pipa retak dan bocor.', 'Ganti pipa dan periksa sambungan.', [], 'complete');
        $maintenance->verify($simple, $d['reporter'], true, 'Pipa sudah tidak bocor.');
        $maintenance->close($simple, $d['facility'], true, 'Aset sudah aman dipakai.');
        $this->assertSame('closed', $simple->fresh()->status);
        $this->assertFalse(app(TicketAssetSafetyService::class)->isBlocked('room', $room->id));
        $modules->save($admin, ['tickets' => true, 'work_orders' => true]);
        $this->assertFalse($simple->fresh()->usesAdvancedWorkflow());
        $this->assertTrue($d['ticket']->fresh()->usesAdvancedWorkflow());
    }

    public function test_cancellation_preserves_unreleased_safety_hold_and_inventory_state(): void
    {
        $d = $this->context();
        $this->actingAs($d['facility']);
        try {
            app(TicketMaintenanceService::class)->cancel($d['ticket'], $d['facility'], 'Laporan duplikat perlu ditinjau kembali.');
            $this->fail('Safety hold cancellation must require physical clearance.');
        } catch (ValidationException) {
            $this->assertSame('open', $d['ticket']->fresh()->status);
        }
        $this->assertNull($d['ticket']->fresh()->maintenance->asset_released_at);
        $this->assertTrue(app(TicketAssetSafetyService::class)->isBlocked('room', $d['room']->id));
        $this->assertFalse(app(LoanAvailabilityService::class)->roomIsAvailable($d['room']->id, now()->addDay(), now()->addDay()->addHour()));
        $this->assertSame('Tersedia', $d['room']->fresh()->status);
    }

    public function test_full_maintenance_signoffs_and_safety_release(): void
    {
        $d = $this->context();
        extract($d);
        $maintenance = app(TicketMaintenanceService::class);
        $availability = app(LoanAvailabilityService::class);
        $from = now()->addDay(); $to = $from->copy()->addHour();

        $this->assertNotNull($ticket->maintenance?->response_due_at);
        $this->assertSame('open', $ticket->status);
        $this->assertTrue(app(TicketAssetSafetyService::class)->isBlocked('room', $room->id));
        $this->assertFalse($availability->roomIsAvailable($room->id, $from, $to));

        try {
            app(TicketService::class)->transition($ticket, $reporter, 'triaged');
            $this->fail('V1 status bypass accepted');
        } catch (ValidationException) {
            $this->assertSame('open', $ticket->fresh()->status);
        }
        try {
            $maintenance->approve($ticket, $reporter, $technician->id, 'high');
            $this->fail('Reporter self-approved');
        } catch (ValidationException) {
            $this->assertNull($ticket->fresh()->maintenance->approved_at);
        }
        $maintenance->approve($ticket, $facility, $technician->id, 'high', 'Tim perawatan ditugaskan.');
        $this->assertSame('triaged', $ticket->fresh()->status);
        $this->assertSame($facility->id, $ticket->fresh()->maintenance->approved_by);
        $maintenance->accept($ticket, $technician);
        $this->assertSame('in_progress', $ticket->fresh()->status);
        $maintenance->waiting($ticket, $technician, true, 'Menunggu pipa baru');
        $this->assertSame('waiting_parts', $ticket->fresh()->status);
        $maintenance->waiting($ticket, $technician, false, 'Pipa baru telah datang');
        $maintenance->finish($ticket, $technician, 'Pipa retak pada sambungan.', 'Ganti pipa dan lakukan uji kebocoran.', [
            ['name' => 'Pipa AC', 'quantity' => 1, 'unit' => 'meter'],
        ], 'complete');
        $this->assertSame('resolved', $ticket->fresh()->status);
        $this->assertFalse($availability->roomIsAvailable($room->id, $from, $to));

        try {
            $maintenance->close($ticket, $facility, true);
            $this->fail('Closed without reporter verification');
        } catch (ValidationException) {
            $this->assertSame('resolved', $ticket->fresh()->status);
        }
        $maintenance->verify($ticket, $reporter, false, 'Masih ada air menetes dari pipa.');
        $this->assertSame('in_progress', $ticket->fresh()->status);
        $maintenance->finish($ticket, $technician, 'Seal sambungan rusak.', 'Segel ulang, tes selama satu jam.', [], 'complete');
        $maintenance->verify($ticket, $reporter, true, 'Sudah kering.');
        $maintenance->close($ticket, $facility, true, 'Sudah dicek dan aman.');
        $this->assertSame('closed', $ticket->fresh()->status);
        $this->assertSame($facility->id, $ticket->fresh()->maintenance->final_approved_by);
        $this->assertNotNull($ticket->fresh()->maintenance->asset_released_at);
        $this->assertFalse(app(TicketAssetSafetyService::class)->isBlocked('room', $room->id));
        $this->assertTrue($availability->roomIsAvailable($room->id, $from, $to));
        $this->assertDatabaseHas('ticket_events', ['ticket_id' => $ticket->id, 'action' => 'maintenance_closed']);
    }

    public function test_temporary_repair_cannot_release_asset_and_role_boundaries_apply(): void
    {
        $d = $this->context();
        $maintenance = app(TicketMaintenanceService::class);
        try {
            $maintenance->approve($d['ticket'], $d['facility'], $d['reporter']->id);
            $this->fail('Reporter assigned as own technician');
        } catch (ValidationException) {}
        $maintenance->approve($d['ticket'], $d['facility'], $d['technician']->id);
        try {
            $maintenance->accept($d['ticket'], $d['outsider']);
            $this->fail('Outsider accepted work');
        } catch (ValidationException) {}
        $maintenance->accept($d['ticket'], $d['technician']);
        $maintenance->finish($d['ticket'], $d['technician'], 'AC bermasalah.', 'Perbaikan sementara.', [], 'temporary');
        $maintenance->verify($d['ticket'], $d['reporter'], true);
        try {
            $maintenance->close($d['ticket'], $d['facility'], true);
            $this->fail('Unsafe repair released inventory');
        } catch (ValidationException) {}
        $maintenance->close($d['ticket'], $d['facility'], false, 'Menunggu penggantian perangkat.');
        $this->assertTrue(app(TicketAssetSafetyService::class)->isBlocked('room', $d['room']->id));
    }

    public function test_protected_pdf_marks_incomplete_and_does_not_leak_to_other_users(): void
    {
        $d = $this->context();
        $url = route('tickets.maintenance.pdf', ['ticket' => $d['ticket']->id]);
        $this->get($url)->assertRedirect();
        $this->get($url.'?preview=1')->assertRedirect();
        $this->actingAs($d['outsider'])->get($url)->assertNotFound();
        $response = $this->actingAs($d['reporter'])->get($url);
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->baseResponse->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));

        $preview = $this->actingAs($d['reporter'])->get($url.'?preview=1')
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertStringContainsString('inline', (string) $preview->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $preview->baseResponse->getContent());
        $this->actingAs($d['outsider'])->get($url.'?preview=1')->assertNotFound();

        Livewire::actingAs($d['reporter'])
            ->test(ViewTicket::class, ['record' => $d['ticket']->id])
            ->assertSee('Ringkasan laporan')
            ->assertSee('Menunggu penanganan')
            ->assertSee('Laporan dibuat')
            ->assertDontSee('Penanganan dan Hasil Perbaikan')
            ->assertDontSee('Jabatan penanggung jawab belum ditetapkan')
            ->assertDontSee('Audit teknis')
            ->assertDontSee('Kebutuhan Material')
            ->assertActionVisible('maintenancePdf')
            ->assertSee('Lihat Bukti Laporan')
            ->mountAction('maintenancePdf')
            ->assertSee('Unduh PDF')
            ->assertSee('Pratinjau Bukti Laporan');

        app(TicketMaintenanceService::class)->approve($d['ticket'], $d['facility'], $d['technician']->id);
        Livewire::actingAs($d['reporter'])
            ->test(ViewTicket::class, ['record' => $d['ticket']->id])
            ->assertSee('Penanganan dan Hasil Perbaikan')
            ->assertSee('Penugasan disetujui')
            ->assertDontSee('Analisis masalah')
            ->assertDontSee('Audit teknis')
            ->assertActionVisible('maintenancePdf')
            ->mountAction('maintenancePdf')
            ->assertSee('Unduh PDF')
            ->assertSee('Pratinjau Form Perawatan');

        $admin = User::factory()->create(['is_enabled' => true]);
        $admin->assignRole(config('role.admin'));
        $modules = app(\App\Services\ModuleManager::class);
        $modules->save($admin, ['tickets' => false]);
        $this->actingAs($d['reporter'])->get($url.'?preview=1')->assertNotFound();
        $this->actingAs($admin)->get($url.'?preview=1')->assertNotFound();
        $modules->save($admin, ['tickets' => true]);
        $this->actingAs($d['reporter'])->get($url.'?preview=1')->assertOk();
    }

    public function test_ticket_details_follow_recorded_stage_and_keep_actions_available(): void
    {
        $d = $this->context();
        $ticket = $d['ticket'];
        $this->assertLessThan(5, abs($ticket->created_at->diffInSeconds($ticket->events()->where('action', 'created')->sole()->created_at)));
        $maintenance = app(TicketMaintenanceService::class);
        Livewire::actingAs($d['facility'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertSee('Audit teknis')
            ->assertSee('Tenggat respons')
            ->assertSee('Jabatan penanggung jawab belum ditetapkan')
            ->assertDontSee('Penanganan dan Hasil Perbaikan')
            ->assertActionVisible('approveMaintenance');

        $maintenance->approve($ticket, $d['facility'], $d['technician']->id);
        Livewire::actingAs($d['technician'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('acceptMaintenance')
            ->assertDontSee('Analisis masalah');
        $maintenance->accept($ticket, $d['technician']);
        Livewire::actingAs($d['technician'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertSee('Pekerjaan dimulai')
            ->assertActionVisible('finishMaintenance');
        $maintenance->finish($ticket, $d['technician'], 'Pipa AC bocor.', 'Perbaikan sementara pada pipa.', [], 'temporary');
        Livewire::actingAs($d['reporter'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertSee('Pipa AC bocor.')
            ->assertSee('Perbaikan sementara pada pipa.')
            ->assertActionVisible('verifyMaintenance')
            ->assertDontSee('Pengesahan akhir');
        $maintenance->verify($ticket, $d['reporter'], true);
        $maintenance->close($ticket, $d['facility'], false, 'Menunggu penggantian pipa.');
        Livewire::actingAs($d['reporter'])->test(ViewTicket::class, ['record' => $ticket->id])
            ->assertSee('Tiket ditutup')
            ->assertSee('Belum dinyatakan layak digunakan')
            ->assertSee('Pengesahan akhir')
            ->assertDontSee('Audit teknis');
    }

    public function test_printed_document_contains_only_recorded_stages_and_real_signoffs(): void
    {
        $d = $this->context();
        $ticket = $d['ticket'];
        $maintenance = app(TicketMaintenanceService::class);
        $render = fn () => view('pdf.tickets.maintenance', ['ticket' => $ticket->fresh()])->render();

        $html = $render();
        $this->assertStringContainsString('BUKTI LAPORAN KERUSAKAN', $html);
        $this->assertStringContainsString('MENUNGGU PENANGANAN', $html);
        $this->assertStringNotContainsString('III. VALIDASI', $html);
        $this->assertStringNotContainsString('IV. TINDAKAN PERBAIKAN', $html);
        $this->assertStringNotContainsString('V. SERAH TERIMA', $html);

        $maintenance->approve($ticket, $d['facility'], $d['technician']->id);
        $html = $render();
        $this->assertStringContainsString('III. VALIDASI', $html);
        $this->assertStringContainsString(e($d['technician']->name), $html);
        $this->assertStringNotContainsString('IV. TINDAKAN PERBAIKAN', $html);

        $maintenance->accept($ticket, $d['technician']);
        $html = $render();
        $this->assertStringContainsString('IV. TINDAKAN PERBAIKAN', $html);
        $this->assertStringNotContainsString('V. SERAH TERIMA', $html);
        $this->assertStringNotContainsString('Analisis masalah', $html);

        $maintenance->finish($ticket, $d['technician'], 'Pipa bocor pada sambungan.', 'Perbaikan pipa dan pengujian.', [['name' => 'Pipa', 'unit' => 'meter', 'quantity' => 1]], 'complete');
        $html = $render();
        $this->assertStringContainsString('Menunggu verifikasi sesuai alur tiket', $html);
        $this->assertStringContainsString('Material / sparepart terpakai', $html);
        $this->assertStringContainsString('Hasil dicatat oleh: <strong>'.e($d['technician']->name).'</strong>', $html);
        $this->assertStringNotContainsString('DOKUMEN PENYELESAIAN', $html);

        $maintenance->verify($ticket, $d['reporter'], false, 'Masih ada kebocoran.');
        $html = $render();
        $this->assertStringContainsString('Hasil dikembalikan untuk perbaikan', $html);
        $this->assertStringNotContainsString('V. SERAH TERIMA', $html);

        $maintenance->finish($ticket, $d['technician'], 'Seal pipa rusak.', 'Segel ulang dengan benar.', [], 'temporary');
        $maintenance->verify($ticket, $d['reporter'], true);
        $maintenance->close($ticket, $d['facility'], false, 'Perlu penggantian pipa.');
        $html = $render();
        $this->assertStringContainsString('DOKUMEN PENYELESAIAN', $html);
        $this->assertStringContainsString('TANPA PERNYATAAN LAYAK PAKAI', $html);
        $this->assertStringContainsString('Pengesahan akhir', $html);
        $this->assertStringContainsString('Perlu penggantian pipa.', $html);
        $this->assertStringNotContainsString('Belum disahkan', $html);
        $this->assertNull($ticket->fresh()->maintenance->asset_released_at);
    }

    public function test_maintenance_pdf_hides_disabled_linked_assets_without_erasing_history(): void
    {
        $d = $this->context();
        $admin = User::factory()->create(['is_enabled' => true]);
        $admin->assignRole(config('role.admin'));
        $modules = app(\App\Services\ModuleManager::class);
        $ticket = $d['ticket'];
        $assetLabel = $d['room']->name.' (Ruangan #'.$d['room']->id.')';
        $render = fn () => view('pdf.tickets.maintenance', [
            'ticket' => $ticket->fresh()->load('assets'),
        ])->render();

        $this->assertStringContainsString($assetLabel, $render());
        $modules->save($admin, ['rooms' => false]);
        $this->assertStringNotContainsString($assetLabel, $render());
        $this->assertStringNotContainsString('Inventaris terkait', $render());
        $this->assertSame(1, $ticket->assets()->count());
        $this->assertTrue(app(TicketAssetSafetyService::class)->isBlocked('room', $d['room']->id));
        $this->actingAs($d['reporter'])->get(route('tickets.maintenance.pdf', ['ticket' => $ticket->id]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $modules->save($admin, ['rooms' => true]);
        $this->assertStringContainsString($assetLabel, $render());
    }

    public function test_sla_business_calendar_and_escalations_are_idempotent(): void
    {
        $d = $this->context();
        $sla = app(TicketSlaService::class);
        $friday = Carbon::parse('2026-10-16 16:00:00', 'Asia/Jakarta');
        $this->assertSame('2026-10-19 09:00', $sla->addWorkingMinutes($friday, 120)->format('Y-m-d H:i'));

        DB::table('ticket_maintenance_cases')->where('ticket_id', $d['ticket']->id)
            ->update(['response_due_at' => now()->subHour(), 'resolution_due_at' => now()->subHour()]);
        $this->assertSame(2, $sla->escalateOverdue());
        $this->assertSame(0, $sla->escalateOverdue());
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $d['ticket']->id, 'action' => 'sla_response_breached',
        ]);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $d['ticket']->id, 'action' => 'sla_resolution_breached',
        ]);
    }

    public function test_sla_deadlines_preserve_the_instant_when_calendar_timezone_differs(): void
    {
        config()->set('ticket_sla.timezone', 'UTC');
        $this->travelTo(Carbon::parse('2026-10-19 15:00:00', config('app.timezone')));
        $d = $this->context();
        $due = $d['ticket']->fresh()->maintenance->response_due_at;

        $this->assertEquals(Carbon::parse('2026-10-19 16:00:00', 'UTC'), $due);
        $this->travelTo(Carbon::parse('2026-10-19 15:59:59', 'UTC'));
        $sla = app(TicketSlaService::class);
        $this->assertSame(0, $sla->escalateOverdue());
        $this->travel(2)->seconds();
        $this->assertSame(1, $sla->escalateOverdue());
        $this->assertSame(0, $sla->escalateOverdue());
    }

    public function test_sla_carries_partial_minutes_across_workdays(): void
    {
        $friday = Carbon::parse('2026-10-16 16:59:30', 'Asia/Jakarta');
        $due = app(TicketSlaService::class)->addWorkingMinutes($friday, 1);

        $this->assertSame('2026-10-19 08:00:30', $due->format('Y-m-d H:i:s'));
    }

    public function test_bulk_stock_returns_to_service_only_after_its_last_maintenance_hold_clears(): void
    {
        $d = $this->context();
        $item = G002M007Item::query()->create([
            'g001_m001_unit_id' => $d['unit']->id,
            'g002_m003_item_management_id' => $d['managerTeam']->id,
            'name' => 'Kursi lipat tanpa nomor satuan',
            'tracking_mode' => 'bulk',
            'quantity' => 5,
            'is_borrowable' => true,
        ]);
        $loans = app(LoanRequestService::class);
        $from = now()->addHour();
        $to = now()->addHours(2);
        $reservation = $loans->submit($d['reporter'], [
            'name' => 'Peminjaman kursi lipat',
            'description' => 'Pinjam kursi lipat untuk kegiatan kelas.',
            'start_time' => $from, 'end_time' => $to,
            'needs' => [['type' => 'item', 'item_id' => $item->id, 'quantity' => 2]],
        ])->item_reservation()->sole();
        $this->actingAs($d['facility']);
        $loans->processReservation('item', $reservation->id, ReservationStatus::Approved);
        $loans->processReservation('item', $reservation->id, ReservationStatus::CheckedOut);
        $this->actingAs($d['reporter']);
        $loans->requestReservationReturn('item', $reservation->id, [
            'is_ok' => false, 'notes' => 'Engsel kursi rusak.',
        ]);
        $this->actingAs($d['facility']);
        $loans->confirmReturn('item', $reservation->id);
        $damagedReturn = Ticket::query()->where('source_key', "return:item:{$reservation->id}:{$item->id}")->sole();
        $secondHold = app(TicketService::class)->open($d['reporter'], [
            'ticket_category_id' => $d['ticket']->ticket_category_id,
            'location' => 'Gudang Kursi',
            'description' => 'Pengunci lipat perlu diperiksa sebelum kursi dipakai.',
            'asset_type' => 'item', 'asset_id' => $item->id,
        ]);

        $available = app(LoanAvailabilityService::class);
        $this->assertSame('perlu_perbaikan', $item->fresh()->status);
        $this->assertSame(0, $available->availableItemQuantity($item->id, $from, $to));

        $maintenance = app(TicketMaintenanceService::class);
        foreach ([$damagedReturn, $secondHold] as $index => $ticket) {
            $maintenance->approve($ticket, $d['facility'], $d['technician']->id);
            $maintenance->accept($ticket, $d['technician']);
            $maintenance->finish($ticket, $d['technician'], 'Engsel dan pengunci lepas.', 'Pasang ulang dan periksa kelayakan.', [], 'complete');
            $maintenance->verify($ticket, $d['reporter'], true);
            $maintenance->close($ticket, $d['facility'], true);
            $this->assertSame($index === 0 ? 0 : 5, $available->availableItemQuantity($item->id, $from, $to));
        }

        $this->assertSame('tersedia', $item->fresh()->status);
        $this->assertSame(5, (int) $item->fresh()->available_quantity);
    }

    public function test_single_item_safety_hold_reduces_available_stock_without_disabling_other_instances(): void
    {
        $d = $this->context();
        $now = now();
        $itemId = DB::table('g002_m007_items')->insertGetId([
            'g001_m001_unit_id' => $d['unit']->id,
            'g002_m003_item_management_id' => $d['managerTeam']->id,
            'name' => 'Proyektor LCD', 'code' => 'PJ',
            'quantity' => '2', 'is_borrowable' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $firstId = DB::table('g002_m015_item_instances')->insertGetId([
            'g002_m007_item_id' => $itemId,
            'g001_m001_unit_id' => $d['unit']->id,
            'name' => 'Proyektor 1', 'code' => 'PJ-001',
            'is_borrowable' => true, 'is_available' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $secondId = DB::table('g002_m015_item_instances')->insertGetId([
            'g002_m007_item_id' => $itemId,
            'g001_m001_unit_id' => $d['unit']->id,
            'name' => 'Proyektor 2', 'code' => 'PJ-002',
            'is_borrowable' => true, 'is_available' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $availability = app(LoanAvailabilityService::class);
        $from = now()->addDays(4); $to = $from->copy()->addHour();
        $this->assertSame(2, $availability->availableItemQuantity($itemId, $from, $to));
        $category = TicketCategory::query()->where('slug', 'maintenance_equipment')->firstOrFail();
        $ticket = app(TicketService::class)->open($d['reporter'], [
            'ticket_category_id' => $category->id,
            'location' => 'Ruang Kelas',
            'description' => 'Kabel proyektor yang pertama terkelupas.',
            'asset_type' => 'item_instance', 'asset_id' => $firstId,
        ]);
        $this->assertSame(1, $availability->availableItemQuantity($itemId, $from, $to));
        $this->assertArrayHasKey($itemId, $availability->itemOptions($from, $to));

        $loans = app(LoanRequestService::class);
        $reservation = $loans->submit($d['reporter'], [
            'name' => 'Proyektor untuk kelas',
            'description' => 'Pinjam satu proyektor yang siap.',
            'start_time' => $from,
            'end_time' => $to,
            'needs' => [['type' => 'item', 'item_id' => $itemId, 'quantity' => 1]],
        ])->item_reservation()->sole();
        $this->actingAs($d['facility']);
        $loans->processReservation('item', $reservation->id, ReservationStatus::Approved);
        $checkout = app(LoanCheckoutService::class);
        $options = $checkout->instanceOptions($reservation);
        $this->assertSame([$secondId], array_column($options, 'item_instance_id'));
        $checkout->begin('item', $reservation->id, ['instances' => $options]);
        $this->actingAs($d['reporter']);
        $checkout->confirm('item', $reservation->id);
        $this->assertSame($secondId, $reservation->item_reservation_detail()->sole()->g002_m015_item_instance_id);
        $this->assertSame(0, $availability->availableItemQuantity($itemId, $from, $to));

        $maintenance = app(TicketMaintenanceService::class);
        $maintenance->approve($ticket, $d['facility'], $d['technician']->id);
        $maintenance->accept($ticket, $d['technician']);
        $maintenance->finish($ticket, $d['technician'], 'Isolasi kabel robek.', 'Ganti kabel dan uji arus.', [], 'complete');
        $maintenance->verify($ticket, $d['reporter'], true);
        $maintenance->close($ticket, $d['facility'], true);
        $this->assertSame(1, $availability->availableItemQuantity($itemId, $from, $to));
        $this->assertTrue((bool) DB::table('g002_m015_item_instances')->where('id', $firstId)->value('is_borrowable'));

        $loans->requestReservationReturn('item', $reservation->id, ['is_ok' => true]);
        $this->actingAs($d['facility']);
        $loans->confirmReturn('item', $reservation->id);
        $this->assertSame(2, $availability->availableItemQuantity($itemId, $from, $to));
    }

    public function test_batched_picker_limits_safety_queries_and_preserves_option_order(): void
    {
        $d = $this->context();
        $now = now();
        $rows = [];
        for ($i = 0; $i < 240; $i++) {
            $rows[] = [
                'name' => sprintf('Aset Demo %03d', $i),
                'code' => sprintf('DEMO-%03d', $i),
                'g001_m001_unit_id' => $d['unit']->id,
                'g002_m003_item_management_id' => $d['managerTeam']->id,
                'quantity' => 2,
                'is_borrowable' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('g002_m007_items')->insert($rows);

        $from = now()->addDays(2);
        $to = $from->copy()->addHours(2);
        DB::connection()->enableQueryLog();
        DB::connection()->flushQueryLog();
        try {
            $options = app(LoanAvailabilityService::class)->itemOptions($from, $to);
            $sql = DB::connection()->getQueryLog();
        } finally {
            DB::connection()->disableQueryLog();
        }
        $holdQueries = collect($sql)->filter(fn (array $row): bool =>
            str_contains($row['query'], 'ticket_maintenance_cases'))->count();

        $this->assertCount(240, $options);
        $this->assertLessThanOrEqual(4, $holdQueries, 'Safety hold queries should scale with pages, not item count.');
        $names = array_values($options);
        $this->assertStringContainsString('Aset Demo 000', $names[0]);
        $this->assertStringContainsString('Aset Demo 239', end($names));
        $this->assertStringContainsString('2 tersedia', $names[0]);
    }

    public function test_safety_batch_preserves_room_and_instance_blocking(): void
    {
        $d = $this->context();
        $now = now();
        $from = now()->addDays(2);
        $to = $from->copy()->addHour();

        // The ticket from context() holds this room from loan selection.
        $roomOptions = app(LoanAvailabilityService::class)->roomOptions($from, $to);
        $this->assertArrayNotHasKey($d['room']->id, $roomOptions);
        $this->assertSame([$d['room']->id], app(TicketAssetSafetyService::class)
            ->blockedAssetIds('room', [$d['room']->id]));
        $this->assertSame([], app(TicketAssetSafetyService::class)
            ->blockedBorrowableItemQuantities([]));

        $itemId = DB::table('g002_m007_items')->insertGetId([
            'name' => 'Multistok', 'code' => 'STOCK-002',
            'g001_m001_unit_id' => $d['unit']->id,
            'g002_m003_item_management_id' => $d['managerTeam']->id,
            'quantity' => 2, 'is_borrowable' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $instanceId = DB::table('g002_m015_item_instances')->insertGetId([
            'g002_m007_item_id' => $itemId, 'g001_m001_unit_id' => $d['unit']->id,
            'name' => 'Baterai 001', 'code' => 'STOCK-002-1',
            'is_borrowable' => true, 'is_available' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('g002_m015_item_instances')->insert([
            'g002_m007_item_id' => $itemId, 'g001_m001_unit_id' => $d['unit']->id,
            'name' => 'Baterai 002', 'code' => 'STOCK-002-2',
            'is_borrowable' => true, 'is_available' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $category = TicketCategory::query()->where('slug', 'maintenance_equipment')->firstOrFail();
        $payload = [
            'ticket_category_id' => $category->id,
            'location' => 'Gudang',
            'description' => 'Baterai tidak aman digunakan, perlu diperiksa.',
            'asset_type' => 'item_instance',
            'asset_id' => $instanceId,
        ];
        // Two active tickets concerning one instance must subtract only 1.
        app(TicketService::class)->open($d['reporter'], $payload);
        app(TicketService::class)->open($d['reporter'], $payload);
        $this->assertSame(1, app(TicketAssetSafetyService::class)
            ->blockedBorrowableItemQuantities([$itemId])[$itemId]);
        $this->assertSame(1, app(LoanAvailabilityService::class)->availableItemQuantity($itemId, $from, $to));
        $this->assertStringContainsString('1 tersedia',
            app(LoanAvailabilityService::class)->itemOptions($from, $to)[$itemId]);
    }

    public function test_legacy_ticket_can_continue_v1_flow_without_v3_signoffs(): void
    {
        $d = $this->context();
        $category = TicketCategory::query()->where('slug', 'damage_room')->firstOrFail();
        $legacy = app(TicketService::class)->openLegacy($d['reporter'], [
            'ticket_category_id' => $category->id,
            'title' => 'Kerusakan pintu',
            'description' => 'Engsel pintu rusak dan sulit dibuka.',
        ]);
        $this->assertFalse($legacy->maintenance()->exists());
        app(TicketService::class)->transition($legacy, $d['facility'], 'triaged');
        $this->assertSame('triaged', $legacy->fresh()->status);
    }
}
