@extends('admin.layout')

@section('title', 'Editar novedad')

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb"><a href="{{ route('panel.tv-news.index') }}">App · Novedades</a></p>
            <h1>Editar novedad</h1>
            <p class="lead">Los cambios se ven en la campana de la app de TV en cuanto guardes.</p>
        </div>
    </div>
@endsection

@section('content')
    <div class="card card-pad">
        @include('admin.tv-news._form', ['action' => route('panel.tv-news.update', $news), 'method' => 'PUT', 'submit' => 'Guardar cambios'])
    </div>
@endsection
