@extends('layouts.app')

@section('title', 'Tambah Holter ECG - Kardiologi RSPAD')
@section('page-title', 'Tambah Pemeriksaan BTL Holter ECG')

@section('content')
<form action="{{ route('kardiologi.holter.store') }}" method="POST">
    @csrf
    @include('kardiologi.holter._form', ['submitLabel' => 'Simpan Pemeriksaan'])
</form>
@endsection
