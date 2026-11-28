<?php

namespace Tests\Feature;

use Tests\TestCase;

class CryptoStorageDiagnosisTest extends TestCase
{
    private string $keyDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keyDirectory = storage_path('framework/testing/crypto-diagnose-'.bin2hex(random_bytes(8)));
        mkdir($this->keyDirectory, 0700, true);
        config(['crypto.key_path' => $this->keyDirectory.'/private.json']);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->keyDirectory)) {
            chmod($this->keyDirectory, 0700);
            rmdir($this->keyDirectory);
        }

        parent::tearDown();
    }

    public function test_it_reports_secure_cli_storage_without_creating_key_files(): void
    {
        chmod($this->keyDirectory, 0700);

        $this->artisan('crypto:diagnose')->assertSuccessful();

        $this->assertFileDoesNotExist($this->keyDirectory.'/private.json');
        $this->assertFileDoesNotExist($this->keyDirectory.'/private.json.lock');
    }

    public function test_it_reports_unsafe_directory_permissions_without_changing_them(): void
    {
        chmod($this->keyDirectory, 0755);

        $this->artisan('crypto:diagnose')->assertFailed();

        $this->assertSame(0755, fileperms($this->keyDirectory) & 0777);
    }
}
