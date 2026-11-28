<x-app-layout>
    <div class="page-heading experiment-heading">
        <div>
            <p class="eyebrow">Hasil eksperimen #{{ $experiment->id }}</p>
            <h1>Evaluasi skema enkripsi</h1>
            <p class="subtitle">Dijalankan {{ $experiment->created_at->format('d M Y, H:i:s') }} <span aria-hidden="true">·</span> input {{ number_format($experiment->data_size_bytes) }} byte <span aria-hidden="true">·</span> {{ $experiment->metrics['iterations'] ?? 1 }} pengulangan.</p>
        </div>
        <a class="button button-secondary" href="{{ route('experiments.index') }}">Kembali ke riwayat</a>
    </div>

    <div class="callout experiment-notice">
        <span><strong>Interpretasi hasil:</strong>
            @if (isset($experiment->metrics['statistics']))
                angka di bawah adalah rata-rata dari {{ $experiment->metrics['iterations'] ?? 1 }} pengulangan aktual. Median, simpangan baku, rentang, dan sampel tiap pengulangan tersimpan bersama hasil.
            @else
                hasil ini berasal dari satu pengulangan dan tidak memiliki statistik pengulangan.
            @endif
            Hasil dapat berubah karena CPU, beban mesin, dan versi Node/OpenSSL.
        </span>
    </div>

    <section class="card card-pad experiment-metrics-card">
        <div class="experiment-section-heading">
            <div>
                <p class="eyebrow">Ringkasan kinerja</p>
                <h2>Metrik kinerja dan penyimpanan</h2>
                <p>Durasi operasi kriptografi dalam milidetik, kecuali ukuran penyimpanan.</p>
            </div>
            <span class="badge {{ $experiment->metrics['tampering_rejected'] ? 'experiment-pass-badge' : 'experiment-fail-badge' }}">
                {{ $experiment->metrics['tampering_rejected'] ? 'Integritas terverifikasi' : 'Integritas perlu diperiksa' }}
            </span>
        </div>

        <div class="experiment-total-grid">
            <article class="experiment-total-card experiment-hybrid-total">
                <span>Skema hybrid</span>
                <strong>{{ number_format($experiment->metrics['hybrid_total_ms'], 3) }} <small>ms</small></strong>
                <p>Total proses enkripsi dan dekripsi</p>
            </article>
            <article class="experiment-total-card">
                <span>Baseline AES-GCM</span>
                <strong>{{ number_format($experiment->metrics['baseline_total_ms'], 3) }} <small>ms</small></strong>
                <p>Total proses enkripsi dan dekripsi</p>
            </article>
            <article class="experiment-total-card">
                <span>Overhead penyimpanan hybrid</span>
                <strong>{{ number_format($experiment->metrics['storage_overhead_bytes']) }} <small>byte</small></strong>
                <p>Tambahan metadata dan ciphertext</p>
            </article>
        </div>

        @php
            $metricRows = [
                ['label' => 'Key generation ML-KEM-768', 'scheme' => 'Hybrid', 'key' => 'key_generation_ms', 'unit' => 'ms'],
                ['label' => 'Encapsulation', 'scheme' => 'Hybrid', 'key' => 'kem_encapsulation_ms', 'unit' => 'ms'],
                ['label' => 'Decapsulation', 'scheme' => 'Hybrid', 'key' => 'kem_decapsulation_ms', 'unit' => 'ms'],
                ['label' => 'HKDF saat enkripsi', 'scheme' => 'Hybrid', 'key' => 'hkdf_encryption_ms', 'unit' => 'ms'],
                ['label' => 'HKDF saat dekripsi', 'scheme' => 'Hybrid', 'key' => 'hkdf_decryption_ms', 'unit' => 'ms'],
                ['label' => 'Enkripsi AES-256-GCM', 'scheme' => 'Hybrid', 'key' => 'aes_encryption_ms', 'unit' => 'ms'],
                ['label' => 'Enkripsi AES-256-GCM', 'scheme' => 'Baseline', 'key' => 'baseline_encryption_ms', 'unit' => 'ms'],
                ['label' => 'Dekripsi AES-256-GCM', 'scheme' => 'Hybrid', 'key' => 'aes_decryption_ms', 'unit' => 'ms'],
                ['label' => 'Dekripsi AES-256-GCM', 'scheme' => 'Baseline', 'key' => 'baseline_decryption_ms', 'unit' => 'ms'],
                ['label' => 'Total enkripsi + dekripsi', 'scheme' => 'Hybrid', 'key' => 'hybrid_total_ms', 'unit' => 'ms'],
                ['label' => 'Total enkripsi + dekripsi', 'scheme' => 'Baseline', 'key' => 'baseline_total_ms', 'unit' => 'ms'],
                ['label' => 'Metadata + ciphertext', 'scheme' => 'Hybrid', 'key' => 'hybrid_storage_bytes', 'unit' => 'byte'],
                ['label' => 'Metadata + ciphertext', 'scheme' => 'Baseline', 'key' => 'baseline_storage_bytes', 'unit' => 'byte'],
                ['label' => 'Overhead penyimpanan', 'scheme' => 'Hybrid', 'key' => 'storage_overhead_bytes', 'unit' => 'byte'],
            ];
            $statistics = $experiment->metrics['statistics'] ?? [];
        @endphp

        <p class="experiment-scroll-hint">Geser tabel ke samping untuk melihat semua statistik.</p>
        <div class="table-wrap experiment-metric-table-wrap" role="region" aria-label="Rincian metrik benchmark" tabindex="0">
            <table class="metric-table experiment-metric-table">
                <thead>
                    <tr>
                        <th scope="col">Tahap pengukuran</th>
                        <th scope="col">Skema</th>
                        <th scope="col">Rata-rata</th>
                        <th scope="col">Median</th>
                        <th scope="col">Simpangan baku</th>
                        <th scope="col">Minimum</th>
                        <th scope="col">Maksimum</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($metricRows as $metric)
                        @php
                            $metricStatistics = $statistics[$metric['key']] ?? [];
                            $mean = $metricStatistics['mean'] ?? $experiment->metrics[$metric['key']];
                            $decimals = $metric['unit'] === 'byte' ? 0 : 3;
                        @endphp
                        <tr @if (str_starts_with($metric['key'], 'hybrid_total') || str_starts_with($metric['key'], 'baseline_total')) class="experiment-total-row" @endif>
                            <td>{{ $metric['label'] }}</td>
                            <td>{{ $metric['scheme'] }}</td>
                            <td>{{ number_format($mean, $decimals) }} {{ $metric['unit'] }}</td>
                            <td>{{ number_format($metricStatistics['median'] ?? $mean, $decimals) }} {{ $metric['unit'] }}</td>
                            <td>{{ number_format($metricStatistics['standard_deviation'] ?? 0, $decimals) }} {{ $metric['unit'] }}</td>
                            <td>{{ number_format($metricStatistics['minimum'] ?? $mean, $decimals) }} {{ $metric['unit'] }}</td>
                            <td>{{ number_format($metricStatistics['maximum'] ?? $mean, $decimals) }} {{ $metric['unit'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <div class="result-grid experiment-validation-grid">
        <section class="card result-card experiment-validation-card">
            <div class="experiment-validation-heading">
                <span class="experiment-validation-icon" aria-hidden="true">↻</span>
                <div>
                    <h2>Validasi roundtrip</h2>
                    <p class="subtitle">Plaintext hasil dekripsi dibandingkan dengan input sintetis.</p>
                </div>
            </div>
            <div class="experiment-validation-results">
                <div class="experiment-validation-result">
                    <span>Skema hybrid</span>
                    <span class="badge {{ $experiment->metrics['hybrid_roundtrip_matches'] ? 'experiment-pass-badge' : 'experiment-fail-badge' }}">
                        {{ $experiment->metrics['hybrid_roundtrip_matches'] ? 'Sesuai' : 'Tidak sesuai' }}
                    </span>
                </div>
                <div class="experiment-validation-result">
                    <span>Baseline AES-GCM</span>
                    <span class="badge {{ $experiment->metrics['baseline_roundtrip_matches'] ? 'experiment-pass-badge' : 'experiment-fail-badge' }}">
                        {{ $experiment->metrics['baseline_roundtrip_matches'] ? 'Sesuai' : 'Tidak sesuai' }}
                    </span>
                </div>
            </div>
        </section>
        <section class="card result-card experiment-validation-card">
            <div class="experiment-validation-heading">
                <span class="experiment-validation-icon experiment-integrity-icon" aria-hidden="true">!</span>
                <div>
                    <h2>Uji integritas</h2>
                    <p class="subtitle">Ciphertext hybrid diubah sebelum authentication tag diverifikasi.</p>
                </div>
            </div>
            <div class="experiment-integrity-result">
                <span class="badge {{ $experiment->metrics['tampering_rejected'] ? 'experiment-pass-badge' : 'experiment-fail-badge' }}">
                    {{ $experiment->metrics['tampering_rejected'] ? 'Perubahan terdeteksi dan ditolak' : 'Pengujian gagal' }}
                </span>
            </div>
        </section>
    </div>
</x-app-layout>
