import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';

import { BadgeStatus } from '@/components/panel/badge-status';
import { FlashPanel } from '@/components/panel/flash-panel';
import { KartuStatistik } from '@/components/panel/kartu-statistik';
import { KeadaanKosong } from '@/components/panel/keadaan-kosong';
import { PageShell } from '@/components/panel/page-shell';
import { TabelPanel } from '@/components/panel/tabel-panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { TableCell, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';

interface Anggota {
    hash: string;
    nama: string;
    nomor: string;
    terdaftar: boolean;
}

interface Peristiwa {
    waktu: string;
    jenis: string;
    nama: string;
    nomor: string;
}

interface DataSync {
    waktu: string;
    status: string;
    peserta: number;
    terdaftar_total: number;
    terdaftar_di_grup: number;
    unreg_di_grup: number;
    dibuat: number;
    dihapus: number;
    gagal: number;
    anggota: Anggota[];
    peristiwa: Peristiwa[];
    sumber: string;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Sinkronisasi Anggota', href: '/sinkronisasi' }];

const LABEL_PERISTIWA: Record<string, string> = {
    join: 'Join grup',
    keluar: 'Keluar grup',
    register: 'Baru register',
};

function waktu(iso: string | null | undefined): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString('id-ID', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

interface SelMemberSync {
    device_id: number;
    device_nama: string;
    device_peran: string;
    group_jid: string;
    grup_nama: string;
    source: string;
    jumlah_anggota: number;
    terakhir_terlihat: string | null;
}

interface Trigger {
    diminta_pada: string | null;
    oleh: string | null;
    status: string;
    selesai_pada: string | null;
}

export default function SinkronisasiIndex({
    ada,
    data,
    killSinkronisasi,
    trigger,
    selMemberSync,
}: {
    ada: boolean;
    data: DataSync | null;
    killSinkronisasi: boolean;
    trigger?: Trigger | null;
    selMemberSync?: SelMemberSync[];
}) {
    const [saring, setSaring] = useState<'semua' | 'terdaftar' | 'unreg'>('semua');
    const [cari, setCari] = useState('');

    const anggota = useMemo(() => {
        const semua = data?.anggota ?? [];
        return semua.filter((a) => {
            if (saring === 'terdaftar' && !a.terdaftar) return false;
            if (saring === 'unreg' && a.terdaftar) return false;
            const kata = cari.toLowerCase();
            return !kata || a.nama.toLowerCase().includes(kata) || a.nomor.includes(kata);
        });
    }, [data, saring, cari]);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Sinkronisasi Anggota" />
            <PageShell
                judul="Sinkronisasi Anggota"
                deskripsi="Status sinkron situs anggota ↔ grup utama ↔ Google Contacts dari berkas status skrip host. Panel tidak memegang token situs anggota dan tidak bisa menghapus kontak."
                aksi={
                    <Button
                        variant="outline"
                        disabled={!killSinkronisasi || trigger?.status === 'menunggu'}
                        title={
                            !killSinkronisasi
                                ? 'Kill switch sinkronisasi MATI'
                                : trigger?.status === 'menunggu'
                                  ? 'Sudah ada permintaan menunggu run cron berikutnya'
                                  : 'Catat permintaan + segarkan angka peserta sekarang'
                        }
                        onClick={() => router.post('/sinkronisasi/trigger', {}, { preserveScroll: true })}
                    >
                        Sinkron Sekarang
                    </Button>
                }
            >
                <FlashPanel />

                <p className="text-muted-foreground text-sm">
                    <strong>Sinkron Sekarang</strong> tidak menjalankan skrip host dari panel: ia mencatat permintaan antrean (maks satu menunggu,
                    throttle 1/jam) yang ditandai selesai sesudah run cron host berikutnya (04:30 WIB), dan menyegarkan angka peserta grup utama dari
                    gateway saat itu juga. Sinkron kontak Google sendiri tetap hanya terjadi pada run cron 04:00/04:30.
                </p>
                {trigger && (
                    <div className="rounded-lg border p-3 text-sm">
                        Permintaan trigger terakhir: <strong>{trigger.status}</strong>
                        {trigger.diminta_pada ? ` · diminta ${waktu(trigger.diminta_pada)}` : ''}
                        {trigger.oleh ? ` oleh ${trigger.oleh}` : ''}
                        {trigger.status === 'selesai' && trigger.selesai_pada ? ` · selesai ${waktu(trigger.selesai_pada)}` : ''}
                        {trigger.status === 'menunggu' ? ' · menunggu run cron berikutnya' : ''}
                    </div>
                )}

                {!killSinkronisasi && (
                    <div className="rounded-lg border border-red-600/30 bg-red-500/10 p-3 text-sm text-red-700 dark:text-red-400">
                        Kill switch <strong>sinkronisasi</strong> sedang MATI — skrip sync-kontak-unreg.py berhenti sopan dan menulis status
                        &quot;dimatikan&quot;. Hidupkan lagi di{' '}
                        <Link href="/kesehatan" className="underline">
                            Kesehatan Sistem
                        </Link>
                        .
                    </div>
                )}

                <div className="grid gap-2">
                    <h2 className="text-base font-semibold">Sel sinkron anggota aktif (member_sync)</h2>
                    <p className="text-muted-foreground text-sm">
                        Kapabilitas <code>member_sync</code> per device × grup dari matriks Grup. Guard server: tidak bisa menyala untuk grup pihak
                        ketiga, jadi roster grup orang lain tidak pernah masuk sini. Tidak ada ekspor roster dari halaman ini.
                    </p>
                    {(selMemberSync ?? []).length === 0 ? (
                        <KeadaanKosong
                            judul="Tidak ada sel member_sync aktif"
                            keterangan="Nyalakan lewat matriks kapabilitas di halaman Grup (hanya Pemilik, hanya grup komunitas)."
                        />
                    ) : (
                        <TabelPanel kolom={['Device', 'Grup', 'Sumber grup', 'Anggota tercatat (group_members)', 'Terakhir terlihat']}>
                            {(selMemberSync ?? []).map((sel) => (
                                <TableRow key={`${sel.device_id}-${sel.group_jid}`}>
                                    <TableCell>
                                        <BadgeStatus status={sel.device_peran === 'prospek' ? 'peringatan' : 'ok'}>
                                            {sel.device_nama} · {sel.device_peran}
                                        </BadgeStatus>
                                    </TableCell>
                                    <TableCell>
                                        <span className="font-medium">{sel.grup_nama}</span>
                                        <div className="text-muted-foreground text-xs">{sel.group_jid}</div>
                                    </TableCell>
                                    <TableCell>{sel.source === 'own' ? 'Grup komunitas' : 'Pihak ketiga'}</TableCell>
                                    <TableCell>{sel.jumlah_anggota.toLocaleString('id-ID')}</TableCell>
                                    <TableCell className="text-sm whitespace-nowrap">{waktu(sel.terakhir_terlihat)}</TableCell>
                                </TableRow>
                            ))}
                        </TabelPanel>
                    )}
                </div>

                {!ada || !data ? (
                    <KeadaanKosong
                        judul="Belum ada status sinkronisasi terbaca"
                        keterangan="storage/sinkronisasi-status.json belum ada — skrip host sync-kontak-unreg.py menulisnya pada run nyata berikutnya (04:30 WIB)."
                    />
                ) : (
                    <>
                        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                            <KartuStatistik label="Peserta grup utama" nilai={data.peserta.toLocaleString('id-ID')} />
                            <KartuStatistik
                                label="Terdaftar di grup"
                                nilai={data.terdaftar_di_grup.toLocaleString('id-ID')}
                                keterangan={`dari ${data.terdaftar_total.toLocaleString('id-ID')} terdaftar web`}
                            />
                            <KartuStatistik label="Belum register (unreg)" nilai={data.unreg_di_grup.toLocaleString('id-ID')} />
                            <KartuStatistik
                                label="Run terakhir"
                                nilai={data.status === 'ok' ? 'OK' : data.status}
                                keterangan={`${waktu(data.waktu)} · dibuat ${data.dibuat}, dihapus ${data.dihapus}, gagal ${data.gagal}`}
                            />
                        </div>

                        <p className="text-muted-foreground text-sm">
                            Sumber: {data.sumber}. Nomor ditampilkan tersensor sebagian. Sinkron kontak terdaftar 04:00 dan unreg 04:30 berjalan
                            lewat cron; halaman ini hanya membaca hasilnya.
                        </p>

                        <div className="flex flex-wrap items-center gap-2">
                            {(
                                [
                                    ['semua', 'Semua peserta'],
                                    ['terdaftar', 'Terdaftar'],
                                    ['unreg', 'Unreg'],
                                ] as const
                            ).map(([nilai, label]) => (
                                <Button key={nilai} variant={saring === nilai ? 'default' : 'outline'} size="sm" onClick={() => setSaring(nilai)}>
                                    {label}
                                </Button>
                            ))}
                            <Input value={cari} onChange={(e) => setCari(e.target.value)} placeholder="Cari nama / nomor tersensor…" className="max-w-xs" />
                        </div>

                        {anggota.length === 0 ? (
                            <KeadaanKosong judul="Tidak ada anggota yang cocok" />
                        ) : (
                            <TabelPanel kolom={['Nama', 'Nomor (tersensor)', 'Status register']}>
                                {anggota.slice(0, 200).map((a) => (
                                    <TableRow key={a.hash}>
                                        <TableCell>{a.nama || '—'}</TableCell>
                                        <TableCell>{a.nomor}</TableCell>
                                        <TableCell>
                                            <BadgeStatus status={a.terdaftar ? 'ok' : 'peringatan'}>
                                                {a.terdaftar ? 'Terdaftar' : 'Unreg'}
                                            </BadgeStatus>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TabelPanel>
                        )}
                        {anggota.length > 200 && (
                            <p className="text-muted-foreground text-sm">
                                Menampilkan 200 dari {anggota.length.toLocaleString('id-ID')} — persempit pencarian/saringan.
                            </p>
                        )}

                        <h2 className="text-base font-semibold">Timeline join / keluar / register</h2>
                        {(data.peristiwa ?? []).length === 0 ? (
                            <KeadaanKosong
                                judul="Timeline mulai dari sekarang"
                                keterangan="Belum ada peristiwa tercatat di berkas status — skrip host membandingkan tiap run dengan run sebelumnya mulai gelombang ini. Riwayat lama ada di snapshot/CSV host, tidak terjangkau panel."
                            />
                        ) : (
                            <TabelPanel kolom={['Waktu', 'Peristiwa', 'Nama', 'Nomor (tersensor)']}>
                                {[...data.peristiwa].reverse().map((p, i) => (
                                    <TableRow key={`${p.waktu}-${i}`}>
                                        <TableCell className="text-sm whitespace-nowrap">{waktu(p.waktu)}</TableCell>
                                        <TableCell>
                                            <BadgeStatus status={p.jenis === 'keluar' ? 'galat' : 'ok'}>
                                                {LABEL_PERISTIWA[p.jenis] ?? p.jenis}
                                            </BadgeStatus>
                                        </TableCell>
                                        <TableCell>{p.nama || '—'}</TableCell>
                                        <TableCell>{p.nomor}</TableCell>
                                    </TableRow>
                                ))}
                            </TabelPanel>
                        )}
                    </>
                )}
            </PageShell>
        </AppLayout>
    );
}
