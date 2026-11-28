<?php

namespace App\Console\Commands;

use App\Services\NodeCryptoBridge;
use App\Services\WindowsKeyAcl;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use RuntimeException;
use Throwable;

class ResetCryptoKey extends Command
{
    protected $signature = 'crypto:reset-key
        {--discard-member-data : Delete old member, loan, and return records after backing them up}';

    protected $description = 'Back up and reset an unreadable ML-KEM key when its old APP_KEY is unavailable.';

    public function handle(): int
    {
        if (! $this->option('discard-member-data')) {
            $this->error('Perintah ini hanya dapat dijalankan dengan --discard-member-data karena data lama tidak akan bisa didekripsi.');

            return self::FAILURE;
        }

        if (! Schema::hasTable('members')) {
            $this->error('Tabel members tidak ditemukan; tidak ada perubahan dilakukan.');

            return self::FAILURE;
        }

        $keyPath = config('crypto.key_path');

        if (! is_string($keyPath) || trim($keyPath) === '') {
            $this->error('Lokasi penyimpanan key ML-KEM tidak valid.');

            return self::FAILURE;
        }

        if (! str_starts_with($keyPath, DIRECTORY_SEPARATOR) && ! preg_match('/^[A-Za-z]:[\\\\\/]/', $keyPath)) {
            $keyPath = base_path($keyPath);
        }

        $directory = dirname($keyPath);
        $publicDirectory = realpath(public_path());
        $resolvedDirectory = realpath($directory);

        if ($publicDirectory === false || $resolvedDirectory === false) {
            $this->error('Folder key atau folder publik tidak dapat ditentukan.');

            return self::FAILURE;
        }

        $publicDirectory = rtrim($publicDirectory, DIRECTORY_SEPARATOR);
        $resolvedDirectory = rtrim($resolvedDirectory, DIRECTORY_SEPARATOR);

        if (PHP_OS_FAMILY === 'Windows') {
            $publicDirectory = strtolower($publicDirectory);
            $resolvedDirectory = strtolower($resolvedDirectory);
        }

        if ($resolvedDirectory === $publicDirectory
            || str_starts_with($resolvedDirectory, $publicDirectory.DIRECTORY_SEPARATOR)) {
            $this->error('Folder key tidak valid atau berada di dalam direktori publik; tidak ada perubahan dilakukan.');

            return self::FAILURE;
        }

        if (is_link($directory) || is_link($keyPath) || is_link($keyPath.'.lock')) {
            $this->error('Folder key, file key, dan file lock tidak boleh berupa symbolic link.');

            return self::FAILURE;
        }

        if (file_exists($keyPath) && ! is_file($keyPath)) {
            $this->error('Path private key bukan file biasa; tidak ada perubahan dilakukan.');

            return self::FAILURE;
        }

        if (! is_dir($directory)) {
            $this->error('Folder key tidak ditemukan. Jalankan crypto:fix-permissions terlebih dahulu.');

            return self::FAILURE;
        }

        try {
            $this->securePath($directory, 'Directory');

            $lockPath = $keyPath.'.lock';
            $lock = fopen($lockPath, 'c');

            if ($lock === false) {
                throw new RuntimeException('File lock key tidak dapat dibuka.');
            }

            try {
                $this->securePath($lockPath, 'File');

                if (! flock($lock, LOCK_EX)) {
                    throw new RuntimeException('File lock key tidak dapat dikunci.');
                }

                return $this->resetWhileLocked($keyPath, $directory);
            } finally {
                if (isset($lock) && is_resource($lock)) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        } catch (RuntimeException|JsonException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function resetWhileLocked(string $keyPath, string $directory): int
    {
        if (is_file($keyPath) && $this->keyCanBeDecrypted($keyPath)) {
            $this->error('Key file masih dapat dibuka dengan APP_KEY saat ini. Reset dibatalkan agar data tidak hilang.');

            return self::FAILURE;
        }

        try {
            $generated = app(NodeCryptoBridge::class)->call('keygen');
        } catch (RuntimeException $exception) {
            $this->error('Node.js tidak dapat membuat key ML-KEM baru; tidak ada data yang dihapus. '.$exception->getMessage());

            return self::FAILURE;
        }

        if (! is_string($generated['public_key'] ?? null)
            || $generated['public_key'] === ''
            || ! is_string($generated['private_key'] ?? null)
            || $generated['private_key'] === '') {
            $this->error('Node.js menghasilkan key pair yang tidak valid; tidak ada data yang dihapus.');

            return self::FAILURE;
        }

        $counts = [];
        foreach (['members', 'loans', 'book_returns'] as $table) {
            $counts[$table] = Schema::hasTable($table) ? DB::table($table)->count() : 0;
        }

        $this->warn('Data anggota lama beserta peminjaman dan pengembaliannya akan dihapus. Akun pengguna dan katalog buku tetap dipertahankan.');
        $this->line('Jumlah yang akan dihapus: '.implode(', ', array_map(
            static fn (string $table, int $count): string => "{$table}={$count}",
            array_keys($counts),
            array_values($counts)
        )));

        if (! $this->confirm('Lanjutkan reset key dan penghapusan data tersebut?', false)) {
            $this->info('Reset dibatalkan; tidak ada data yang dihapus.');

            return self::SUCCESS;
        }

        $backupDirectory = $directory.DIRECTORY_SEPARATOR
            .'key-recovery-'.date('Ymd-His').'-'.bin2hex(random_bytes(4));

        if (! mkdir($backupDirectory, 0700)) {
            throw new RuntimeException('Folder backup pemulihan tidak dapat dibuat.');
        }

        $this->securePath($backupDirectory, 'Directory');

        $snapshot = [];
        foreach (array_keys($counts) as $table) {
            if (Schema::hasTable($table)) {
                $snapshot[$table] = DB::table($table)->get()
                    ->map(static fn (object $row): array => (array) $row)
                    ->all();
            }
        }

        $snapshotPath = $backupDirectory.DIRECTORY_SEPARATOR.'member-data.json';
        $snapshotContents = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $written = file_put_contents($snapshotPath, $snapshotContents, LOCK_EX);

        if ($written !== strlen($snapshotContents)) {
            throw new RuntimeException('Snapshot data tidak dapat disimpan lengkap; reset dibatalkan.');
        }

        $this->securePath($snapshotPath, 'File');

        $backupKeyPath = $backupDirectory.DIRECTORY_SEPARATOR.basename($keyPath);
        $keyWasMoved = false;

        try {
            if (is_file($keyPath)) {
                if (! rename($keyPath, $backupKeyPath)) {
                    throw new RuntimeException('File key lama tidak dapat dipindahkan ke backup; reset dibatalkan.');
                }

                $keyWasMoved = true;
                $this->securePath($backupKeyPath, 'File');
            }

            DB::transaction(function (): void {
                foreach (['book_returns', 'loans', 'members'] as $table) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->delete();
                    }
                }
            });
        } catch (Throwable $exception) {
            if ($keyWasMoved && is_file($backupKeyPath) && ! file_exists($keyPath)) {
                if (! rename($backupKeyPath, $keyPath)) {
                    throw new RuntimeException(
                        "Reset gagal dan key lama tidak dapat dipulihkan otomatis. Backup key tersedia di {$backupKeyPath}.",
                        previous: $exception
                    );
                }
            }

            throw $exception;
        }

        $this->info("Backup tersimpan di: {$backupDirectory}");
        $this->info('Data anggota, peminjaman, dan pengembalian telah dihapus. Akun pengguna dan katalog buku tetap ada.');
        $this->warn('Key baru akan dibuat saat enkripsi pertama. APP_KEY tidak diubah; jangan jalankan php artisan key:generate.');

        return self::SUCCESS;
    }

    private function keyCanBeDecrypted(string $keyPath): bool
    {
        $contents = file_get_contents($keyPath);

        if ($contents === false) {
            throw new RuntimeException('File key lama tidak dapat dibaca.');
        }

        try {
            $stored = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        if (! is_array($stored) || ! is_string($stored['private_key'] ?? null)) {
            return false;
        }

        try {
            return Crypt::decryptString($stored['private_key']) !== '';
        } catch (DecryptException) {
            return false;
        }
    }

    private function securePath(string $path, string $kind): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $result = app(WindowsKeyAcl::class)->ensure($path, $kind);

            if (! $result['safe']) {
                throw new RuntimeException(implode(' ', $result['errors']));
            }

            return;
        }

        if (! function_exists('posix_geteuid')) {
            throw new RuntimeException('Ekstensi POSIX diperlukan untuk mengamankan backup dan key di Linux.');
        }

        $uid = posix_geteuid();
        $owner = fileowner($path);

        if ($owner === false || $owner !== $uid) {
            throw new RuntimeException("Path harus dimiliki user proses PHP sebelum reset: {$path}");
        }

        $mode = $kind === 'Directory' ? 0700 : 0600;

        if (! chmod($path, $mode)) {
            throw new RuntimeException("Permission tidak dapat diamankan: {$path}");
        }

        clearstatcache(true, $path);
        $permissions = fileperms($path);

        if ($permissions === false || ($permissions & 0777) !== $mode) {
            throw new RuntimeException("Filesystem tidak menerapkan permission ".sprintf('%04o', $mode).": {$path}");
        }
    }
}
