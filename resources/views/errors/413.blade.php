@extends('errors.layout')

@section('code', '413')
@section('icon', 'triangle-alert')
@section('title', 'Ukuran Berkas Terlalu Besar')
@section('message', 'Ukuran berkas atau data yang dikirim melebihi batas maksimal server. Perkecil ukuran berkas lalu coba lagi.')
@section('actions')
    <a href="{{ url()->previous() }}" class="inline-flex items-center justify-center rounded-control bg-primary px-5 py-3 text-sm font-semibold text-white hover:bg-primary/90">Kembali ke halaman sebelumnya</a>
@endsection
