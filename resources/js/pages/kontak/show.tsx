import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { CheckCircle2, Download, RefreshCw, ShieldCheck } from 'lucide-react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';

interface Kontak {
    id: number;
    nama: string | null;
    nomor: string;
    nomor_asli: string;
    status: 'baru' | 'valid' | 'tidak_valid' | 'ditolak';
    catatan: string | null;
}

interface Props {
    daftar: {
        id: number;
        nama: string;
        berkas_nama_asli: string;
        jumlah_baris: number;
        jumlah_duplikat: number;
        status_validasi: 'belum' | 'berjalan' | 'selesai';
    };
    kontak: { data: Kontak[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filter: { status: string; cari: string };
    ringkasan: { valid: number; tidak_valid: number; baru: number; ditolak: number };
    adaNomorTersambung: boolean;
}

const LABEL: Record<Kontak['status'], { teks: string; kelas: string }> = {
    valid: { teks: 'Aktif di WhatsApp', kelas: 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400' },
    tidak_valid: { teks: 'Tidak terdaftar', kelas: 'bg-amber-500/15 text-amber-700 dark:text-amber-400' },
    baru: { teks: 'Belum dicek', kelas: 'bg-muted text-muted-foreground' },
    ditolak: { teks: 'Format salah', kelas: 'bg-red-500/15 text-red-700 dark:text-red-400' },
};

export default function KontakShow({ daftar, kontak, filter, ringkasan, adaNomorTersambung }: Props) {
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Kontak', href: '/kontak' },
        { title: daftar.nama, href: `/kontak/${daftar.id}` },
    ];

    const [data, setDataState] = useState({ cari: filter.cari, status: filter.status });
    const setData = (kunci: 'cari' | 'status', nilai: string) => setDataState((d) => ({ ...d, [kunci]: nilai }));

    const terapkan = (ubah: Partial<typeof data>) => {
        const baru = { ...data, ...ubah };
        setDataState(baru);
        router.get(`/kontak/${daftar.id}`, baru, { preserveState: true, replace: true });
    };

    const kartu = [
        { kunci: '', label: 'Semua', nilai: kontak.total },
        { kunci: 'valid', label: 'Siap kirim', nilai: ringkasan.valid },
        { kunci: 'baru', label: 'Belum dicek', nilai: ringkasan.baru },
        { kunci: 'tidak_valid', label: 'Tidak terdaftar', nilai: ringkasan.tidak_valid },
        { kunci: 'ditolak', label: 'Format salah', nilai: ringkasan.ditolak },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={daftar.nama} />

            <div className="flex flex-col gap-6 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-semibold">{daftar.nama}</h1>
                        <p className="text-muted-foreground text-sm">
                            {daftar.jumlah_baris} baris dibaca dari {daftar.berkas_nama_asli}
                            {daftar.jumlah_duplikat > 0 && ` · ${daftar.jumlah_duplikat} duplikat dibuang`}
                        </p>
                    </div>

                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" size="sm" asChild>
                            <a href={`/kontak/${daftar.id}/unduh`}>
                                <Download className="h-4 w-4" />
                                Berkas asli
                            </a>
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => {
                                if (confirm('Impor ulang dari berkas asli? Semua kontak di daftar ini ditulis ulang.')) {
                                    router.post(`/kontak/${daftar.id}/impor-ulang`);
                                }
                            }}
                        >
                            <RefreshCw className="h-4 w-4" />
                            Impor ulang
                        </Button>
                        <Button
                            size="sm"
                            disabled={daftar.status_validasi === 'berjalan' || ringkasan.baru === 0}
                            onClick={() => router.post(`/kontak/${daftar.id}/validasi`)}
                        >
                            <ShieldCheck className="h-4 w-4" />
                            {daftar.status_validasi === 'berjalan' ? 'Sedang mengecek…' : 'Cek ke WhatsApp'}
                        </Button>
                    </div>
                </div>

                {!adaNomorTersambung && ringkasan.baru > 0 && (
                    <Card className="border-amber-500/40">
                        <CardContent className="py-3 text-sm">
                            Pengecekan nomor butuh minimal satu nomor WhatsApp tersambung.{' '}
                            <Link href="/nomor" className="underline">
                                Tautkan nomor dulu
                            </Link>
                            .
                        </CardContent>
                    </Card>
                )}

                <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
                    {kartu.map((k) => (
                        <button
                            key={k.label}
                            onClick={() => terapkan({ status: k.kunci })}
                            className={`rounded-lg border p-3 text-left transition-colors ${
                                data.status === k.kunci ? 'border-primary bg-primary/5' : 'hover:bg-muted/50'
                            }`}
                        >
                            <div className="text-lg font-semibold">{k.nilai}</div>
                            <div className="text-muted-foreground text-xs">{k.label}</div>
                        </button>
                    ))}
                </div>

                <Input
                    placeholder="Cari nama atau nomor…"
                    value={data.cari}
                    onChange={(e) => setData('cari', e.target.value)}
                    onKeyDown={(e) => e.key === 'Enter' && terapkan({})}
                    className="max-w-sm"
                />

                <Card>
                    <CardContent className="p-0">
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="border-b">
                                    <tr className="text-muted-foreground text-left">
                                        <th className="p-3 font-medium">Nama</th>
                                        <th className="p-3 font-medium">Nomor</th>
                                        <th className="p-3 font-medium">Asli di berkas</th>
                                        <th className="p-3 font-medium">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {kontak.data.length === 0 ? (
                                        <tr>
                                            <td colSpan={4} className="text-muted-foreground p-8 text-center">
                                                Tidak ada kontak yang cocok.
                                            </td>
                                        </tr>
                                    ) : (
                                        kontak.data.map((k) => (
                                            <tr key={k.id} className="border-b last:border-0">
                                                <td className="p-3">{k.nama ?? '—'}</td>
                                                <td className="p-3 font-mono text-xs">
                                                    {k.status === 'ditolak' ? '—' : k.nomor}
                                                </td>
                                                <td className="text-muted-foreground p-3 font-mono text-xs">
                                                    {k.nomor_asli}
                                                </td>
                                                <td className="p-3">
                                                    <Badge className={`${LABEL[k.status].kelas} border-0`}>
                                                        {k.status === 'valid' && <CheckCircle2 className="h-3 w-3" />}
                                                        {LABEL[k.status].teks}
                                                    </Badge>
                                                    {k.catatan && (
                                                        <p className="text-muted-foreground mt-1 text-xs">{k.catatan}</p>
                                                    )}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </CardContent>
                </Card>

                {kontak.links.length > 3 && (
                    <div className="flex flex-wrap justify-center gap-1">
                        {kontak.links.map((l, i) => (
                            <Button
                                key={i}
                                size="sm"
                                variant={l.active ? 'default' : 'outline'}
                                disabled={!l.url}
                                onClick={() => l.url && router.visit(l.url, { preserveState: true })}
                                dangerouslySetInnerHTML={{ __html: l.label }}
                            />
                        ))}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
