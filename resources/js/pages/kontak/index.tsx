import { Head, Link, router, useForm } from '@inertiajs/react';
import { Download, FastForward, FileSpreadsheet, LoaderCircle, Plus, Trash2, Users } from 'lucide-react';
import { useState } from 'react';

import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';

interface Daftar {
    id: number;
    nama: string;
    berkas_nama_asli: string;
    berkas_ukuran: number;
    jumlah_baris: number;
    jumlah_kontak: number;
    jumlah_duplikat: number;
    jumlah_ditolak: number;
    status_validasi: 'belum' | 'berjalan' | 'selesai';
    kontak_count: number;
    jumlah_valid: number;
    jumlah_tidak_valid: number;
    jumlah_baru: number;
    jumlah_tanpa_cek: number;
    created_at: string;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Kontak', href: '/kontak' }];

function ukuran(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

function DialogUnggah({ onClose }: { onClose: () => void }) {
    const { data, setData, post, processing, errors, progress } = useForm<{ nama: string; berkas: File | null }>({
        nama: '',
        berkas: null,
    });

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="sm:max-w-md">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        post('/kontak', { forceFormData: true, onSuccess: onClose });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Unggah daftar kontak</DialogTitle>
                        <DialogDescription>
                            Format .xlsx, .csv, atau .txt — maksimal 10 MB. Berkas aslinya disimpan, jadi impor bisa
                            diulang kapan saja.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 py-4">
                        <div className="grid gap-2">
                            <Label htmlFor="nama">Nama daftar</Label>
                            <Input
                                id="nama"
                                value={data.nama}
                                onChange={(e) => setData('nama', e.target.value)}
                                placeholder="Pelanggan Agustus"
                                autoFocus
                            />
                            <InputError message={errors.nama} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="berkas">Berkas</Label>
                            <Input
                                id="berkas"
                                type="file"
                                accept=".xlsx,.csv,.txt"
                                onChange={(e) => setData('berkas', e.target.files?.[0] ?? null)}
                            />
                            <p className="text-muted-foreground text-xs leading-relaxed">
                                Kolom nama dan nomor dikenali otomatis, urutannya bebas. Nomor `08…`, `+62…`, `62…`,
                                dan `8…` dianggap sama.
                            </p>
                            <InputError message={errors.berkas} />
                        </div>

                        {progress && (
                            <div className="bg-muted h-2 w-full overflow-hidden rounded-full">
                                <div className="bg-primary h-full" style={{ width: `${progress.percentage}%` }} />
                            </div>
                        )}
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            Batal
                        </Button>
                        <Button type="submit" disabled={processing || !data.berkas}>
                            {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                            Unggah
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function KontakIndex({
    daftar,
    bolehHapus,
}: {
    daftar: Daftar[];
    adaNomorTersambung: boolean;
    bolehHapus: boolean;
}) {
    const [unggah, setUnggah] = useState(false);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Kontak" />

            <div className="flex flex-col gap-6 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-semibold">Daftar kontak</h1>
                        <p className="text-muted-foreground text-sm">
                            {daftar.length} daftar ·{' '}
                            {daftar.reduce((t, d) => t + d.jumlah_valid, 0)} nomor terverifikasi
                        </p>
                    </div>
                    <Button onClick={() => setUnggah(true)}>
                        <Plus className="h-4 w-4" />
                        Unggah daftar
                    </Button>
                </div>

                {daftar.length === 0 ? (
                    <Card>
                        <CardContent className="flex flex-col items-center gap-3 py-12 text-center">
                            <Users className="text-muted-foreground h-10 w-10" />
                            <div>
                                <p className="font-medium">Belum ada daftar kontak</p>
                                <p className="text-muted-foreground text-sm">
                                    Unggah berkas Excel, CSV, atau teks berisi nomor tujuan.
                                </p>
                            </div>
                            <Button onClick={() => setUnggah(true)}>
                                <Plus className="h-4 w-4" />
                                Unggah daftar pertama
                            </Button>
                        </CardContent>
                    </Card>
                ) : (
                    <div className="grid gap-4">
                        {daftar.map((d) => (
                            <Card key={d.id}>
                                <CardContent className="flex flex-wrap items-center justify-between gap-4 py-4">
                                    <div className="min-w-0 flex-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <Link href={`/kontak/${d.id}`} className="font-medium hover:underline">
                                                {d.nama}
                                            </Link>
                                            {d.status_validasi === 'berjalan' && (
                                                <Badge className="border-0 bg-blue-500/15 text-blue-700 dark:text-blue-400">
                                                    Mengecek…
                                                </Badge>
                                            )}
                                            {d.status_validasi === 'selesai' && (
                                                <Badge className="border-0 bg-emerald-500/15 text-emerald-700 dark:text-emerald-400">
                                                    Sudah dicek
                                                </Badge>
                                            )}
                                        </div>
                                        <p className="text-muted-foreground mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                                            <span className="inline-flex items-center gap-1">
                                                <FileSpreadsheet className="h-3 w-3" />
                                                {d.berkas_nama_asli} · {ukuran(d.berkas_ukuran)}
                                            </span>
                                            <span>{d.jumlah_kontak} kontak</span>
                                            {d.jumlah_duplikat > 0 && <span>{d.jumlah_duplikat} duplikat dibuang</span>}
                                            {d.jumlah_ditolak > 0 && (
                                                <span className="text-destructive">{d.jumlah_ditolak} ditolak</span>
                                            )}
                                        </p>
                                    </div>

                                    <div className="flex items-center gap-4">
                                        <div className="text-right text-sm">
                                            <div className="font-medium text-emerald-600 dark:text-emerald-400">
                                                {d.jumlah_valid + d.jumlah_tanpa_cek} siap kirim
                                            </div>
                                            <div className="text-muted-foreground text-xs">
                                                {d.jumlah_baru} belum dicek
                                                {d.jumlah_tanpa_cek > 0 && ` · ${d.jumlah_tanpa_cek} tanpa dicek`}
                                                {d.jumlah_tidak_valid > 0 && ` · ${d.jumlah_tidak_valid} tidak aktif`}
                                            </div>
                                        </div>

                                        <div className="flex gap-1">
                                            {/* Jalan pintas kalau pengecekan terlalu lama atau tidak
                                                perlu. Nomor yang ternyata tidak terdaftar tetap
                                                dilewati sendiri saat broadcast. */}
                                            {d.jumlah_baru > 0 && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    title="Pakai nomor yang belum dicek apa adanya"
                                                    onClick={() => {
                                                        if (
                                                            confirm(
                                                                `Pakai ${d.jumlah_baru} nomor yang belum dicek?\n\nNomor yang ternyata tidak terdaftar di WhatsApp akan dilewati otomatis saat broadcast.`,
                                                            )
                                                        ) {
                                                            router.post(`/kontak/${d.id}/tanpa-cek`);
                                                        }
                                                    }}
                                                >
                                                    <FastForward className="h-4 w-4" />
                                                    Pakai tanpa dicek
                                                </Button>
                                            )}
                                            <Button size="sm" variant="outline" asChild title="Unduh berkas asli">
                                                <a href={`/kontak/${d.id}/unduh`}>
                                                    <Download className="h-4 w-4" />
                                                </a>
                                            </Button>
                                            {/* Disembunyikan lewat saklar di config/whatsapp.php
                                                (`izin.hapus_daftar_kontak`). Rutenya ikut dijaga saklar
                                                yang sama, jadi tombol dan penjaga tak mungkin berbeda. */}
                                            {bolehHapus && (
                                                <Button
                                                    size="sm"
                                                    variant="ghost"
                                                    className="text-destructive"
                                                    onClick={() => {
                                                        if (confirm(`Hapus daftar "${d.nama}" beserta berkas aslinya?`)) {
                                                            router.delete(`/kontak/${d.id}`);
                                                        }
                                                    }}
                                                >
                                                    <Trash2 className="h-4 w-4" />
                                                </Button>
                                            )}
                                        </div>
                                    </div>
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                )}
            </div>

            {unggah && <DialogUnggah onClose={() => setUnggah(false)} />}
        </AppLayout>
    );
}
