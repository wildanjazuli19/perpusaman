<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\NodeCryptoBridge;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CryptoKeyResetTest extends TestCase
{
    use RefreshDatabase;

    private string $keyDirectory;

    private string $keyPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keyDirectory = storage_path('framework/testing/crypto-reset-'.bin2hex(random_bytes(8)));
        mkdir($this->keyDirectory, 0700, true);
        $this->keyPath = $this->keyDirectory.DIRECTORY_SEPARATOR.'private.json';
        config(['crypto.key_path' => $this->keyPath]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->keyDirectory.DIRECTORY_SEPARATOR.'key-recovery-*', GLOB_ONLYDIR) ?: [] as $backupDirectory) {
            foreach (glob($backupDirectory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }

            rmdir($backupDirectory);
        }

        foreach ([$this->keyPath, $this->keyPath.'.lock'] as $path) {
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

    public function test_it_requires_explicit_data_discard_consent_before_changing_anything(): void
    {
        file_put_contents($this->keyPath, 'old-key');

        $this->artisan('crypto:reset-key')
            ->assertFailed();

        $this->assertSame('old-key', file_get_contents($this->keyPath));
    }

    public function test_it_backs_up_and_resets_the_unreadable_key_and_member_related_data(): void
    {
        User::factory()->create();

        $otherEncrypter = new Encrypter(
            Encrypter::generateKey(config('app.cipher')),
            config('app.cipher')
        );
        file_put_contents($this->keyPath, json_encode([
            'public_key' => 'old-public-key',
            'private_key' => $otherEncrypter->encryptString('old-private-key'),
        ], JSON_THROW_ON_ERROR));

        $now = now();
        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'Uji',
            'description' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $bookId = DB::table('books')->insertGetId([
            'category_id' => $categoryId,
            'isbn' => 'TEST-RESET-001',
            'title' => 'Buku Uji',
            'author' => 'Penulis Uji',
            'publisher' => null,
            'publication_year' => 2026,
            'stock_total' => 1,
            'stock_available' => 1,
            'shelf_location' => 'A1',
            'description' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $memberId = DB::table('members')->insertGetId([
            'hybrid_payload' => json_encode(['ciphertext' => 'old'], JSON_THROW_ON_ERROR),
            'baseline_payload' => json_encode(['ciphertext' => 'old'], JSON_THROW_ON_ERROR),
            'metrics' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $loanId = DB::table('loans')->insertGetId([
            'loan_code' => 'RESET-LOAN-001',
            'member_id' => $memberId,
            'book_id' => $bookId,
            'quantity' => 1,
            'quantity_returned' => 0,
            'loan_date' => $now->toDateString(),
            'due_date' => $now->copy()->addWeek()->toDateString(),
            'returned_at' => null,
            'status' => 'borrowed',
            'notes' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('book_returns')->insert([
            'return_code' => 'RESET-RETURN-001',
            'loan_id' => $loanId,
            'quantity' => 1,
            'book_condition' => 'good',
            'notes' => null,
            'returned_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $appKey = config('app.key');

        $this->mock(NodeCryptoBridge::class)
            ->shouldReceive('call')
            ->once()
            ->with('keygen')
            ->andReturn(['public_key' => 'new-public-key', 'private_key' => 'new-private-key']);

        $this->artisan('crypto:reset-key', ['--discard-member-data' => true])
            ->expectsConfirmation('Lanjutkan reset key dan penghapusan data tersebut?', 'yes')
            ->assertSuccessful();

        $backupDirectories = glob($this->keyDirectory.DIRECTORY_SEPARATOR.'key-recovery-*', GLOB_ONLYDIR) ?: [];
        $this->assertCount(1, $backupDirectories);
        $this->assertFileExists($backupDirectories[0].DIRECTORY_SEPARATOR.'member-data.json');
        $this->assertFileExists($backupDirectories[0].DIRECTORY_SEPARATOR.'private.json');
        $this->assertStringContainsString(
            'old',
            file_get_contents($backupDirectories[0].DIRECTORY_SEPARATOR.'member-data.json')
        );
        $this->assertFileDoesNotExist($this->keyPath);
        $this->assertSame(0, DB::table('members')->count());
        $this->assertSame(0, DB::table('loans')->count());
        $this->assertSame(0, DB::table('book_returns')->count());
        $this->assertSame(1, DB::table('books')->count());
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame($appKey, config('app.key'));
    }
}
