<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\PanelHealth;
use Illuminate\View\View;

/**
 * Salud del sistema: comprobaciones baratas sobre lo que existe de verdad
 * (logs, caché, ficheros de versión, disco). Sin llamadas de red.
 */
class HealthController extends Controller
{
    public function index(): View
    {
        return view('admin.health.index', PanelHealth::all());
    }
}
