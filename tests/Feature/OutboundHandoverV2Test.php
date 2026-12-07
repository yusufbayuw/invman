<?php

namespace Tests\Feature;

use App\Enums\ReservationStatus;
use App\Filament\Pages\PeminjamanSerahTerima;
use App\Models\G001M001Unit;
use App\Models\G002M003ItemManagement;
use App\Models\G002M007Item;
use App\Models\G002M015ItemInstance;
use App\Models\G004M008Activity;
use App\Models\G005M009ItemReservation;
use App\Models\G005M010RoomReservation;
use App\Models\G008M017Vehicle;
use App\Models\G005M019VehicleReservation;
use App\Models\User;
use App\Services\LoanCheckoutService;
use App\Services\LoanRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OutboundHandoverV2Test extends TestCase
{
    use RefreshDatabase;

    private function actors(): array
    {
        Role::query()->firstOrCreate(['name' => config('role.sarpras'), 'guard_name' => 'web']);
        $unit = G001M001Unit::query()->create(['name' => 'Unit Serah Terima V2']);
        $manager = User::factory()->create();
        $borrower = User::factory()->create(['g001_m001_unit_id' => $unit->id]);
        $borrower->assignRole(config('role.sarpras'));
        $outsider = User::factory()->create();
        $management = G002M003ItemManagement::query()->create(['name' => 'Tim Gudang']);
        $management->users()->attach($manager);
        $activity = G004M008Activity::query()->create([
            'name' => 'Pelatihan Instrumentasi',
            'user_id' => $borrower->id,
            'g001_m001_unit_id' => $unit->id,
            'status' => ReservationStatus::Approved->value,
            'start_time' => now()->addHour(),
            'end_time' => now()->addHours(3),
        ]);

        return [$manager, $borrower, $outsider, $management, $activity];
    }

    private function room(): array
    {
        [$manager, $borrower, $outsider, $management, $activity] = $this->actors();
        $room = \App\Models\G003M006Room::query()->create([
            'name' => 'Studio QR V2',
            'g001_m001_unit_id' => $activity->g001_m001_unit_id,
            'g002_m003_item_management_id' => $management->id,
            'is_borrowable' => true,
        ]);
        $reservation = G005M010RoomReservation::query()->create([
            'g004_m008_activity_id' => $activity->id,
            'g003_m006_room_id' => $room->id,
            'status' => ReservationStatus::Approved->value,
            'start_time' => $activity->start_time,
            'end_time' => $activity->end_time,
        ]);

        return [$manager, $borrower, $outsider, $reservation];
    }

    public function test_manager_initial_checklist_does_not_checkout_until_different_borrower_confirms(): void
    {
        [$manager, $borrower, $outsider, $reservation] = $this->room();
        $service = app(LoanCheckoutService::class);

        $this->actingAs($manager);
        $receipt = $service->begin('room', $reservation->id, [
            'is_ok' => false, 'notes' => 'Kursi nomor 5 sudah rusak.',
            'receipt_notes' => 'Pengelola mencatat kondisi sebelum dipakai.',
        ]);

        $this->assertSame(ReservationStatus::Approved->value, $reservation->fresh()->status);
        $this->assertStringStartsWith('OUT-', $receipt->receipt_number);
        $this->assertNotNull($receipt->manager_confirmed_at);
        $this->assertNull($receipt->borrower_confirmed_at);
        $this->assertDatabaseHas('loan_checkout_checklists', [
            'reservation_type' => 'room', 'reservation_id' => $reservation->id,
            'is_ok' => false, 'notes' => 'Kursi nomor 5 sudah rusak.',
        ]);

        $this->expectException(ValidationException::class);
        $service->confirm('room', $reservation->id);
    }

    public function test_checkout_confirmation_is_scoped_and_concurrent_resubmission_is_rejected(): void
    {
        [$manager, $borrower, $outsider, $reservation] = $this->room();
        $service = app(LoanCheckoutService::class);
        $this->actingAs($manager);
        $service->begin('room', $reservation->id, ['is_ok' => true]);

        $this->actingAs($outsider);
        $this->assertFalse((bool) $service->canConfirm($reservation->fresh()));
        try {
            $service->confirm('room', $reservation->id);
            $this->fail('Outsider should not confirm checkout.');
        } catch (ValidationException) {
            $this->assertSame(ReservationStatus::Approved->value, $reservation->fresh()->status);
        }

        $this->actingAs($borrower);
        $service->confirm('room', $reservation->id);

        $this->assertSame(ReservationStatus::CheckedOut->value, $reservation->fresh()->status);
        $this->assertNotNull($reservation->fresh()->outboundReceipt->borrower_confirmed_at);
        $this->assertNotNull($reservation->fresh()->outboundReceipt->completed_at);
        $this->assertSame($borrower->id, $reservation->fresh()->outboundReceipt->borrower_confirmed_by);

        $this->expectException(ValidationException::class);
        $service->confirm('room', $reservation->id);
    }

    public function test_checkout_waits_for_the_previous_room_return_even_for_separate_bookings(): void
    {
        [$manager, $borrower, , $first] = $this->room();
        $loans = app(LoanRequestService::class);
        $checkout = app(LoanCheckoutService::class);
        $second = $loans->submit($borrower, [
            'name' => 'Sesi berikutnya',
            'description' => 'Reservasi setelah jadwal selesai sebelumnya.',
            'start_time' => now()->addHours(4),
            'end_time' => now()->addHours(6),
            'needs' => [['type' => 'room', 'room_id' => $first->g003_m006_room_id]],
        ])->room_reservation()->sole();

        $this->actingAs($manager);
        $loans->processReservation('room', $second->id, ReservationStatus::Approved);
        $checkout->begin('room', $first->id, ['is_ok' => true]);
        $secondReceipt = $checkout->begin('room', $second->id, ['is_ok' => true]);
        $this->actingAs($borrower);
        $checkout->confirm('room', $first->id);
        $loans->requestReservationReturn('room', $first->id, ['is_ok' => true]);

        try {
            $checkout->confirm('room', $second->id);
            $this->fail('The room was handed over while awaiting confirmation of its previous return.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $this->assertSame(ReservationStatus::Approved->value, $second->fresh()->status);
        $this->assertNull($secondReceipt->fresh()->completed_at);
        $this->assertNull($secondReceipt->fresh()->borrower_confirmed_at);

        $this->actingAs($manager);
        $loans->confirmReturn('room', $first->id);
        $this->actingAs($borrower);
        $checkout->confirm('room', $second->id);
        $this->assertSame(ReservationStatus::CheckedOut->value, $second->fresh()->status);
    }

    public function test_handover_uploads_stay_private_and_render_in_the_scoped_pdf(): void
    {
        [$manager, $borrower, $outsider, $reservation] = $this->room();
        Storage::fake('local');
        Storage::fake('public');
        config()->set('filament.default_filesystem_disk', 'public');

        Livewire::withQueryParams(['type' => 'room', 'reservation' => $reservation->id])
            ->actingAs($manager)
            ->test(PeminjamanSerahTerima::class)
            ->fillForm([
                'is_ok' => true,
                'proof_path' => UploadedFile::fake()->image('condition.png', 10, 10),
            ])
            ->call('submitCheckout')
            ->assertHasNoFormErrors();

        $this->actingAs($borrower);
        app(LoanCheckoutService::class)->confirm('room', $reservation->id);
        Livewire::withQueryParams(['type' => 'room', 'reservation' => $reservation->id])
            ->actingAs($borrower)
            ->test(PeminjamanSerahTerima::class)
            ->fillForm([
                'is_ok' => true,
                'proof_path' => UploadedFile::fake()->image('return-condition.png', 10, 10),
            ])
            ->call('submitReturn')
            ->assertHasNoFormErrors();

        $this->actingAs($manager);
        app(LoanRequestService::class)->confirmReturn('room', $reservation->id);
        $reservation->refresh();
        $this->assertSame(ReservationStatus::Returned->value, $reservation->status);
        $checkoutProof = $reservation->outboundReceipt->proof_path;
        $returnProof = $reservation->returnReceipt->proof_path;
        $this->assertStringStartsWith('loan-checkout-receipts/', $checkoutProof);
        $this->assertStringStartsWith('loan-return-receipts/', $returnProof);
        Storage::disk('local')->assertExists([$checkoutProof, $returnProof]);
        Storage::disk('public')->assertMissing([$checkoutProof, $returnProof]);
        $data = app(\App\Services\LoanHandoverDocumentService::class)->document('room', $reservation->fresh());
        $this->assertStringStartsWith('data:image/png;base64,', $data['checkout']['proofImage']);
        $this->assertStringStartsWith('data:image/png;base64,', $data['returnEvidence']['proofImage']);

        $url = route('loans.handover.pdf', ['type' => 'room', 'reservation' => $reservation->id, 'preview' => 1]);
        $this->actingAs($outsider)->get($url)->assertNotFound();
        $this->actingAs($borrower)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_fallback_requires_reason_and_records_single_party_exception(): void
    {
        [$manager, $borrower, , $reservation] = $this->room();
        $service = app(LoanCheckoutService::class);
        $this->actingAs($manager);

        try {
            $service->fallback('room', $reservation->id, ['reason' => 'singkat']);
            $this->fail('Short reason accepted.');
        } catch (ValidationException) {
            $this->assertNull($reservation->fresh()->outboundReceipt);
        }

        $service->begin('room', $reservation->id, ['is_ok' => true]);
        $service->fallback('room', $reservation->id, [
            'reason' => 'Peminjam berhalangan hadir secara fisik; penerimaan disaksikan staf.',
        ]);

        $this->assertSame(ReservationStatus::CheckedOut->value, $reservation->fresh()->status);
        $receipt = $reservation->fresh()->outboundReceipt;
        $this->assertNotNull($receipt->manager_confirmed_at);
        $this->assertNull($receipt->borrower_confirmed_at);
        $this->assertNotNull($receipt->completed_at);
        $this->assertStringContainsString('berhalangan hadir', $receipt->fallback_reason);

        $this->actingAs($borrower);
        $this->assertFalse((bool) $service->canConfirm($reservation->fresh()));
    }

    public function test_fallback_without_physical_inspection_leaves_no_receipt_or_state_change(): void
    {
        [$manager, , , $reservation] = $this->room();
        $this->actingAs($manager);
        try {
            app(LoanCheckoutService::class)->fallback('room', $reservation->id, [
                'reason' => 'Peminjam tidak dapat melakukan konfirmasi.',
            ]);
            $this->fail('Uninspected checkout was accepted.');
        } catch (ValidationException) {
            $this->assertSame(ReservationStatus::Approved->value, $reservation->fresh()->status);
            $this->assertNull($reservation->fresh()->outboundReceipt);
            $this->assertDatabaseCount('loan_checkout_checklists', 0);
            $this->assertDatabaseCount('operational_overrides', 0);
        }
    }

    public function test_fallback_preserves_inspector_and_audits_actual_exception_actor(): void
    {
        [$manager, $borrower, , $reservation] = $this->room();
        $other = User::factory()->create();
        $reservation->room->item_management->users()->attach($other);
        $this->actingAs($manager);
        $service = app(LoanCheckoutService::class);
        $receipt = $service->begin('room', $reservation->id, ['is_ok' => true]);
        $this->actingAs($other);
        $service->fallback('room', $reservation->id, ['reason' => 'Peminjam berhalangan mengonfirmasi langsung.']);
        $this->assertSame($manager->id, $receipt->fresh()->manager_confirmed_by);
        $this->assertNull($receipt->fresh()->borrower_confirmed_by);
        $this->assertDatabaseHas('operational_overrides', [
            'action' => 'checkout_confirmation_exception', 'actor_id' => $other->id,
            'subject_user_id' => $borrower->id,
        ]);
    }

    public function test_fallback_rolls_back_if_physical_allocation_changes_after_inspection(): void
    {
        [$manager, , , $management, $activity] = $this->actors();
        $item = G002M007Item::create(['name' => 'Three physical laptops',
            'g002_m003_item_management_id' => $management->id, 'quantity' => 3, 'is_borrowable' => true]);
        $reservation = G005M009ItemReservation::create([
            'g004_m008_activity_id' => $activity->id, 'g002_m007_item_id' => $item->id,
            'quantity' => 2, 'status' => ReservationStatus::Approved->value,
            'start_time' => $activity->start_time, 'end_time' => $activity->end_time,
        ]);
        $this->actingAs($manager);
        $service = app(LoanCheckoutService::class);
        $options = $service->instanceOptions($reservation);
        $receipt = $service->begin('item', $reservation->id, ['instances' => $options]);
        G002M015ItemInstance::findOrFail($options[0]['item_instance_id'])->update(['is_available' => false]);
        try {
            $service->fallback('item', $reservation->id, ['reason' => 'Peminjam berhalangan mengonfirmasi langsung.']);
            $this->fail('Uninspected substitute asset must not be handed over.');
        } catch (ValidationException) {
            $this->assertSame(ReservationStatus::Approved->value, $reservation->fresh()->status);
            $this->assertNull($receipt->fresh()->completed_at);
            $this->assertNull($receipt->fresh()->fallback_reason);
            $this->assertSame(0, $reservation->item_reservation_detail()->count());
            $this->assertDatabaseCount('operational_overrides', 0);
            $this->assertSame(2, (int) $item->fresh()->available_quantity);
        }
    }

    public function test_initial_item_conditions_are_bound_to_exact_allocated_instances(): void
    {
        [$manager, $borrower, , $management, $activity] = $this->actors();
        $item = G002M007Item::query()->create([
            'name' => 'Alat Mikroskop',
            'g002_m003_item_management_id' => $management->id,
            'quantity' => 2, 'available_quantity' => 2, 'is_borrowable' => true,
        ]);
        $reservation = G005M009ItemReservation::query()->create([
            'g004_m008_activity_id' => $activity->id,
            'g002_m007_item_id' => $item->id,
            'quantity' => 2,
            'status' => ReservationStatus::Approved->value,
            'start_time' => $activity->start_time,
            'end_time' => $activity->end_time,
        ]);
        foreach (['MIC-01', 'MIC-02'] as $code) {
            G002M015ItemInstance::query()->create([
                'g002_m007_item_id' => $item->id,
                'name' => $code,
                'code' => $code,
                'status' => 'tersedia',
                'is_available' => true, 'is_borrowable' => true,
            ]);
        }
        $reservation->item_reservation_detail()->create([
            'g002_m015_item_instance_id' => G002M015ItemInstance::query()->where('code', 'MIC-02')->sole()->id,
        ]);

        $service = app(LoanCheckoutService::class);
        $this->actingAs($manager);
        $options = $service->instanceOptions($reservation);
        $this->assertCount(2, $options);
        $options[0]['notes'] = 'Lensa perlu dibersihkan.';
        $options[0]['is_ok'] = false;

        $service->begin('item', $reservation->id, [
            'instances' => $options, 'receipt_notes' => 'Diserahkan oleh petugas inventaris',
        ]);
        $this->assertDatabaseCount('loan_checkout_checklists', 2);
        $this->assertSame(ReservationStatus::Approved->value, $reservation->fresh()->status);

        $this->actingAs($borrower);
        $service->confirm('item', $reservation->id);
        $this->assertSame(ReservationStatus::CheckedOut->value, $reservation->fresh()->status);

        $allocated = $reservation->fresh()->item_reservation_detail()
            ->pluck('g002_m015_item_instance_id')->sort()->values()->all();
        $expected = collect($options)->pluck('item_instance_id')->sort()->values()->all();
        $this->assertSame($expected, $allocated);
        $this->assertDatabaseHas('loan_checkout_checklists', [
            'reservation_id' => $reservation->id,
            'g002_m015_item_instance_id' => $options[0]['item_instance_id'],
            'is_ok' => false,
            'notes' => 'Lensa perlu dibersihkan.',
        ]);
    }

    public function test_outbound_vehicle_optional_odometer_and_no_status_change_until_confirmation(): void
    {
        [$manager, $borrower, , $management, $activity] = $this->actors();
        $vehicle = G008M017Vehicle::query()->create([
            'name' => 'Mobil Pool',
            'g002_m003_item_management_id' => $management->id,
            'license_plate' => 'D 9090 QW',
            'is_borrowable' => true,
        ]);
        $reservation = G005M019VehicleReservation::query()->create([
            'g004_m008_activity_id' => $activity->id,
            'g008_m017_vehicle_id' => $vehicle->id,
            'status' => ReservationStatus::Approved->value,
            'start_time' => $activity->start_time,
            'end_time' => $activity->end_time,
        ]);

        $this->actingAs($manager);
        app(LoanCheckoutService::class)->begin('vehicle', $reservation->id, [
            'is_ok' => true, 'checkout_odometer' => 18752,
        ]);
        $this->assertSame(18752, $reservation->fresh()->outboundReceipt->checkout_odometer);
        $this->assertSame(ReservationStatus::Approved->value, $reservation->fresh()->status);
    }

    public function test_legacy_direct_checkout_is_annotated_as_unverified_without_forged_borrower(): void
    {
        [$manager, $borrower, , $reservation] = $this->room();
        $this->actingAs($manager);
        app(LoanRequestService::class)->processReservation('room', $reservation->id, ReservationStatus::CheckedOut);
        $receipt = $reservation->fresh()->outboundReceipt;
        $this->assertNotNull($receipt);
        $this->assertNull($receipt->borrower_confirmed_by);
        $this->assertStringContainsString('legacy', $receipt->fallback_reason);
        $this->assertSame(ReservationStatus::CheckedOut->value, $reservation->fresh()->status);
    }

    public function test_production_style_guard_blocks_direct_checkout_but_allows_audited_fallback(): void
    {
        config()->set('loans.allow_legacy_direct_checkout', false);
        [$manager, , , $reservation] = $this->room();
        $this->actingAs($manager);

        try {
            app(LoanRequestService::class)->processReservation('room', $reservation->id, ReservationStatus::CheckedOut);
            $this->fail('Direct checkout must be blocked when compatibility is disabled.');
        } catch (ValidationException) {
            $this->assertSame(ReservationStatus::Approved->value, $reservation->fresh()->status);
            $this->assertNull($reservation->fresh()->outboundReceipt);
        }

        app(LoanCheckoutService::class)->begin('room', $reservation->id, ['is_ok' => true]);
        app(LoanCheckoutService::class)->fallback('room', $reservation->id, [
            'reason' => 'Peminjam tidak dapat memindai QR; berita acara fisik disimpan.',
        ]);
        $this->assertSame(ReservationStatus::CheckedOut->value, $reservation->fresh()->status);
        $this->assertNull($reservation->fresh()->outboundReceipt->borrower_confirmed_by);
        $this->assertNotNull($reservation->fresh()->outboundReceipt->fallback_reason);
    }

    public function test_qr_screen_shows_initial_condition_form_and_borrower_acceptance(): void
    {
        [$manager, $borrower, , $reservation] = $this->room();
        $q = ['type' => 'room', 'reservation' => $reservation->id];

        Livewire::withQueryParams($q)->actingAs($manager)
            ->test(PeminjamanSerahTerima::class)
            ->assertSee('Pemeriksaan Awal saat Penyerahan')
            ->fillForm(['is_ok' => true])
            ->call('submitCheckout')
            ->assertHasNoFormErrors();

        Livewire::withQueryParams($q)->actingAs($borrower)
            ->test(PeminjamanSerahTerima::class)
            ->assertSee('Konfirmasi Penerimaan')
            ->callAction('confirmCheckout')
            ->assertHasNoActionErrors();

        $this->assertSame(ReservationStatus::CheckedOut->value, $reservation->fresh()->status);
    }
}
