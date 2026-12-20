import { Head, router } from '@inertiajs/react';
import { Download, History, LoaderCircle, Search, X } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';

interface BarisRiwayat {
    id: number;
    dikirim_at: string | null;
    pengirim: string | null;
    pengirim_nomor: string | null;
    tujuan: string;
    isi: string | null;
    tipe: string;
    asal: string;
    status: string;
    berhasil: boolean;
    pesan_error: string | null;
}

interface Filter {
    dari: string;
    sampai: string;
    device: string;
    asal: string;
    status: string;
    cari: string;
}

interface NomorPengirim {
    id: number;
    nama: string;
    label: string | null;
    nomor: string | null;
}

interface Props {
    riwayat: {
        data: BarisRiwayat[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
        from: number | null;
        to: number | null;
    };
    filter: Filter;
    ringkasan: { berhasil: number; gagal: number };
    nomorPengirim: NomorPengirim[];
    pilihanAsal: { nilai: string; label: string }[];
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Riwayat Pesan', href: '/riwayat' }];

/**
 * Radix Select melempar galat untuk `value=""`, jadi pilihan "semua" butuh nilai
 * penanda tersendiri. Penanda ini tidak pernah sampai ke server: ia diterjemahkan
 * kembali menjadi string kosong sebelum dikirim.
 */
const SEMUA = '__semua__';

const LABEL_ASAL: Record<string, string> = {
    kampanye: 'Kampanye',
    inbox: 'Inbox',
    api: 'API',
};

const LABEL_STATUS: Record<string, string> = {
    sent: 'Terkirim',
    failed: 'Gagal',
    invalid_number: 'Nomor tidak terdaftar',
    banned: 'Nomor diblokir',
};

function waktu(iso: string | null): string {
    if (!iso) return '—';

    return new Date(iso).toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
    });
}

/** Buang saringan kosong supaya URL tetap pendek dan bisa dibagikan. */
function bersih(filter: Filter): Record<string, string> {
    return Object.fromEntries(Object.entries(filter).filter(([, nilai]) => nilai !== ''));
}

