<?php

namespace App\Http\Controllers\Panel;

use App\Enums\Area;
use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Placeholder jujur area gelombang berikutnya (P1/P2).
 * Menu + rute + middleware sudah terpasang sejak fondasi P0 supaya tidak 404;
 * isinya dibangun gelombang berikut. Judul diambil dari Area (satu sumber).
 */
class SegeraController extends Controller
{
    public function __invoke(string $area): Response
    {
        $a = Area::from($area);

        return Inertia::render('segera/index', [
            'judul' => $a->judul(),
            'keterangan' => $a->keterangan(),
        ]);
    }
}
