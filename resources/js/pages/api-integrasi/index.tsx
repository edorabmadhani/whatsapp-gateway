import { Head, Link, router, usePage } from '@inertiajs/react';
import { Check, Copy } from 'lucide-react';
import { useState } from 'react';

import { BadgeStatus } from '@/components/panel/badge-status';
import { FlashPanel } from '@/components/panel/flash-panel';
import { KartuStatistik } from '@/components/panel/kartu-statistik';
import { KeadaanKosong } from '@/components/panel/keadaan-kosong';
import { PageShell } from '@/components/panel/page-shell';
import { TabelPanel } from '@/components/panel/tabel-panel';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { TableCell, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';

interface Endpoint {
    metode: string;
    uri: string;
    nama: string;
    grup: string;
    izin: string;
    deskripsi: string;
    parameter: { nama: string; wajib: boolean; keterangan: string }[];
    balasan: string;
}

interface Props {
    endpoint: Endpoint[];
    statistik: Record<string, { total: number; gagal: number }>;
    total30: number;
    terakhir: { waktu: string | null; endpoint: string; metode: string; status: number; ip: string | null; nama_user: string | null }[];
    pemegang: { id: number; nama: string; email: string; peran: string; status: string; kunci: string }[];
    headerKunci: string;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'API & Integrasi', href: '/api-integrasi' }];

