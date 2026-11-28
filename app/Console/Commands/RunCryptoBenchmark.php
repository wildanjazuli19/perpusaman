<?php

namespace App\Console\Commands;

use App\Models\ExperimentRun;
use App\Services\MemberCryptography;
use Illuminate\Console\Command;
use JsonException;
use RuntimeException;

class RunCryptoBenchmark extends Command
{
    protected $signature = 'crypto:benchmark {--iterations=30 : Jumlah pengulangan benchmark (1-1000)}';

    protected $description = 'Jalankan benchmark kriptografi berulang dengan data sintetis.';

    public function handle(MemberCryptography $cryptography): int
    {
        $iterations = filter_var($this->option('iterations'), FILTER_VALIDATE_INT);

        if ($iterations === false || $iterations < 1 || $iterations > 1000) {
            $this->error('Opsi --iterations harus berupa bilangan bulat antara 1 dan 1000.');

            return self::FAILURE;
        }

        $data = [
            'no_anggota' => 'DEMO-2026-001',
            'nama' => 'Data Sintetis Eksperimen',
            'kampus' => 'Meruya',
            'tanggal_berlaku' => '2027-12-31',
            'email' => 'anggota.demo@example.test',
            'telepon' => '081200000000',
        ];

        try {
            $result = $cryptography->benchmark($data, $iterations);
        } catch (JsonException|RuntimeException $exception) {
            $this->error('Benchmark gagal: '.$exception->getMessage());

            return self::FAILURE;
        }

        if (($result['iterations'] ?? null) !== $iterations
            || ! is_array($result['results'] ?? null)
            || ! is_array($result['statistics'] ?? null)
            || ! is_array($result['samples'] ?? null)
            || ! is_int($result['data_size_bytes'] ?? null)) {
            $this->error('Node.js mengembalikan hasil benchmark dengan format tidak valid.');

            return self::FAILURE;
        }

        $experiment = ExperimentRun::create([
            'metrics' => [
                ...$result['results'],
                'iterations' => $iterations,
                'statistics' => $result['statistics'],
                'samples' => $result['samples'],
            ],
            'data_size_bytes' => $result['data_size_bytes'],
        ]);

        $this->info("Benchmark selesai: {$iterations} pengulangan. Hasil tersimpan sebagai eksperimen #{$experiment->id}.");
        $this->table(
            ['Metrik', 'Rata-rata', 'Median', 'Simpangan baku', 'Minimum', 'Maksimum'],
            collect($result['statistics'])
                ->map(fn (array $statistics, string $metric): array => [
                    $metric,
                    $statistics['mean'],
                    $statistics['median'],
                    $statistics['standard_deviation'],
                    $statistics['minimum'],
                    $statistics['maximum'],
                ])
                ->values()
                ->all()
        );

        if (! ($result['results']['hybrid_roundtrip_matches'] ?? false)
            || ! ($result['results']['baseline_roundtrip_matches'] ?? false)
            || ! ($result['results']['tampering_rejected'] ?? false)) {
            $this->error('Benchmark tersimpan, tetapi setidaknya satu validasi kriptografi gagal.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
