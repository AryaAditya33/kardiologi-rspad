<?php

namespace App\Http\Controllers;

use App\Http\Requests\SimpanPemeriksaanHolterRequest;
use App\Models\Dokter;
use App\Models\PemeriksaanHolter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PemeriksaanHolterController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = PemeriksaanHolter::query()->latest('tanggal_tes');

        if ($request->filled('search')) {
            $cari = $request->search;
            $query->where(function ($q) use ($cari) {
                $q->where('nama_pasien', 'like', "%{$cari}%")
                  ->orWhere('no_rm', 'like', "%{$cari}%");
            });
        }

        $dataHolter = $query->paginate(10)->withQueryString();

        return view('kardiologi.holter.index', compact('dataHolter'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $metrik = PemeriksaanHolter::defaultRingkasanMesin();
        $daftarDokter = Dokter::aktif()->orderBy('nama')->get();

        return view('kardiologi.holter.create', compact('metrik', 'daftarDokter'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(SimpanPemeriksaanHolterRequest $request)
    {
        $data = $this->siapkanDataDokter($request->validated());
        $data['durasi_rekam'] = PemeriksaanHolter::hitungDurasi(
            $data['waktu_mulai'],
            $data['waktu_selesai']
        );
        $data['ringkasan_mesin'] = array_replace_recursive(
            PemeriksaanHolter::defaultRingkasanMesin(),
            $data['ringkasan_mesin'] ?? []
        );

        PemeriksaanHolter::create($data);

        return redirect()
            ->route('kardiologi.holter.index')
            ->with('success', 'Data pemeriksaan Holter ECG berhasil disimpan.');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(PemeriksaanHolter $holter)
    {
        $metrik = array_replace_recursive(
            PemeriksaanHolter::defaultRingkasanMesin(),
            $holter->ringkasan_mesin ?? []
        );
        $daftarDokter = Dokter::aktif()->orderBy('nama')->get();

        return view('kardiologi.holter.edit', compact('holter', 'metrik', 'daftarDokter'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(SimpanPemeriksaanHolterRequest $request, PemeriksaanHolter $holter)
    {
        $data = $this->siapkanDataDokter($request->validated());
        $data['durasi_rekam'] = PemeriksaanHolter::hitungDurasi(
            $data['waktu_mulai'],
            $data['waktu_selesai']
        );
        $data['ringkasan_mesin'] = array_replace_recursive(
            PemeriksaanHolter::defaultRingkasanMesin(),
            $data['ringkasan_mesin'] ?? []
        );

        $holter->update($data);

        return redirect()
            ->route('kardiologi.holter.index')
            ->with('success', 'Data pemeriksaan Holter ECG berhasil diperbarui.');
    }

    private function siapkanDataDokter(array $data): array
    {
        if (!empty($data['dokter_id'])) {
            $dokter = Dokter::find($data['dokter_id']);
            if ($dokter) {
                $data['nama_dokter'] = $dokter->nama;
                if (blank($data['jabatan_dokter'] ?? null)) {
                    $data['jabatan_dokter'] = $dokter->jabatan;
                }
                if (blank($data['sip_dokter'] ?? null)) {
                    $data['sip_dokter'] = $dokter->sip;
                }
            }
        }

        return $data;
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(PemeriksaanHolter $holter)
    {
        $holter->delete();

        return redirect()
            ->route('kardiologi.holter.index')
            ->with('success', 'Data pemeriksaan Holter ECG berhasil dihapus.');
    }

    public function cetak(PemeriksaanHolter $holter)
    {
        $metrik = array_replace_recursive(
            PemeriksaanHolter::defaultRingkasanMesin(),
            $holter->ringkasan_mesin ?? []
        );

        return view('kardiologi.holter.cetak', compact('holter', 'metrik'));
    }

    /**
     * Ekstraksi otomatis hasil BTL Holter ECG dari file PDF atau gambar (foto/scan)
     * menggunakan Gemini Vision API jika GEMINI_API_KEY tersedia; jika belum dikonfigurasi,
     * mengembalikan mode fallback agar browser menjalankan PDF.js + Tesseract OCR lokal.
     */
    public function scan(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
        ], [
            'file.required' => 'Pilih file PDF atau gambar hasil Holter terlebih dahulu.',
            'file.mimes' => 'Format file harus PDF, JPG, JPEG, PNG, atau WEBP.',
            'file.max' => 'Ukuran file maksimal 15 MB.',
        ]);

        $apiKey = config('services.gemini.api_key');
        if (blank($apiKey)) {
            return response()->json([
                'mode' => 'fallback',
                'message' => 'Menggunakan pembacaan lokal (PDF.js / OCR browser).',
            ]);
        }

        $file = $request->file('file');
        $mimeType = $file->getMimeType() ?: 'application/octet-stream';
        $base64 = base64_encode(file_get_contents($file->getRealPath()));
        $primaryModel = config('services.gemini.model', 'gemini-3-flash-preview');
        $daftarNamaDokter = Dokter::aktif()->orderBy('nama')->pluck('nama')->implode('; ');

        // Rantai fallback model otomatis jika model utama sedang 503/sibuk
        $modelCandidates = array_values(array_unique(array_filter([
            $primaryModel,
            'gemini-3-flash-preview',
            'gemini-3.5-flash-lite',
            'gemini-3.6-flash',
            'gemini-3.1-flash-lite',
        ])));

        $prompt = <<<PROMPT
Anda adalah sistem ekstraksi data medis BTL CardioPoint Holter ECG (RSPAD Gatot Soebroto).
Baca dokumen (PDF atau foto/scan kertas hasil pemeriksaan BTL CardioPoint Holter ECG, termasuk tulisan tangan dokter dan stempel dokter) lalu ekstrak ke dalam JSON valid SAJA tanpa markdown atau penjelasan tambahan.

Struktur khas kertas BTL CardioPoint RSPAD:
- Kiri atas: Logo BTL, baris 1 = nama pasien, baris 2 = ID (no_rm), Born (DD/MM/YYYY) + (Male/Female umur), baris 3 = Test Date (DD/MM/YYYY HH:MM:SS), PCM (pacemaker).
- 3 kotak atas: "Patient Info" (Sex, Weight, Height, Smoker, Pacemaker), "Recording Info" (Start, End, Duration, Leads, Signal Quality), "Operating staff" (Physician, Technician).
- 3 kotak di bawahnya (sering tulisan tangan): "Medications" -> obat_rutin, "Reason for admission" -> alasan_pemeriksaan, "Medical history" -> riwayat_medis.
- Kotak besar berlabel "Conclusion" berisi 2 kolom metrik mesin:
  * Kiri: Heart Rate (Beats total, paced %, HR max/min, HR Avg dengan simbol Ø, Sinus HR Max/Min, HR Avg Awake/Sleep, Circadian index, Tachy/Brady), Pauses (RR Max, Pauses >2000ms), Atrial fibrilation / Flutter, Bradycardia (Slowest & Longest dengan Ø bpm dan waktu/durasi HH:MM:SS), ST (ST Elevation Max + lead, ST Depression Max + lead).
  * Kanan: Ventricular Ectopy (V Total + %, V/Hour Max, V Tach Episodes/Fastest, V Sequence Longest, Triplets/Runs, Couplets, Bigeminy format "68 Σ 272 beats" -> bigeminy_ep=68 & bigeminy_beats=272, Trigeminy format "46 Σ 117 beats" -> trigeminy_ep=46 & trigeminy_beats=117), Supraventricular Ectopy (S All + %, SV Tach Episodes/Fastest, S Sequence Longest, Triplets/Runs, Couplets).
- Stempel dokter di kanan bawah (di bawah Supraventricular Ectopy): berisi nama lengkap dokter, jabatan/subspesialis, dan No. SIP. Jika di Operating staff Physician hanya tertulis "BTL", AMBIL nama_dokter, jabatan_dokter, dan sip_dokter dari stempel dokter tersebut!
- Bagian paling bawah berlabel "Medical Findings":
  * Sisi kiri = medical_findings (tulisan tangan temuan klinis).
  * Sisi kanan = tulisan tangan "Conclusion" -> conclusion, dan "Suggestion" -> suggestion. (PENTING: field "conclusion" adalah narasi kesimpulan medis di kanan bawah, BUKAN judul kotak tabel metrik di tengah halaman.)
- Footer paling bawah: info software/perangkat BTL CardioPoint -> info_perangkat.

Daftar dokter yang terdaftar di database sistem (HANYA gunakan penulisan dari daftar ini jika NAMA ORANG-nya benar-benar sama dengan dokter di dokumen; JANGAN mengganti ke dokter lain hanya karena gelarnya mirip—jika tidak ada di daftar, tulis persis seperti di stempel dokumen):
{$daftarNamaDokter}

Kembalikan JSON dengan struktur persis berikut (isi null jika tidak ditemukan):
{
  "kualitas_dokumen": {
    "status": "jelas | kurang_jelas | tidak_terbaca",
    "skor": 95,
    "bagian_buram": [],
    "pesan": null
  },
  "no_rm": null,
  "nama_pasien": null,
  "tanggal_lahir": "YYYY-MM-DD atau null",
  "jenis_kelamin": "L atau P atau null",
  "berat_badan": null,
  "tinggi_badan": null,
  "perokok": "Tidak | Ya | Tidak Diketahui | null",
  "pacemaker": null,
  "obat_rutin": null,
  "alasan_pemeriksaan": null,
  "riwayat_medis": null,
  "tanggal_tes": "YYYY-MM-DD HH:MM atau null",
  "waktu_mulai": "YYYY-MM-DD HH:MM atau null",
  "waktu_selesai": "YYYY-MM-DD HH:MM atau null",
  "jumlah_lead": null,
  "kualitas_sinyal": null,
  "nama_teknisi": null,
  "info_perangkat": null,
  "nama_dokter": null,
  "jabatan_dokter": null,
  "sip_dokter": null,
  "medical_findings": null,
  "conclusion": null,
  "suggestion": null,
  "ringkasan_mesin": {
    "hr": {
      "beats_total": null,
      "paced_pct": null,
      "hr_max": null,
      "hr_min": null,
      "hr_avg": null,
      "sinus_max": null,
      "sinus_min": null,
      "avg_awake": null,
      "avg_sleep": null,
      "tachy_pct": null,
      "brady_pct": null,
      "circadian_index": null
    },
    "pauses": {
      "rr_max_ms": null,
      "pauses_gt_2000ms": null
    },
    "af": {
      "af_total": null,
      "af_hr_max": null,
      "af_longest": null
    },
    "bradycardia": {
      "slowest_bpm": null,
      "slowest_time": null,
      "longest_bpm": null,
      "longest_duration": null
    },
    "st": {
      "elevation_max_mv": null,
      "elevation_lead": null,
      "depression_max_mv": null,
      "depression_lead": null
    },
    "ve": {
      "v_total": null,
      "v_total_pct": null,
      "v_hour_max": null,
      "vtach_episodes": null,
      "vtach_fastest": null,
      "v_seq_longest": null,
      "triplets_runs": null,
      "couplets": null,
      "bigeminy_ep": null,
      "bigeminy_beats": null,
      "trigeminy_ep": null,
      "trigeminy_beats": null
    },
    "sve": {
      "s_all": null,
      "s_all_pct": null,
      "svtach_episodes": null,
      "svtach_fastest": null,
      "s_seq_longest": null,
      "triplets_runs": null,
      "couplets": null
    }
  }
}

Aturan format nilai:
- Semua tanggal pada kertas BTL menggunakan format DD/MM/YYYY (contoh: 04/05/1981 -> "1981-05-04", 09/12/2026 11:27 -> "2026-12-09 11:27").
- Field angka murni (hr_max, hr_min, hr_avg, sinus_max, sinus_min, avg_awake, avg_sleep, pauses_gt_2000ms, af_hr_max, slowest_bpm, longest_bpm, jumlah_lead, kualitas_sinyal, berat_badan, tinggi_badan, bigeminy_ep, bigeminy_beats, trigeminy_ep, trigeminy_beats): angka saja tanpa simbol Ø/bpm/%.
- Field persentase (paced_pct, tachy_pct, brady_pct, v_total_pct, s_all_pct): PERTAHANKAN simbol "<" dan "%" persis seperti tercetak (contoh: "0%", "5%", "10%", "<1%", JANGAN hilangkan "<" atau "%").
- Untuk beats_total dan rr_max_ms: simpan dengan pemisah spasi seperti tercetak (contoh: "109 680", "1 560").
- Untuk triplets_runs & couplets: simpan seperti "0 Σ 0 beats".
- Untuk medical_findings, conclusion, suggestion: pertahankan baris baru ("\n") untuk setiap poin/bullet sesuai tulisan pada kertas.
- Untuk jenis_kelamin: "Male"/"Laki-laki" -> "L", "Female"/"Perempuan" -> "P".
- Penilaian kualitas_dokumen (WAJIB jujur menilai keterbacaan foto/dokumen):
  * "jelas" (skor 80-100): seluruh angka metrik utama & identitas terbaca jelas. bagian_buram=[], pesan=null.
  * "kurang_jelas" (skor 40-79): sebagian area blur/buram, gelap, terkena silau/flash, terpotong, atau meragukan. Sebutkan nama bagiannya di bagian_buram (misal ["Heart Rate", "Tulisan tangan Medical Findings"]) dan beri pesan singkat agar dicek atau difoto ulang.
  * "tidak_terbaca" (skor 0-39): foto terlalu blur/buram, sangat gelap, terpotong parah, atau bukan lembar hasil Holter ECG. Beri pesan jelas untuk memfoto ulang.
- Jangan mengarang nilai; jika kosong atau tidak terbaca jelas, isi null saja.
PROMPT;

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt],
                        [
                            'inline_data' => [
                                'mime_type' => $mimeType,
                                'data' => $base64,
                            ],
                        ],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.1,
                'responseMimeType' => 'application/json',
            ],
        ];

        $lastError = 'Tidak ada respons dari Gemini API';

        foreach ($modelCandidates as $candidateModel) {
            try {
                $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$candidateModel}:generateContent";

                $response = Http::withHeaders([
                    'x-goog-api-key' => $apiKey,
                ])
                    ->withOptions(['force_ip_resolve' => 'v4'])
                    ->connectTimeout(10)
                    ->timeout(35)
                    ->post($endpoint, $payload);

                if (!$response->successful()) {
                    $status = $response->status();
                    $errMsg = data_get($response->json(), 'error.message', 'HTTP ' . $status);
                    $lastError = "{$candidateModel}: {$errMsg}";

                    Log::warning('Holter AI scan model failed', [
                        'model' => $candidateModel,
                        'status' => $status,
                        'message' => $errMsg,
                    ]);

                    // Jika API key salah/ditolak (400/401/403), tidak perlu mencoba model lain
                    if (in_array($status, [400, 401, 403], true) && str_contains(strtolower($errMsg), 'api key')) {
                        break;
                    }

                    continue;
                }

                $rawText = (string) data_get($response->json(), 'candidates.0.content.parts.0.text', '');
                $cleanJson = trim(preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($rawText)));
                $parsed = json_decode($cleanJson, true);

                if (!is_array($parsed)) {
                    $lastError = "{$candidateModel}: Format JSON tidak valid";
                    continue;
                }

                return response()->json([
                    'mode' => 'ai',
                    'model' => $candidateModel,
                    'data' => $parsed,
                    'raw_text' => $cleanJson,
                ]);
            } catch (\Throwable $e) {
                $lastError = "{$candidateModel}: " . $e->getMessage();
                Log::warning('Holter AI scan exception', [
                    'model' => $candidateModel,
                    'error' => $e->getMessage(),
                ]);
                continue;
            }
        }

        return response()->json([
            'mode' => 'fallback',
            'message' => "AI Vision gagal ({$lastError}), beralih ke pembacaan lokal.",
        ]);
    }
}
