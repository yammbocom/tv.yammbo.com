@extends('admin.layout')

@section('title', 'Editar plan')

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb"><a href="{{ route('panel.plans.index') }}">Dinero · Planes</a></p>
            <h1>Editar plan {{ $plan->name }}</h1>
            <p class="lead">Cambia el nombre, los precios que se muestran y el rol que recibe quien lo contrata.</p>
        </div>
    </div>
@endsection

@section('content')
    <div class="card card-pad">
        <form method="POST" action="{{ route('panel.plans.update', $plan) }}" class="form">
            @csrf
            @method('PUT')

            <div class="form-grid" style="align-items:start">
                <div class="field">
                    <label for="name">Nombre</label>
                    <input type="text" id="name" name="name" class="input" value="{{ old('name', $plan->name) }}" required>
                </div>

                <div class="field">
                    <label for="role_id">Rol asociado</label>
                    <select id="role_id" name="role_id" class="select" required>
                        @foreach($roles as $role)
                            <option value="{{ $role->id }}" @selected(old('role_id', $plan->role_id) == $role->id)>{{ $role->name }}</option>
                        @endforeach
                    </select>
                    <p class="help">El rol que se asigna al usuario al contratar este plan.</p>
                </div>

                <div class="field full">
                    <label for="description">Descripción</label>
                    <textarea id="description" name="description" class="textarea" rows="3">{{ old('description', $plan->description) }}</textarea>
                </div>

                <div class="field">
                    <label for="monthly_price">Precio mensual (USD)</label>
                    <input type="text" id="monthly_price" name="monthly_price" class="input" value="{{ old('monthly_price', $plan->monthly_price) }}">
                </div>

                <div class="field">
                    <label for="yearly_price">Precio anual (USD)</label>
                    <input type="text" id="yearly_price" name="yearly_price" class="input" value="{{ old('yearly_price', $plan->yearly_price) }}">
                    <p class="help">Solo cambia lo que se muestra: el cobro lo marcan los Price IDs de Stripe.</p>
                </div>

                <div class="field">
                    <label for="monthly_price_id">Price ID mensual (Stripe)</label>
                    <input type="text" id="monthly_price_id" name="monthly_price_id" class="input mono" value="{{ old('monthly_price_id', $plan->monthly_price_id) }}">
                </div>

                <div class="field">
                    <label for="yearly_price_id">Price ID anual (Stripe)</label>
                    <input type="text" id="yearly_price_id" name="yearly_price_id" class="input mono" value="{{ old('yearly_price_id', $plan->yearly_price_id) }}">
                </div>

                <div class="field">
                    <label for="sort_order">Orden</label>
                    <input type="number" id="sort_order" name="sort_order" class="input" value="{{ old('sort_order', $plan->sort_order) }}">
                    <p class="help">Los números menores salen primero.</p>
                </div>

                <div class="field">
                    <span class="label">Visibilidad</span>
                    <label class="check"><input type="checkbox" id="active" name="active" value="1" @checked(old('active', $plan->active))> Plan activo (visible en /pricing)</label>
                </div>
            </div>

            <div class="form-actions">
                <a href="{{ route('panel.plans.index') }}" class="btn btn-ghost">Cancelar</a>
                <button type="submit" class="btn btn-primary">Guardar cambios</button>
            </div>
        </form>
    </div>
@endsection
