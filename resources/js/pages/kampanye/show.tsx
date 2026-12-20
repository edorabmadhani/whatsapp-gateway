import { Head, Link, router } from '@inertiajs/react';
import { AlertTriangle, Clock, Pause, Pencil, Play, Send, Smartphone, Square, Users } from 'lucide-react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import BalasanOtomatis from './balasan-otomatis';
import { type BreadcrumbItem } from '@/types';

interface Sasaran {
    id: number;
    nama: string | null;
    nomor: string;
    status: 'menunggu' | 'terkirim' | 'gagal' | 'dilewati';
    alasan: string | null;
}

interface Props {
    kampanye: {
        id: number;
        nama: string;
        pesan: string;
        footer: string | null;
        jam_mulai: string;
        jam_selesai: string;
        jeda_min: number;
        jeda_maks: number;
        kuota_harian: number;
        status: string;
        alasan_jeda: string | null;
        daftar: { id: number; nama: string } | null;
    };
    ringkasan: { total: number; menunggu: number; terkirim: number; gagal: number };
    sasaran: { data: Sasaran[]; total: number };
    nomorPengirim: { id: number; nama: string; kuota_efektif: number; terpakai_hari_ini: number }[];
    kapasitasHarian: number;
    perkiraanHari: number | null;
    contohPesan: string[];
    jumlahVariasi: number;
    balasanOtomatis: { id: number; urutan: number; isi: string; aktif: boolean }[];
    jumlahMembalas: number;
}

const LABEL: Record<Sasaran['status'], string> = {
    menunggu: 'Menunggu',
    terkirim: 'Terkirim',
    gagal: 'Gagal',
    dilewati: 'Dilewati',
};

