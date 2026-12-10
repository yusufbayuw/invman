<?php

namespace Tests\Feature;

use App\Models\ChMessage;
use App\Models\User;
use App\Services\ApplicationSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GlobalFileViewerTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_viewer_is_mounted_on_both_panels_and_closed_by_default(): void
    {
        foreach (['/', '/admin/login'] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('id="file-preview-modal"', false)
                ->assertSee('#file-preview-modal:not([open])', false)
                ->assertSee('credentials:', false);
        }
    }

    public function test_chat_preview_is_bound_to_message_participant_and_module(): void
    {
        Storage::fake('public');
        config()->set('chatify.storage_disk_name', 'public');
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $outsider = User::factory()->create();
        Storage::disk('public')->put('attachments/viewer.txt', 'Synthetic chat attachment');
        $message = ChMessage::query()->create([
            'from_id' => $sender->id, 'to_id' => $recipient->id, 'body' => '',
            'attachment' => json_encode(['new_name' => 'viewer.txt', 'old_name' => 'Catatan.txt']),
        ]);
        $url = route('files.chat', ['message' => $message->id]);
        $this->get($url)->assertRedirect();
        $this->actingAs($outsider)->get($url)->assertNotFound();
        $this->actingAs($outsider)->get($url.'?download=1')->assertNotFound();
        $this->actingAs($sender)->get($url)->assertOk()->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        $this->actingAs($recipient)->get($url)->assertOk();
        $download = $this->actingAs($recipient)->get($url.'?download=1')->assertOk();
        $this->assertStringContainsString('attachment', $download->headers->get('Content-Disposition'));
        app(ApplicationSettings::class)->setChatEnabled(false);
        $this->actingAs($sender)->get($url)->assertNotFound();
    }
    public function test_master_photo_viewer_checks_resource_permission_and_module(): void
    {
        Storage::fake('public');
        config()->set('filament.default_filesystem_disk', 'public');
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole(config('role.admin'));
        $outsider = User::factory()->create();
        $image = \Illuminate\Http\UploadedFile::fake()->image('building.png', 16, 16);
        Storage::disk('public')->put('building-photos/test.png', $image->getContent());
        $building = \App\Models\G003M004Building::query()->create([
            'name' => 'Gedung latihan', 'photo' => 'building-photos/test.png',
        ]);
        $url = route('files.record', ['kind' => 'building', 'id' => $building->id]);
        $this->actingAs($outsider)->get($url)->assertNotFound();
        $this->actingAs($admin)->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get(\App\Filament\Resources\G003M004BuildingResource::getUrl('view', ['record' => $building], panel: 'admin'))
            ->assertOk()->assertSee('Lihat file')->assertSee($url, false);
        $this->get(\App\Filament\Resources\G003M004BuildingResource::getUrl('edit', ['record' => $building], panel: 'admin'))
            ->assertOk()->assertSee('Lihat file tersimpan')->assertSee($url, false);
        app(\App\Services\ModuleManager::class)->save($admin, ['rooms' => false]);
        $this->actingAs($admin)->get($url)->assertNotFound();
    }

    public function test_legacy_root_checklist_photo_remains_viewable_and_is_not_a_free_path(): void
    {
        Storage::fake('public');
        config()->set('filament.default_filesystem_disk', 'public');
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole(config('role.admin'));
        $outsider = User::factory()->create();
        $item = \App\Models\G002M007Item::create(['name' => 'Barang QA', 'quantity' => 1]);
        $instance = $item->item_instance()->firstOrFail();
        $name = (string) \Illuminate\Support\Str::ulid().'.png';
        $image = \Illuminate\Http\UploadedFile::fake()->image('checklist.png', 16, 16);
        Storage::disk('public')->put($name, $image->getContent());
        $checklist = \App\Models\G009M022ItemInstanceChecklist::create([
            'g002_m015_item_instance_id' => $instance->id,
            'user_id' => $admin->id, 'date' => now()->startOfMonth(),
            'photo' => $name, 'is_ok' => true,
        ]);
        $url = route('files.record', ['kind' => 'item-checklist', 'id' => $checklist->id]);
        $this->actingAs($outsider)->get($url)->assertNotFound();
        $this->actingAs($admin)->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertStringContainsString('attachment', $this->get($url.'?download=1')->assertOk()->headers->get('Content-Disposition'));
        $legacyHash = \Illuminate\Support\Str::random(40).'.png';
        Storage::disk('public')->put($legacyHash, $image->getContent());
        $checklist->forceFill(['photo' => $legacyHash])->save();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get(\App\Filament\Resources\G009M022ItemInstanceChecklistResource::getUrl('view', ['record' => $checklist], panel: 'admin'))
            ->assertOk()->assertSee('Lihat foto')->assertSee($url, false);
        $this->get(\App\Filament\Resources\G009M022ItemInstanceChecklistResource::getUrl('edit', ['record' => $checklist], panel: 'admin'))
            ->assertOk()->assertSee('Lihat file tersimpan')->assertSee($url, false);

        Storage::disk('public')->put('not-an-upload.png', $image->getContent());
        $checklist->forceFill(['photo' => 'not-an-upload.png'])->save();
        $this->get($url)->assertNotFound();
        $checklist->forceFill(['photo' => 'item-checklists/../'.$name])->save();
        $this->get($url)->assertNotFound();
        $checklist->forceFill(['photo' => $name])->save();
        app(\App\Services\ModuleManager::class)->save($admin, ['inventory' => false]);
        $this->get($url)->assertNotFound();
    }

}
