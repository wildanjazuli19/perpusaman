<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class FixCryptoPermissions extends Command
{
    protected $signature = 'crypto:fix-permissions';

    protected $description = 'Atur permission POSIX folder dan file key ML-KEM tanpa mengganti key.';

    public function handle(): int
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->error('Command ini memerlukan permission POSIX. Jalankan di Linux atau WSL2 pada filesystem Linux.');

            return self::FAILURE;
        }

        if (! function_exists('posix_geteuid')) {
            $this->error('Tidak dapat memastikan user proses PHP. Jalankan pada Linux/WSL dengan ekstensi POSIX.');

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

        if (! is_dir($directory) || is_link($directory)) {
            $this->error('Folder key tidak ditemukan atau berupa symbolic link; tidak ada perubahan dilakukan.');

            return self::FAILURE;
        }

        $resolvedDirectory = realpath($directory);
        $publicDirectory = realpath(public_path());

        if ($resolvedDirectory === false || $publicDirectory === false) {
            $this->error('Lokasi folder key atau folder publik tidak dapat ditentukan.');

            return self::FAILURE;
        }

        $resolvedDirectory = rtrim($resolvedDirectory, DIRECTORY_SEPARATOR);
        $publicDirectory = rtrim($publicDirectory, DIRECTORY_SEPARATOR);

        if ($resolvedDirectory === $publicDirectory
            || str_starts_with($resolvedDirectory, $publicDirectory.DIRECTORY_SEPARATOR)) {
            $this->error('Folder key berada di dalam direktori publik; tidak ada perubahan dilakukan.');

            return self::FAILURE;
        }

        $uid = posix_geteuid();
        $targets = [
            [$directory, 0700, 'Folder key'],
        ];

        foreach ([
            [$keyPath, 'File private key'],
            [$keyPath.'.lock', 'File lock'],
        ] as [$path, $label]) {
            if (is_link($path)) {
                $this->error("{$label} berupa symbolic link; tidak ada perubahan dilakukan: {$path}");

                return self::FAILURE;
            }

            if (! file_exists($path)) {
                continue;
            }

            if (! is_file($path)) {
                $this->error("{$label} bukan file biasa; tidak ada perubahan dilakukan: {$path}");

                return self::FAILURE;
            }

            $targets[] = [$path, 0600, $label];
        }

        foreach ($targets as [$path, $mode, $label]) {
            $owner = fileowner($path);

            if ($owner === false || $owner !== $uid) {
                $this->error("{$label} harus dimiliki user yang menjalankan command (UID {$uid}); tidak ada perubahan dilakukan: {$path}");

                return self::FAILURE;
            }
        }

        foreach ($targets as [$path, $mode, $label]) {
            if (! chmod($path, $mode)) {
                $this->error("Tidak dapat mengatur permission {$label}: {$path}");

                return self::FAILURE;
            }

            clearstatcache(true, $path);
            $actualMode = fileperms($path);

            if ($actualMode === false || ($actualMode & 0777) !== $mode) {
                $this->error("Filesystem tidak dapat menerapkan mode ".sprintf('%04o', $mode)." pada {$label}: {$path}");

                return self::FAILURE;
            }

            $this->info("{$label}: ".sprintf('%04o', $mode));
        }

        $this->info('Permission diperbaiki tanpa mengubah isi file key atau database.');

        return self::SUCCESS;
    }
}
