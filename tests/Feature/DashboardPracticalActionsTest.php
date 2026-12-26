<?php

namespace Tests\Feature;

use App\Filament\Pages\AjukanPeminjaman;
use App\Filament\Pages\PeminjamanCepat;
use App\Filament\Resources\TicketResource;
use App\Filament\Widgets\DashboardShortcuts;
use App\Models\G001M001Unit;
use App\Models\G002M003ItemManagement;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardPracticalActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_facility_and_sarpras_have_one_primary_loan_action_and_secondary_multi_asset(): void
    {
        $this->seed(RoleSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        foreach ([config('role.admin'), config('role.fasilitas'), config('role.sarpras')] as $role) {
            $unit = G001M001Unit::create(['name' => 'Unit '.$role]);
            $user = User::factory()->create(['g001_m001_unit_id' => $unit->id]);
            $user->assignRole($role);
            $this->actingAs($user);
            $links = collect(app(DashboardShortcuts::class)->shortcuts())->where('featured', true)->values();
            $this->assertSame(['Ajukan Peminjaman', 'Laporan Kerusakan'], $links->pluck('label')->all());
            $this->assertSame([PeminjamanCepat::getUrl(), TicketResource::getUrl('create')], $links->pluck('url')->all());
            $secondary = collect(app(DashboardShortcuts::class)->shortcuts())->where('group', 'secondary')->sole();
            $this->assertSame(AjukanPeminjaman::getUrl(), $secondary['url']);
            $this->get('/admin')->assertOk()->assertSee('Tindakan Cepat')->assertSee('Pantau &amp; Riwayat', false)
                ->assertSee('Opsi Lanjutan')->assertSee('Pengajuan Multi-aset');
            $this->assertSame($role !== config('role.sarpras'), app(DashboardShortcuts::class)->prioritizesQueue());
        }
    }

    public function test_asset_manager_does_not_gain_loan_creation_from_the_shortcuts(): void
    {
        $this->seed(RoleSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::factory()->create();
        $group = G002M003ItemManagement::create(['name' => 'Pengelola']);
        $group->users()->attach($user->id);
        $this->actingAs($user);
        $links = collect(app(DashboardShortcuts::class)->shortcuts())->where('featured', true)->pluck('label')->all();
        $this->assertSame(['Laporan Kerusakan'], $links);
        $this->get('/admin/peminjaman-cepat')->assertForbidden();
        $this->get('/admin/ajukan-peminjaman')->assertForbidden();
    }
}
