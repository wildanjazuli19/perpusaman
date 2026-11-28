<?php

namespace Tests\Feature;

use Tests\TestCase;

class CryptoPermissionsRepairTest extends TestCase
{
    private string $keyDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keyDirectory = storage_path('framework/testing/crypto-repair-'.bin2hex(random_bytes(8)));
        mkdir($this->keyDirectory, 0755, true);
        file_put_contents($this->keyDirectory.'/private.json', 'key fixture');
        file_put_contents($this->keyDirectory.'/private.json.lock', '');
        chmod($this->keyDirectory.'/private.json', 0644);
        chmod($this->keyDirectory.'/private.json.lock', 0644);
        config(['crypto.key_path' => $this->keyDirectory.'/private.json']);
    }

    protected function tearDown(): void
    {
        foreach ([$this->keyDirectory.'/private.json', $this->keyDirectory.'/private.json.lock'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        if (is_dir($this->keyDirectory)) {
            chmod($this->keyDirectory, 0700);
            rmdir($this->keyDirectory);
        }

        parent::tearDown();
    }

    public function test_it_repairs_posix_modes_without_changing_key_contents(): void
    {
        $this->artisan('crypto:fix-permissions')->assertSuccessful();

        $this->assertSame(0700, fileperms($this->keyDirectory) & 0777);
        $this->assertSame(0600, fileperms($this->keyDirectory.'/private.json') & 0777);
        $this->assertSame(0600, fileperms($this->keyDirectory.'/private.json.lock') & 0777);
        $this->assertSame('key fixture', file_get_contents($this->keyDirectory.'/private.json'));
    }
}