function waktu(iso: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString('id-ID', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

export default function ApiIntegrasiIndex({ endpoint, statistik, total30, terakhir, pemegang, headerKunci }: Props) {
    const [aksiKunci, setAksiKunci] = useState<{ jenis: 'rotate' | 'revoke'; id: number; nama: string; email: string } | null>(null);
    const [konfirmasi, setKonfirmasi] = useState('');
    // Kunci mentah hasil rotate: hanya ada di flash permintaan ini.
    const flash = usePage<{ flash?: { api_key_baru?: string } }>().props.flash;
    const [kunciBaru, setKunciBaru] = useState<string | null>(flash?.api_key_baru ?? null);
    const [tersalin, setTersalin] = useState(false);
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="API & Integrasi" />
            <PageShell
                judul="API & Integrasi"
                deskripsi="Dokumentasi API publik dari satu sumber definisi yang sama dengan rute routes/api.php, log pemakaian, dan pemegang kunci. Khusus Pemilik."
            >
                <FlashPanel />
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <KartuStatistik label="Endpoint publik" nilai={endpoint.length} keterangan="8 kirim + 2 nomor + 1 cek-nomor" />
                    <KartuStatistik label="Permintaan 30 hari" nilai={total30.toLocaleString('id-ID')} />
                    <KartuStatistik label="Pemegang kunci" nilai={pemegang.length} />
                    <KartuStatistik label="Autentikasi" nilai={headerKunci} keterangan="header, bukan query string" />
                </div>

                <p className="text-muted-foreground text-sm">
                    Semua endpoint di belakang kunci API per pengguna; kuasa mengikuti peran pemilik kunci. Bentuk balasan selalu{' '}
                    <code>{'{success, data, message}'}</code>; validasi gagal = 400, kunci salah/tidak ada = 401, akun nonaktif/peran tidak boleh =
                    403, kuota/jeda kirim = 429. Log pemakaian mencatat pemilik + endpoint + status — kunci tidak pernah dicatat, dan permintaan
                    berkunci tidak dikenal sengaja tidak dilog.
                </p>

                <h2 className="text-base font-semibold">Dokumentasi endpoint</h2>
                <div className="grid gap-3">
                    {endpoint.map((e) => (
                        <Card key={e.nama}>
                            <CardHeader>
                                <CardTitle className="flex flex-wrap items-center gap-3 text-base">
                                    <BadgeStatus status={e.grup === 'kirim' ? 'peringatan' : 'ok'}>{e.metode}</BadgeStatus>
                                    <code>{e.uri}</code>
                                    <span className="text-muted-foreground text-xs font-normal">
                                        {e.nama} · pemakaian 30 hari: {(statistik[e.nama]?.total ?? 0).toLocaleString('id-ID')}
                                        {(statistik[e.nama]?.gagal ?? 0) > 0 ? ` (${statistik[e.nama].gagal} gagal)` : ''}
                                    </span>
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-2 text-sm">
                                <p>{e.deskripsi}</p>
                                <p className="text-muted-foreground">Izin: {e.izin}</p>
                                {e.parameter.length > 0 && (
                                    <ul className="list-disc pl-5">
                                        {e.parameter.map((p) => (
                                            <li key={p.nama}>
                                                <code>{p.nama}</code> {p.wajib ? '(wajib)' : '(opsional)'} — {p.keterangan}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                <p className="text-muted-foreground">
                                    Balasan: <code>{e.balasan}</code>
                                </p>
                            </CardContent>
                        </Card>
                    ))}
                </div>

                <h2 className="text-base font-semibold">Pemegang kunci API</h2>
                {pemegang.length === 0 ? (
                    <KeadaanKosong
                        judul="Belum ada pengguna berkunci API"
                        keterangan="Terbitkan kunci lewat halaman Pengguna; kunci hanya tampil sekali saat diterbitkan."
                    />
                ) : (
                    <TabelPanel kolom={['Nama', 'Peran', 'Status akun', 'Kunci', 'Aksi']}>
                        {pemegang.map((p) => (
                            <TableRow key={p.nama}>
                                <TableCell className="font-medium">{p.nama}</TableCell>
                                <TableCell>{p.peran}</TableCell>
                                <TableCell>
                                    <BadgeStatus status={p.status === 'aktif' ? 'ok' : 'galat'}>{p.status}</BadgeStatus>
                                </TableCell>
                                <TableCell className="text-muted-foreground text-sm">{p.kunci}</TableCell>
                                <TableCell>
                                    <div className="flex flex-wrap gap-2">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => {
                                                setAksiKunci({ jenis: 'rotate', id: p.id, nama: p.nama, email: p.email });
                                                setKonfirmasi('');
                                            }}
                                        >
                                            Rotate
                                        </Button>
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => {
                                                setAksiKunci({ jenis: 'revoke', id: p.id, nama: p.nama, email: p.email });
                                                setKonfirmasi('');
                                            }}
                                        >
                                            Revoke
                                        </Button>
                                    </div>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TabelPanel>
                )}
                <p className="text-muted-foreground text-sm">
                    Rotate = cabut + terbit atomik; kunci lama langsung berhenti berlaku dan kunci baru tampil sekali di modal. Revoke mencabut tanpa
                    pengganti. Keduanya wajib ketik ulang nama pengguna dan tercatat di audit — kunci tidak pernah tampil penuh sesudah dibuat dan tidak
                    pernah ditulis ke log/audit. Terbitkan kunci pertama tetap lewat{' '}
                    <Link href="/pengguna" className="underline">
                        Pengguna
                    </Link>
                    .
                </p>

                <Dialog open={aksiKunci !== null} onOpenChange={(buka) => !buka && setAksiKunci(null)}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>{aksiKunci?.jenis === 'rotate' ? 'Rotate kunci API?' : 'Revoke kunci API?'}</DialogTitle>
                            <DialogDescription>
                                {aksiKunci?.jenis === 'rotate'
                                    ? `Kunci lama ${aksiKunci?.email} langsung berhenti berlaku dan kunci baru diterbitkan. Integrasi yang masih memakai kunci lama akan ditolak sampai diperbarui.`
                                    : `Kunci ${aksiKunci?.email} dicabut permanen; permintaan yang memakainya langsung ditolak.`}{' '}
                                Ketik ulang nama pengguna persis: <strong>{aksiKunci?.nama}</strong>
                            </DialogDescription>
                        </DialogHeader>
                        <Input placeholder={aksiKunci?.nama} value={konfirmasi} onChange={(e) => setKonfirmasi(e.target.value)} />
                        <DialogFooter>
                            <Button variant="outline" onClick={() => setAksiKunci(null)}>
                                Batal
                            </Button>
                            <Button
                                variant="destructive"
                                disabled={!aksiKunci || konfirmasi !== aksiKunci.nama}
                                onClick={() =>
                                    aksiKunci &&
                                    router.post(`/api-integrasi/${aksiKunci.id}/${aksiKunci.jenis}`, { konfirmasi }, { preserveScroll: true, onSuccess: () => setAksiKunci(null) })
                                }
                            >
                                {aksiKunci?.jenis === 'rotate' ? 'Rotate sekarang' : 'Revoke sekarang'}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>

                <Dialog open={kunciBaru !== null} onOpenChange={(buka) => !buka && setKunciBaru(null)}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>Kunci API baru (hasil rotate)</DialogTitle>
                            <DialogDescription>
                                Salin sekarang. Kunci ini <strong>tidak bisa ditampilkan lagi</strong> — yang tersimpan hanya sidik SHA-256-nya. Kunci
                                lama sudah berhenti berlaku.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="flex items-center gap-2">
                            <Input readOnly value={kunciBaru ?? ''} className="font-mono text-xs" onFocus={(e) => e.currentTarget.select()} />
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                title="Salin"
                                onClick={async () => {
                                    try {
                                        await navigator.clipboard.writeText(kunciBaru ?? '');
                                        setTersalin(true);
                                    } catch {
                                        // salin manual dari kotak terseleksi
                                    }
                                }}
                            >
                                {tersalin ? <Check className="h-4 w-4 text-emerald-600" /> : <Copy className="h-4 w-4" />}
                            </Button>
                        </div>
                        <DialogFooter>
                            <Button onClick={() => setKunciBaru(null)}>Sudah saya salin</Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>

                <h2 className="text-base font-semibold">Pemakaian terakhir</h2>
                {terakhir.length === 0 ? (
                    <KeadaanKosong
                        judul="Belum ada pemakaian API tercatat"
                        keterangan="Pencatatan mulai gelombang ini (tabel log_api) — permintaan berkunci valid berikutnya akan muncul di sini."
                    />
                ) : (
                    <TabelPanel kolom={['Waktu', 'Endpoint', 'Metode', 'Status', 'Pengguna', 'IP']}>
                        {terakhir.map((l, i) => (
                            <TableRow key={`${l.waktu}-${i}`}>
                                <TableCell className="text-sm whitespace-nowrap">{waktu(l.waktu)}</TableCell>
                                <TableCell>
                                    <code className="text-xs">{l.endpoint}</code>
                                </TableCell>
                                <TableCell>{l.metode}</TableCell>
                                <TableCell>
                                    <BadgeStatus status={l.status < 400 ? 'ok' : 'galat'}>{l.status}</BadgeStatus>
                                </TableCell>
                                <TableCell>{l.nama_user ?? '—'}</TableCell>
                                <TableCell className="text-muted-foreground text-sm">{l.ip ?? '—'}</TableCell>
                            </TableRow>
                        ))}
                    </TabelPanel>
                )}
            </PageShell>
        </AppLayout>
    );
}
