<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UserController extends Controller
{
    /** Chips del listado: clave => etiqueta. */
    private const FILTERS = [
        '' => 'Todos',
        'pagando' => 'Pagando',
        'promo' => 'Promoción',
        'sin' => 'Sin suscripción',
        'sinnombre' => 'Sin nombre',
    ];

    public function index(Request $request): View
    {
        [$search, $filter] = $this->filters($request);

        $users = $this->filteredQuery($search, $filter)
            ->with('roles')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $ids = $users->pluck('id')->all();
        $meta = \App\Support\PanelStats::usersMeta($ids);
        $subs = $this->currentSubs($ids);
        $filters = self::FILTERS;

        return view('admin.users.index', compact('users', 'search', 'filter', 'filters', 'meta', 'subs'));
    }

    /** CSV con los mismos filtros que el listado (sin datos sensibles). */
    public function export(Request $request): StreamedResponse
    {
        [$search, $filter] = $this->filters($request);
        $query = $this->filteredQuery($search, $filter)->with('roles');
        $tz = 'America/Managua';
        $fmt = fn ($v) => $v ? \Carbon\Carbon::parse($v)->timezone($tz)->format('d/m/Y H:i') : '';

        return response()->streamDownload(function () use ($query, $fmt) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM para que Excel lea UTF-8
            fputcsv($out, ['ID', 'Nombre', 'Email', 'Rol', 'Suscripción', 'Estado', 'Ciclo', 'Fin de suscripción', 'Aparatos activos', 'Última actividad', 'Alta'], ',', '"', '');

            $query->chunkById(500, function ($chunk) use ($out, $fmt) {
                $ids = $chunk->pluck('id')->all();
                $meta = \App\Support\PanelStats::usersMeta($ids);
                $subs = $this->currentSubs($ids);
                foreach ($chunk as $u) {
                    $s = $subs[$u->id] ?? null;
                    $m = $meta[$u->id] ?? null;
                    fputcsv($out, array_map([self::class, 'csvSafe'], [
                        $u->id,
                        $u->name,
                        $u->email,
                        $u->roles->pluck('name')->implode(', '),
                        $s ? \App\Support\PanelLabels::text('vendor', $s->vendor_slug) : 'Sin suscripción',
                        $s ? \App\Support\PanelLabels::text('status', $s->status) : '',
                        $s ? \App\Support\PanelLabels::text('cycle', $s->cycle) : '',
                        $s ? ($s->ends_at ? $fmt($s->ends_at) : 'Sin fin') : '',
                        $m ? $m['devices'] : 0,
                        $m ? $fmt($m['last_seen']) : '',
                        $fmt($u->created_at),
                    ]), ',', '"', '');
                }
            });
            fclose($out);
        }, 'usuarios-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0:string,1:string} búsqueda y chip activo (`search` es el nombre antiguo del parámetro) */
    private function filters(Request $request): array
    {
        $search = trim((string) $request->query('q', $request->query('search', '')));
        $filter = (string) $request->query('f', '');

        return [$search, array_key_exists($filter, self::FILTERS) ? $filter : ''];
    }

    private function filteredQuery(string $search, string $filter)
    {
        // Suscripción vigente: misma regla que la app (activa/en prueba y sin caducar)
        $live = fn (?string $vendor = null) => function ($q) use ($vendor) {
            $q->select(DB::raw(1))->from('subscriptions')
                ->whereColumn('subscriptions.billable_id', 'users.id')
                ->where('subscriptions.billable_type', 'user')
                ->whereIn('subscriptions.status', ['active', 'trialing'])
                ->where(fn ($w) => $w->whereNull('subscriptions.ends_at')->orWhere('subscriptions.ends_at', '>', now()))
                ->when($vendor, fn ($w) => $w->where('subscriptions.vendor_slug', $vendor));
        };

        return User::query()
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')
                        ->orWhere('email', 'like', '%'.addcslashes($search, '%_\\').'%');
                });
            })
            ->when($filter === 'pagando', fn ($q) => $q->whereExists($live('stripe')))
            ->when($filter === 'promo', fn ($q) => $q->whereExists($live('promo')))
            ->when($filter === 'sin', fn ($q) => $q->whereNotExists($live()))
            ->when($filter === 'sinnombre', fn ($q) => $q->where(fn ($w) => $w->whereNull('name')->orWhere('name', '')));
    }

    /**
     * Suscripción que da acceso a cada usuario (vigente) o, si no hay, la última.
     *
     * @return array<int, \App\Models\Subscription>
     */
    private function currentSubs(array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $out = [];
        foreach (\App\Models\Subscription::where('billable_type', 'user')->whereIn('billable_id', $ids)->orderBy('id')->get() as $s) {
            $live = in_array($s->status, ['active', 'trialing'], true)
                && ($s->ends_at === null || \Carbon\Carbon::parse($s->ends_at)->isFuture());
            $cur = $out[$s->billable_id] ?? null;
            $curLive = $cur && in_array($cur->status, ['active', 'trialing'], true)
                && ($cur->ends_at === null || \Carbon\Carbon::parse($cur->ends_at)->isFuture());
            // Gana la vigente; entre iguales, la más reciente (orden por id asc)
            if (! $cur || $live || ! $curLive) {
                $out[$s->billable_id] = $s;
            }
        }

        return $out;
    }

    /** Evita que Excel interprete como fórmula un texto que empieza por = + - @ */
    public static function csvSafe(mixed $v): mixed
    {
        return is_string($v) && $v !== '' && str_contains("=+-@\t\r", $v[0]) ? "'".$v : $v;
    }

    public function edit(User $user): View
    {
        // Solo roles del guard "web": es el único que usa la app.
        $roles = Role::where('guard_name', 'web')->orderBy('name')->get();
        $plans = \App\Models\Plan::orderBy('id')->get();
        // Se muestra la suscripcion que da acceso con la misma regla que la app
        // (activa y sin caducar); si no hay ninguna, la ultima que exista.
        $subs = \App\Models\Subscription::where('billable_type', 'user')
            ->where('billable_id', $user->id)->orderByDesc('id')->get();
        $sub = $subs->first(fn ($s) => in_array($s->status, ['active', 'trialing'], true)
            && ($s->ends_at === null || \Carbon\Carbon::parse($s->ends_at)->isFuture())) ?? $subs->first();
        $hasAccess = \App\Http\Controllers\AppTv\AppTvAuthController::isSubscriptionActive($user);

        $devices = \App\Support\PanelStats::devicesOf($user->id);
        $topWatched = \App\Support\PanelStats::topOf($user->id);
        $limits = \App\Support\DeviceGuard::limitsOf($user);
        $usage = AudienceController::usageOf($user->id);

        return view('admin.users.edit', compact('user', 'roles', 'plans', 'sub', 'hasAccess', 'devices', 'topWatched', 'limits', 'usage'));
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,'.$user->id,
            'role' => 'required|exists:roles,id',
            'access_plan'   => ['nullable', \Illuminate\Validation\Rule::in(array_merge(['none'], \App\Models\Plan::pluck('id')->map(fn ($id) => (string) $id)->all()))],
            'access_status' => 'nullable|in:active,cancelled',
        ]);

        // Un solo rol por usuario, igual que hace Plan::switchPlans().
        $role = Role::where('guard_name', 'web')->findOrFail($validated['role']);

        // Quitarse a uno mismo el rol admin, siendo el único que lo tiene,
        // cierra /panel y /admin a la vez y solo se arregla por base de datos.
        if ($role->name !== 'admin' && $user->hasRole('admin') && $this->isLastAdmin($user)) {
            return Redirect::route('panel.users.edit', $user)
                ->with('error', 'No se puede quitar el rol admin: es el único administrador que queda.');
        }

        $user->update([
            'name' => $validated['name'],
            'email' => $validated['email'],
        ]);

        // User::syncRoles keeps "admin" unless told otherwise: an explicit
        // role change in the panel is the one place where it may go.
        if ($role->name !== 'admin' && $user->hasRole('admin')) {
            $user->removeRole('admin');
        }
        $user->syncRoles([$role]);
        $user->clearUserCache();

        // Acceso real de la app: vive en la tabla subscriptions, no en el rol.
        // Aqui el admin puede activar/cancelar el acceso a mano.
        $warning = null;
        if ($request->filled('access_plan') && $request->input('access_plan') !== 'none') {
            $warning = \App\Support\AccessAdmin::grant(
                $user,
                (int) $request->input('access_plan'),
                $request->input('access_status', 'active')
            );
        }

        $redirect = Redirect::route('panel.users.index')->with('success', 'Usuario actualizado.');

        return $warning ? $redirect->with('error', $warning) : $redirect;
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        if ($request->user()->id === $user->id) {
            return Redirect::route('panel.users.index')
                ->with('error', 'No puedes eliminar tu propia cuenta desde el panel.');
        }

        // El borrado es soft y el listado no muestra los borrados, así que
        // perder al último admin aquí no tendría vuelta atrás desde la interfaz.
        if ($user->hasRole('admin') && $this->isLastAdmin($user)) {
            return Redirect::route('panel.users.index')
                ->with('error', 'No se puede eliminar al único administrador.');
        }

        $user->delete();

        return Redirect::route('panel.users.index')->with('success', 'Usuario eliminado.');
    }

    /**
     * ¿Es el único usuario con rol admin?
     */
    private function isLastAdmin(User $user): bool
    {
        return User::role('admin')->where('id', '!=', $user->id)->doesntExist();
    }
}
