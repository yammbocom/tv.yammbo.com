<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Support\PanelLabels;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SubscriptionController extends Controller
{
    /** Valores reales de vendor_slug en la tabla (los que muestra el select). */
    private const VENDORS = ['stripe', 'promo', 'manual', 'trial'];

    public function index(Request $request): View
    {
        [$search, $status, $vendor] = $this->filters($request);

        $subscriptions = $this->filteredQuery($search, $status, $vendor)
            ->with(['user', 'plan'])
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $vendors = self::VENDORS;

        return view('admin.subscriptions.index', compact('subscriptions', 'search', 'status', 'vendor', 'vendors'));
    }

    /** CSV con los mismos filtros que el listado (sin ids de Stripe ni datos de pago). */
    public function export(Request $request): StreamedResponse
    {
        [$search, $status, $vendor] = $this->filters($request);
        $query = $this->filteredQuery($search, $status, $vendor)->with(['user', 'plan']);
        $tz = 'America/Managua';
        $fmt = fn ($v) => $v ? \Carbon\Carbon::parse($v)->timezone($tz)->format('d/m/Y H:i') : '';

        return response()->streamDownload(function () use ($query, $fmt) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM para que Excel lea UTF-8
            fputcsv($out, ['ID', 'Usuario', 'Email', 'Plan', 'Origen', 'Estado', 'Ciclo', 'Fin de prueba', 'Fin', 'Alta'], ',', '"', '');

            $query->chunkById(500, function ($chunk) use ($out, $fmt) {
                foreach ($chunk as $s) {
                    fputcsv($out, array_map([UserController::class, 'csvSafe'], [
                        $s->id,
                        $s->user->name ?? '',
                        $s->user->email ?? '',
                        $s->plan->name ?? '',
                        PanelLabels::text('vendor', $s->vendor_slug),
                        PanelLabels::text('status', $s->status),
                        PanelLabels::text('cycle', $s->cycle),
                        $fmt($s->trial_ends_at),
                        $s->ends_at ? $fmt($s->ends_at) : 'Sin fin',
                        $fmt($s->created_at),
                    ]), ',', '"', '');
                }
            });
            fclose($out);
        }, 'suscripciones-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0:string,1:string,2:string} búsqueda, estado (`active`|`cancelled`|crudo|vacío) y vendor */
    private function filters(Request $request): array
    {
        $vendor = (string) $request->query('vendor', '');

        return [
            trim((string) $request->query('q', '')),
            (string) $request->query('status', ''),
            in_array($vendor, self::VENDORS, true) ? $vendor : '',
        ];
    }

    private function filteredQuery(string $search, string $status, string $vendor)
    {
        return Subscription::query()
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('vendor_subscription_id', 'like', '%'.addcslashes($search, '%_\\').'%')
                        ->orWhere(fn ($w) => $w->where('billable_type', 'user')
                            ->whereIn('billable_id', fn ($u) => $u->select('id')->from('users')
                                ->where(fn ($x) => $x->where('email', 'like', '%'.addcslashes($search, '%_\\').'%')->orWhere('name', 'like', '%'.addcslashes($search, '%_\\').'%'))));
                });
            })
            ->when($status === 'active', fn ($q) => $q->whereIn('status', ['active', 'trialing']))
            ->when($status === 'cancelled', fn ($q) => $q->whereIn('status', ['cancelled', 'canceled', 'expired']))
            ->when(! in_array($status, ['', 'active', 'cancelled'], true), fn ($q) => $q->where('status', $status))
            ->when($vendor !== '', fn ($q) => $q->where('vendor_slug', $vendor));
    }

    public function cancel(Subscription $subscription): RedirectResponse
    {
        // NO se usa Subscription::cancel(): ese es el handler del webhook
        // `customer.subscription.deleted`, o sea, lo que corre cuando Stripe ya
        // dio por terminado el cobro, y por eso degrada el rol en el acto.
        // Aquí se replica lo que hace el propio usuario en
        // /mi-suscripcion/cancelar: marcar la baja conservando el rol y
        // `ends_at`, porque lo pagado sigue disfrutándose hasta esa fecha.
        //
        // Sin esto, cancelar la suscripción del único administrador (que es la
        // única de pago que hay) le quitaba el rol `admin` y cerraba de golpe
        // /panel y /admin, sin forma de recuperarlo salvo tocando la base.
        if ($subscription->user === null) {
            // El usuario está borrado: cancel() reventaría al sincronizar sus
            // roles, después de haber guardado ya el cambio de estado.
            return Redirect::route('panel.subscriptions.index')
                ->with('error', 'La suscripción #'.$subscription->id.' pertenece a un usuario eliminado.');
        }

        // De Stripe: se para el cobro allí primero (al final del período pagado).
        if ($subscription->vendor_slug === 'stripe') {
            $r = \App\Support\StripeCancel::atPeriodEnd($subscription);
            if (! $r['ok']) {
                return Redirect::route('panel.subscriptions.index')->with('error', 'Suscripción #'.$subscription->id.': '.$r['message']);
            }
            if ($r['ends_at']) {
                // Sigue activa hasta el fin del período; el webhook la cierra ese día.
                $subscription->ends_at = $r['ends_at'];
            } else {
                $subscription->status = 'cancelled';
            }
            $subscription->save();
            $subscription->user->clearUserCache();

            return Redirect::route('panel.subscriptions.index')->with('success', 'Suscripción #'.$subscription->id.': '.$r['message']);
        }

        // Manual o prueba: no hay cobro; se corta el acceso.
        $subscription->status = 'cancelled';
        $subscription->save();

        $subscription->user->clearUserCache();

        return Redirect::route('panel.subscriptions.index')
            ->with('success', 'Suscripción #'.$subscription->id.' cancelada: el acceso se corta ya (no tenía cobro en Stripe).');
    }
}
