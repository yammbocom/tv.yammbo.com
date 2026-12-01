<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\PushLog;
use App\Models\Subscription;
use App\Models\User;
use App\Support\PanelStats;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Portada del panel: números de un vistazo + lo último que ha pasado en la app.
 */
class DashboardController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        // ?fresh=1 salta la caché de 120 s de las estadísticas y vuelve a la portada limpia.
        if ($request->boolean('fresh')) {
            PanelStats::overview(true);

            return redirect()->route('panel.dashboard');
        }

        $stats = [
            'users' => User::count(),
            // Misma regla que la app: activa y sin caducar.
            'active_subscriptions' => Subscription::whereIn('status', ['active', 'trialing'])
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->count(),
            'active_plans' => Plan::where('active', true)->count(),
            'push_sent' => PushLog::count(),
        ];

        $recentUsers = User::latest()->take(5)->get();

        $recentSubscriptions = Subscription::with(['user', 'plan'])
            ->latest()
            ->take(5)
            ->get();

        $insights = PanelStats::overview();

        return view('admin.dashboard', compact('stats', 'recentUsers', 'recentSubscriptions', 'insights'));
    }
}
