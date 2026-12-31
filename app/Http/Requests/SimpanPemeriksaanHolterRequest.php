<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SimpanPemeriksaanHolterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reg_id' => ['nullable', 'string', 'max:50'],
            'no_rm' => ['required', 'string', 'max:30'],
            'nama_pasien' => ['required', 'string', 'max:255'],
            'tanggal_lahir' => ['required', 'date'],
            'jenis_kelamin' => ['required', 'in:L,P'],
            'berat_badan' => ['nullable', 'numeric', 'between:1,300'],
            'tinggi_badan' => ['nullable', 'numeric', 'between:30,250'],
            'perokok' => ['nullable', 'in:Tidak,Ya,Tidak Diketahui'],
            'pacemaker' => ['nullable', 'string', 'max:50'],
            'obat_rutin' => ['nullable', 'string'],
            'alasan_pemeriksaan' => ['nullable', 'string', 'max:255'],
            'riwayat_medis' => ['nullable', 'string'],

            'tanggal_tes' => ['required', 'date'],
            'waktu_mulai' => ['required', 'date'],
            'waktu_selesai' => ['required', 'date', 'after:waktu_mulai'],
            'jumlah_lead' => ['required', 'integer', 'between:1,15'],
            'kualitas_sinyal' => ['required', 'integer', 'between:0,100'],
            'nama_teknisi' => ['nullable', 'string', 'max:255'],
            'info_perangkat' => ['nullable', 'string', 'max:255'],

            'ringkasan_mesin' => ['nullable', 'array'],

            'medical_findings' => ['nullable', 'string'],
            'conclusion' => ['nullable', 'string'],
            'suggestion' => ['nullable', 'string'],

            'dokter_id' => ['nullable', 'integer', 'exists:dokter,id'],
            'nama_dokter' => ['required', 'string', 'max:255'],
            'jabatan_dokter' => ['nullable', 'string', 'max:255'],
            'sip_dokter' => ['nullable', 'string', 'max:150'],
        ];
    }

    public function messages(): array
    {
        return [
            'waktu_selesai.after' => 'Waktu selesai perekaman harus lebih besar dari waktu mulai.',
        ];
    }
}
