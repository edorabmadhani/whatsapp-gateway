import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { cn } from '@/lib/utils';
import { type Kuota } from './tipe';

/** Ambang yang sama dengan DashboardController::AMBANG_MEPET. */
const MEPET = 80;

function warnaBar(persen: number): string {
    if (persen >= 100) return 'bg-red-500';
    if (persen >= MEPET) return 'bg-amber-500';

    return 'bg-emerald-500';
}

export default function TekananKuota({ kuota }: { kuota: Kuota }) {
    return (
        <Card>
            <CardHeader className="pb-2">
                <CardTitle className="text-base">Kuota harian per nomor</CardTitle>
            </CardHeader>

            <CardContent className="flex flex-col gap-4">
                {kuota.nomor.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        Belum ada nomor aktif. Aktifkan minimal satu nomor supaya kampanye punya pengirim.
                    </p>
                ) : (
                    <>
                        <p className="text-muted-foreground text-sm">
                            {kuota.terpakai_hari_ini.toLocaleString('id-ID')} pesan terkirim hari ini
                            {kuota.kapasitas_hari_ini > 0 && (
                                <> dari kapasitas {kuota.kapasitas_hari_ini.toLocaleString('id-ID')}</>
                            )}
                            {kuota.ada_tanpa_batas && <> (sebagian nomor tanpa batas)</>}.
                        </p>

                        <ul className="flex flex-col gap-3">
                            {kuota.nomor.map((n) => (
                                <li key={n.id}>
                                    <div className="mb-1 flex items-baseline justify-between gap-3 text-sm">
                                        <span className="min-w-0 truncate">
                                            <span className="font-medium">{n.nama}</span>
                                            {n.warmup_aktif && (
                                                <span className="text-muted-foreground ml-2 text-xs">
                                                    pemanasan hari {n.warmup_hari}
                                                </span>
                                            )}
                                        </span>
                                        <span className="text-muted-foreground shrink-0 text-xs tabular-nums">
                                            {n.terpakai.toLocaleString('id-ID')}
                                            {/* Kuota 0 berarti TANPA BATAS, bukan
                                                nol jatah — menampilkan "x / 0"
                                                membuatnya terbaca terbalik. */}
                                            {n.kuota_efektif > 0
                                                ? ` / ${n.kuota_efektif.toLocaleString('id-ID')}`
                                                : ' · tanpa batas'}
                                        </span>
                                    </div>
                                    {/* Nomor tanpa batas SENGAJA tidak digambar
                                        barnya. Bar butuh penyebut, dan satu-
                                        satunya penyebut yang tersedia (nomor
                                        tersibuk) akan membuat nomor paling
                                        longgar tampil penuh — persis kebalikan
                                        dari yang sebenarnya. */}
                                    {n.persen !== null && (
                                        <div className="bg-muted h-2 overflow-hidden rounded-full">
                                            <div
                                                className={cn('h-full', warnaBar(n.persen))}
                                                style={{ width: `${n.persen}%` }}
                                            />
                                        </div>
                                    )}
                                </li>
                            ))}
                        </ul>

                        {kuota.lainnya > 0 && (
                            <p className="text-muted-foreground text-xs">
                                {kuota.lainnya} nomor lain kuotanya masih longgar.
                            </p>
                        )}

                        {(kuota.mepet > 0 || kuota.habis > 0) && (
                            <p className="text-sm">
                                {kuota.habis > 0 && (
                                    <span className="text-red-600 dark:text-red-400">
                                        {kuota.habis} nomor kuotanya habis
                                    </span>
                                )}
                                {kuota.habis > 0 && kuota.mepet > 0 && <span className="text-muted-foreground"> · </span>}
                                {kuota.mepet > 0 && (
                                    <span className="text-amber-600 dark:text-amber-400">
                                        {kuota.mepet} nomor sudah mepet ({MEPET}% ke atas)
                                    </span>
                                )}
                            </p>
                        )}
                    </>
                )}
            </CardContent>
        </Card>
    );
}
