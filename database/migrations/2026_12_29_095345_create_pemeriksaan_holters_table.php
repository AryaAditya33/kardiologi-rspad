<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('pemeriksaan_holter', function (Blueprint $table) {
            $table->id();
            $table->string('reg_id')->nullable()->index();

            // Identitas & Info Pasien
            $table->string('no_rm', 30)->index();
            $table->string('nama_pasien');
            $table->date('tanggal_lahir');
            $table->enum('jenis_kelamin', ['L', 'P']);
            $table->decimal('berat_badan', 5, 1)->nullable();
            $table->decimal('tinggi_badan', 5, 1)->nullable();
            $table->enum('perokok', ['Tidak', 'Ya', 'Tidak Diketahui'])->default('Tidak Diketahui');
            $table->string('pacemaker', 50)->default('not present');
            $table->text('obat_rutin')->nullable();
            $table->string('alasan_pemeriksaan')->nullable();
            $table->text('riwayat_medis')->nullable();

            // Info Perekaman
            $table->dateTime('tanggal_tes');
            $table->dateTime('waktu_mulai');
            $table->dateTime('waktu_selesai');
            $table->string('durasi_rekam', 10)->nullable();
            $table->unsignedTinyInteger('jumlah_lead')->default(12);
            $table->unsignedTinyInteger('kualitas_sinyal')->default(100);
            $table->string('nama_teknisi')->nullable();
            $table->string('info_perangkat')->default('BTL CardioPoint / BTL-08 Holter');

            // 7 Grup Metrik Mesin BTL (JSON)
            $table->json('ringkasan_mesin')->nullable();

            // Narasi & Dokter
            $table->text('medical_findings')->nullable();
            $table->text('conclusion')->nullable();
            $table->text('suggestion')->nullable();
            $table->string('nama_dokter');
            $table->string('jabatan_dokter')->nullable();
            $table->string('sip_dokter')->nullable();

            $table->timestamps();
        });
    }


    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pemeriksaan_holters');
    }
};
