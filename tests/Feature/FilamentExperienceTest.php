<?php

namespace Tests\Feature;

use App\Enums\ReservationStatus;
use App\Filament\Resources\G002M007ItemResource;
use App\Filament\Resources\G002M015ItemInstanceResource;
use App\Filament\Resources\G002M007ItemResource\RelationManagers\ItemInstanceRelationManager;
use App\Filament\Resources\G002M007ItemResource\Pages\EditG002M007Item;
use App\Filament\Resources\G002M007ItemResource\Pages\ViewG002M007Item;
use App\Filament\Resources\G004M008ActivityResource;
use App\Filament\Widgets\RecentLoanRequests;
use App\Models\G001M001Unit;
use App\Models\G002M007Item;
use App\Models\G002M015ItemInstance;
use App\Models\G004M008Activity;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class FilamentExperienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_renders_native_operational_widgets(): void
    {
        [$facility] = $this->fixtures();

        $this->actingAs($facility)
            ->get('/admin')
            ->assertOk()
            ->assertSee('Dasbor Operasional')
            ->assertDontSee('Cakupan pekerjaan')
            ->assertSee('Perlu Tindakan Anda')
            ->assertSee('Lihat pemantauan aset')
            ->assertDontSee('Pengajuan Terbaru');
    }

    public function test_recent_requests_widget_respects_sarpras_unit_scope(): void
    {
        [, $sarpras, $ownActivity, $otherActivity] = $this->fixtures();

        Livewire::actingAs($sarpras)
            ->test(RecentLoanRequests::class, [
                'filters' => [
                    'start_date' => now()->startOfMonth()->toDateString(),
                    'end_date' => now()->endOfMonth()->toDateString(),
                ],
            ])
            ->assertCanSeeTableRecords([$ownActivity])
            ->assertCanNotSeeTableRecords([$otherActivity]);
    }

    public function test_global_search_finds_core_inventory_and_activity_records(): void
    {
        [$facility, , $ownActivity, , $item] = $this->fixtures();
        $this->actingAs($facility);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $activityResults = G004M008ActivityResource::getGlobalSearchResults('Koordinasi');
        $itemResults = G002M007ItemResource::getGlobalSearchResults('PRJ-001');

        $this->assertCount(1, $activityResults);
        $this->assertSame($ownActivity->name, (string) $activityResults->first()->title);
        $this->assertCount(1, $itemResults);
        $this->assertSame($item->name, (string) $itemResults->first()->title);
    }

    public function test_item_instance_relation_manager_renders_detail_link_and_native_edit_modal(): void
    {
        [$facility, $sarpras, , , $item] = $this->fixtures();
        $instance = G002M015ItemInstance::query()->create([
            'g002_m007_item_id' => $item->id,
            'g001_m001_unit_id' => $item->g001_m001_unit_id,
            'name' => 'Proyektor Rapat 01',
            'code' => 'PRJ-001-01',
            'is_available' => true,
            'is_borrowable' => true,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        // The current relation manager uses a native edit modal, not an edit URL.
        // A view-only parent remains read-only even for an authorized facility user.
        Livewire::actingAs($facility)
            ->test(ItemInstanceRelationManager::class, [
                'ownerRecord' => $item->fresh(),
                'pageClass' => ViewG002M007Item::class,
            ])
            ->assertOk()
            ->assertSee(G002M015ItemInstanceResource::getUrl('view', ['record' => $instance]))
            ->assertTableActionHidden('edit', $instance);

        $component = Livewire::actingAs($sarpras)
            ->test(ItemInstanceRelationManager::class, [
                'ownerRecord' => $item->fresh(),
                'pageClass' => EditG002M007Item::class,
            ])
            ->assertOk()
            ->assertSee(G002M015ItemInstanceResource::getUrl('view', ['record' => $instance]))
            ->assertTableActionVisible('edit', $instance);

        $component->callTableAction('edit', $instance, data: [
            'name' => 'Proyektor Rapat 01 diperbarui',
            'code' => $instance->code,
            'is_available' => true,
            'is_borrowable' => true,
        ])->assertHasNoTableActionErrors();
        $this->assertSame('Proyektor Rapat 01 diperbarui', $instance->fresh()->name);
        $this->assertSame($item->id, $instance->fresh()->g002_m007_item_id);
    }

    public function test_item_instance_detail_uses_the_locked_livewire_bundle(): void
    {
        [, $sarpras, , , $item] = $this->fixtures();
        $instance = $item->item_instance()->create([
            'g001_m001_unit_id' => $item->g001_m001_unit_id,
            'name' => 'Proyektor Rapat 01',
            'code' => 'PRJ-001-01',
        ]);
        config()->set('app.debug', false);

        $distribution = base_path('vendor/livewire/livewire/dist');
        $manifest = json_decode(file_get_contents($distribution.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $bundle = 'livewire.min.js';

        $response = $this->actingAs($sarpras)->get(G002M015ItemInstanceResource::getUrl('view', [
            'record' => $instance,
        ], panel: 'admin'));

        $response->assertOk()->assertSee($instance->code);
        $this->assertFalse(
            str_contains($response->getContent(), 'Livewire: The published Livewire assets are out of date'),
            'The ItemInstance detail page warns that it serves a stale Livewire bundle.',
        );
        $response->assertSee('/vendor/livewire/'.$bundle.'?id='.$manifest['/livewire.js']);
        $this->assertSame(
            hash_file('sha256', $distribution.'/'.$bundle),
            hash_file('sha256', public_path('vendor/livewire/'.$bundle)),
        );
    }

    private function fixtures(): array
    {
        $this->seed(RoleSeeder::class);

        $unit = G001M001Unit::query()->create(['name' => 'Unit Pengujian']);
        $otherUnit = G001M001Unit::query()->create(['name' => 'Unit Lain']);
        $facility = User::factory()->create();
        $facility->assignRole(config('role.fasilitas'));
        $facility->givePermissionTo(collect([
            'view_any_g002::m007::item',
            'view_g002::m007::item',
        ])->map(fn (string $name) => Permission::query()->firstOrCreate([
            'name' => $name,
            'guard_name' => 'web',
        ])));
        $sarpras = User::factory()->create(['g001_m001_unit_id' => $unit->id]);
        $sarpras->assignRole(config('role.sarpras'));
        $otherRequester = User::factory()->create(['g001_m001_unit_id' => $otherUnit->id]);

        $ownActivity = G004M008Activity::query()->create([
            'user_id' => $sarpras->id,
            'g001_m001_unit_id' => $unit->id,
            'name' => 'Koordinasi Bulanan',
            'description' => 'Kegiatan koordinasi sarpras.',
            'start_time' => now()->startOfMonth()->addDay(),
            'end_time' => now()->startOfMonth()->addDay()->addHours(2),
            'status' => ReservationStatus::Submitted->value,
        ]);
        $otherActivity = G004M008Activity::query()->create([
            'user_id' => $otherRequester->id,
            'g001_m001_unit_id' => $otherUnit->id,
            'name' => 'Kegiatan Unit Lain',
            'start_time' => now()->startOfMonth()->addDays(2),
            'end_time' => now()->startOfMonth()->addDays(2)->addHour(),
            'status' => ReservationStatus::Approved->value,
        ]);
        $item = G002M007Item::query()->create([
            'g001_m001_unit_id' => $unit->id,
            'name' => 'Proyektor Rapat',
            'code' => 'PRJ-001',
            'quantity' => 3,
            'available_quantity' => 3,
            'is_borrowable' => true,
        ]);

        return [$facility, $sarpras, $ownActivity, $otherActivity, $item];
    }
}
