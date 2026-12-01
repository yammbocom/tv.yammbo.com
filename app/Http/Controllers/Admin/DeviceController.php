<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\DeviceGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Aparatos vinculados (tabla tv_devices): listado y "Cerrar sesión" a mano.
 * La autorización la da el middleware del grupo /panel.
 */
class DeviceController extends Controller
{
    /** Texto de revoked_by cuando lo expulsa un admin (DeviceGuard pone el nombre del aparato que entra). */
    private const REVOKED_BY_ADMIN = 'un administrador';

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));
        $platform = in_array($request->query('p'), ['tv', 'movil'], true) ? (string) $request->query('p') : '';
        $state = in_array($request->query('s'), ['activos', 'revocados'], true) ? (string) $request->query('s') : '';
        $userId = (int) $request->query('user', 0);
        $filterUser = $userId > 0 ? DB::table('users')->where('id', $userId)->first(['id', 'name', 'email']) : null;

        $devices = DB::table('tv_devices as d')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->when($filterUser, fn ($q) => $q->where('d.user_id', $filterUser->id))
            ->when($search !== '', function ($query) use ($search) {
                // El país se guarda como código ISO: también se busca por su nombre en español.
                $codes = $this->countryCodesMatching($search);
                $query->where(function ($q) use ($search, $codes) {
                    $q->where('u.email', 'like', '%'.addcslashes($search, '%_\\').'%')
                        ->orWhere('u.name', 'like', '%'.addcslashes($search, '%_\\').'%')
                        ->orWhere('d.name', 'like', '%'.addcslashes($search, '%_\\').'%')
                        ->orWhere('d.city', 'like', '%'.addcslashes($search, '%_\\').'%');
                    if ($codes) {
                        $q->orWhereIn('d.country', $codes);
                    }
                });
            })
            ->when($platform !== '', fn ($q) => $q->where('d.platform', $platform))
            ->when($state === 'activos', fn ($q) => $q->whereNull('d.revoked_at'))
            ->when($state === 'revocados', fn ($q) => $q->whereNotNull('d.revoked_at'))
            ->orderByRaw('d.last_seen_at is null')
            ->orderByDesc('d.last_seen_at')
            ->orderByDesc('d.id')
            ->select('d.*', 'u.name as user_name', 'u.email as user_email', 'u.deleted_at as user_deleted_at')
            ->paginate(50)
            ->withQueryString();

        // Tarjetas de arriba: globales (no dependen de los filtros).
        $now = now();
        $kpi = DB::table('tv_devices')->selectRaw(
            'sum(revoked_at is null and last_seen_at >= ?) used7, sum(revoked_at is null and platform = ?) tv, '
            .'sum(revoked_at is null and platform = ?) movil, sum(revoked_at >= ?) revoked30',
            [$now->copy()->subDays(7), 'tv', 'movil', $now->copy()->subDays(30)]
        )->first();

        return view('admin.devices.index', compact('devices', 'search', 'platform', 'state', 'filterUser', 'kpi'));
    }

    public function revoke(Request $request, int $device): RedirectResponse
    {
        $row = DB::table('tv_devices')->where('id', $device)->first();
        abort_if(! $row, 404);

        $label = $row->name ?: ($row->platform === 'movil' ? 'un teléfono' : 'un televisor');

        // Mismo marcado que DeviceGuard::register() al expulsar por límite del plan
        // (se marca, no se borra: la app explica por qué se cerró la sesión).
        // El `whereNull` hace la operación idempotente y no pisa una expulsión previa.
        // revoked_by_id queda null: no hay otro aparato que haya tomado su sitio
        // (revokedInfo() ya lo tolera). DeviceGuard no cachea nada de aparatos.
        $changed = DB::table('tv_devices')->where('id', $row->id)->whereNull('revoked_at')->update([
            'revoked_at' => now(),
            'revoked_by' => self::REVOKED_BY_ADMIN,
            'revoked_by_id' => null,
            'updated_at' => now(),
        ]);

        return back()->with('success', $changed
            ? "Sesión cerrada en «{$label}»"
            : "La sesión en «{$label}» ya estaba cerrada");
    }

    /** @return list<string> códigos de país cuyo código o nombre en español contiene $term */
    private function countryCodesMatching(string $term): array
    {
        $needle = mb_strtolower($term);
        $out = [];
        foreach (DB::table('tv_devices')->whereNotNull('country')->distinct()->pluck('country') as $cc) {
            $name = DeviceGuard::placeOf(null, $cc) ?? $cc;
            if (mb_strtolower($cc) === $needle || str_contains(mb_strtolower($name), $needle)) {
                $out[] = $cc;
            }
        }

        return $out;
    }
}
