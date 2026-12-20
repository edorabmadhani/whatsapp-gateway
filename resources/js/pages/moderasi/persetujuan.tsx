import { router } from '@inertiajs/react';

import { BadgeStatus } from '@/components/panel/badge-status';
import { FlashPanel } from '@/components/panel/flash-panel';
import { KartuStatistik } from '@/components/panel/kartu-statistik';
import { KeadaanKosong } from '@/components/panel/keadaan-kosong';
import { TabelPanel } from '@/components/panel/tabel-panel';
import { Button } from '@/components/ui/button';
import { TableCell, TableRow } from '@/components/ui/table';

interface Kandidat {
    jenis: string;
    nilai: string;
    kemunculan: number | null;
    pengirim_unik: number | null;
    contoh: string | null;
    sumber: string;
}

export interface PersetujuanData {
    kandidat: Kandidat[];
    riwayat: { jenis: string; nilai: string; keputusan: string; oleh: string | null; tunda_sampai: string | null; pada: string | null }[];
    tierA: { domain: string; pada: string | null; sumber: string }[];
}

function waktu(iso: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString('id-ID', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

export function PersetujuanTab({ data }: { data: PersetujuanData }) {
    const putuskan = (k: Kandidat, keputusan: string) =>
        router.post('/moderasi/persetujuan/keputusan', { jenis: k.jenis, nilai: k.nilai, keputusan }, { preserveScroll: true });

    return (
        <div className="grid gap-4">
            <FlashPanel />
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-3">
                <KartuStatistik label="Kandidat menunggu keputusan" nilai={data.kandidat.length} />
                <KartuStatistik label="Keputusan tercatat" nilai={data.riwayat.length} />
                <KartuStatistik label="Domain auto-ditambah Tier A" nilai={data.tierA.length} />
            </div>

            <p className="text-muted-foreground text-sm">
                Kandidat Tier B ditambang panel dari rekaman grup utama 7 hari terakhir (aturan sama dengan <code>moderasi-belajar.py usulan</code>,
                yang tidak menyimpan antrean) plus usulan lama yang belum diputuskan. Keputusan tersimpan di tabel <code>keputusan_belajar</code> dan
                dibaca cron belajar — yang ditolak tidak diusulkan ulang. Setujui = masuk bank (berlaku ≤30 detik).
            </p>

            {data.kandidat.length === 0 ? (
                <KeadaanKosong judul="Tidak ada kandidat menunggu" keterangan="Tambang 7 hari terakhir tidak menemukan kandidat baru yang belum diputuskan." />
            ) : (
                <TabelPanel kolom={['Jenis', 'Kandidat', 'Kemunculan', 'Contoh (tersensor)', 'Sumber', 'Keputusan']}>
                    {data.kandidat.map((k) => (
                        <TableRow key={`${k.jenis}:${k.nilai}`}>
                            <TableCell>
                                <BadgeStatus status="netral">{k.jenis}</BadgeStatus>
                            </TableCell>
                            <TableCell className="font-mono text-sm">{k.nilai}</TableCell>
                            <TableCell>
                                {k.kemunculan ?? '—'}
                                {k.pengirim_unik !== null && <div className="text-muted-foreground text-xs">{k.pengirim_unik} pengirim unik</div>}
                            </TableCell>
                            <TableCell className="max-w-xs">
                                <span className="line-clamp-2">{k.contoh ?? '—'}</span>
                            </TableCell>
                            <TableCell className="text-muted-foreground text-xs">{k.sumber}</TableCell>
                            <TableCell>
                                <div className="flex flex-wrap gap-2">
                                    <Button size="sm" onClick={() => putuskan(k, 'setujui')}>
                                        Setujui
                                    </Button>
                                    <Button variant="destructive" size="sm" onClick={() => putuskan(k, 'tolak')}>
                                        Tolak
                                    </Button>
                                    <Button variant="outline" size="sm" onClick={() => putuskan(k, 'tunda')}>
                                        Tunda 7 hari
                                    </Button>
                                </div>
                            </TableCell>
                        </TableRow>
                    ))}
                </TabelPanel>
            )}

            <h2 className="text-base font-semibold">Aktivitas Tier A (otomatis)</h2>
            <p className="text-muted-foreground text-sm">
                Domain dari pesan yang sudah terhapus filter, ditambahkan otomatis oleh cron belajar. Pencatatan log dimulai gelombang P1a; entri
                bank bersumber tier-a dari sebelumnya ikut ditampilkan.
            </p>
            {data.tierA.length === 0 ? (
                <KeadaanKosong judul="Belum ada aktivitas Tier A tercatat" keterangan="Belum ada domain yang auto-ditambah sejak pencatatan dimulai." />
            ) : (
                <TabelPanel kolom={['Domain', 'Waktu', 'Sumber catatan']}>
                    {data.tierA.map((t, i) => (
                        <TableRow key={`${t.domain}-${i}`}>
                            <TableCell className="font-mono text-sm">{t.domain}</TableCell>
                            <TableCell>{waktu(t.pada)}</TableCell>
                            <TableCell className="text-muted-foreground text-xs">{t.sumber}</TableCell>
                        </TableRow>
                    ))}
                </TabelPanel>
            )}

            <h2 className="text-base font-semibold">Riwayat keputusan</h2>
            {data.riwayat.length === 0 ? (
                <KeadaanKosong judul="Belum ada keputusan" keterangan="Keputusan Setujui/Tolak/Tunda akan tercatat di sini beserta pelakunya." />
            ) : (
                <TabelPanel kolom={['Waktu', 'Jenis', 'Nilai', 'Keputusan', 'Oleh']}>
                    {data.riwayat.map((r, i) => (
                        <TableRow key={`${r.jenis}:${r.nilai}-${i}`}>
                            <TableCell>{waktu(r.pada)}</TableCell>
                            <TableCell>{r.jenis}</TableCell>
                            <TableCell className="font-mono text-sm">{r.nilai}</TableCell>
                            <TableCell>
                                <BadgeStatus status={r.keputusan === 'setujui' ? 'ok' : r.keputusan === 'tolak' ? 'galat' : 'peringatan'}>
                                    {r.keputusan}
                                    {r.keputusan === 'tunda' && r.tunda_sampai ? ` s.d. ${waktu(r.tunda_sampai)}` : ''}
                                </BadgeStatus>
                            </TableCell>
                            <TableCell>{r.oleh ?? '—'}</TableCell>
                        </TableRow>
                    ))}
                </TabelPanel>
            )}
        </div>
    );
}
