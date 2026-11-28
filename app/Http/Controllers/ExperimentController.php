<?php

namespace App\Http\Controllers;

use App\Models\ExperimentRun;
use App\Services\MemberCryptography;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;

class ExperimentController extends Controller
{
    public function index(): View
    {
        return view('experiments.index', [
            'experiments' => ExperimentRun::latest()->paginate(10),
        ]);
    }

    public function store(Request $request, MemberCryptography $cryptography): RedirectResponse
    {
        $validated = $request->validate([
            'iterations' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000'],
        ]);
        $iterations = (int) ($validated['iterations'] ?? 30);

        $data = [
            'no_anggota' => 'DEMO-2026-001',
            'nama' => 'Data Sintetis Eksperimen',
            'kampus' => 'Meruya',
            'tanggal_berlaku' => '2027-12-31',
            'email' => 'anggota.demo@example.test',
            'telepon' => '081200000000',
        ];

        $result = $cryptography->benchmark($data, $iterations);
        $experiment = ExperimentRun::create([
            'metrics' => [
                ...$result['results'],
                'iterations' => $result['iterations'],
                'statistics' => $result['statistics'],
                'samples' => $result['samples'],
            ],
            'data_size_bytes' => $result['data_size_bytes'],
        ]);

        return redirect()->route('experiments.show', $experiment)
            ->with('status', 'Eksperimen selesai. Angka berikut berasal dari pengukuran proses aktual.');
    }

    public function show(ExperimentRun $experiment): View
    {
        return view('experiments.show', ['experiment' => $experiment]);
    }
}
