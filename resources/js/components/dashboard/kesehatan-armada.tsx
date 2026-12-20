import { Link } from '@inertiajs/react';
import { AlertTriangle, Unplug } from 'lucide-react';

import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { type Armada, type StatusNomor, LABEL_STATUS, waktuRelatif } from './tipe';

/**
 * Warna hanya mengikuti VONIS aplikasi (`wa_devices.status`) — kolom yang
 * benar-benar dipakai PemilihNomor saat menyusun kolam pengirim. Klaim gerbang
 * ditampilkan terpisah di bawah, bukan dicampur ke warna yang sama, karena
 * keduanya bisa berbeda dan perbedaan itulah informasinya.
 */
const GAYA: Record<StatusNomor, string> = {
    connected: 'bg-emerald-500',
    disconnected: 'bg-amber-500',
    banned: 'bg-red-500',
    pending: 'bg-muted-foreground/40',
};

const URUTAN: StatusNomor[] = ['connected', 'disconnected', 'banned', 'pending'];

export default function KesehatanArmada({ armada, bolehBukaNomor }: { armada: Armada; bolehBukaNomor: boolean }) {
    // Ember yang isinya nol tidak digambar sama sekali. 'banned' misalnya belum
    // pernah ditulis kode mana pun — menampilkannya sebagai segmen kosong
    // permanen cuma melatih mata untuk mengabaikan bar ini.
    const segmen = URUTAN.filter((s) => (armada.status[s] ?? 0) > 0).map((s) => ({
        status: s,
        jumlah: armada.status[s] ?? 0,
    }));

    return (
        <Card>
            <CardHeader className="pb-2">
                <CardTitle className="flex items-center justify-between text-base">
                    <span>Kesehatan armada nomor</span>
                    {bolehBukaNomor && (
                        <Link href="/nomor" className="text-muted-foreground text-xs font-normal hover:underline">
                            Kelola nomor
                        </Link>
                    )}
                </CardTitle>
            </CardHeader>

            <CardContent className="flex flex-col gap-4">
                {armada.total === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        Belum ada nomor WhatsApp yang ditautkan. Kampanye tidak bisa berjalan tanpa minimal satu nomor
                        tersambung.
                    </p>
                ) : (
                    <>
                        <div className="bg-muted flex h-2.5 overflow-hidden rounded-full">
                            {segmen.map((s) => (
                                <div
                                    key={s.status}
                                    className={GAYA[s.status]}
                                    style={{ width: `${(s.jumlah / armada.total) * 100}%` }}
                                    title={`${LABEL_STATUS[s.status]}: ${s.jumlah}`}
                                />
                            ))}
                        </div>

                        <div className="flex flex-wrap gap-x-5 gap-y-2 text-sm">
                            {segmen.map((s) => (
                                <span key={s.status} className="flex items-center gap-2">
                                    <span className={`h-2.5 w-2.5 rounded-full ${GAYA[s.status]}`} />
                                    <span className="font-medium">{s.jumlah}</span>
                                    <span className="text-muted-foreground">{LABEL_STATUS[s.status]}</span>
                                </span>
                            ))}
                        </div>

                        <p className="text-muted-foreground text-xs">
                            {armada.siap_kirim} dari {armada.total} nomor siap dipakai kampanye (aktif dan tersambung).
                        </p>

                        {/* Gerbang dan aplikasi berbeda pendapat. Gejala paling
                            awal dari `nomor:selaraskan` yang berhenti jalan —
                            muncul jauh sebelum kampanye mulai gagal beruntun. */}
                        {armada.beda_pendapat > 0 && (
                            <div className="flex items-start gap-2 rounded-md border border-amber-500/40 bg-amber-500/10 p-3 text-sm">
                                <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-amber-600" />
                                <span>
                                    {armada.beda_pendapat} nomor dilaporkan gerbang berbeda dengan status di sini.
                                    Biasanya berarti penyelarasan status (<code>nomor:selaraskan</code>) sedang tidak
                                    jalan atau gerbang tak bisa dihubungi.
                                </span>
                            </div>
                        )}

                        {armada.klaim_gerbang.belum_lapor > 0 && (
                            <p className="text-muted-foreground text-xs">
                                {armada.klaim_gerbang.belum_lapor} nomor belum pernah dilaporkan gerbang — belum tentu
                                mati, tapi statusnya juga belum terbukti.
                            </p>
                        )}

                        {armada.baru_tumbang.length > 0 && (
                            <div>
                                <div className="text-muted-foreground mb-2 flex items-center gap-2 text-xs font-medium">
                                    <Unplug className="h-3.5 w-3.5" />
                                    Baru saja tumbang
                                </div>
                                <ul className="divide-border divide-y text-sm">
                                    {armada.baru_tumbang.map((n) => (
                                        <li key={n.id} className="flex items-center justify-between gap-3 py-2">
                                            <span className="min-w-0">
                                                <span className="truncate font-medium">{n.nama}</span>
                                                {n.label && (
                                                    <span className="text-muted-foreground ml-2 text-xs">
                                                        {n.label}
                                                    </span>
                                                )}
                                                {!n.aktif && (
                                                    <Badge variant="outline" className="ml-2 text-xs">
                                                        nonaktif
                                                    </Badge>
                                                )}
                                            </span>
                                            <span className="text-muted-foreground shrink-0 text-xs">
                                                terakhir hidup {waktuRelatif(n.terakhir_terhubung_at)}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                    </>
                )}
            </CardContent>
        </Card>
    );
}
