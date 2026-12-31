<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Holter ECG - {{ $holter->nama_pasien }} ({{ $holter->no_rm }})</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 8mm 10mm;
        }
        * { box-sizing: border-box; }
        body {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 9.5px;
            color: #1f2937;
            background: #e5e7eb;
            margin: 0;
            padding: 16px 0;
        }
        .toolbar {
            width: 210mm;
            margin: 0 auto 12px auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .btn {
            padding: 7px 14px;
            font-size: 12px;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            text-decoration: none;
            font-weight: 600;
        }
        .btn-back { background: #ffffff; color: #334155; border: 1px solid #cbd5e1; }
        .btn-print { background: linear-gradient(135deg, #0f2e22, #14532d, #1e5c40); color: #ffffff; }

        .sheet {
            width: 210mm;
            min-height: 297mm;
            margin: 0 auto;
            background: #ffffff;
            padding: 8mm 10mm 7mm 10mm;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.12);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }
        .sheet-body {
            flex: 1;
            display: flex;
            flex-direction: column;
        }

        /* ===== HEADER ATAS (Logo BTL + Identitas + Box RSPAD) ===== */
        .btl-header {
            display: flex;
            justify-content: space-between;
            align-items: stretch;
            gap: 10px;
            margin-bottom: 8px;
        }
        .btl-header-left {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            flex: 1;
            min-width: 0;
        }
        .btl-logo-wrap {
            width: 72px;
            height: 44px;
            flex-shrink: 0;
            margin-top: 1px;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .btl-logo {
            width: 100%;
            height: 100%;
            object-fit: contain;
            transform: scale(1.55);
            display: block;
        }
        .patient-name {
            font-size: 13px;
            font-weight: 700;
            color: #111827;
            letter-spacing: 0.2px;
            line-height: 1.2;
            margin-bottom: 2px;
            text-transform: uppercase;
        }
        .header-meta {
            font-size: 8.8px;
            color: #374151;
            line-height: 1.38;
        }
        .header-meta .test-type {
            font-size: 9.2px;
            color: #111827;
        }
        .hospital-box {
            width: 33%;
            border: 1px solid #cbd5e1;
            padding: 5px 8px;
            font-size: 9.2px;
            color: #1f2937;
            font-weight: 500;
            display: flex;
            align-items: flex-start;
        }

        /* ===== GRID 3x2 FIELDSET ALA BTL ===== */
        .btl-grid-3 {
            display: grid;
            grid-template-columns: 1fr 1fr 1fr;
            gap: 6px;
            margin-bottom: 7px;
        }
        .btl-fieldset {
            position: relative;
            border: 1px solid #cbd5e1;
            padding: 9px 7px 6px 7px;
            min-height: 22mm;
        }
        .btl-fieldset.clinical-box {
            min-height: 24mm;
            padding-top: 10px;
        }
        .btl-legend {
            position: absolute;
            top: -6px;
            left: 7px;
            background: #ffffff;
            padding: 0 4px;
            font-size: 9.2px;
            font-weight: 700;
            color: #374151;
            line-height: 1;
        }

        table.info-tbl {
            width: 100%;
            border-collapse: collapse;
        }
        table.info-tbl td {
            padding: 1px 2px;
            font-size: 8.6px;
            vertical-align: top;
            line-height: 1.32;
        }
        table.info-tbl td.lbl {
            width: 44%;
            color: #4b5563;
            white-space: nowrap;
        }
        table.info-tbl td.val {
            color: #111827;
            word-break: break-word;
        }
        .clinical-text {
            font-size: 9px;
            color: #111827;
            line-height: 1.4;
            white-space: pre-line;
            word-break: break-word;
        }

        /* ===== KOTAK CONCLUSION (2 KOLOM METRIK MESIN BTL) ===== */
        .conclusion-frame {
            position: relative;
            border: 1px solid #cbd5e1;
            padding: 10px 8px 8px 8px;
            margin-top: 4px;
            margin-bottom: 8px;
        }
        .metrics-columns {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            align-items: start;
        }
        .btl-card {
            border: 1px solid #cbd5e1;
            margin-bottom: 7px;
        }
        .btl-card:last-child {
            margin-bottom: 0;
        }
        .btl-card-head {
            background: #e5e7eb;
            border-bottom: 1px solid #cbd5e1;
            text-align: center;
            font-size: 8.8px;
            font-weight: 700;
            color: #374151;
            padding: 2px 6px;
        }
        .btl-card-body {
            padding: 4px 6px;
        }

        table.m-tbl {
            width: 100%;
            border-collapse: collapse;
        }
        table.m-tbl td {
            padding: 1.4px 2px;
            font-size: 8.6px;
            vertical-align: middle;
            line-height: 1.32;
        }
        table.m-tbl tr.gap td {
            padding-top: 6px;
        }
        table.m-tbl td.mk {
            color: #374151;
            width: 44%;
        }
        table.m-tbl td.mv {
            text-align: right;
            color: #111827;
            width: 32%;
            white-space: nowrap;
        }
        table.m-tbl td.me {
            text-align: left;
            padding-left: 8px;
            color: #374151;
            width: 24%;
            white-space: nowrap;
        }
        table.m-tbl td.mv-wide {
            text-align: center;
            color: #111827;
            width: 56%;
            white-space: nowrap;
        }
        .bold {
            font-weight: 700;
            color: #111827;
        }

        /* ===== BLOK STEMPEL / TANDA TANGAN DOKTER DI KANAN BAWAH TABEL SVE ===== */
        .doctor-stamp-wrap {
            margin-top: 10px;
            padding: 6px 4px 2px 4px;
            text-align: center;
            font-size: 8.6px;
            line-height: 1.42;
            color: #1f2937;
        }
        .doctor-stamp-space {
            height: 10mm;
        }
        .doctor-stamp-name {
            font-weight: 700;
            color: #111827;
            font-size: 8.9px;
        }
        .doctor-stamp-sip {
            font-size: 8.1px;
            color: #374151;
        }

        /* ===== MEDICAL FINDINGS + CONCLUSION + SUGGESTION (KOTAK BORDER PENUH) ===== */
        .findings-frame {
            position: relative;
            border: 1px solid #cbd5e1;
            padding: 11px 9px 8px 9px;
            margin-top: 2px;
            flex-grow: 1;
            min-height: 46mm;
            display: grid;
            grid-template-columns: 1.05fr 0.95fr;
            gap: 14px;
        }
        .findings-frame.findings-single {
            grid-template-columns: 1fr;
        }
        .findings-frame .btl-legend {
            left: 7px;
        }
        .narrative-title {
            font-size: 9px;
            font-weight: 700;
            color: #111827;
            margin-bottom: 2px;
        }
        .narrative-block {
            margin-bottom: 9px;
        }
        .narrative-block:last-child {
            margin-bottom: 0;
        }
        .narrative-text {
            font-size: 9px;
            color: #111827;
            line-height: 1.45;
            white-space: pre-line;
            word-break: break-word;
        }

        /* ===== FOOTER BTL ===== */
        .btl-footer {
            margin-top: 6px;
            padding-top: 4px;
            border-top: 1px solid #cbd5e1;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 8.2px;
            color: #4b5563;
        }

        @media print {
            body { background: #ffffff; padding: 0; }
            .toolbar { display: none; }
            .sheet {
                width: 100%;
                min-height: 280mm;
                box-shadow: none;
                padding: 0;
                margin: 0;
            }
        }
    </style>
</head>
<body>
    @php
        $fmtSigma = function (?string $val): string {
            if ($val === null || trim($val) === '' || trim($val) === '-') {
                return '-';
            }
            if (str_contains($val, 'Σ')) {
                return $val;
            }
            // Konversi format "0 / 0 beats" -> "0 Σ 0 beats" seperti tampilan asli BTL
            if (preg_match('/^(\d+)\s*\/\s*(\d+)(?:\s*beats?)?$/i', trim($val), $m)) {
                return "{$m[1]} Σ {$m[2]} beats";
            }
            return $val;
        };

        $fmtPctParen = function (?string $val): string {
            if ($val === null || trim($val) === '') {
                return '';
            }
            $clean = trim($val, " ()\t\n\r");
            return "( {$clean} )";
        };
    @endphp

    {{-- Toolbar disembunyikan saat dibuka di dalam modal (?preview=1) --}}
    @unless(request()->boolean('preview'))
        <div class="toolbar">
            <a href="{{ route('kardiologi.holter.index') }}" class="btn btn-back">&larr; Kembali ke Daftar</a>
            <button onclick="window.print()" class="btn btn-print">Cetak / Simpan PDF (A4)</button>
        </div>
    @endunless

    <div class="sheet">
        <div class="sheet-body">
            {{-- 1. HEADER ATAS: LOGO BTL + IDENTITAS PASIEN + BOX RSPAD --}}
            <div class="btl-header">
                <div class="btl-header-left">
                    {{-- Logo Resmi BTL --}}
                    <div class="btl-logo-wrap">
                        <img src="{{ asset('images/BTL_LOGO_color_RGB_Blue_Logo.png') }}"
                             alt="Logo BTL"
                             class="btl-logo">
                    </div>

                    <div>
                        <div class="patient-name">{{ $holter->nama_pasien }}</div>
                        <div class="header-meta">
                            ID: {{ $holter->no_rm }}, Born: {{ $holter->tanggal_lahir->format('d/m/Y') }} ({{ $holter->jenis_kelamin === 'L' ? 'Male' : 'Female' }} {{ $holter->umur }})<br>
                            Test Date: {{ $holter->tanggal_tes->format('d/m/Y H:i:s') }}, PCM: {{ $holter->pacemaker ?: 'not present' }}<br>
                            <span class="test-type">Test type: <strong>Holter ECG</strong></span>
                        </div>
                    </div>
                </div>

                <div class="hospital-box">
                    RSPAD Gatot Soebroto
                </div>
            </div>

            {{-- 2. BARIS 1: PATIENT INFO | RECORDING INFO | OPERATING STAFF --}}
            <div class="btl-grid-3">
                <div class="btl-fieldset">
                    <span class="btl-legend">Patient Info</span>
                    <table class="info-tbl">
                        <tr>
                            <td class="lbl">Sex:</td>
                            <td class="val">{{ $holter->jenis_kelamin === 'L' ? 'Male' : 'Female' }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">Weight:</td>
                            <td class="val">{{ $holter->berat_badan ? $holter->berat_badan . ' kg' : '' }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">Height:</td>
                            <td class="val">{{ $holter->tinggi_badan ? $holter->tinggi_badan . ' cm' : '' }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">Smoker:</td>
                            <td class="val">{{ $holter->perokok && $holter->perokok !== 'Tidak Diketahui' ? ($holter->perokok === 'Ya' ? 'Yes' : 'No') : '' }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">Pacemaker:</td>
                            <td class="val">{{ $holter->pacemaker ?: 'not present' }}</td>
                        </tr>
                    </table>
                </div>

                <div class="btl-fieldset">
                    <span class="btl-legend">Recording Info</span>
                    <table class="info-tbl">
                        <tr>
                            <td class="lbl">Start:</td>
                            <td class="val">{{ $holter->waktu_mulai->format('d/m/Y, H:i') }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">End:</td>
                            <td class="val">{{ $holter->waktu_selesai->format('d/m/Y, H:i') }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">Duration:</td>
                            <td class="val">{{ $holter->durasi_rekam ?: '-' }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">Leads:</td>
                            <td class="val">{{ $holter->jumlah_lead }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">Signal Quality:</td>
                            <td class="val">{{ $holter->kualitas_sinyal }}%</td>
                        </tr>
                    </table>
                </div>

                <div class="btl-fieldset">
                    <span class="btl-legend">Operating staff</span>
                    <table class="info-tbl">
                        <tr>
                            <td class="lbl">Physician:</td>
                            <td class="val">{{ $holter->nama_dokter ?: 'BTL' }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">Technician:</td>
                            <td class="val">{{ $holter->nama_teknisi ?: '' }}</td>
                        </tr>
                    </table>
                </div>
            </div>

            {{-- 3. BARIS 2: MEDICATIONS | REASON FOR ADMISSION | MEDICAL HISTORY --}}
            <div class="btl-grid-3">
                <div class="btl-fieldset clinical-box">
                    <span class="btl-legend">Medications</span>
                    <div class="clinical-text">{{ $holter->obat_rutin ?: '' }}</div>
                </div>

                <div class="btl-fieldset clinical-box">
                    <span class="btl-legend">Reason for admission</span>
                    <div class="clinical-text">{{ $holter->alasan_pemeriksaan ?: '' }}</div>
                </div>

                <div class="btl-fieldset clinical-box">
                    <span class="btl-legend">Medical history</span>
                    <div class="clinical-text">{{ $holter->riwayat_medis ?: '' }}</div>
                </div>
            </div>

            {{-- 4. CONCLUSION FRAME (2 KOLOM METRIK MESIN BTL) --}}
            <div class="conclusion-frame">
                <span class="btl-legend">Conclusion</span>

                <div class="metrics-columns">
                    {{-- KOLOM KIRI: Heart Rate, Pauses, AF, Bradycardia, ST --}}
                    <div>
                        <div class="btl-card">
                            <div class="btl-card-head">Heart Rate</div>
                            <div class="btl-card-body">
                                <table class="m-tbl">
                                    <tr>
                                        <td class="mk">Beats total</td>
                                        <td class="mv">{{ $metrik['hr']['beats_total'] ?: '-' }}</td>
                                        <td class="me">( {{ $metrik['hr']['paced_pct'] ?: '0%' }} paced )</td>
                                    </tr>
                                    <tr>
                                        <td class="mk">HR max / min</td>
                                        <td class="mv bold">
                                            @if($metrik['hr']['hr_max'] || $metrik['hr']['hr_min'])
                                                {{ $metrik['hr']['hr_max'] ?? '-' }} / {{ $metrik['hr']['hr_min'] ?? '-' }} bpm
                                            @else
                                                -
                                            @endif
                                        </td>
                                        <td class="me"></td>
                                    </tr>
                                    <tr>
                                        <td class="mk">HR Avg</td>
                                        <td class="mv bold">
                                            {{ $metrik['hr']['hr_avg'] ? 'Ø ' . $metrik['hr']['hr_avg'] . ' bpm' : '-' }}
                                        </td>
                                        <td class="me"></td>
                                    </tr>
                                    <tr class="gap">
                                        <td class="mk">Sinus HR Max / Min</td>
                                        <td class="mv">
                                            @if($metrik['hr']['sinus_max'] || $metrik['hr']['sinus_min'])
                                                {{ $metrik['hr']['sinus_max'] ?? '-' }} / {{ $metrik['hr']['sinus_min'] ?? '-' }} bpm
                                            @else
                                                -
                                            @endif
                                        </td>
                                        <td class="me"></td>
                                    </tr>
                                    <tr>
                                        <td class="mk">HR Avg (Awake/Sleep)</td>
                                        <td class="mv">
                                            @if($metrik['hr']['avg_awake'] || $metrik['hr']['avg_sleep'])
                                                {{ $metrik['hr']['avg_awake'] ?? '-' }} / {{ $metrik['hr']['avg_sleep'] ?? '-' }} bpm
                                            @else
                                                -
                                            @endif
                                        </td>
                                        <td class="me"></td>
                                    </tr>
                                    <tr>
                                        <td class="mk">Circadian index</td>
                                        <td class="mv">{{ $metrik['hr']['circadian_index'] ?: '-' }}</td>
                                        <td class="me"></td>
                                    </tr>
                                    <tr>
                                        <td class="mk">Tachy / Brady</td>
                                        <td class="mv">
                                            @if($metrik['hr']['tachy_pct'] || $metrik['hr']['brady_pct'])
                                                {{ $metrik['hr']['tachy_pct'] ?? '-' }} / {{ $metrik['hr']['brady_pct'] ?? '-' }}
                                            @else
                                                -
                                            @endif
                                        </td>
                                        <td class="me"></td>
                                    </tr>
                                </table>
                            </div>
                        </div>

                        <div class="btl-card">
                            <div class="btl-card-head">Pauses</div>
                            <div class="btl-card-body">
                                <table class="m-tbl">
                                    <tr>
                                        <td class="mk">RR Max</td>
                                        <td class="mv bold">{{ $metrik['pauses']['rr_max_ms'] ? $metrik['pauses']['rr_max_ms'] . ' ms' : '-' }}</td>
                                        <td class="me"></td>
                                    </tr>
                                    <tr>
                                        <td class="mk">Pauses (&gt;2000ms)</td>
                                        <td class="mv bold">{{ $metrik['pauses']['pauses_gt_2000ms'] ?? '0' }}</td>
                                        <td class="me"></td>
                                    </tr>
                                </table>
                            </div>
                        </div>

                        <div class="btl-card">
                            <div class="btl-card-head">Atrial fibrilation / Flutter</div>
                            <div class="btl-card-body">
                                <table class="m-tbl">
                                    <tr>
                                        <td class="mk">AF Total</td>
                                        <td class="mv">{{ $metrik['af']['af_total'] ?: '-' }}</td>
                                        <td class="me"></td>
                                    </tr>
                                    <tr>
                                        <td class="mk">AF HR Max</td>
                                        <td class="mv">{{ ($metrik['af']['af_hr_max'] !== null && $metrik['af']['af_hr_max'] !== '') ? $metrik['af']['af_hr_max'] . ' bpm' : '0 bpm' }}</td>
                                        <td class="me"></td>
                                    </tr>
                                    <tr>
                                        <td class="mk">AF Longest</td>
                                        <td class="mv">{{ $metrik['af']['af_longest'] ?: '-' }}</td>
                                        <td class="me"></td>
                                    </tr>
                                </table>
                            </div>
                        </div>

                        <div class="btl-card">
                            <div class="btl-card-head">Bradycardia</div>
                            <div class="btl-card-body">
                                <table class="m-tbl">
                                    <tr>
                                        <td class="mk">Slowest</td>
                                        <td class="mv">{{ $metrik['bradycardia']['slowest_bpm'] ? 'Ø ' . $metrik['bradycardia']['slowest_bpm'] . ' bpm' : '-' }}</td>
                                        <td class="me">{{ $metrik['bradycardia']['slowest_time'] ?? '' }}</td>
                                    </tr>
                                    <tr>
                                        <td class="mk">Longest</td>
                                        <td class="mv">{{ $metrik['bradycardia']['longest_bpm'] ? 'Ø ' . $metrik['bradycardia']['longest_bpm'] . ' bpm' : '-' }}</td>
                                        <td class="me">{{ $metrik['bradycardia']['longest_duration'] ?? '' }}</td>
                                    </tr>
                                </table>
                            </div>
                        </div>

                        <div class="btl-card">
                            <div class="btl-card-head">ST</div>
                            <div class="btl-card-body">
                                <table class="m-tbl">
                                    <tr>
                                        <td class="mk">ST Elevation Max</td>
                                        <td class="mv">{{ $metrik['st']['elevation_max_mv'] ? $metrik['st']['elevation_max_mv'] . ' mV' : '-' }}</td>
                                        <td class="me">{{ $metrik['st']['elevation_lead'] ?? '' }}</td>
                                    </tr>
                                    <tr>
                                        <td class="mk">ST Depression Max</td>
                                        <td class="mv">{{ $metrik['st']['depression_max_mv'] ? $metrik['st']['depression_max_mv'] . ' mV' : '-' }}</td>
                                        <td class="me">{{ $metrik['st']['depression_lead'] ?? '' }}</td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                    </div>

                    {{-- KOLOM KANAN: Ventricular Ectopy, Supraventricular Ectopy, & Stempel Dokter --}}
                    <div>
                        <div class="btl-card">
                            <div class="btl-card-head">Ventricular Ectopy</div>
                            <div class="btl-card-body">
                                <table class="m-tbl">
                                    <tr>
                                        <td class="mk">V Total</td>
                                        <td class="mv">{{ $metrik['ve']['v_total'] ?: '-' }}</td>
                                        <td class="me">{{ $fmtPctParen($metrik['ve']['v_total_pct'] ?? null) }}</td>
                                    </tr>
                                    <tr>
                                        <td class="mk">V / Hour Max</td>
                                        <td class="mv">{{ $metrik['ve']['v_hour_max'] ?: '-' }}</td>
                                        <td class="me">{{ $metrik['ve']['v_hour_max'] ? 'per hour' : '' }}</td>
                                    </tr>
                                    <tr class="gap">
                                        <td class="mk">V Tach Episodes</td>
                                        <td class="mv-wide" colspan="2">{{ $metrik['ve']['vtach_episodes'] ?: '-' }}</td>
                                    </tr>
                                    <tr>
                                        <td class="mk">V Tach Fastest</td>
                                        <td class="mv-wide" colspan="2">{{ $metrik['ve']['vtach_fastest'] ?: '-' }}</td>
                                    </tr>
                                    <tr>
                                        <td class="mk">V Sequence Longest</td>
                                        <td class="mv-wide" colspan="2">{{ $metrik['ve']['v_seq_longest'] ?: '-' }}</td>
                                    </tr>
                                    <tr class="gap">
                                        <td class="mk">Triplets / Runs</td>
                                        <td class="mv-wide" colspan="2">{{ $fmtSigma($metrik['ve']['triplets_runs'] ?? null) }}</td>
                                    </tr>
                                    <tr>
                                        <td class="mk">Couplets</td>
                                        <td class="mv-wide" colspan="2">{{ $fmtSigma($metrik['ve']['couplets'] ?? null) }}</td>
                                    </tr>
                                    <tr>
                                        <td class="mk">Bigeminy</td>
                                        <td class="mv-wide" colspan="2">
                                            @if(($metrik['ve']['bigeminy_ep'] !== null && $metrik['ve']['bigeminy_ep'] !== '') || ($metrik['ve']['bigeminy_beats'] !== null && $metrik['ve']['bigeminy_beats'] !== ''))
                                                {{ $metrik['ve']['bigeminy_ep'] ?? 0 }} Σ {{ $metrik['ve']['bigeminy_beats'] ?? 0 }} beats
                                            @else
                                                -
                                            @endif
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="mk">Trigeminy</td>
                                        <td class="mv-wide" colspan="2">
                                            @if(($metrik['ve']['trigeminy_ep'] !== null && $metrik['ve']['trigeminy_ep'] !== '') || ($metrik['ve']['trigeminy_beats'] !== null && $metrik['ve']['trigeminy_beats'] !== ''))
                                                {{ $metrik['ve']['trigeminy_ep'] ?? 0 }} Σ {{ $metrik['ve']['trigeminy_beats'] ?? 0 }} beats
                                            @else
                                                -
                                            @endif
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </div>

                        <div class="btl-card">
                            <div class="btl-card-head">Supraventricular Ectopy</div>
                            <div class="btl-card-body">
                                <table class="m-tbl">
                                    <tr>
                                        <td class="mk">S All</td>
                                        <td class="mv">{{ $metrik['sve']['s_all'] !== null && $metrik['sve']['s_all'] !== '' ? $metrik['sve']['s_all'] : '-' }}</td>
                                        <td class="me">{{ $fmtPctParen($metrik['sve']['s_all_pct'] ?? null) }}</td>
                                    </tr>
                                    <tr class="gap">
                                        <td class="mk">SV Tach Episodes</td>
                                        <td class="mv-wide" colspan="2">{{ $metrik['sve']['svtach_episodes'] ?: '-' }}</td>
                                    </tr>
                                    <tr>
                                        <td class="mk">SV Tach Fastest</td>
                                        <td class="mv-wide" colspan="2">{{ $metrik['sve']['svtach_fastest'] ?: '-' }}</td>
                                    </tr>
                                    <tr>
                                        <td class="mk">S Sequence Longest</td>
                                        <td class="mv-wide" colspan="2">{{ $metrik['sve']['s_seq_longest'] ?: '-' }}</td>
                                    </tr>
                                    <tr class="gap">
                                        <td class="mk">Triplets / Runs</td>
                                        <td class="mv-wide" colspan="2">{{ $fmtSigma($metrik['sve']['triplets_runs'] ?? null) }}</td>
                                    </tr>
                                    <tr>
                                        <td class="mk">Couplets</td>
                                        <td class="mv-wide" colspan="2">{{ $fmtSigma($metrik['sve']['couplets'] ?? null) }}</td>
                                    </tr>
                                </table>
                            </div>
                        </div>

                        {{-- Stempel & Validasi Dokter Pemeriksa (sesuai posisi kertas RSPAD) --}}
                        <div class="doctor-stamp-wrap">
                            <div class="doctor-stamp-space"></div>
                            <div class="doctor-stamp-name">{{ $holter->nama_dokter }}</div>
                            @if($holter->jabatan_dokter)
                                <div>{{ $holter->jabatan_dokter }}</div>
                            @endif
                            @if($holter->sip_dokter)
                                <div class="doctor-stamp-sip">{{ $holter->sip_dokter }}</div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            {{-- 5. MEDICAL FINDINGS (FLEKSIBEL: 1 KOLOM PENUH JIKA TANPA CONCLUSION/SUGGESTION, 2 KOLOM JIKA ADA) --}}
            @php
                $hasConclusion = filled(trim((string) ($holter->conclusion ?? '')));
                $hasSuggestion = filled(trim((string) ($holter->suggestion ?? '')));
                $hasRightNotes = $hasConclusion || $hasSuggestion;
            @endphp
            <div class="findings-frame {{ $hasRightNotes ? '' : 'findings-single' }}">
                <span class="btl-legend">Medical Findings</span>

                <div>
                    <div class="narrative-text">{{ $holter->medical_findings ?: '-' }}</div>
                </div>

                @if($hasRightNotes)
                    <div>
                        @if($hasConclusion)
                            <div class="narrative-block">
                                <div class="narrative-title">Conclusion :</div>
                                <div class="narrative-text">{{ $holter->conclusion }}</div>
                            </div>
                        @endif

                        @if($hasSuggestion)
                            <div class="narrative-block">
                                <div class="narrative-title">Suggestion :</div>
                                <div class="narrative-text">{{ $holter->suggestion }}</div>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        </div>

        {{-- 6. FOOTER BTL --}}
        <div class="btl-footer">
            <span>{{ $holter->info_perangkat ?: 'BTL CardioPoint 2.42.604.0, BTL-08 Holter' }}</span>
            <span>Holter Examination</span>
            <span>Page: 1</span>
        </div>
    </div>

    {{-- Pengaman tambahan jika dimuat dalam iframe tanpa ?preview=1 --}}
    <script>
        if (window.self !== window.top) {
            document.querySelector('.toolbar')?.remove();
        }
    </script>
</body>
</html>
