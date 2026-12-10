<?php

namespace App\Console\Commands;

use App\Licensing\LicenseManager;
use App\Services\AdminProvisioner;
use App\Services\ProductionSecurityAudit;
use App\Support\AccountPasswordPolicy;
use Database\Seeders\InvManAdvancedScenarioSeeder;
use Database\Seeders\InvManBusinessScenarioSeeder;
use Database\Seeders\InvManRoleMatrixDemoSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WorkOrderJobTitleSeeder;
use Illuminate\Console\Command;
use Illuminate\Database\SQLiteDatabaseDoesNotExistException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class InstallInvMan extends Command
{
    protected $signature = 'invman:install';

    protected $description = 'Instalasi awal LIST: production, kosong, atau demo organisasi lengkap.';

    public function handle(AdminProvisioner $admins, ProductionSecurityAudit $audit, LicenseManager $licenses): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Gunakan terminal interaktif agar pilihan instalasi dan sandi tidak masuk ke argumen atau log.');

            return self::FAILURE;
        }

        $runtime = app()->environment();
        $configured = config('app.env');
        if ($runtime !== $configured || app()->configurationIsCached()) {
            $this->error('Konfigurasi environment tidak konsisten atau masih tercache. Periksa .env, jalankan config:clear, lalu ulangi.');

            return self::FAILURE;
        }

        $this->info('LIST — Instalasi database baru');
        $this->line('Environment: '.$runtime);
        $this->line('Database: '.DB::connection()->getDriverName().' / '.DB::connection()->getDatabaseName());
        $this->line('production = referensi dasar + administrator asli');
        $this->line('clean = referensi dasar + administrator, tanpa data contoh (non-production)');
        $this->line('demo = seluruh organisasi, akun dan transaksi simulasi (local/testing saja)');
        $mode = $this->choice('Pilih jenis instalasi', ['production', 'clean', 'demo'], $runtime === 'production' ? 'production' : 'clean');

        if (($runtime === 'production') !== ($mode === 'production')
            || ($mode === 'demo' && ! in_array($runtime, ['local', 'testing'], true))) {
            $this->error('Pilihan tidak sesuai APP_ENV. Mode demo tidak diizinkan pada staging atau production.');

            return self::FAILURE;
        }

        // Refuse live data before generating a key, migrating or running seeders.
        try {
            $this->assertEmptyDatabase();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('Database tidak dapat diperiksa. Siapkan database kosong dan periksa koneksi pada .env.');

            return self::FAILURE;
        }

        if ($mode === 'demo') {
            if (! extension_loaded('gd')) {
                $this->error('PHP GD diperlukan untuk lampiran demo Maintenance V4.');

                return self::FAILURE;
            }
            if (! $this->confirm('Database demo terisolasi dan tidak digunakan oleh pengguna production?', false)) {
                $this->warn('Instalasi dibatalkan.');

                return self::FAILURE;
            }
        }

        $license = $licenses->validateAppUrl();
        if (! $license->valid) {
            $this->error('Lisensi/APP_URL belum valid: '.$license->code->value.'. Perbaiki konfigurasi sebelum instalasi.');

            return self::FAILURE;
        }

        $username = $mode === 'demo' ? 'admin' : (string) $this->ask('Username administrator', 'admin');
        $email = $mode === 'demo' ? 'admin@invman.invalid' : (string) $this->ask('Email administrator');
        $password = $this->secret($mode === 'demo'
            ? 'Sandi semua akun demo (minimal 16 karakter, huruf besar/kecil, angka, simbol)'
            : 'Sandi administrator (minimal 16 karakter, huruf besar/kecil, angka, simbol)');
        $confirmation = $this->secret('Konfirmasi sandi');

        if (! is_string($password) || $password !== $confirmation) {
            $this->error('Konfirmasi sandi tidak cocok.');

            return self::FAILURE;
        }

        $validator = Validator::make(compact('username', 'email', 'password'), [
            'username' => ['required', 'string', 'min:3', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', AccountPasswordPolicy::rule()],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        if (! $this->confirm('Jalankan migrasi dan instalasi '.$mode.' pada database di atas?', false)) {
            $this->warn('Instalasi dibatalkan.');

            return self::FAILURE;
        }

        $previous = [
            'security.seed_demo_users' => config('security.seed_demo_users'),
            'security.seed_demo_password' => config('security.seed_demo_password'),
        ];

        try {
            // Recheck immediately before writes. Never replace a configured key.
            $this->assertEmptyDatabase();
            if (blank(config('app.key'))) {
                if ($this->call('key:generate', ['--force' => true]) !== self::SUCCESS || blank(config('app.key'))) {
                    throw new RuntimeException('APP_KEY belum tersedia; periksa .env.');
                }
            }
            foreach ($audit->findings() as $issue) {
                $this->error($issue);

                return self::FAILURE;
            }

            // Only additive migrations; never migrate:fresh, db:wipe, or default demo seeder.
            if ($this->call('migrate', ['--force' => true]) !== self::SUCCESS) {
                throw new RuntimeException('Migrasi tidak selesai.');
            }
            $this->assertEmptyDatabase();
            // Do not overwrite an existing storage path (including deployment-managed links).
            foreach (config('filesystems.links', []) as $link => $target) {
                if (! file_exists($link) && ! is_link($link)) {
                    $this->call('storage:link');
                    break;
                }
            }
            foreach (config('filesystems.links', []) as $link => $target) {
                if (! is_dir($link)) {
                    throw new RuntimeException('Storage link belum tersedia: periksa konfigurasi dan izin filesystem.');
                }
            }

            // Demo credentials exist only in this PHP process, not .env.
            if ($mode === 'demo') {
                config()->set(['security.seed_demo_users' => true, 'security.seed_demo_password' => $password]);
            }

            DB::transaction(function () use ($mode, $admins, $username, $email, $password): void {
                $this->seedClass(RoleSeeder::class);
                if ($mode === 'demo') {
                    // One canonical dataset; never mix in legacy organization fixture or FullDemo.
                    $this->seedClass(InvManRoleMatrixDemoSeeder::class);
                    $this->seedClass(InvManBusinessScenarioSeeder::class);
                    $this->seedClass(InvManAdvancedScenarioSeeder::class);
                } else {
                    $this->seedClass(WorkOrderJobTitleSeeder::class);
                    $admins->provision($username, $email, $password);
                }
            });
        } catch (ValidationException $e) {
            foreach ($e->errors() as $errors) {
                foreach ($errors as $message) {
                    $this->error($message);
                }
            }

            return self::FAILURE;
        } catch (Throwable $e) {
            // Do not dump SQL bindings, configuration, or credentials to the terminal.
            $this->error('Instalasi tidak selesai ('.class_basename($e).'). Periksa status migrasi dan konfigurasi; jangan hapus database.');

            return self::FAILURE;
        } finally {
            config()->set($previous);
        }

        $this->info('Instalasi '.$mode.' selesai. Login: '.rtrim(config('app.url'), '/').'/admin/login');
        $this->line('Username administrator: '.$username);
        if ($mode === 'demo') {
            $this->line('Akun demo: admin, sarpras.tk, sarpras.sd, sarpras.smp, sarpras.sma, sarpras.univ, staf.fas, spv.fas, man.fas, teknisi, it, perpus, driver, qc.fas.');
            $this->warn('Gunakan sandi demo yang baru dimasukkan. Jangan expose instalasi demo ke internet.');
        } else {
            $this->line('Tidak ada akun demo, unit, aset, peminjaman atau tiket contoh.');
        }
        $this->line('Pastikan frontend telah dibuild; aktifkan queue worker dan scheduler untuk operasional.');

        return self::SUCCESS;
    }

    private function seedClass(string $class): void
    {
        if ($this->call('db:seed', ['--class' => $class, '--force' => true]) !== self::SUCCESS) {
            throw new RuntimeException('Seeder gagal: '.$class);
        }
    }

    private function assertEmptyDatabase(): void
    {
        try {
            $tables = Schema::getTables();
        } catch (Throwable $e) {
            // Laravel migrate creates a missing SQLite file, but only after confirmation.
            if ($e instanceof SQLiteDatabaseDoesNotExistException
                || $e->getPrevious() instanceof SQLiteDatabaseDoesNotExistException) {
                return;
            }

            throw new RuntimeException('Database tidak dapat diperiksa. Periksa konfigurasi dan koneksi .env.');
        }

        // Only migration-generated reference data and framework metadata may
        // already exist. Reject ANY other populated table, not just users.
        $allowed = [
            'migrations', 'cache', 'cache_locks', 'sessions',
            'ticket_categories', 'application_settings',
        ];
        foreach ($tables as $table) {
            $name = $table['name'];
            if (! in_array($name, $allowed, true) && DB::table($name)->exists()) {
                throw new RuntimeException('Database tidak kosong ('.$name.'). Installer hanya untuk instalasi baru; tidak ada data yang direset.');
            }
        }
    }
}
