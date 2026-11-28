<?php

namespace App\Console\Commands;

use App\Services\WindowsKeyAcl;
use Illuminate\Console\Command;
use RuntimeException;

class DiagnoseCryptoStorage extends Command
{
    protected $signature = 'crypto:diagnose';

    protected $description = 'Periksa user dan permission penyimpanan key ML-KEM tanpa mengubah file.';

    public function handle(): int
    {
        $keyPath = config('crypto.key_path');

        if (! is_string($keyPath) || trim($keyPath) === '') {
            $this->error('Lokasi penyimpanan key ML-KEM tidak valid.');

            return self::FAILURE;
        }

        if (! str_starts_with($keyPath, DIRECTORY_SEPARATOR) && ! preg_match('/^[A-Za-z]:[\\\\\/]/', $keyPath)) {
            $keyPath = base_path($keyPath);
        }

        $directory = dirname($keyPath);

        if (PHP_OS_FAMILY === 'Windows') {
            return $this->diagnoseWindows($keyPath, $directory);
        }

        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        $user = $uid === null ? 'tidak diketahui' : $this->userName($uid);
        $issues = 0;

        $this->line("User PHP CLI: {$user}".($uid === null ? '' : " (UID {$uid})"));
        $this->line("Folder key: {$directory}");
        $this->comment('Command ini memeriksa user CLI; Apache/PHP-FPM dapat berjalan sebagai user berbeda.');

        if (is_dir($directory)) {
            if (! $this->checkPermissions($directory, 0700, 'Folder key', $uid)) {
                $issues++;
            }
        } else {
            $parent = $directory;

            while (! is_dir($parent) && dirname($parent) !== $parent) {
                $parent = dirname($parent);
            }

            if (is_dir($parent) && is_writable($parent) && is_executable($parent)) {
                $this->info('Folder key belum dibuat; parent dapat diakses untuk inisialisasi.');
            } else {
                $this->error('Folder key belum ada dan parent tidak dapat ditulis/diakses oleh user ini.');
                $issues++;
            }
        }

        foreach ([
            $keyPath => 'File private key',
            $keyPath.'.lock' => 'File lock',
        ] as $path => $label) {
            if (is_link($path)) {
                $this->error("{$label} tidak boleh berupa symbolic link: {$path}");
                $issues++;

                continue;
            }

            if (! file_exists($path)) {
                $this->info("{$label} belum ada; akan dibuat saat enkripsi pertama.");

                continue;
            }

            if (! is_file($path) || ! $this->checkPermissions($path, 0600, $label, $uid)) {
                $issues++;
            }
        }

        if ($issues > 0) {
            $this->error("Ditemukan {$issues} masalah permission. Samakan user proses PHP dengan pemilik folder dan gunakan mode 700/600.");

            return self::FAILURE;
        }

        $this->info('Permission penyimpanan key terlihat sesuai untuk user PHP CLI ini.');

        return self::SUCCESS;
    }

    private function diagnoseWindows(string $keyPath, string $directory): int
    {
        $acl = app(WindowsKeyAcl::class);
        $issues = 0;

        $this->line("User Windows: ".(getenv('USERDOMAIN') ? getenv('USERDOMAIN').'\\' : '').(getenv('USERNAME') ?: 'tidak diketahui'));
        $this->line("Folder key: {$directory}");

        if (is_link($directory)) {
            $this->error('Folder key tidak boleh berupa symbolic link.');
            $issues++;
        } elseif (is_dir($directory)) {
            if (! $this->checkWindowsAcl($acl, $directory, 'Directory', 'Folder key')) {
                $issues++;
            }
        } else {
            $this->info('Folder key belum dibuat; ACL akan diamankan saat key pertama kali dibuat.');
        }

        foreach ([
            $keyPath => 'File private key',
            $keyPath.'.lock' => 'File lock',
        ] as $path => $label) {
            if (is_link($path)) {
                $this->error("{$label} tidak boleh berupa symbolic link: {$path}");
                $issues++;

                continue;
            }

            if (! file_exists($path)) {
                $this->info("{$label} belum ada; akan dibuat saat enkripsi pertama.");

                continue;
            }

            if (! is_file($path) || ! $this->checkWindowsAcl($acl, $path, 'File', $label)) {
                $issues++;
            }
        }

        if ($issues > 0) {
            $this->error("Ditemukan {$issues} masalah ACL Windows. Jalankan crypto:fix-permissions sebagai user pemilik folder.");

            return self::FAILURE;
        }

        $this->info('ACL penyimpanan key terlihat sesuai untuk user Windows ini.');

        return self::SUCCESS;
    }

    private function checkWindowsAcl(WindowsKeyAcl $acl, string $path, string $kind, string $label): bool
    {
        try {
            $result = $acl->inspect($path, $kind);
        } catch (RuntimeException $exception) {
            $this->error("{$label}: ".$exception->getMessage());

            return false;
        }

        if (! $result['safe']) {
            foreach ($result['errors'] as $error) {
                $this->error("{$label}: {$error}");
            }

            return false;
        }

        $this->line("{$label} ACL: OK");

        return true;
    }

    private function checkPermissions(string $path, int $expectedMode, string $label, ?int $uid): bool
    {
        $permissions = fileperms($path);
        $owner = fileowner($path);

        if ($permissions === false || $owner === false) {
            $this->error("Tidak dapat membaca metadata {$label}: {$path}");

            return false;
        }

        $valid = true;
        $mode = $permissions & 0777;

        if ($mode !== $expectedMode) {
            $this->error(sprintf('%s bermode %04o; seharusnya %04o: %s', $label, $mode, $expectedMode, $path));
            $valid = false;
        } else {
            $this->line(sprintf('%s mode %04o: OK', $label, $mode));
        }

        if ($uid !== null && $owner !== $uid) {
            $this->error("{$label} dimiliki UID {$owner}, bukan UID proses PHP {$uid}: {$path}");
            $valid = false;
        }

        if (! is_readable($path) || ! is_writable($path)) {
            $this->error("{$label} tidak dapat dibaca/ditulis oleh user PHP: {$path}");
            $valid = false;
        }

        return $valid;
    }

    private function userName(int $uid): string
    {
        if (! function_exists('posix_getpwuid')) {
            return 'UID '.$uid;
        }

        $user = posix_getpwuid($uid);

        return is_array($user) && isset($user['name']) ? $user['name'] : 'UID '.$uid;
    }
}
