<?php

namespace Tests\Feature;

use App\Models\G001M001Unit;
use App\Models\G002M007Item;
use App\Models\G004M008Activity;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkOrderWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InstallInvManTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'InstallDemo!2026#Secure';

    private const DEMO_FIXTURE = 'qatest';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'filesystems.links' => [], 'security.seed_demo_users' => false, 'security.seed_demo_password' => null]);
        Storage::fake('local');
        Storage::fake('public');
    }

    private function adminInstall(string $mode)
    {
        return $this->artisan('invman:install')
            ->expectsChoice('Pilih jenis instalasi', $mode, ['production', 'clean', 'demo'])
            ->expectsQuestion('Username administrator', 'owner')
            ->expectsQuestion('Email administrator', 'owner@example.org')
            ->expectsQuestion('Sandi administrator (minimal 16 karakter, huruf besar/kecil, angka, simbol)', self::PASSWORD)
            ->expectsQuestion('Konfirmasi sandi', self::PASSWORD)
            ->expectsConfirmation('Jalankan migrasi dan instalasi '.$mode.' pada database di atas?', 'yes');
    }

    public function test_clean_install_creates_only_real_admin_and_references_and_refuses_reinstall(): void
    {
        $this->adminInstall('clean')->assertSuccessful();
        $admin = User::query()->sole();
        $this->assertSame('owner', $admin->username);
        $this->assertTrue($admin->isAdmin());
        $this->assertTrue(Hash::check(self::PASSWORD, $admin->password));
        $this->assertDatabaseCount('roles', 4);
        $this->assertDatabaseCount('work_order_job_titles', 11);
        $this->assertSame(0, G001M001Unit::count());
        $this->assertSame(0, G002M007Item::count());
        $this->assertSame(0, Ticket::count());
        $hash = $admin->password;
        $this->artisan('invman:install')->expectsChoice('Pilih jenis instalasi', 'clean', ['production', 'clean', 'demo'])->assertFailed();
        $this->assertSame($hash, $admin->fresh()->password);
    }

    public function test_production_install_has_no_demo_and_protects_environment(): void
    {
        $this->app->instance('env', 'production');
        config()->set(['app.env' => 'production', 'app.debug' => false, 'app.url' => 'https://localhost', 'session.secure' => true, 'session.http_only' => true, 'session.same_site' => 'lax', 'security.trusted_proxies' => '', 'loans.allow_legacy_direct_checkout' => false]);
        $this->artisan('invman:install')->expectsChoice('Pilih jenis instalasi', 'demo', ['production', 'clean', 'demo'])->assertFailed();
        $this->assertDatabaseCount('users', 0);
        $this->adminInstall('production')->assertSuccessful();
        $this->assertTrue(User::query()->sole()->isAdmin());
        $this->assertDatabaseCount('g001_m001_units', 0);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_demo_install_uses_one_complete_dataset_and_operator_password(): void
    {
        $this->artisan('invman:install')
            ->expectsChoice('Pilih jenis instalasi', 'demo', ['production', 'clean', 'demo'])
            ->expectsConfirmation('Database demo terisolasi dan tidak digunakan oleh pengguna production?', 'yes')
            ->expectsQuestion('Sandi semua akun demo (minimal 6 karakter)', self::DEMO_FIXTURE)
            ->expectsQuestion('Konfirmasi sandi', self::DEMO_FIXTURE)
            ->expectsConfirmation('Jalankan migrasi dan instalasi demo pada database di atas?', 'yes')
            ->assertSuccessful();
        $this->assertSame(5, G001M001Unit::count());
        $this->assertSame(14, User::count());
        $this->assertSame(27, G004M008Activity::count());
        $this->assertSame(9, Ticket::query()->where('source_key', 'like', 'invman:org-demo:v4:%')->count());
        $this->assertSame(1, WorkOrderWorkflow::query()->where('status', 'published')->count());
        foreach (User::all() as $user) {
            $this->assertTrue(Hash::check(self::DEMO_FIXTURE, $user->password), $user->username);
            $this->assertFalse(Hash::check('password', $user->password));
        }
        $this->assertFalse(config('security.seed_demo_users'));
        $this->assertNull(config('security.seed_demo_password'));
    }

    public function test_demo_rejects_fixture_shorter_than_six_characters(): void
    {
        $short = substr(self::DEMO_FIXTURE, 0, 5);
        $this->artisan('invman:install')
            ->expectsChoice('Pilih jenis instalasi', 'demo', ['production', 'clean', 'demo'])
            ->expectsConfirmation('Database demo terisolasi dan tidak digunakan oleh pengguna production?', 'yes')
            ->expectsQuestion('Sandi semua akun demo (minimal 6 karakter)', $short)
            ->expectsQuestion('Konfirmasi sandi', $short)
            ->assertFailed();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_real_install_profiles_retain_strong_password_validation(): void
    {
        foreach (['clean', 'production'] as $mode) {
            if ($mode === 'production') {
                $this->app->instance('env', 'production');
                config()->set(['app.env' => 'production', 'app.debug' => false, 'app.url' => 'https://localhost', 'session.secure' => true, 'session.http_only' => true, 'session.same_site' => 'lax', 'security.trusted_proxies' => '', 'loans.allow_legacy_direct_checkout' => false]);
            }
            $this->artisan('invman:install')
                ->expectsChoice('Pilih jenis instalasi', $mode, ['production', 'clean', 'demo'])
                ->expectsQuestion('Username administrator', 'owner')
                ->expectsQuestion('Email administrator', 'owner@example.org')
                ->expectsQuestion('Sandi administrator (minimal 16 karakter, huruf besar/kecil, angka, simbol)', self::DEMO_FIXTURE)
                ->expectsQuestion('Konfirmasi sandi', self::DEMO_FIXTURE)
                ->assertFailed();
            $this->assertDatabaseCount('users', 0);
        }
    }

    public function test_installer_refuses_existing_master_data_even_without_users(): void
    {
        G001M001Unit::create(['name' => 'Unit asli']);
        $this->artisan('invman:install')->expectsChoice('Pilih jenis instalasi', 'clean', ['production', 'clean', 'demo'])->assertFailed();
        $this->assertSame(1, G001M001Unit::count());
        $this->assertDatabaseCount('users', 0);
    }
}
