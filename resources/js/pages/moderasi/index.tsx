import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

import { BadgeStatus } from '@/components/panel/badge-status';
import { KartuStatistik } from '@/components/panel/kartu-statistik';
import { KeadaanKosong } from '@/components/panel/keadaan-kosong';
import { PageShell } from '@/components/panel/page-shell';
import { TabelPanel } from '@/components/panel/tabel-panel';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { TableCell, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { BankTab, type BankData } from './bank';
import { DeteksiTab, type DeteksiData } from './deteksi';
import { StikerTab, type StikerData } from './stiker';
import { PersetujuanTab, type PersetujuanData } from './persetujuan';
import { type BreadcrumbItem } from '@/types';

interface BarisLog {
    id: number;
    device_id: number | null;
    device_nama: string | null;
    waktu: string | null;
    grup_jid: string;
    grup_nama: string | null;
    pengirim: string | null;
    pengirim_nama: string | null;
    kategori: string;
    tindakan: string;
    pemicu: string | null;
    cuplikan: string | null;
    false_positive: boolean;
    ditandai_oleh: string | null;
    ditandai_pada: string | null;
}

interface Filter {
    grup: string;
    kategori: string;
    dari: string;
    sampai: string;
    cari: string;
    device: string;
}

interface Props {
    tab?: string;
    bank?: BankData;
    persetujuan?: PersetujuanData;
    stiker?: StikerData;
    deteksi?: DeteksiData;
    log?: {
        data: BarisLog[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
    };
    filter?: Filter;
    ringkasan?: { tanggal: string; kategori: string; jumlah: number }[];
    total?: number;
    pilihanGrup?: { jid: string; nama: string }[];
    pilihanKategori?: string[];
    pilihanDevice?: { id: number; nama: string; peran: string }[];
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Moderasi', href: '/moderasi' }];
const SEMUA = '__semua__';

function waktu(iso: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString('id-ID', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

export default function ModerasiIndex(props: Props) {
    const tab = props.tab ?? 'log';
    if (tab === 'bank' && props.bank) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <Head title="Moderasi — Bank Kata & Domain" />
                <PageShell judul="Moderasi" deskripsi="Bank kata & domain detektor spam/judol." tab={tabModerasi('bank')}>
                    <BankTab bank={props.bank} />
                </PageShell>
            </AppLayout>
        );
    }
    if (tab === 'stiker' && props.stiker) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <Head title="Moderasi — Stiker & Laporan Anggota" />
                <PageShell judul="Moderasi" deskripsi="Grid stiker tersimpan (blokir/abaikan) dan laporan anggota +report." tab={tabModerasi('stiker')}>
                    <StikerTab data={props.stiker} />
                </PageShell>
            </AppLayout>
        );
    }
    if (tab === 'deteksi' && props.deteksi) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <Head title="Moderasi — Pengaturan Deteksi" />
                <PageShell judul="Moderasi" deskripsi="Toggle kategori deteksi per grup dan pengecualian admin." tab={tabModerasi('deteksi')}>
                    <DeteksiTab data={props.deteksi} />
                </PageShell>
            </AppLayout>
        );
    }
    if (tab === 'persetujuan' && props.persetujuan) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <Head title="Moderasi — Persetujuan Auto-Learning" />
                <PageShell judul="Moderasi" deskripsi="Persetujuan kandidat auto-learning Tier B." tab={tabModerasi('persetujuan')}>
                    <PersetujuanTab data={props.persetujuan} />
                </PageShell>
            </AppLayout>
        );
    }
    return <LogModerasi {...props} />;
}

function tabModerasi(aktif: string) {
    return [
        { label: 'Log Moderasi', href: '/moderasi', aktif: aktif === 'log' },
        { label: 'Bank Kata & Domain', href: '/moderasi?tab=bank', aktif: aktif === 'bank' },
        { label: 'Persetujuan Auto-Learning', href: '/moderasi?tab=persetujuan', aktif: aktif === 'persetujuan' },
        { label: 'Stiker & Laporan', href: '/moderasi?tab=stiker', aktif: aktif === 'stiker' },
        { label: 'Pengaturan Deteksi', href: '/moderasi?tab=deteksi', aktif: aktif === 'deteksi' },
    ];
}

