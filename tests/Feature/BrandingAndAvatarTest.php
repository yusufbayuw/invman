<?php

namespace Tests\Feature;

use App\Filament\Pages\CustomChatifyPage;
use App\Models\User;
use Chatify\Facades\ChatifyMessenger;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BrandingAndAvatarTest extends TestCase
{
    use RefreshDatabase;

    public function test_auth_logo_uses_intrinsic_dimensions_and_responsive_bounds(): void
    {
        $this->get('/admin/login')
            ->assertOk()
            ->assertSee('invman-brand-logo-auth', false)
            ->assertSee('width: auto; height: auto; object-fit: contain', false)
            ->assertSee('max-width: min(100%, 13rem); max-height: 5.5rem', false)
            ->assertDontSee('height: 10rem', false);
    }

    public function test_public_home_uses_proportional_branding_for_desktop_and_mobile(): void
    {
        config()->set('app.logo', 'images/app/bg-main.png');

        $this->get('/')
            ->assertOk()
            ->assertSee('invman-brand-logo-navigation', false)
            ->assertSee('max-width: 9rem; max-height: 2.5rem', false)
            ->assertSee('images/app/bg-main.png', false)
            ->assertSee('class="flex lg:hidden"', false)
            ->assertSee('images/app/fav.png', false)
            ->assertDontSee('invman-brand-logo-auth', false);
    }

    public function test_admin_sidebar_uses_same_navigation_logo(): void
    {
        config()->set('app.logo', 'images/app/bg-main.png');
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $user->assignRole(config('role.admin'));

        $this->actingAs($user)->get('/admin')
            ->assertOk()
            ->assertSee('invman-brand-logo-navigation', false)
            ->assertSee('max-width: 9rem; max-height: 2.5rem', false)
            ->assertSee('images/app/bg-main.png', false)
            ->assertDontSee('invman-brand-logo-auth', false);
    }

    public function test_chatify_uses_application_name_and_logo(): void
    {
        $this->assertSame(config('app.name'), config('chatify.name'));
        $this->assertSame(config('app.logo'), config('chatify.logo'));

        $user = User::factory()->create();
        $user->givePermissionTo(Permission::query()->create([
            'name' => config('filament-shield.permission_prefixes.page').'_'.class_basename(CustomChatifyPage::class),
            'guard_name' => 'web',
        ]));

        Role::query()->firstOrCreate(['name' => config('role.sarpras'), 'guard_name' => 'web']);
        $user->assignRole(config('role.sarpras'));

        $this->actingAs($user)
            ->get(CustomChatifyPage::getUrl())
            ->assertOk()
            ->assertSee('chatify-page-active', false)
            ->assertSee('class="chatify-page-shell"', false)
            ->assertSee('id="message-form"', false)
            ->assertSee('PESAN '.strtoupper(config('app.name')))
            ->assertSee('Semua Pesan')
            ->assertSee('max-width: 72px;', false)
            ->assertSee('max-height: 30px;', false)
            ->assertSee(asset(config('app.logo')), false)
            ->assertDontSee('Chatify Messenger');
    }

    public function test_default_avatar_uses_fav_image(): void
    {
        $user = User::factory()->create(['avatar' => 'avatar.png']);

        $this->assertSame(asset('images/app/fav.png'), $user->getFilamentAvatarUrl());

        $this->get('/storage/users-avatar/avatar.png')
            ->assertOk()
            ->assertHeader('content-type', 'image/png');
    }

    public function test_uploaded_avatar_uses_chatify_public_storage_url(): void
    {
        $user = User::factory()->create(['avatar' => 'foto-pengguna.jpg']);

        $this->assertStringEndsWith(
            '/storage/users-avatar/foto-pengguna.jpg',
            $user->getFilamentAvatarUrl(),
        );
    }

    public function test_filament_does_not_prefix_an_avatar_url_formatted_by_chatify(): void
    {
        $user = User::factory()->create(['avatar' => 'foto-pengguna.jpg']);
        $avatarUrl = asset('storage/users-avatar/foto-pengguna.jpg');

        $user->avatar = $avatarUrl;

        $this->assertSame($avatarUrl, $user->getFilamentAvatarUrl());
    }

    public function test_chatify_formatted_default_avatar_still_uses_fav_image(): void
    {
        $user = User::factory()->create(['avatar' => 'avatar.png']);
        $user->avatar = asset('storage/users-avatar/avatar.png');

        $this->assertSame(asset('images/app/fav.png'), $user->getFilamentAvatarUrl());
    }

    public function test_chatify_uses_square_icon_for_default_avatar(): void
    {
        config()->set('app.logo', 'images/app/bg-main.png');
        $user = User::factory()->create(['avatar' => 'avatar.png']);

        $this->assertSame(
            asset('images/app/fav.png'),
            ChatifyMessenger::getUserWithAvatar($user)->avatar,
        );
    }

    public function test_chatify_does_not_duplicate_the_avatar_folder(): void
    {
        $user = User::factory()->create(['avatar' => 'users-avatar/foto-pengguna.jpg']);

        $this->assertStringEndsWith(
            '/storage/users-avatar/foto-pengguna.jpg',
            ChatifyMessenger::getUserWithAvatar($user)->avatar,
        );
    }
}
