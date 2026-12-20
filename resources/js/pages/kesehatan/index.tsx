import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { RefreshCw } from 'lucide-react';

import { BadgeStatus } from '@/components/panel/badge-status';
import { FlashPanel } from '@/components/panel/flash-panel';
import { KartuStatistik } from '@/components/panel/kartu-statistik';
import { PageShell } from '@/components/panel/page-shell';
import { TabelPanel } from '@/components/panel/tabel-panel';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { TableCell, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';

interface Layanan {
    nama: string;
    label: string;
    port: number | null;
    pid: number | null;
    hidup: boolean;
    port_terbuka: boolean | null;
    sejak: string | null;
}

interface DeviceKesehatan {
    id: number;
    nama: string;
    label: string;
    nomor: string | null;
    peran: string;
    status_db: string;
    state: string | null;
    state_sumber: string;
    sejak: string | null;
    macet: boolean;
    enabled: boolean;
    batas_richard_per_jam: number;
    jumlah_grup: number;
    jumlah_admin: number;
    kapabilitas_aktif: number;
}

interface Props {
    devices?: DeviceKesehatan[];
    layanan: Layanan[];
    database: { hidup: boolean; versi: string | null; pesan: string | null };
    tunnel: { terjangkau: boolean; koneksi: number | null; pesan: string | null };
    waAsisten: { ada: boolean; state: string | null; sejak: string | null; macet: boolean; catatan: string };
    killSwitch: { modul: { kunci: string; label: string; aktif: boolean }[]; berkas_ada: boolean };
    log: { sumber: string; baris: string }[];
    level: string;
    diperiksaPada: string;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Kesehatan Sistem', href: '/kesehatan' }];

function sejak(iso: string | null): string {
    if (!iso) return '—';
    const detik = Math.max(0, Math.floor((Date.now() - new Date(iso).getTime()) / 1000));
    if (detik < 3600) return `${Math.floor(detik / 60)} menit`;
    if (detik < 86400) return `${Math.floor(detik / 3600)} jam`;
    return `${Math.floor(detik / 86400)} hari`;
}

const PENEGAKAN: Record<string, string> = {
    moderasi: 'Ditegakkan: gateway berhenti menghapus (≤30 detik).',
    'asisten-ai': 'Ditegakkan: mention-ai.py berhenti menjawab (check berikutnya ≤60 detik).',
    laporan: 'Belum ditegakkan — status tersimpan, perilaku belum berubah (gelombang berikut).',
    sinkronisasi: 'Belum ditegakkan — status tersimpan, perilaku belum berubah (gelombang berikut).',
};

export default function KesehatanIndex({ devices, layanan, database, tunnel, waAsisten, killSwitch, log, level, diperiksaPada }: Props) {
    const hidup = layanan.filter((l) => l.hidup).length;
    const [ubah, setUbah] = useState<{ kunci: string; label: string; aktif: boolean } | null>(null);
    const [konfirmasi, setKonfirmasi] = useState('');
    const [ubahDevice, setUbahDevice] = useState<DeviceKesehatan | null>(null);
    const [konfirmasiDevice, setKonfirmasiDevice] = useState('');

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Kesehatan Sistem" />
            <PageShell
                judul="Kesehatan Sistem"
                deskripsi={`Status nyata stack DANWA, diperiksa ${new Date(diperiksaPada).toLocaleString('id-ID')}. Halaman ini hanya membaca — tidak menyentuh sesi WhatsApp.`}
                aksi={
                    <Button variant="outline" size="sm" onClick={() => router.reload()}>
                        <RefreshCw className="h-4 w-4" /> Periksa lagi
                    </Button>
                }
            >
                <FlashPanel />
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <KartuStatistik label="Layanan aplikasi hidup" nilai={`${hidup}/${layanan.length}`} />
                    <KartuStatistik
                        label="WA-Asisten"
                        nilai={waAsisten.state ?? 'tidak diketahui'}
                        keterangan={waAsisten.macet ? 'MACET >30 menit — butuh perhatian/QR' : `sejak ${sejak(waAsisten.sejak)} lalu`}
                    />
                    <KartuStatistik
                        label="Tunnel Cloudflare"
                        nilai={tunnel.terjangkau ? `${tunnel.koneksi ?? '?'} koneksi` : 'tidak terjangkau'}
                        keterangan={tunnel.pesan ?? undefined}
                    />
                    <KartuStatistik
                        label="MariaDB"
                        nilai={database.hidup ? 'hidup' : 'mati'}
                        keterangan={database.versi ?? database.pesan ?? undefined}
                    />
                </div>

                {waAsisten.macet && (
                    <div className="rounded-lg border border-red-600/30 bg-red-500/10 p-3 text-sm text-red-700 dark:text-red-400">
                        WA-Asisten berstatus “{waAsisten.state}” lebih dari 30 menit. Kemungkinan butuh scan QR ulang di menu Nomor
                        WhatsApp.
                    </div>
                )}

                <TabelPanel kolom={['Layanan', 'Status', 'PID', 'Port', 'Berjalan sejak']}>
                    {layanan.map((l) => (
                        <TableRow key={l.nama}>
                            <TableCell className="font-medium">{l.label}</TableCell>
                            <TableCell>
                                <BadgeStatus status={l.hidup ? 'ok' : 'galat'}>{l.hidup ? 'Hidup' : 'Mati'}</BadgeStatus>
                            </TableCell>
                            <TableCell>{l.pid ?? '—'}</TableCell>
                            <TableCell>
                                {l.port ?? '—'}
                                {l.port !== null && l.port_terbuka !== null && (
                                    <span className="text-muted-foreground"> ({l.port_terbuka ? 'terbuka' : 'tertutup'})</span>
                                )}
                            </TableCell>
                            <TableCell>{l.sejak ? `${sejak(l.sejak)} lalu` : '—'}</TableCell>
                        </TableRow>
                    ))}
                    <TableRow>
                        <TableCell className="font-medium">MariaDB</TableCell>
                        <TableCell>
                            <BadgeStatus status={database.hidup ? 'ok' : 'galat'}>{database.hidup ? 'Hidup' : 'Mati'}</BadgeStatus>
                        </TableCell>
                        <TableCell>—</TableCell>
                        <TableCell>3306</TableCell>
                        <TableCell>{database.versi ?? '—'}</TableCell>
                    </TableRow>
                    <TableRow>
                        <TableCell className="font-medium">Tunnel Cloudflare</TableCell>
                        <TableCell>
                            <BadgeStatus status={!tunnel.terjangkau ? 'peringatan' : (tunnel.koneksi ?? 0) > 0 ? 'ok' : 'galat'}>
                                {!tunnel.terjangkau ? 'Tidak terjangkau dari panel' : `${tunnel.koneksi ?? 0} koneksi`}
                            </BadgeStatus>
                        </TableCell>
                        <TableCell>—</TableCell>
                        <TableCell>20241 (metrik)</TableCell>
                        <TableCell>{tunnel.pesan ?? '—'}</TableCell>
                    </TableRow>
                </TabelPanel>

                <div className="grid gap-3">
                    <h2 className="text-base font-semibold">Device WhatsApp (per nomor)</h2>
                    <p className="text-muted-foreground text-sm">
                        Kill switch per device (<code>wa_devices.enabled</code>) mematikan <strong>otomasi</strong> nomor itu — moderasi, Richard,
                        laporan, sinkron, aksi panel yang membaca DB — <strong>bukan</strong> memutus socket WhatsApp-nya. Mematikan wajib ketik ulang
                        nama device dan tercatat di audit dengan device-nya.
                    </p>
                    <div className="grid gap-3 lg:grid-cols-2">
                        {(devices ?? []).map((d) => (
                            <Card key={d.id}>
                                <CardHeader className="pb-2">
                                    <CardTitle className="flex flex-wrap items-center gap-2 text-base">
                                        {d.nama}
                                        <BadgeStatus status={d.peran === 'prospek' ? 'peringatan' : 'ok'}>{d.peran}</BadgeStatus>
                                        <BadgeStatus status={d.state === 'connected' ? 'ok' : d.macet ? 'galat' : 'peringatan'}>
                                            {d.state ?? 'tidak diketahui'}
                                        </BadgeStatus>
                                        <BadgeStatus status={d.enabled ? 'ok' : 'galat'}>
                                            {d.enabled ? 'Otomasi AKTIF' : 'Otomasi MATI'}
                                        </BadgeStatus>
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="grid gap-2 text-sm">
                                    <div className="text-muted-foreground">
                                        {d.nomor ?? '—'} · status dari {d.state_sumber}
                                        {d.sejak ? ` · sejak ${sejak(d.sejak)} lalu` : ''}
                                        {d.macet ? ' · MACET >30 menit — kemungkinan butuh scan QR' : ''}
                                    </div>
                                    <div className="text-muted-foreground">
                                        Registry: {d.jumlah_grup} grup ({d.jumlah_admin} sebagai admin) · {d.kapabilitas_aktif} kapabilitas menyala ·
                                        cap Richard {d.batas_richard_per_jam}/jam
                                    </div>
                                    <div>
                                        <Button
                                            variant={d.enabled ? 'destructive' : 'default'}
                                            size="sm"
                                            onClick={() => {
                                                setUbahDevice(d);
                                                setKonfirmasiDevice('');
                                            }}
                                        >
                                            {d.enabled ? `Matikan otomasi ${d.nama}` : `Hidupkan otomasi ${d.nama}`}
                                        </Button>
                                    </div>
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                </div>

                <Dialog open={ubahDevice !== null} onOpenChange={(buka) => !buka && setUbahDevice(null)}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                {ubahDevice?.enabled ? 'Matikan' : 'Hidupkan'} otomasi {ubahDevice?.nama}?
                            </DialogTitle>
                            <DialogDescription>
                                {ubahDevice?.enabled
                                    ? `Runtime yang membaca wa_devices.enabled berhenti menjalankan otomasi ${ubahDevice?.nama} (${ubahDevice?.peran}); socket WhatsApp tetap tersambung dan nomor tetap bisa dipakai manual. Ketik ulang nama device persis (${ubahDevice?.nama}) untuk mematikan.`
                                    : `Otomasi ${ubahDevice?.nama} berjalan lagi sesuai matriks kapabilitasnya.`}
                            </DialogDescription>
                        </DialogHeader>
                        {ubahDevice?.enabled && (
                            <Input
                                placeholder={ubahDevice.nama}
                                value={konfirmasiDevice}
                                onChange={(e) => setKonfirmasiDevice(e.target.value)}
                            />
                        )}
                        <DialogFooter>
                            <Button variant="outline" onClick={() => setUbahDevice(null)}>
                                Batal
                            </Button>
                            <Button
                                variant={ubahDevice?.enabled ? 'destructive' : 'default'}
                                disabled={ubahDevice?.enabled === true && konfirmasiDevice !== ubahDevice.nama}
                                onClick={() =>
                                    ubahDevice &&
                                    router.post(
                                        '/kesehatan/device-kill-switch',
                                        { device_id: ubahDevice.id, enabled: !ubahDevice.enabled, konfirmasi: konfirmasiDevice },
                                        { preserveScroll: true, onSuccess: () => setUbahDevice(null) },
                                    )
                                }
                            >
                                {ubahDevice?.enabled ? 'Matikan otomasi' : 'Hidupkan otomasi'}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Kill switch modul</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-2">
                        <p className="text-muted-foreground text-sm">
                            Status di <code>storage/panel-killswitch.json</code> (true = AKTIF)
                            {killSwitch.berkas_ada ? '' : ' — berkas belum ada, semua modul dianggap AKTIF'}. Mematikan modul wajib konfirmasi ketik
                            ulang nama modul dan tercatat di audit panel.
                        </p>
                        {killSwitch.modul.map((m) => (
                            <div key={m.kunci} className="flex flex-wrap items-center justify-between gap-2 border-b py-2 last:border-0">
                                <div>
                                    <div className="text-sm font-medium">{m.label}</div>
                                    <div className="text-muted-foreground text-xs">{PENEGAKAN[m.kunci] ?? ''}</div>
                                </div>
                                <div className="flex items-center gap-2">
                                    <BadgeStatus status={m.aktif ? 'ok' : 'galat'}>{m.aktif ? 'AKTIF' : 'MATI'}</BadgeStatus>
                                    <Button
                                        variant={m.aktif ? 'destructive' : 'default'}
                                        size="sm"
                                        onClick={() => {
                                            setUbah(m);
                                            setKonfirmasi('');
                                        }}
                                    >
                                        {m.aktif ? 'Matikan' : 'Hidupkan'}
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </CardContent>
                </Card>

                <Dialog open={ubah !== null} onOpenChange={(buka) => !buka && setUbah(null)}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                {ubah?.aktif ? 'Matikan' : 'Hidupkan'} {ubah?.label}?
                            </DialogTitle>
                            <DialogDescription>
                                {ubah ? PENEGAKAN[ubah.kunci] : ''}
                                {ubah?.aktif ? ` Ketik ulang nama modul persis (${ubah.kunci}) untuk mematikan.` : ''}
                            </DialogDescription>
                        </DialogHeader>
                        {ubah?.aktif && (
                            <Input placeholder={ubah.kunci} value={konfirmasi} onChange={(e) => setKonfirmasi(e.target.value)} />
                        )}
                        <DialogFooter>
                            <Button variant="outline" onClick={() => setUbah(null)}>
                                Batal
                            </Button>
                            <Button
                                variant={ubah?.aktif ? 'destructive' : 'default'}
                                disabled={ubah?.aktif === true && konfirmasi !== ubah.kunci}
                                onClick={() =>
                                    ubah &&
                                    router.post(
                                        '/kesehatan/kill-switch',
                                        { modul: ubah.kunci, aktif: !ubah.aktif, konfirmasi },
                                        { preserveScroll: true, onSuccess: () => setUbah(null) },
                                    )
                                }
                            >
                                {ubah?.aktif ? 'Matikan modul' : 'Hidupkan modul'}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Log terakhir (tersensor, maks 200 baris)</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-3">
                        <div className="flex gap-2 text-sm">
                            {[
                                ['', 'Semua'],
                                ['error', 'Error'],
                                ['warning', 'Warning'],
                                ['info', 'Info'],
                            ].map(([nilai, label]) => (
                                <Link
                                    key={label}
                                    href={nilai ? `/kesehatan?level=${nilai}` : '/kesehatan'}
                                    className={`rounded-full border px-3 py-1 ${level === nilai ? 'border-primary font-medium' : 'text-muted-foreground'}`}
                                >
                                    {label}
                                </Link>
                            ))}
                        </div>
                        <pre className="bg-muted/50 max-h-96 overflow-auto rounded-lg p-3 font-mono text-xs whitespace-pre-wrap">
                            {log.length === 0
                                ? 'Tidak ada baris log yang cocok.'
                                : log.map((l) => `[${l.sumber}] ${l.baris}`).join('\n')}
                        </pre>
                    </CardContent>
                </Card>
            </PageShell>
        </AppLayout>
    );
}