export default function KampanyeShow({
    kampanye, ringkasan, sasaran, nomorPengirim, kapasitasHarian, perkiraanHari, contohPesan, jumlahVariasi,
    balasanOtomatis, jumlahMembalas,
}: Props) {
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Kampanye', href: '/kampanye' },
        { title: kampanye.nama, href: `/kampanye/${kampanye.id}` },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={kampanye.nama} />

            <div className="flex flex-col gap-6 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-semibold">{kampanye.nama}</h1>
                        <p className="text-muted-foreground text-sm">
                            {kampanye.daftar?.nama ?? 'Daftar dihapus'} · {ringkasan.total.toLocaleString('id-ID')} sasaran
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge variant="outline" className="text-sm">
                            {kampanye.status === 'draft' ? 'Draf — belum berjalan' : kampanye.status}
                        </Badge>

                        {/* Hanya draf yang bisa disunting. Begitu berjalan, sebagian
                            orang sudah menerima pesannya — mengubah isinya setelah itu
                            membuat satu daftar penerima mendapat dua tawaran berbeda
                            tanpa jejak mana yang mana. */}
                        {kampanye.status === 'draft' && (
                            <Button size="sm" variant="outline" asChild>
                                <Link href={`/kampanye/${kampanye.id}/edit`}>
                                    <Pencil className="h-4 w-4" />
                                    Sunting
                                </Link>
                            </Button>
                        )}

                        {(kampanye.status === 'draft' || kampanye.status === 'jeda') && ringkasan.menunggu > 0 && (
                            <Button size="sm" onClick={() => router.post(`/kampanye/${kampanye.id}/jalankan`)}>
                                <Play className="h-4 w-4" />
                                {kampanye.status === 'jeda' ? 'Lanjutkan' : 'Jalankan'}
                            </Button>
                        )}

                        {kampanye.status === 'berjalan' && (
                            <Button size="sm" variant="outline" onClick={() => router.post(`/kampanye/${kampanye.id}/jeda`)}>
                                <Pause className="h-4 w-4" />
                                Jeda
                            </Button>
                        )}

                        {(kampanye.status === 'berjalan' || kampanye.status === 'jeda') && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => {
                                    if (confirm('Hentikan kampanye? Sasaran yang belum terkirim tidak akan dikirimi lagi.')) {
                                        router.post(`/kampanye/${kampanye.id}/hentikan`);
                                    }
                                }}
                            >
                                <Square className="h-4 w-4" />
                                Hentikan
                            </Button>
                        )}
                    </div>
                </div>

                {kampanye.alasan_jeda && kampanye.status === 'jeda' && (
                    <Card className="border-amber-500/40">
                        <CardContent className="flex items-start gap-2 py-3 text-sm">
                            <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-amber-600" />
                            <span>{kampanye.alasan_jeda}</span>
                        </CardContent>
                    </Card>
                )}

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    {[
                        { ikon: Users, label: 'Sasaran', nilai: ringkasan.total },
                        { ikon: Send, label: 'Terkirim', nilai: ringkasan.terkirim },
                        { ikon: Smartphone, label: 'Kapasitas/hari', nilai: kapasitasHarian },
                        { ikon: Clock, label: 'Perkiraan hari', nilai: perkiraanHari ?? 0 },
                    ].map((k) => (
                        <Card key={k.label}>
                            <CardContent className="flex items-center gap-3 py-4">
                                <k.ikon className="text-muted-foreground h-5 w-5" />
                                <div>
                                    <div className="text-lg font-semibold">{k.nilai.toLocaleString('id-ID')}</div>
                                    <div className="text-muted-foreground text-xs">{k.label}</div>
                                </div>
                            </CardContent>
                        </Card>
                    ))}
                </div>

                <div className="grid gap-4 lg:grid-cols-2">
                    <Card>
                        <CardContent className="py-4">
                            <div className="mb-2 flex items-center justify-between">
                                <span className="font-medium">Contoh pesan</span>
                                <Badge variant="outline">{jumlahVariasi.toLocaleString('id-ID')} variasi</Badge>
                            </div>
                            <div className="flex flex-col gap-2">
                                {contohPesan.map((c, i) => (
                                    <div key={i} className="bg-muted/50 rounded-md border p-2 text-sm whitespace-pre-wrap">
                                        {c}
                                        {kampanye.footer && (
                                            <div className="text-muted-foreground mt-2 text-xs italic">{kampanye.footer}</div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="py-4">
                            <div className="mb-2 font-medium">Pengaturan kirim</div>
                            <dl className="text-sm">
                                <div className="flex justify-between border-b py-1.5">
                                    <dt className="text-muted-foreground">Jam kirim</dt>
                                    <dd>{kampanye.jam_mulai} – {kampanye.jam_selesai}</dd>
                                </div>
                                <div className="flex justify-between border-b py-1.5">
                                    <dt className="text-muted-foreground">Jeda antar pesan</dt>
                                    <dd>{kampanye.jeda_min}–{kampanye.jeda_maks} detik</dd>
                                </div>
                                <div className="flex justify-between border-b py-1.5">
                                    <dt className="text-muted-foreground">Batas kampanye/hari</dt>
                                    <dd>{kampanye.kuota_harian === 0 ? 'ikut kapasitas nomor' : kampanye.kuota_harian}</dd>
                                </div>
                                <div className="py-1.5">
                                    <dt className="text-muted-foreground mb-1">Nomor pengirim</dt>
                                    <dd className="flex flex-col gap-1">
                                        {nomorPengirim.length === 0 ? (
                                            <span className="text-destructive text-xs">Tidak ada nomor tersambung</span>
                                        ) : (
                                            nomorPengirim.map((n) => (
                                                <span key={n.id} className="text-xs">
                                                    {n.nama} — sisa {Math.max(0, n.kuota_efektif - n.terpakai_hari_ini)}/
                                                    {n.kuota_efektif} hari ini
                                                </span>
                                            ))
                                        )}
                                    </dd>
                                </div>
                            </dl>
                        </CardContent>
                    </Card>
                </div>

                <BalasanOtomatis
                    kampanyeId={kampanye.id}
                    awal={balasanOtomatis}
                    jumlahMembalas={jumlahMembalas}
                />

                <Card>
                    <CardContent className="p-0">
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="border-b">
                                    <tr className="text-muted-foreground text-left">
                                        <th className="p-3 font-medium">Nama</th>
                                        <th className="p-3 font-medium">Nomor</th>
                                        <th className="p-3 font-medium">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {sasaran.data.map((s) => (
                                        <tr key={s.id} className="border-b last:border-0">
                                            <td className="p-3">{s.nama ?? '—'}</td>
                                            <td className="p-3 font-mono text-xs">{s.nomor}</td>
                                            <td className="p-3">
                                                {LABEL[s.status]}
                                                {s.alasan && (
                                                    <span className="text-muted-foreground block text-xs">{s.alasan}</span>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </CardContent>
                </Card>

                <p className="text-muted-foreground max-w-2xl text-xs leading-relaxed">
                    Pengiriman berjalan bertahap: satu pesan tiap {kampanye.jeda_min}–{kampanye.jeda_maks} detik, hanya
                    di dalam jam kirim, dan berhenti sendiri saat kuota nomor habis. Halaman ini boleh ditinggal —
                    pengiriman diatur penjadwal di server, bukan oleh peramban.
                </p>
            </div>
        </AppLayout>
    );
}
