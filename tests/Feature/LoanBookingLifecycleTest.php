<?php

namespace Tests\Feature;

use App\Enums\ReservationStatus;
use App\Models\G001M001Unit;
use App\Models\G002M003ItemManagement;
use App\Models\G002M007Item;
use App\Models\G003M006Room;
use App\Models\G008M017Vehicle;
use App\Models\G008M018Driver;
use App\Models\User;
use App\Services\LoanAvailabilityService;
use App\Services\LoanRequestService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LoanBookingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-01 07:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_active_submitted_hold_blocks_items_rooms_and_vehicles(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);
        $availability = app(LoanAvailabilityService::class);

        $this->assertTrue($activity->hold_expires_at->isFuture());
        $this->assertSame(3, $availability->availableItemQuantity($item->id, '2026-09-01 10:00', '2026-09-01 11:00'));
        $this->assertFalse($availability->roomIsAvailable($room->id, now()->parse('2026-09-01 10:00'), now()->parse('2026-09-01 11:00')));
        $this->assertFalse($availability->vehicleIsAvailable($vehicle->id, now()->parse('2026-09-01 10:00'), now()->parse('2026-09-01 11:00')));
    }

    public function test_draft_and_elapsed_submitted_holds_do_not_block_availability(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);
        $activity->item_reservation()->first()->updateQuietly(['status' => ReservationStatus::Draft->value]);
        $activity->updateQuietly(['hold_expires_at' => now()->subMinute()]);
        $availability = app(LoanAvailabilityService::class);

        $this->assertSame(5, $availability->availableItemQuantity($item->id, '2026-09-01 10:00', '2026-09-01 11:00'));
        $this->assertTrue($availability->roomIsAvailable($room->id, now()->parse('2026-09-01 10:00'), now()->parse('2026-09-01 11:00')));
        $this->assertTrue($availability->vehicleIsAvailable($vehicle->id, now()->parse('2026-09-01 10:00'), now()->parse('2026-09-01 11:00')));
    }

    public function test_unavailable_assets_can_remain_in_a_draft_but_cannot_be_submitted(): void
    {
        [$user, $item] = $this->fixtures();
        $service = app(LoanRequestService::class);
        $draftData = [
            'name' => 'Draf sebelum bentrok',
            'description' => 'Draf ini belum menahan stok.',
            'start_time' => '2026-09-01 10:00:00',
            'end_time' => '2026-09-01 11:00:00',
            'needs' => [
                ['type' => 'item', 'item_id' => $item->id, 'quantity' => 4],
            ],
        ];
        $draft = $service->saveDraft($user, $draftData);

        $service->submit($user, [
            'name' => 'Pengajuan yang menahan stok',
            'description' => 'Pengajuan lain masuk setelah draf disimpan.',
            'start_time' => '2026-09-01 10:00:00',
            'end_time' => '2026-09-01 11:00:00',
            'needs' => [
                ['type' => 'item', 'item_id' => $item->id, 'quantity' => 3],
            ],
        ]);

        $draftData['description'] = 'Draf masih dapat diperbarui meskipun stok berubah.';
        $updatedDraft = $service->saveDraft($user, $draftData, $draft);

        $this->assertSame(ReservationStatus::Draft->value, $updatedDraft->status);
        $this->assertSame('Draf masih dapat diperbarui meskipun stok berubah.', $updatedDraft->description);
        $this->assertSame(4, $updatedDraft->item_reservation()->value('quantity'));

        try {
            $service->submitDraft($user, $updatedDraft);
            $this->fail('Expected the unavailable draft to be rejected on submit.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $this->assertSame(ReservationStatus::Draft->value, $updatedDraft->fresh()->status);
    }

    public function test_expiry_releases_all_pending_needs_and_marks_the_activity_expired(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);
        $activity->updateQuietly(['hold_expires_at' => now()->subMinute()]);

        $this->assertSame(1, app(LoanRequestService::class)->expireStaleHolds());

        $activity->refresh();
        $this->assertSame(ReservationStatus::Expired->value, $activity->status);
        $this->assertNotNull($activity->expired_at);
        $this->assertSame([ReservationStatus::Expired->value], $activity->item_reservation()->distinct()->pluck('status')->all());
        $this->assertSame([ReservationStatus::Expired->value], $activity->room_reservation()->distinct()->pluck('status')->all());
        $this->assertSame([ReservationStatus::Expired->value], $activity->vehicle_reservation()->distinct()->pluck('status')->all());
        $this->assertSame(0, app(LoanRequestService::class)->expireStaleHolds());
    }

    public function test_expiry_keeps_approved_needs_and_only_releases_pending_needs(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);
        $activity->item_reservation()->first()->update(['status' => ReservationStatus::Approved->value]);
        $activity->updateQuietly(['hold_expires_at' => now()->subMinute()]);

        app(LoanRequestService::class)->expireStaleHolds();

        $activity->refresh();
        $this->assertSame(ReservationStatus::PartiallyApproved->value, $activity->status);
        $this->assertSame(ReservationStatus::Approved->value, $activity->item_reservation()->first()->status);
        $this->assertSame(ReservationStatus::Expired->value, $activity->room_reservation()->first()->status);
        $this->assertSame(ReservationStatus::Expired->value, $activity->vehicle_reservation()->first()->status);
        $this->assertSame(3, app(LoanAvailabilityService::class)->availableItemQuantity($item->id, '2026-09-01 10:00', '2026-09-01 11:00'));
    }

    public function test_checkout_keeps_pending_siblings_held_until_the_original_deadline(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);
        $service = app(LoanRequestService::class);
        $roomReservation = $activity->room_reservation()->sole();
        $service->processReservation('room', $roomReservation->id, ReservationStatus::Approved);
        $service->processReservation('room', $roomReservation->id, ReservationStatus::CheckedOut);

        $this->assertSame(ReservationStatus::CheckedOut->value, $activity->fresh()->status);
        $availability = app(LoanAvailabilityService::class);
        $this->assertSame(3, $availability->availableItemQuantity($item->id, $activity->start_time, $activity->end_time));
        $this->assertFalse($availability->vehicleIsAvailable($vehicle->id, $activity->start_time, $activity->end_time));

        Carbon::setTestNow($activity->hold_expires_at);

        $this->assertSame(5, $availability->availableItemQuantity($item->id, $activity->start_time, $activity->end_time));
        $this->assertSame(1, $service->expireStaleHolds());
        $this->assertSame(0, $service->expireStaleHolds());
        $this->assertSame(ReservationStatus::Expired->value, $activity->item_reservation()->sole()->status);
        $this->assertSame(ReservationStatus::Expired->value, $activity->vehicle_reservation()->sole()->status);
        $this->assertSame(ReservationStatus::CheckedOut->value, $roomReservation->fresh()->status);
        $this->assertSame(ReservationStatus::CheckedOut->value, $activity->fresh()->status);
    }

    public function test_submitted_hold_cannot_approve_assets_that_became_unborrowable(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);
        $service = app(LoanRequestService::class);

        foreach (['item' => $item, 'room' => $room, 'vehicle' => $vehicle] as $type => $asset) {
            $asset->update(['is_borrowable' => false]);
            $reservation = $activity->{$type.'_reservation'}()->sole();
            try {
                $service->processReservation($type, $reservation->id, ReservationStatus::Approved);
                $this->fail("An unavailable {$type} was approved.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('status', $exception->errors());
            }
            $this->assertSame(ReservationStatus::Submitted->value, $reservation->fresh()->status);
            $this->assertNull($reservation->fresh()->decision_at);
        }
    }

    public function test_cancellation_cannot_use_a_stale_submitted_status_after_checkout(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);
        $roomReservation = $activity->room_reservation()->sole();
        $service = app(LoanRequestService::class);
        $service->processReservation('room', $roomReservation->id, ReservationStatus::Approved);
        $service->processReservation('room', $roomReservation->id, ReservationStatus::CheckedOut);

        try {
            $service->cancel($activity);
            $this->fail('A stale request cancelled an active loan.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $this->assertSame(ReservationStatus::CheckedOut->value, $roomReservation->fresh()->status);
        $this->assertSame(ReservationStatus::Submitted->value, $activity->item_reservation()->sole()->status);
    }

    public function test_rejected_activity_return_does_not_write_a_checklist(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);

        try {
            app(LoanRequestService::class)->requestReturn($activity, ['is_ok' => true, 'notes' => 'Belum ada aset dipakai.']);
            $this->fail('Return without any checked-out asset was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $this->assertNull($activity->return_checklist()->first());
    }

    public function test_mixed_request_rejects_duplicate_ids_with_different_representations(): void
    {
        [$user, , $room] = $this->fixtures();
        try {
            app(LoanRequestService::class)->submit($user, [
                'name' => 'Duplikat ruang',
                'description' => 'Kebutuhan yang sama harus menjadi satu baris.',
                'start_time' => now()->addHour(),
                'end_time' => now()->addHours(2),
                'needs' => [
                    ['type' => 'room', 'room_id' => $room->id],
                    ['type' => 'room', 'room_id' => '0'.$room->id],
                ],
            ]);
            $this->fail('The same room was accepted twice.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.needs.1.room_id', $exception->errors());
        }

        $this->assertFalse($room->room_reservation()->exists());
    }

    public function test_cancelling_pending_siblings_keeps_the_return_in_progress(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);
        $roomReservation = $activity->room_reservation()->sole();
        $loans = app(LoanRequestService::class);
        $loans->processReservation('room', $roomReservation->id, ReservationStatus::Approved);
        $loans->processReservation('room', $roomReservation->id, ReservationStatus::CheckedOut);
        $loans->requestReservationReturn('room', $roomReservation->id, ['is_ok' => true]);

        $loans->cancel($activity->fresh());

        $this->assertSame(ReservationStatus::ReturnRequested->value, $activity->fresh()->status);
        $this->assertSame(ReservationStatus::ReturnRequested->value, $roomReservation->fresh()->status);
        $this->assertSame($user->id, $roomReservation->fresh()->returnReceipt->borrower_confirmed_by);
        $this->assertSame(ReservationStatus::Cancelled->value, $activity->item_reservation()->sole()->status);
        $this->assertSame(ReservationStatus::Cancelled->value, $activity->vehicle_reservation()->sole()->status);
    }

    public function test_bulk_handover_counts_stock_outside_the_scheduled_window(): void
    {
        [$user, $item] = $this->fixtures();
        $bulk = G002M007Item::query()->create([
            'g001_m001_unit_id' => $user->g001_m001_unit_id,
            'g002_m003_item_management_id' => $item->g002_m003_item_management_id,
            'name' => 'Kursi tanpa kode satuan',
            'tracking_mode' => 'bulk',
            'quantity' => 5,
            'is_borrowable' => true,
        ]);
        $loans = app(LoanRequestService::class);
        $data = [
            'name' => 'Kegiatan bergiliran',
            'description' => 'Jadwal tidak tumpang tindih, stok fisik tetap terbatas.',
            'needs' => [['type' => 'item', 'item_id' => $bulk->id, 'quantity' => 3]],
        ];
        $first = $loans->submit($user, [...$data, 'start_time' => now()->addHour(), 'end_time' => now()->addHours(2)])
            ->item_reservation()->sole();
        $second = $loans->submit($user, [...$data, 'start_time' => now()->addHours(2), 'end_time' => now()->addHours(3)])
            ->item_reservation()->sole();
        $loans->processReservation('item', $first->id, ReservationStatus::Approved);
        $loans->processReservation('item', $second->id, ReservationStatus::Approved);
        $loans->processReservation('item', $first->id, ReservationStatus::CheckedOut);

        try {
            $loans->processReservation('item', $second->id, ReservationStatus::CheckedOut);
            $this->fail('The second handover exceeded the bulk stock in physical custody.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->assertSame(ReservationStatus::Approved->value, $second->fresh()->status);
        $this->assertNull($second->fresh()->outboundReceipt);
    }

    public function test_decision_is_rejected_after_the_hold_deadline(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);
        $activity->updateQuietly(['hold_expires_at' => now()->subMinute()]);

        $this->expectException(ValidationException::class);
        $activity->item_reservation()->first()->update(['status' => ReservationStatus::Approved->value]);
    }

    public function test_expiry_command_processes_elapsed_holds(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);
        $activity->updateQuietly(['hold_expires_at' => now()->subMinute()]);

        $this->artisan('loans:expire-holds')
            ->expectsOutput('1 hold peminjaman kedaluwarsa telah diproses.')
            ->assertSuccessful();
    }

    public function test_item_availability_follows_the_complete_status_matrix(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);
        $reservation = $activity->item_reservation()->first();
        $availability = app(LoanAvailabilityService::class);
        $available = fn (): int => $availability->availableItemQuantity(
            $item->id,
            '2026-09-01 10:00',
            '2026-09-01 11:00',
        );

        foreach ([
            ReservationStatus::Submitted,
            ReservationStatus::Approved,
            ReservationStatus::PartiallyApproved,
            ReservationStatus::CheckedOut,
        ] as $status) {
            $reservation->updateQuietly(['status' => $status->value]);
            $this->assertSame(3, $available(), "{$status->value} harus menahan stok.");
        }

        foreach ([
            ReservationStatus::Draft,
            ReservationStatus::Rejected,
            ReservationStatus::Returned,
            ReservationStatus::Cancelled,
            ReservationStatus::Expired,
        ] as $status) {
            $reservation->updateQuietly(['status' => $status->value]);
            $this->assertSame(5, $available(), "{$status->value} harus melepaskan stok.");
        }
    }

    public function test_open_overdue_usage_blocks_future_item_room_and_vehicle_availability(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);
        $activity->item_reservation()->update([
            'status' => ReservationStatus::CheckedOut->value,
            'start_time' => now()->subDays(2),
            'end_time' => now()->subDay(),
        ]);
        $activity->room_reservation()->update([
            'status' => ReservationStatus::ReturnRequested->value,
            'start_time' => now()->subDays(2),
            'end_time' => now()->subDay(),
        ]);
        $activity->vehicle_reservation()->update([
            'status' => ReservationStatus::CheckedOut->value,
            'start_time' => now()->subDays(2),
            'end_time' => now()->subDay(),
        ]);
        $availability = app(LoanAvailabilityService::class);
        $futureStart = now()->addDay();
        $futureEnd = now()->addDay()->addHour();

        $this->assertSame(3, $availability->availableItemQuantity($item->id, $futureStart, $futureEnd));
        $this->assertFalse($availability->roomIsAvailable($room->id, $futureStart, $futureEnd));
        $this->assertFalse($availability->vehicleIsAvailable($vehicle->id, $futureStart, $futureEnd));
    }

    public function test_approval_time_strategy_allows_competing_pending_requests_but_only_one_room_approval(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $settings = app(\App\Services\LoanSettings::class);
        $settings->saveConfiguration(['hold_strategy' => \App\Services\LoanSettings::HOLD_ON_APPROVAL]);

        $first = $this->submit($user, $item, $room, $vehicle);
        $second = $this->submit($user, $item, $room, $vehicle);
        $availability = app(LoanAvailabilityService::class);
        $start = Carbon::parse('2026-09-01 10:00:00');
        $end = Carbon::parse('2026-09-01 11:00:00');

        $this->assertSame('on_approval', $first->hold_strategy);
        $this->assertSame('on_approval', $second->hold_strategy);
        $this->assertSame(5, $availability->availableItemQuantity($item->id, $start, $end));
        $this->assertTrue($availability->roomIsAvailable($room->id, $start, $end));
        $this->assertTrue($availability->vehicleIsAvailable($vehicle->id, $start, $end));

        app(LoanRequestService::class)->processReservation(
            'room', $first->room_reservation()->sole()->id, ReservationStatus::Approved,
        );

        $this->assertFalse($availability->roomIsAvailable($room->id, $start, $end));
        $this->expectException(ValidationException::class);
        app(LoanRequestService::class)->processReservation(
            'room', $second->room_reservation()->sole()->id, ReservationStatus::Approved,
        );
    }

    public function test_approval_time_strategy_enforces_remaining_item_stock(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        app(\App\Services\LoanSettings::class)->saveConfiguration(['hold_strategy' => 'on_approval']);
        $first = $this->submit($user, $item, $room, $vehicle);
        $second = $this->submit($user, $item, $room, $vehicle);
        $third = $this->submit($user, $item, $room, $vehicle);

        $service = app(LoanRequestService::class);
        $service->processReservation('item', $first->item_reservation()->sole()->id, ReservationStatus::Approved);
        $service->processReservation('item', $second->item_reservation()->sole()->id, ReservationStatus::Approved);

        $this->assertSame(1, app(LoanAvailabilityService::class)->availableItemQuantity(
            $item->id, '2026-09-01 10:00', '2026-09-01 11:00',
        ));

        try {
            $service->processReservation('item', $third->item_reservation()->sole()->id, ReservationStatus::Approved);
            $this->fail('Expected conflicting approval to be blocked.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $this->assertSame(ReservationStatus::Submitted->value, $third->item_reservation()->sole()->status);
    }

    public function test_changed_strategy_does_not_remove_existing_submission_hold(): void
    {
        [$user, $item, $room, $vehicle] = $this->fixtures();
        $activity = $this->submit($user, $item, $room, $vehicle);
        $deadline = $activity->hold_expires_at->toDateTimeString();

        app(\App\Services\LoanSettings::class)->saveConfiguration([
            'hold_strategy' => 'on_approval',
            'hold_hours' => 72,
        ]);

        $this->assertSame('on_submission', $activity->fresh()->hold_strategy);
        $this->assertSame($deadline, $activity->fresh()->hold_expires_at->toDateTimeString());
        $this->assertSame(3, app(LoanAvailabilityService::class)->availableItemQuantity(
            $item->id, '2026-09-01 10:00', '2026-09-01 11:00',
        ));
    }

    public function test_working_hours_deadline_excludes_off_hours_and_respects_start_time(): void
    {
        $settings = app(\App\Services\LoanSettings::class);
        $settings->saveConfiguration([
            'hold_clock' => 'working_hours',
            'hold_hours' => 2,
            'work_start' => '08:00',
            'work_end' => '17:00',
            'work_days' => ['1', '2', '3', '4', '5'],
        ]);

        $this->assertSame('2026-09-01 10:00:00', $settings->expiresAt()->toDateTimeString());
        $this->assertSame('2026-09-01 09:00:00', $settings->expiresAt(
            Carbon::parse('2026-09-01 09:00:00'),
        )->toDateTimeString());

        Carbon::setTestNow('2026-09-04 16:00:00');
        $this->assertSame('2026-09-07 09:00:00', $settings->expiresAt()->toDateTimeString());
    }

    private function submit(User $user, G002M007Item $item, G003M006Room $room, G008M017Vehicle $vehicle)
    {
        return app(LoanRequestService::class)->submit($user, [
            'name' => 'Kegiatan terjadwal',
            'description' => 'Pengujian siklus booking.',
            'start_time' => '2026-09-01 09:00:00',
            'end_time' => '2026-09-01 12:00:00',
            'needs' => [
                ['type' => 'item', 'item_id' => $item->id, 'quantity' => 2],
                ['type' => 'room', 'room_id' => $room->id],
                ['type' => 'vehicle', 'vehicle_id' => $vehicle->id],
            ],
        ]);
    }

    private function fixtures(): array
    {
        $unit = G001M001Unit::query()->create(['name' => 'Unit Booking']);
        $user = User::factory()->create(['g001_m001_unit_id' => $unit->id]);
        Role::query()->firstOrCreate(['name' => config('role.sarpras'), 'guard_name' => 'web']);
        $user->assignRole(config('role.sarpras'));
        $management = G002M003ItemManagement::query()->create(['name' => 'Pengelola Booking']);
        $management->users()->attach($user);
        $this->actingAs($user);
        $item = G002M007Item::query()->create([
            'g001_m001_unit_id' => $unit->id,
            'g002_m003_item_management_id' => $management->id,
            'name' => 'Proyektor Booking',
            'is_borrowable' => true,
            'quantity' => 5,
            'available_quantity' => 5,
            'status' => 'tersedia',
        ]);
        $room = G003M006Room::query()->create([
            'g001_m001_unit_id' => $unit->id,
            'g002_m003_item_management_id' => $management->id,
            'name' => 'Aula Booking',
            'is_borrowable' => true,
            'status' => 'tersedia',
        ]);
        $vehicle = G008M017Vehicle::query()->create([
            'g001_m001_unit_id' => $unit->id,
            'g002_m003_item_management_id' => $management->id,
            'name' => 'Mobil Booking',
            'license_plate' => 'B 1000 TEST',
            'is_borrowable' => true,
            'status' => 'tersedia',
        ]);

        $driver = G008M018Driver::query()->create([
            'user_id' => $user->id,
            'sim_number' => 'SIM-TEST',
            'sim_type' => 'B1',
        ]);
        $vehicle->update(['default_driver_id' => $driver->id]);

        return [$user, $item, $room, $vehicle];
    }
}