export default function RiwayatIndex({ riwayat, filter, ringkasan, nomorPengirim, pilihanAsal }: Props) {
    const [nilai, setNilai] = useState<Filter>(filter);
    const [isLoading, setIsLoading] = useState(false);

    // Menandai nilai pencarian yang saringannya SUDAH terkirim ke server. Tanpa
    // penanda ini, effect debounce di bawah ikut menembak sekali saat halaman
    // pertama dibuka — dan sekali lagi setiap kali saringan lain diubah.
    const cariTerpasang = useRef(filter.cari);

    const kunjungi = useCallback((baru: Filter) => {
        // Parameter `page` sengaja TIDAK dibawa serta. Orang yang sedang di
        // halaman 7 lalu mengetik pencarian hampir selalu mendapat hasil yang
        // kurang dari 7 halaman, dan mendarat di halaman kosong yang terlihat
        // seperti "tidak ada hasil".
        router.get('/riwayat', bersih(baru), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            // Daftar nomor pengirim tidak berubah karena saringan; menyusunnya
            // ulang di tiap ketikan cuma menambah kueri tanpa mengubah apa pun.
            only: ['riwayat', 'ringkasan', 'filter'],
            onStart: () => setIsLoading(true),
            onFinish: () => setIsLoading(false),
        });
    }, []);

    const ubah = (bagian: Partial<Filter>) => {
        const baru = { ...nilai, ...bagian };
        setNilai(baru);
        cariTerpasang.current = baru.cari;
        kunjungi(baru);
    };

    // Debounce 300 ms untuk kolom pencarian: tiap huruf yang diketik akan jadi
    // satu kueri LIKE ke tabel terbesar di sistem kalau dikirim apa adanya.
    useEffect(() => {
        if (nilai.cari === cariTerpasang.current) return;

        const t = setTimeout(() => {
            cariTerpasang.current = nilai.cari;
            kunjungi(nilai);
        }, 300);

        return () => clearTimeout(t);
    }, [nilai, kunjungi]);

    const adaSaringan = Object.values(filter).some((v) => v !== '');
    const kueriEkspor = new URLSearchParams(bersih(filter)).toString();

    const kartu = [
        { kunci: '', label: 'Semua', nilai: ringkasan.berhasil + ringkasan.gagal },
        { kunci: 'berhasil', label: 'Terkirim', nilai: ringkasan.berhasil },
        { kunci: 'gagal', label: 'Gagal', nilai: ringkasan.gagal },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Riwayat Pesan" />

            <div className="flex flex-col gap-6 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-semibold">Riwayat Pesan</h1>
                        <p className="text-muted-foreground text-sm">
                            {riwayat.total.toLocaleString('id-ID')} pesan terkirim
                            {adaSaringan && ' (tersaring)'}
                        </p>
                    </div>

                    {/* Tautan biasa, bukan router.visit: unduhan harus ditangani
                        peramban. Inertia akan mencoba membaca balasannya sebagai
                        JSON dan berkasnya tidak pernah tersimpan.

                        Alamatnya disusun dari prop `filter` — saringan yang sudah
                        DITERIMA server — bukan dari state lokal, supaya isi CSV
                        selalu sama dengan yang sedang tampil di layar walau
                        pengguna menekan Unduh di tengah jeda debounce. */}
                    {riwayat.total > 0 && (
                        <Button variant="outline" size="sm" asChild>
                            <a href={`/riwayat/ekspor${kueriEkspor ? `?${kueriEkspor}` : ''}`}>
                                <Download className="h-4 w-4" />
                                Unduh CSV
                            </a>
                        </Button>
                    )}
                </div>

                <div className="grid grid-cols-3 gap-3">
                    {kartu.map((k) => (
                        <button
                            key={k.label}
                            onClick={() => ubah({ status: k.kunci })}
                            className={`rounded-lg border p-3 text-left transition-colors ${
                                nilai.status === k.kunci ? 'border-primary bg-primary/5' : 'hover:bg-muted/50'
                            }`}
                        >
                            <div className="text-lg font-semibold">{k.nilai.toLocaleString('id-ID')}</div>
                            <div className="text-muted-foreground text-xs">{k.label}</div>
                        </button>
                    ))}
                </div>

                <Card>
                    <CardContent className="grid gap-3 py-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div className="grid gap-1.5">
                            <Label htmlFor="dari" className="text-xs">
                                Dari tanggal
                            </Label>
                            <Input
                                id="dari"
                                type="date"
                                value={nilai.dari}
                                max={nilai.sampai || undefined}
                                onChange={(e) => ubah({ dari: e.target.value })}
                                // Tanpa color-scheme, ikon kalender bawaan
                                // peramban tetap terang di atas latar gelap.
                                className="dark:[color-scheme:dark]"
                            />
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="sampai" className="text-xs">
                                Sampai tanggal
                            </Label>
                            <Input
                                id="sampai"
                                type="date"
                                value={nilai.sampai}
                                min={nilai.dari || undefined}
                                onChange={(e) => ubah({ sampai: e.target.value })}
                                className="dark:[color-scheme:dark]"
                            />
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="device" className="text-xs">
                                Nomor pengirim
                            </Label>
                            <Select value={nilai.device || SEMUA} onValueChange={(v) => ubah({ device: v === SEMUA ? '' : v })}>
                                <SelectTrigger id="device">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={SEMUA}>Semua nomor</SelectItem>
                                    {nomorPengirim.map((n) => (
                                        <SelectItem key={n.id} value={String(n.id)}>
                                            {n.label || n.nama}
                                            {n.nomor && ` · ${n.nomor}`}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="asal" className="text-xs">
                                Asal pesan
                            </Label>
                            <Select value={nilai.asal || SEMUA} onValueChange={(v) => ubah({ asal: v === SEMUA ? '' : v })}>
                                <SelectTrigger id="asal">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={SEMUA}>Semua asal</SelectItem>
                                    {pilihanAsal.map((a) => (
                                        <SelectItem key={a.nilai} value={a.nilai}>
                                            {a.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="relative sm:col-span-2 lg:col-span-4">
                            <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2" />
                            <Input
                                placeholder="Cari isi pesan atau nomor tujuan…"
                                value={nilai.cari}
                                maxLength={100}
                                onChange={(e) => setNilai((n) => ({ ...n, cari: e.target.value }))}
                                className="pr-24 pl-9"
                            />
                            <div className="absolute top-1/2 right-2 flex -translate-y-1/2 items-center gap-1">
                                {isLoading && <LoaderCircle className="text-muted-foreground h-4 w-4 animate-spin" />}
                                {adaSaringan && (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => ubah({ dari: '', sampai: '', device: '', asal: '', status: '', cari: '' })}
                                    >
                                        <X className="h-4 w-4" />
                                        Reset
                                    </Button>
                                )}
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {riwayat.data.length === 0 ? (
                    <Card>
                        <CardContent className="flex flex-col items-center gap-3 py-12 text-center">
                            <History className="text-muted-foreground h-10 w-10" />
                            <div>
                                <p className="font-medium">{adaSaringan ? 'Tidak ada pesan yang cocok' : 'Belum ada pesan terkirim'}</p>
                                <p className="text-muted-foreground text-sm">
                                    {adaSaringan
                                        ? 'Coba longgarkan rentang tanggal atau kosongkan pencarian.'
                                        : 'Riwayat terisi sendiri begitu kampanye berjalan atau kamu membalas dari Inbox.'}
                                </p>
                            </div>
                        </CardContent>
                    </Card>
                ) : (
                    <Card>
                        <CardContent className="p-0">
                            <div className="overflow-x-auto">
                                {/* Tabel diredupkan selagi halaman berikutnya
                                    diambil — bukan dikosongkan. Mengosongkannya
                                    membuat tinggi halaman melompat dan posisi
                                    gulir hilang tiap kali saringan diubah. */}
                                <table className={`w-full text-sm transition-opacity ${isLoading ? 'opacity-50' : ''}`}>
                                    <thead className="border-b">
                                        <tr className="text-muted-foreground text-left">
                                            <th className="p-3 font-medium whitespace-nowrap">Waktu</th>
                                            <th className="p-3 font-medium">Pengirim</th>
                                            <th className="p-3 font-medium">Tujuan</th>
                                            <th className="p-3 font-medium">Isi pesan</th>
                                            <th className="p-3 font-medium">Asal</th>
                                            <th className="p-3 font-medium">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {riwayat.data.map((b) => (
                                            <tr key={b.id} className="border-b align-top last:border-0">
                                                <td className="text-muted-foreground p-3 text-xs whitespace-nowrap">{waktu(b.dikirim_at)}</td>
                                                <td className="p-3 text-xs">
                                                    <div>{b.pengirim ?? '—'}</div>
                                                    {b.pengirim_nomor && <div className="text-muted-foreground font-mono">{b.pengirim_nomor}</div>}
                                                </td>
                                                <td className="p-3 font-mono text-xs whitespace-nowrap">{b.tujuan}</td>
                                                <td className="max-w-md p-3">
                                                    {b.isi ? (
                                                        <p className="line-clamp-3 whitespace-pre-wrap">{b.isi}</p>
                                                    ) : (
                                                        // Kiriman sebelum kolom `isi` ada memang tidak
                                                        // punya teks; katakan apa adanya daripada
                                                        // menampilkan sel kosong yang terbaca seperti
                                                        // pesan kosong.
                                                        <span className="text-muted-foreground text-xs italic">teks tidak tercatat</span>
                                                    )}
                                                </td>
                                                <td className="text-muted-foreground p-3 text-xs whitespace-nowrap">
                                                    {LABEL_ASAL[b.asal] ?? b.asal}
                                                </td>
                                                <td className="p-3">
                                                    <Badge
                                                        className={`border-0 whitespace-nowrap ${
                                                            b.berhasil
                                                                ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400'
                                                                : 'bg-red-500/15 text-red-700 dark:text-red-400'
                                                        }`}
                                                    >
                                                        {LABEL_STATUS[b.status] ?? b.status}
                                                    </Badge>
                                                    {b.pesan_error && <p className="text-muted-foreground mt-1 max-w-xs text-xs">{b.pesan_error}</p>}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {riwayat.links.length > 3 && (
                    <div className="flex flex-wrap items-center justify-center gap-1">
                        {riwayat.links.map((l, i) => (
                            <Button
                                key={i}
                                size="sm"
                                variant={l.active ? 'default' : 'outline'}
                                disabled={!l.url}
                                onClick={() =>
                                    l.url &&
                                    router.visit(l.url, {
                                        preserveState: true,
                                        preserveScroll: true,
                                        only: ['riwayat', 'ringkasan', 'filter'],
                                        onStart: () => setIsLoading(true),
                                        onFinish: () => setIsLoading(false),
                                    })
                                }
                            >
                                {/* Label paginasi Laravel memuat entitas HTML
                                    (&laquo;). Diterjemahkan manual supaya tidak
                                    perlu dangerouslySetInnerHTML untuk teks
                                    sesederhana panah halaman. */}
                                {l.label.replace('&laquo;', '«').replace('&raquo;', '»')}
                            </Button>
                        ))}
                    </div>
                )}

                {riwayat.total > 0 && (
                    <p className="text-muted-foreground text-center text-xs">
                        Menampilkan {riwayat.from ?? 0}–{riwayat.to ?? 0} dari {riwayat.total.toLocaleString('id-ID')} pesan
                    </p>
                )}
            </div>
        </AppLayout>
    );
}
