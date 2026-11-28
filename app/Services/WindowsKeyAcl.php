<?php

namespace App\Services;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class WindowsKeyAcl
{
    /**
     * @return array{safe: bool, errors: list<string>, current_sid: string, owner_sid: string}
     *
     */
    public function inspect(string $path, string $kind): array
    {
        return $this->run('check', $path, $kind);
    }

    /**
     * @return array{safe: bool, errors: list<string>, current_sid: string, owner_sid: string}
     *
     */
    public function apply(string $path, string $kind): array
    {
        return $this->run('apply', $path, $kind);
    }

    /**
     * @return array{safe: bool, errors: list<string>, current_sid: string, owner_sid: string}
     */
    public function ensure(string $path, string $kind): array
    {
        $result = $this->inspect($path, $kind);

        return $result['safe'] ? $result : $this->apply($path, $kind);
    }

    /**
     * @return array{safe: bool, errors: list<string>, current_sid: string, owner_sid: string}
     *
     */
    private function run(string $action, string $path, string $kind): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            throw new RuntimeException('Windows ACL hanya dapat diperiksa atau diubah pada Windows.');
        }

        $script = base_path('scripts/windows/crypto-key-acl.ps1');

        if (! is_file($script)) {
            throw new RuntimeException('Script pemeriksaan ACL Windows tidak ditemukan.');
        }

        $systemRoot = rtrim(getenv('SystemRoot') ?: getenv('WINDIR') ?: 'C:\\Windows', '\\/');
        $powershell = $systemRoot.'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';

        if (! is_file($powershell)) {
            $powershell = (new ExecutableFinder)->find('powershell.exe');
        }

        if ($powershell === null) {
            throw new RuntimeException('Windows PowerShell tidak ditemukan.');
        }

        $process = new Process([
            $powershell,
            '-NoLogo',
            '-NoProfile',
            '-NonInteractive',
            '-ExecutionPolicy',
            'Bypass',
            '-File',
            $script,
            '-Action',
            $action,
            '-Path',
            $path,
            '-Kind',
            $kind,
        ], base_path(), [
            'SystemRoot' => getenv('SystemRoot') ?: 'C:\\Windows',
            'WINDIR' => getenv('WINDIR') ?: 'C:\\Windows',
        ]);
        $process->setTimeout(20);
        $process->run();

        $output = trim($process->getOutput());

        try {
            $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $details = trim($process->getErrorOutput()) ?: $output;

            throw new RuntimeException(
                $details === ''
                    ? 'Windows PowerShell mengembalikan hasil ACL yang tidak valid.'
                    : 'Pemeriksaan ACL Windows gagal: '.mb_substr($details, 0, 1000),
                previous: $exception
            );
        }

        if (! is_array($result)
            || ! is_bool($result['safe'] ?? null)
            || ! is_array($result['errors'] ?? null)
            || ! is_string($result['current_sid'] ?? null)
            || ! is_string($result['owner_sid'] ?? null)) {
            throw new RuntimeException('Windows PowerShell mengembalikan struktur hasil ACL yang tidak valid.');
        }

        if ($process->isSuccessful() !== $result['safe']) {
            throw new RuntimeException('Status proses ACL Windows tidak sesuai dengan hasil pemeriksaannya.');
        }

        return $result;
    }
}
