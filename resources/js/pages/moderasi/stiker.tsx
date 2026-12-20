import { router } from '@inertiajs/react';
import { useState } from 'react';

import { BadgeStatus } from '@/components/panel/badge-status';
import { FlashPanel } from '@/components/panel/flash-panel';
import { KartuStatistik } from '@/components/panel/kartu-statistik';
import { KeadaanKosong } from '@/components/panel/keadaan-kosong';
import { TabelPanel } from '@/components/panel/tabel-panel';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { TableCell, TableRow } from '@/components/ui/table';

export interface GambarStiker {
    berkas: string;
    wa_id: string;
    ukuran: number;
    diubah: string | null;
    hash: string;
    status: 'diblokir' | 'diabaikan' | 'belum-ditinjau';
}

export interface LaporanAnggota {
    wa_id: string;
    waktu: string | null;
    grup_jid: string;
    grup_nama: string;
    pelapor: string;
    teks_laporan: string;
    target_id: string;
    target_pengirim: string;
    target_teks: string;
    target_stiker_berkas: string | null;
    target_stiker_hash: string | null;
    status: 'menunggu' | 'selesai' | 'diabaikan';
    status_oleh: string | null;
    status_pada: string | null;
}

export interface StikerData {
    gambar: GambarStiker[];
    jumlah_gambar: number;
    bank: string[];
    laporan: LaporanAnggota[];
    jumlah_laporan: number;
}

