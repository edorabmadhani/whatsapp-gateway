<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\DefinisiApiPublik;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

/**
 * API & Integrasi — khusus Pemilik (area api-integrasi, P1b).
 *
 * Dokumentasi dari DefinisiApiPublik, sumber yang sama dengan rute
 * routes/api.php. Log pemakaian dari tabel log_api (diisi CekApiKey,
 * tanpa mencatat kunci). Kunci tersimpan sebagai SHA-256, jadi yang
 * ditampilkan hanya status kepemilikannya — tidak ada potongan kunci
 * yang bisa ditampilkan dengan jujur. Rotate/revoke (P2) di halaman
 * ini lewat ApiKeyController::rotate/cabutPanel — modal ketik ulang
 * nama pengguna + audit; kunci baru tampil sekali di modal.
 */
class ApiIntegrasiController extends Controller
{
    public function index(): Response
    {
        $endpoint = array_map(fn (array $e) => [
            'metode' => $e['metode'],
            'uri' => '/api/'.$e['uri'],
            'nama' => $e['nama'],
            'grup' => $e['grup'],
            'izin' => DefinisiApiPublik::izin($e['grup']),
            'deskripsi' => $e['deskripsi'],
            'parameter' => $e['parameter'],
            'balasan' => $e['balasan'],
        ], DefinisiApiPublik::semua());

        $statistik = [];
        $total30 = 0;
        $terakhir = [];
        if (Schema::hasTable('log_api')) {
            $sejak = now()->subDays(30);
            $perEndpoint = DB::table('log_api')->where('created_at', '>=', $sejak)
                ->selectRaw('endpoint, COUNT(*) total, SUM(status >= 400) gagal')
                ->groupBy('endpoint')->get()->keyBy('endpoint');
            foreach ($endpoint as $e) {
                $r = $perEndpoint[$e['nama']] ?? null;
                $statistik[$e['nama']] = [
                    'total' => (int) ($r->total ?? 0),
                    'gagal' => (int) ($r->gagal ?? 0),
                ];
                $total30 += (int) ($r->total ?? 0);
            }
            $terakhir = DB::table('log_api')
                ->leftJoin('users', 'users.id', '=', 'log_api.user_id')
                ->orderByDesc('log_api.id')->limit(30)
                ->get(['log_api.created_at', 'log_api.endpoint', 'log_api.metode', 'log_api.status', 'log_api.ip', 'users.name as nama_user'])
                ->map(fn ($r) => [
                    'waktu' => $r->created_at ? date('c', strtotime((string) $r->created_at)) : null,
                    'endpoint' => $r->endpoint,
                    'metode' => $r->metode,
                    'status' => (int) $r->status,
                    'ip' => $r->ip,
                    'nama_user' => $r->nama_user,
                ])->all();
        }

        $pemegang = User::query()->whereNotNull('api_key')->orderBy('name')->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'nama' => $u->name ?? $u->email,
                'email' => $u->email,
                'peran' => $u->peran?->label() ?? (string) $u->peran,
                'status' => $u->status,
                'kunci' => 'tersimpan ter-hash (SHA-256) — tidak bisa ditampilkan',
            ])->all();

        return Inertia::render('api-integrasi/index', [
            'endpoint' => $endpoint,
            'statistik' => $statistik,
            'total30' => $total30,
            'terakhir' => $terakhir,
            'pemegang' => $pemegang,
            'headerKunci' => DefinisiApiPublik::HEADER_KUNCI,
        ]);
    }
}
