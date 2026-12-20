import { Head, Link, router } from '@inertiajs/react';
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
import { TemplateTab, type TemplateData } from './template';
import { type BreadcrumbItem } from '@/types';

interface Job {
    id: string;
    nama: string;
    jadwal: string;
    tujuan: string;
    posting_otomatis: boolean;
    jenis: string;
    skrip: string;
    ditegakkan: boolean;
    aktif: boolean;
    device_id: number | null;
    device_nama: string | null;
    device_peran: string | null;
}

interface ItemArsip {
    id: string;
    waktu: string | null;
    job: string;
    tujuan: string;
    device_nama?: string;
    isi: string;
    sumber: string;
}

interface Props {
    tab: string;
    config?: { job: Job[]; berkas_ada: boolean; sumber?: string };
    killLaporan?: boolean;
    pratinjau?: { job: string; judul: string; baris: string[] } | null;
    arsip?: ItemArsip[];
    draf?: ItemArsip[];
    template?: TemplateData;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Laporan Terjadwal', href: '/laporan' }];

function waktu(iso: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString('id-ID', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

export default function LaporanIndex(props: Props) {
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Laporan Terjadwal" />
            <PageShell
                judul="Laporan Terjadwal"
                deskripsi="Jadwal job laporan/sinkronisasi dan arsipnya. Jam milik cron runtime Muse — panel tidak bisa mengubahnya; toggle di sini ditegakkan skrip pengirim sebelum posting."
                tab={[
                    { label: 'Jadwal', href: '/laporan?tab=jadwal', aktif: props.tab === 'jadwal' },
                    { label: 'Riwayat & Draf', href: '/laporan?tab=riwayat', aktif: props.tab === 'riwayat' },
                    { label: 'Template Laporan', href: '/laporan?tab=template', aktif: props.tab === 'template' },
                ]}
            >
                <FlashPanel />
                {props.tab === 'template' && props.template ? (
                    <TemplateTab template={props.template} />
                ) : props.tab === 'riwayat' ? (
                    <RiwayatTab arsip={props.arsip ?? []} draf={props.draf ?? []} />
                ) : (
                    <JadwalTab config={props.config} killLaporan={props.killLaporan ?? true} pratinjau={props.pratinjau ?? null} />
                )}
            </PageShell>
        </AppLayout>
    );
}

function JadwalTab({ config, killLaporan, pratinjau }: { config?: Props['config']; killLaporan: boolean; pratinjau: Props['pratinjau'] }) {
    const job = config?.job ?? [];
    return (
        <div className="grid gap-4">
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <KartuStatistik label="Total job" nilai={job.length} />
                <KartuStatistik label="Job aktif" nilai={job.filter((j) => j.aktif).length} />
                <KartuStatistik label="Posting otomatis ke grup" nilai={job.filter((j) => j.posting_otomatis).length} />
                <KartuStatistik
                    label="Kill switch laporan"
                    nilai={killLaporan ? 'AKTIF' : 'MATI'}
                    keterangan="Rem darurat semua laporan"
                />
            </div>

            {!killLaporan && (
                <div className="rounded-lg border border-red-600/30 bg-red-500/10 p-3 text-sm text-red-700 dark:text-red-400">
                    Kill switch <strong>laporan</strong> sedang MATI — semua skrip pengirim laporan menolak posting, apa pun toggle job di bawah.
                    Hidupkan lagi di{' '}
                    <Link href="/kesehatan" className="underline">
                        Kesehatan Sistem
                    </Link>
                    .
                </div>
            )}

            <p className="text-muted-foreground text-sm">
                {config?.sumber === 'file' && (
                    <>
                        Tabel <code>jadwal_laporan</code> kosong/tidak terbaca — menampilkan fallback berkas <code>laporan-config.json</code> (kolom
                        device kosong).{' '}
                    </>
                )}
                Sumber kebenaran jadwal adalah cron runtime Muse; panel tidak bisa membaca atau mengubah jamnya — mengubah jam lewat chat/cron.
                Yang nyata dari panel: <strong>toggle aktif per job</strong> (dibaca skrip host sebelum posting) dan{' '}
                <strong>dry-run pratinjau data mentah</strong> dari DB panel (tidak mengirim apa pun; komposisi laporan asli dibuat agen cron).
                Rem darurat: kill switch laporan di{' '}
                <Link href="/kesehatan" className="underline">
                    Kesehatan Sistem
                </Link>
                .
            </p>

            <TabelPanel kolom={['Job', 'Device', 'Jadwal (info cron)', 'Tujuan', 'Posting otomatis', 'Status', 'Aksi']}>
                {job.map((j) => (
                    <TableRow key={j.id}>
                        <TableCell>
                            <span className="font-medium">{j.nama}</span>
                            <div className="text-muted-foreground text-xs">
                                {j.id} · {j.jenis} · {j.skrip}
                            </div>
                        </TableCell>
                        <TableCell>
                            {j.device_nama ? (
                                <BadgeStatus status={j.device_peran === 'prospek' ? 'peringatan' : 'ok'}>
                                    {j.device_nama}
                                    {j.device_peran ? ` · ${j.device_peran}` : ''}
                                </BadgeStatus>
                            ) : (
                                <span className="text-muted-foreground text-sm">— (fallback berkas)</span>
                            )}
                        </TableCell>
                        <TableCell className="text-sm">{j.jadwal}</TableCell>
                        <TableCell className="text-sm">{j.tujuan}</TableCell>
                        <TableCell>{j.posting_otomatis ? 'Ya' : 'Tidak'}</TableCell>
                        <TableCell>
                            <BadgeStatus status={j.aktif ? 'ok' : 'galat'}>{j.aktif ? 'AKTIF' : 'NONAKTIF'}</BadgeStatus>
                            {!j.ditegakkan && <div className="text-muted-foreground mt-1 text-xs">toggle belum ditegakkan skrip</div>}
                        </TableCell>
                        <TableCell>
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={!j.ditegakkan}
                                    title={j.ditegakkan ? undefined : 'Cron agen langsung ke Google Contacts; belum ada skrip host yang membaca toggle ini.'}
                                    onClick={() => router.post('/laporan/toggle', { job: j.id, aktif: !j.aktif }, { preserveScroll: true })}
                                >
                                    {j.aktif ? 'Matikan' : 'Aktifkan'}
                                </Button>
                                <Button variant="outline" size="sm" asChild>
                                    <Link href={`/laporan?tab=jadwal&dry=${j.id}`}>Dry-run</Link>
                                </Button>
                            </div>
                        </TableCell>
                    </TableRow>
                ))}
            </TabelPanel>

            {pratinjau && (
                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            {pratinjau.judul} — job <code>{pratinjau.job}</code>
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-2 text-sm">
                        <p className="text-muted-foreground">
                            Dry-run tidak mengirim WhatsApp ke siapa pun. Ini data mentah terstruktur dari DB panel; laporan asli disusun agen cron
                            dari data semacam ini.
                        </p>
                        <ul className="list-disc pl-5">
                            {pratinjau.baris.map((b) => (
                                <li key={b}>{b}</li>
                            ))}
                        </ul>
                    </CardContent>
                </Card>
            )}
        </div>
    );
}

function RiwayatTab({ arsip, draf }: { arsip: ItemArsip[]; draf: ItemArsip[] }) {
    const [kirimUlang, setKirimUlang] = useState<ItemArsip | null>(null);
    const [konfirmasi, setKonfirmasi] = useState('');
    const [lihat, setLihat] = useState<ItemArsip | null>(null);

    const tabel = (items: ItemArsip[]) => (
        <TabelPanel kolom={['Waktu', 'Job', 'Device', 'Tujuan', 'Cuplikan', 'Sumber', 'Aksi']}>
            {items.map((a) => (
                <TableRow key={a.id}>
                    <TableCell className="text-sm whitespace-nowrap">{waktu(a.waktu)}</TableCell>
                    <TableCell className="text-sm">{a.job || '—'}</TableCell>
                    <TableCell>
                        <BadgeStatus status="netral">{a.device_nama ?? 'WA-Asisten'}</BadgeStatus>
                    </TableCell>
                    <TableCell className="text-sm">{a.tujuan}</TableCell>
                    <TableCell className="max-w-md truncate text-sm">{a.isi.split('\n')[0]}</TableCell>
                    <TableCell className="text-muted-foreground text-xs">{a.sumber}</TableCell>
                    <TableCell>
                        <div className="flex flex-wrap gap-2">
                            <Button variant="outline" size="sm" onClick={() => setLihat(a)}>
                                Lihat isi
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => {
                                    setKirimUlang(a);
                                    setKonfirmasi('');
                                }}
                            >
                                Kirim ulang manual
                            </Button>
                        </div>
                    </TableCell>
                </TableRow>
            ))}
        </TabelPanel>
    );

    return (
        <div className="grid gap-4">
            <div className="grid grid-cols-2 gap-3">
                <KartuStatistik label="Laporan terarsip di panel" nilai={arsip.length} />
                <KartuStatistik label="Draf fallback" nilai={draf.length} />
            </div>
            <p className="text-muted-foreground text-sm">
                Arsip dibaca dari <code>storage/laporan-arsip.jsonl</code> (ditulis skrip pengirim sesudah gateway mengonfirmasi, sejak gelombang
                ini) dan tabel pesan panel. Arsip berkas <code>reports/</code> di host tidak terjangkau panel dan tidak disalin ke sini; pesan keluar
                asisten ke grup juga tidak terekam webhook, jadi arsip lama memang belum ada di panel.
            </p>

            <h2 className="text-base font-semibold">Arsip laporan terkirim</h2>
            {arsip.length === 0 ? (
                <KeadaanKosong
                    judul="Belum ada laporan terarsip di panel"
                    keterangan="Laporan berikutnya yang terkirim lewat skrip pengirim akan tercatat di sini otomatis."
                />
            ) : (
                tabel(arsip)
            )}

            <h2 className="text-base font-semibold">Draf fallback</h2>
            {draf.length === 0 ? (
                <KeadaanKosong
                    judul="Tidak ada draf fallback"
                    keterangan="Belum ada mekanisme yang menulis draf ke storage/draf-laporan/ — bila posting otomatis gagal, draf saat ini masih dibuat agen cron di luar panel."
                />
            ) : (
                tabel(draf)
            )}

            <Dialog open={lihat !== null} onOpenChange={(buka) => !buka && setLihat(null)}>
                <DialogContent className="max-h-[80vh] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>
                            {lihat?.job || 'Laporan'} — {lihat?.tujuan}
                        </DialogTitle>
                        <DialogDescription>
                            {waktu(lihat?.waktu ?? null)} · {lihat?.sumber}
                        </DialogDescription>
                    </DialogHeader>
                    <pre className="text-sm break-words whitespace-pre-wrap">{lihat?.isi}</pre>
                </DialogContent>
            </Dialog>

            <Dialog open={kirimUlang !== null} onOpenChange={(buka) => !buka && setKirimUlang(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Kirim ulang laporan ke grup?</DialogTitle>
                        <DialogDescription>
                            Isi laporan ini akan dikirim lagi sebagai <strong>{kirimUlang?.device_nama ?? 'WA-Asisten'}</strong> ke <strong>{kirimUlang?.tujuan}</strong> sekarang juga. Ketik ulang
                            nama grup tujuan persis untuk mengonfirmasi. Maks 3 kali/jam, tercatat di audit.
                        </DialogDescription>
                    </DialogHeader>
                    <Input placeholder={kirimUlang?.tujuan} value={konfirmasi} onChange={(e) => setKonfirmasi(e.target.value)} />
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setKirimUlang(null)}>
                            Batal
                        </Button>
                        <Button
                            variant="destructive"
                            disabled={konfirmasi !== kirimUlang?.tujuan}
                            onClick={() =>
                                kirimUlang &&
                                router.post(
                                    '/laporan/kirim-ulang',
                                    { id: kirimUlang.id, konfirmasi },
                                    { preserveScroll: true, onSuccess: () => setKirimUlang(null) },
                                )
                            }
                        >
                            Kirim ulang sekarang
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