function waktu(iso: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString('id-ID', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

const LABEL_STATUS: Record<GambarStiker['status'], { teks: string; badge: 'ok' | 'galat' | 'peringatan' | 'netral' }> = {
    diblokir: { teks: 'Diblokir', badge: 'galat' },
    diabaikan: { teks: 'Diabaikan', badge: 'netral' },
    'belum-ditinjau': { teks: 'Belum ditinjau', badge: 'peringatan' },
};

export function StikerTab({ data }: { data: StikerData }) {
    const [saring, setSaring] = useState<'semua' | GambarStiker['status']>('semua');
    const [lepas, setLepas] = useState<string | null>(null);
    const [konfirmasi, setKonfirmasi] = useState('');

    const gambar = data.gambar.filter((g) => saring === 'semua' || g.status === saring);
    const menunggu = data.laporan.filter((l) => l.status === 'menunggu').length;

    const post = (url: string, isi: Record<string, string | boolean>) => router.post(url, isi, { preserveScroll: true });

    return (
        <div className="grid gap-4">
            <FlashPanel />
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <KartuStatistik label="Hash di bank stiker" nilai={data.bank.length} keterangan="stiker ini dihapus otomatis" />
                <KartuStatistik label="Gambar stiker tersimpan" nilai={data.jumlah_gambar} keterangan="retensi ±300 berkas" />
                <KartuStatistik label="Laporan anggota (+report)" nilai={data.jumlah_laporan} keterangan={`${menunggu} menunggu tinjauan`} />
                <KartuStatistik label="Belum ditinjau" nilai={data.gambar.filter((g) => g.status === 'belum-ditinjau').length} />
            </div>

            <p className="text-muted-foreground text-sm">
                Setiap stiker yang masuk grup termoderasi disimpan gambarnya oleh gateway. <strong>Blokir</strong> memasukkan sidik jari (hash) stiker
                ke bank — stiker yang sama berikutnya dihapus otomatis, berlaku tanpa restart. <strong>Abaikan</strong> hanya penanda sudah ditinjau dan
                dianggap aman. Panel tidak menghapus pesan dari sini; penghapusan tetap jalur admin grup / laporan admin.
            </p>

            <div className="flex flex-wrap gap-2">
                {(
                    [
                        ['semua', 'Semua'],
                        ['belum-ditinjau', 'Belum ditinjau'],
                        ['diblokir', 'Diblokir'],
                        ['diabaikan', 'Diabaikan'],
                    ] as const
                ).map(([nilai, label]) => (
                    <Button key={nilai} variant={saring === nilai ? 'default' : 'outline'} size="sm" onClick={() => setSaring(nilai)}>
                        {label}
                    </Button>
                ))}
            </div>

            {gambar.length === 0 ? (
                <KeadaanKosong judul="Tidak ada gambar stiker" keterangan="Belum ada stiker tersimpan dengan status ini." />
            ) : (
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-6">
                    {gambar.map((g) => (
                        <Card key={g.berkas}>
                            <CardContent className="grid gap-2 py-3">
                                <img
                                    src={`/moderasi/stiker/gambar/${g.berkas}`}
                                    alt={`Stiker ${g.wa_id}`}
                                    className="bg-muted mx-auto h-28 w-28 rounded object-contain"
                                    loading="lazy"
                                />
                                <div className="flex items-center justify-between gap-2">
                                    <BadgeStatus status={LABEL_STATUS[g.status].badge}>{LABEL_STATUS[g.status].teks}</BadgeStatus>
                                    <span className="text-muted-foreground text-xs">{waktu(g.diubah)}</span>
                                </div>
                                <code className="text-muted-foreground truncate text-[10px]" title={g.hash}>
                                    {g.hash.slice(0, 16)}…
                                </code>
                                <div className="flex flex-wrap gap-1.5">
                                    {g.status !== 'diblokir' && (
                                        <Button variant="destructive" size="sm" onClick={() => post('/moderasi/stiker/blokir', { hash: g.hash })}>
                                            Blokir
                                        </Button>
                                    )}
                                    {g.status === 'diblokir' && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => {
                                                setLepas(g.hash);
                                                setKonfirmasi('');
                                            }}
                                        >
                                            Lepas blokir
                                        </Button>
                                    )}
                                    {g.status === 'belum-ditinjau' && (
                                        <Button variant="outline" size="sm" onClick={() => post('/moderasi/stiker/abaikan', { hash: g.hash, abaikan: true })}>
                                            Abaikan
                                        </Button>
                                    )}
                                    {g.status === 'diabaikan' && (
                                        <Button variant="outline" size="sm" onClick={() => post('/moderasi/stiker/abaikan', { hash: g.hash, abaikan: false })}>
                                            Batal abaikan
                                        </Button>
                                    )}
                                </div>
                            </CardContent>
                        </Card>
                    ))}
                </div>
            )}
            {data.jumlah_gambar > data.gambar.length && (
                <p className="text-muted-foreground text-sm">
                    Menampilkan {data.gambar.length} gambar terbaru dari {data.jumlah_gambar}.
                </p>
            )}

            {data.bank.length > 0 && (
                <>
                    <h2 className="text-base font-semibold">Bank hash stiker ({data.bank.length})</h2>
                    <TabelPanel kolom={['Hash (potongan)', 'Aksi']}>
                        {data.bank.map((h) => (
                            <TableRow key={h}>
                                <TableCell>
                                    <code className="text-xs">{h.slice(0, 24)}…</code>
                                </TableCell>
                                <TableCell>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => {
                                            setLepas(h);
                                            setKonfirmasi('');
                                        }}
                                    >
                                        Lepas blokir
                                    </Button>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TabelPanel>
                </>
            )}

            <h2 className="text-base font-semibold">Laporan anggota (+report)</h2>
            <p className="text-muted-foreground text-sm">
                Laporan non-admin yang menunggu tinjauan agen/admin. Tandai selesai/diabaikan sesudah ditindaklanjuti (mis. pesan dihapus admin, hash
                stiker diblokir). Laporan dari admin grup tidak masuk sini — langsung dieksekusi gateway dan tercatat di Log Moderasi.
            </p>
            {data.laporan.length === 0 ? (
                <KeadaanKosong judul="Belum ada laporan anggota" keterangan="Anggota melapor dengan membalas (quote) pesan spam + kata report/lapor/spam/hapus atau mention WA-Asisten." />
            ) : (
                <TabelPanel kolom={['Waktu', 'Grup', 'Pelapor', 'Isi laporan', 'Pesan target', 'Status', 'Aksi']}>
                    {data.laporan.map((l) => (
                        <TableRow key={l.wa_id} className={l.status !== 'menunggu' ? 'opacity-60' : undefined}>
                            <TableCell className="text-sm whitespace-nowrap">{waktu(l.waktu)}</TableCell>
                            <TableCell className="text-sm">{l.grup_nama}</TableCell>
                            <TableCell className="text-sm">{l.pelapor || '—'}</TableCell>
                            <TableCell className="max-w-xs text-sm">
                                <span className="line-clamp-2">{l.teks_laporan || '—'}</span>
                            </TableCell>
                            <TableCell className="max-w-xs text-sm">
                                {l.target_stiker_berkas ? (
                                    <span className="flex items-center gap-2">
                                        <img src={`/moderasi/stiker/gambar/${l.target_stiker_berkas}`} alt="Stiker target" className="bg-muted h-12 w-12 rounded object-contain" />
                                        <span>[stiker]</span>
                                    </span>
                                ) : (
                                    <span className="line-clamp-2">{l.target_teks || '—'}</span>
                                )}
                                <div className="text-muted-foreground text-xs">pengirim target: {l.target_pengirim || '—'}</div>
                            </TableCell>
                            <TableCell>
                                <BadgeStatus status={l.status === 'menunggu' ? 'peringatan' : l.status === 'selesai' ? 'ok' : 'netral'}>{l.status}</BadgeStatus>
                                {l.status_oleh && <div className="text-muted-foreground mt-1 text-xs">oleh {l.status_oleh}</div>}
                            </TableCell>
                            <TableCell>
                                <div className="flex flex-wrap gap-1.5">
                                    {l.target_stiker_hash && (
                                        <Button variant="destructive" size="sm" onClick={() => post('/moderasi/stiker/blokir', { hash: l.target_stiker_hash as string })}>
                                            Blokir stikernya
                                        </Button>
                                    )}
                                    {l.status !== 'selesai' && (
                                        <Button variant="outline" size="sm" onClick={() => post('/moderasi/laporan-anggota/tandai', { wa_id: l.wa_id, status: 'selesai' })}>
                                            Selesai
                                        </Button>
                                    )}
                                    {l.status !== 'diabaikan' && (
                                        <Button variant="outline" size="sm" onClick={() => post('/moderasi/laporan-anggota/tandai', { wa_id: l.wa_id, status: 'diabaikan' })}>
                                            Abaikan
                                        </Button>
                                    )}
                                    {l.status !== 'menunggu' && (
                                        <Button variant="outline" size="sm" onClick={() => post('/moderasi/laporan-anggota/tandai', { wa_id: l.wa_id, status: 'menunggu' })}>
                                            Buka lagi
                                        </Button>
                                    )}
                                </div>
                            </TableCell>
                        </TableRow>
                    ))}
                </TabelPanel>
            )}

            <Dialog open={lepas !== null} onOpenChange={(buka) => !buka && setLepas(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Lepas blokir stiker ini?</DialogTitle>
                        <DialogDescription>
                            Hash keluar dari bank — stiker ini tidak lagi dihapus otomatis. Ketik ulang 12 karakter pertama hash untuk mengonfirmasi:{' '}
                            <code>{lepas?.slice(0, 12)}</code>
                        </DialogDescription>
                    </DialogHeader>
                    <Input placeholder={lepas?.slice(0, 12)} value={konfirmasi} onChange={(e) => setKonfirmasi(e.target.value)} />
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setLepas(null)}>
                            Batal
                        </Button>
                        <Button
                            variant="destructive"
                            disabled={!lepas || konfirmasi !== lepas.slice(0, 12)}
                            onClick={() =>
                                lepas &&
                                router.post('/moderasi/stiker/lepas-blokir', { hash: lepas, konfirmasi }, { preserveScroll: true, onSuccess: () => setLepas(null) })
                            }
                        >
                            Lepas blokir
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
