@extends('layouts.app')

@section('title', 'Edit Holter ECG - Kardiologi RSPAD')
@section('page-title', 'Edit Pemeriksaan BTL Holter ECG')

@section('content')
<form action="{{ route('kardiologi.holter.update', $holter) }}" method="POST">
    @csrf
    @method('PUT')
    @include('kardiologi.holter._form', ['submitLabel' => 'Update Pemeriksaan'])
</form>
@endsection