function LogModerasi({ log, filter, ringkasan, total, pilihanGrup, pilihanKategori, pilihanDevice }: Props) {
    const [nilai, setNilai] = useState<Filter>(filter ?? { grup: '', kategori: '', dari: '', sampai: '', cari: '', device: '' });
    const cariTerpasang = useRef(filter?.cari ?? '');

    const kunjungi = (baru: Filter) => {
        router.get('/moderasi', Object.fromEntries(Object.entries(baru).filter(([, v]) => v !== '')), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const ubah = (bagian: Partial<Filter>) => {
        const baru = { ...nilai, ...bagian };
        setNilai(baru);
        cariTerpasang.current = baru.cari;
        kunjungi(baru);
    };

    useEffect(() => {
        if (nilai.cari === cariTerpasang.current) return;
        const t = setTimeout(() => {
            cariTerpasang.current = nilai.cari;
            kunjungi(nilai);
        }, 300);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [nilai.cari]);

    const perKategori7Hari = (ringkasan ?? []).reduce<Record<string, number>>((acc, r) => {
        acc[r.kategori] = (acc[r.kategori] ?? 0) + r.jumlah;
        return acc;
    }, {});

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Moderasi" />
            <PageShell
                judul="Moderasi"
                deskripsi="Log penghapusan otomatis spam/judol di grup komunitas. Cuplikan tersensor — isi spam utuh tidak ditampilkan."
                tab={tabModerasi('log')}
            >
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <KartuStatistik label="Total log terimpor" nilai={(total ?? 0).toLocaleString('id-ID')} />
                    {Object.entries(perKategori7Hari).map(([kategori, jumlah]) => (
                        <KartuStatistik key={kategori} label={`${kategori} (7 hari)`} nilai={jumlah.toLocaleString('id-ID')} />
                    ))}
                </div>

                <Card>
                    <CardContent className="grid gap-3 py-4 sm:grid-cols-2 lg:grid-cols-5">
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Grup</Label>
                            <Select value={nilai.grup || SEMUA} onValueChange={(v) => ubah({ grup: v === SEMUA ? '' : v })}>
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={SEMUA}>Semua grup</SelectItem>
                                    {(pilihanGrup ?? []).map((g) => (
                                        <SelectItem key={g.jid} value={g.jid}>
                                            {g.nama}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Device pelaku</Label>
                            <Select value={nilai.device || SEMUA} onValueChange={(v) => ubah({ device: v === SEMUA ? '' : v })}>
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={SEMUA}>Semua device</SelectItem>
                                    {(pilihanDevice ?? []).map((d) => (
                                        <SelectItem key={d.id} value={String(d.id)}>
                                            {d.nama} · {d.peran}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Kategori</Label>
                            <Select value={nilai.kategori || SEMUA} onValueChange={(v) => ubah({ kategori: v === SEMUA ? '' : v })}>
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={SEMUA}>Semua kategori</SelectItem>
                                    {(pilihanKategori ?? []).map((k) => (
                                        <SelectItem key={k} value={k}>
                                            {k}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Dari tanggal</Label>
                            <Input type="date" value={nilai.dari} onChange={(e) => ubah({ dari: e.target.value })} className="dark:[color-scheme:dark]" />
                        </div>
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Sampai tanggal</Label>
                            <Input type="date" value={nilai.sampai} onChange={(e) => ubah({ sampai: e.target.value })} className="dark:[color-scheme:dark]" />
                        </div>
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Cari cuplikan/pemicu/pengirim</Label>
                            <Input value={nilai.cari} onChange={(e) => setNilai({ ...nilai, cari: e.target.value })} placeholder="Kata kunci…" />
                        </div>
                    </CardContent>
                </Card>

                {(log?.data.length ?? 0) === 0 ? (
                    <KeadaanKosong judul="Tidak ada log yang cocok" keterangan="Longgarkan saringan, atau memang belum ada pesan yang dimoderasi." />
                ) : (
                    <TabelPanel kolom={['Waktu', 'Device', 'Grup', 'Pengirim', 'Kategori', 'Tindakan', 'Cuplikan (tersensor)', 'Pemicu', 'False-positive']}>
                        {(log?.data ?? []).map((l) => (
                            <TableRow key={l.id} className={l.false_positive ? 'opacity-60' : undefined}>
                                <TableCell className="whitespace-nowrap">{waktu(l.waktu)}</TableCell>
                                <TableCell>
                                    <BadgeStatus status="netral">{l.device_nama ?? '—'}</BadgeStatus>
                                </TableCell>
                                <TableCell>{l.grup_nama ?? l.grup_jid}</TableCell>
                                <TableCell>
                                    {l.pengirim_nama ?? '—'}
                                    {l.pengirim && <div className="text-muted-foreground text-xs">{l.pengirim}</div>}
                                </TableCell>
                                <TableCell>
                                    <BadgeStatus status={l.kategori === 'laporan' ? 'netral' : 'peringatan'}>{l.kategori}</BadgeStatus>
                                </TableCell>
                                <TableCell>{l.tindakan}</TableCell>
                                <TableCell className="max-w-xs">
                                    <span className="line-clamp-2">{l.cuplikan ?? '—'}</span>
                                </TableCell>
                                <TableCell className="text-muted-foreground text-xs">{l.pemicu ?? '—'}</TableCell>
                                <TableCell>
                                    <Button
                                        variant={l.false_positive ? 'secondary' : 'outline'}
                                        size="sm"
                                        onClick={() =>
                                            router.post(`/moderasi/${l.id}/false-positive`, {}, { preserveScroll: true })
                                        }
                                    >
                                        {l.false_positive ? 'Ditandai' : 'Tandai'}
                                    </Button>
                                    {l.false_positive && l.ditandai_oleh && (
                                        <div className="text-muted-foreground mt-1 text-xs">
                                            oleh {l.ditandai_oleh} · {waktu(l.ditandai_pada)}
                                        </div>
                                    )}
                                </TableCell>
                            </TableRow>
                        ))}
                    </TabelPanel>
                )}

                {(log?.links.length ?? 0) > 3 && (
                    <div className="flex flex-wrap gap-1">
                        {(log?.links ?? []).map((tautan, i) =>
                            tautan.url ? (
                                <Link
                                    key={i}
                                    href={tautan.url}
                                    className={`rounded border px-2.5 py-1 text-sm ${tautan.active ? 'border-primary font-medium' : 'text-muted-foreground'}`}
                                    dangerouslySetInnerHTML={{ __html: tautan.label }}
                                />
                            ) : (
                                <span key={i} className="text-muted-foreground/50 rounded border px-2.5 py-1 text-sm" dangerouslySetInnerHTML={{ __html: tautan.label }} />
                            ),
                        )}
                    </div>
                )}
            </PageShell>
        </AppLayout>
    );
}
