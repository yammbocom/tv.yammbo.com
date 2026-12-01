@extends('admin.layout')

@section('title', 'Editar anuncio')

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb"><a href="{{ route('panel.tv-ads.index') }}">App · Anuncios</a></p>
            <h1>Editar anuncio</h1>
            <p class="lead">Si subes otro video, el anterior se borra del servidor al guardar.</p>
        </div>
    </div>
@endsection

@section('content')
    <div class="card card-pad">
        @include('admin.tv-ads._form', ['action' => route('panel.tv-ads.update', $ad), 'method' => 'PUT', 'submit' => 'Guardar cambios'])
    </div>
@endsection
