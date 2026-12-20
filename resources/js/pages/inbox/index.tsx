import { Head, router, useForm } from '@inertiajs/react';
import { Bell, BellOff, Bot, LoaderCircle, MessageSquare, Paperclip, Search, Send, User } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';

import {
    isiKosong,
    muatanUntukKirim,
    periksaIsi,
    punyaTeks,
    teksUntukKirim,
    type IsiPesan,
    type JenisPesan,
    type MuatanPesan,
} from '@/components/pesan/jenis';
import PenyusunPesan from '@/components/pesan/penyusun-pesan';
import PratinjauPesan from '@/components/pesan/pratinjau-pesan';
import { FlashPanel } from '@/components/panel/flash-panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { apiGet } from '@/lib/api';
import { bunyikanLonceng, loncengMenyala, setLonceng } from '@/lib/lonceng';
import { type BreadcrumbItem } from '@/types';

interface RingkasPercakapan {
    id: number;
    nomor: string;
    nama: string | null;
    device: string | null;
    cuplikan: string | null;
    pada: string | null;
    belum_dibaca: number;
}

interface PesanItem {
    id: number;
    arah: 'masuk' | 'keluar';
    isi: string;
    sumber: 'kampanye' | 'otomatis' | 'manual' | 'masuk';
    pada: string | null;
    /** Jenis pesan; 'text' untuk seluruh riwayat lama. */
    tipe?: string;
    /** Terisi untuk kiriman non-teks — lihat migrasi media_url pada tabel pesan. */
    media_url?: string | null;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Inbox', href: '/inbox' }];

const LABEL_SUMBER: Record<PesanItem['sumber'], string | null> = {
    kampanye: 'kampanye',
    otomatis: 'balasan otomatis',
    manual: null,
    masuk: null,
};

function jam(iso: string | null): string {
    if (!iso) return '';
    const d = new Date(iso);
    const hariIni = new Date().toDateString() === d.toDateString();
    return hariIni
        ? d.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })
        : d.toLocaleDateString('id-ID', { day: '2-digit', month: 'short' });
}

export default function Inbox({
    percakapan: awal,
    terpilih: terpilihAwal,
    cari: cariAwal,
    jenisDidukung = ['teks'],
}: {
    percakapan: RingkasPercakapan[];
    terpilih: number | null;
    cari: string;
    /**
     * Jenis pesan yang endpoint balas sudah bisa kirim — dikirim server.
     *
     * Bakunya 'teks' saja, sama seperti di halaman kampanye: menawarkan jenis
     * yang belum ditangani controller berarti mengirim ringkasan teks ke orang
     * yang mengira dia akan menerima gambar.
     */
    jenisDidukung?: JenisPesan[];
}) {
    const [daftar, setDaftar] = useState(awal);
    const [cari, setCari] = useState(cariAwal);
    const [aktif, setAktif] = useState<number | null>(terpilihAwal);
    const [thread, setThread] = useState<PesanItem[]>([]);
    const [judul, setJudul] = useState<{ nama: string | null; nomor: string; device: string | null; kampanye: string | null } | null>(null);
    const [memuat, setMemuat] = useState(false);
    const bawah = useRef<HTMLDivElement>(null);

    // Deteksi pesan masuk TIDAK dilakukan di sini, melainkan di layout lewat
    // usePantauInbox() — supaya lonceng tetap berbunyi walau pengguna sedang
    // membuka halaman lain. Kalau halaman ini ikut mendeteksi, loncengnya
    // berbunyi dua kali saat pengguna kebetulan sedang di Inbox.
    const [bunyi, setBunyi] = useState(loncengMenyala);

    const [isi, setIsi] = useState<IsiPesan>(() => isiKosong());

    const { setData, post, processing, reset } = useForm({
        // `isi` tetap berisi teks dan tetap wajib — endpoint balas membacanya
        // sebagai badan pesan, dan untuk jenis yang tak punya teks (lokasi,
        // vcard) ia diisi ringkasan supaya cuplikan percakapan tidak kosong.
        isi: '',
        jenis_pesan: 'teks' as JenisPesan,
        pesan_media: null as MuatanPesan,
    });

    const ubahIsi = (baru: IsiPesan) => {
        setIsi(baru);
        setData({
            isi: teksUntukKirim(baru),
            jenis_pesan: baru.jenis,
            pesan_media: muatanUntukKirim(baru),
        });
    };

    const galatIsi = periksaIsi(isi);

    const bukaThread = useCallback(async (id: number) => {
        setMemuat(true);
        setAktif(id);
        try {
            const hasil = await apiGet<{ percakapan: typeof judul; pesan: PesanItem[] }>(`/inbox/${id}/thread`);
            setThread(hasil.pesan);
            setJudul(hasil.percakapan);
            setDaftar((d) => d.map((p) => (p.id === id ? { ...p, belum_dibaca: 0 } : p)));
        } finally {
            setMemuat(false);
        }
    }, []);

    // Muat ulang daftar tiap 10 detik supaya pesan baru muncul tanpa refresh.
    // Thread yang sedang dibuka ikut disegarkan.
    useEffect(() => {
        const t = setInterval(async () => {
            try {
                const hasil = await apiGet<{ percakapan: RingkasPercakapan[] }>(
                    `/inbox/daftar${cari ? `?cari=${encodeURIComponent(cari)}` : ''}`,
                );
                setDaftar(hasil.percakapan);
                if (aktif) {
                    const t2 = await apiGet<{ pesan: PesanItem[] }>(`/inbox/${aktif}/thread`);
                    setThread(t2.pesan);
                }
            } catch {
                /* diamkan — coba lagi di putaran berikutnya */
            }
        }, 10000);
        return () => clearInterval(t);
    }, [aktif, cari]);

    useEffect(() => {
        if (terpilihAwal) void bukaThread(terpilihAwal);
    }, [terpilihAwal, bukaThread]);

    useEffect(() => {
        bawah.current?.scrollIntoView({ behavior: 'smooth' });
    }, [thread]);

    const belumDibacaTotal = daftar.reduce((t, p) => t + p.belum_dibaca, 0);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Inbox" />

            <div className="flex h-[calc(100vh-8rem)] flex-col gap-4 p-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-semibold">Inbox</h1>
                        <p className="text-muted-foreground text-sm">
                            {daftar.length} percakapan
                            {belumDibacaTotal > 0 && ` · ${belumDibacaTotal} belum dibaca`}
                        </p>
                    </div>

                    <Button
                        size="sm"
                        variant="outline"
                        title={
                            bunyi
                                ? 'Lonceng menyala — klik untuk membisukan'
                                : 'Lonceng bisu — klik untuk menyalakan'
                        }
                        onClick={() => {
                            const baru = !bunyi;
                            setLonceng(baru);
                            setBunyi(baru);
                            // Bunyikan contohnya saat dinyalakan: sekalian
                            // membangunkan audio lewat klik ini, jadi pesan
                            // masuk pertama nanti tidak ditolak peramban.
                            if (baru) bunyikanLonceng();
                        }}
                    >
                        {bunyi ? <Bell className="h-4 w-4" /> : <BellOff className="h-4 w-4" />}
                        {bunyi ? 'Bunyi menyala' : 'Bisu'}
                    </Button>
                </div>

                <div className="grid min-h-0 flex-1 gap-4 lg:grid-cols-[20rem_1fr]">
                    {/* Daftar percakapan */}
                    <Card className="flex min-h-0 flex-col">
                        <div className="border-b p-3">
                            <div className="relative">
                                <Search className="text-muted-foreground absolute top-2.5 left-2 h-4 w-4" />
                                <Input
                                    value={cari}
                                    onChange={(e) => setCari(e.target.value)}
                                    onKeyDown={(e) =>
                                        e.key === 'Enter' &&
                                        router.get('/inbox', { cari }, { preserveState: true, replace: true })
                                    }
                                    placeholder="Cari nama atau nomor…"
                                    className="pl-8"
                                />
                            </div>
                        </div>

                        <div className="min-h-0 flex-1 overflow-y-auto">
                            {daftar.length === 0 ? (
                                <div className="text-muted-foreground flex flex-col items-center gap-2 p-8 text-center text-sm">
                                    <MessageSquare className="h-8 w-8" />
                                    Belum ada percakapan masuk.
                                </div>
                            ) : (
                                daftar.map((p) => (
                                    <button
                                        key={p.id}
                                        onClick={() => bukaThread(p.id)}
                                        className={`hover:bg-muted/50 flex w-full items-start gap-3 border-b p-3 text-left transition-colors ${
                                            aktif === p.id ? 'bg-muted' : ''
                                        }`}
                                    >
                                        <div className="bg-muted flex h-9 w-9 shrink-0 items-center justify-center rounded-full">
                                            <User className="text-muted-foreground h-4 w-4" />
                                        </div>
                                        <div className="min-w-0 flex-1">
                                            <div className="flex items-baseline justify-between gap-2">
                                                <span className="truncate text-sm font-medium">
                                                    {p.nama || p.nomor}
                                                </span>
                                                <span className="text-muted-foreground shrink-0 text-xs">
                                                    {jam(p.pada)}
                                                </span>
                                            </div>
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="text-muted-foreground truncate text-xs">
                                                    {p.cuplikan ?? '—'}
                                                </span>
                                                {p.belum_dibaca > 0 && (
                                                    <Badge className="h-5 min-w-5 shrink-0 justify-center rounded-full px-1.5 text-[10px]">
                                                        {p.belum_dibaca}
                                                    </Badge>
                                                )}
                                            </div>
                                        </div>
                                    </button>
                                ))
                            )}
                        </div>
                    </Card>

                    {/* Thread */}
                    <Card className="flex min-h-0 flex-col">
                        {!aktif ? (
                            <CardContent className="text-muted-foreground flex flex-1 flex-col items-center justify-center gap-2 text-sm">
                                <MessageSquare className="h-10 w-10" />
                                Pilih percakapan di sebelah kiri.
                            </CardContent>
                        ) : (
                            <>
                                <div className="flex items-center justify-between border-b p-3">
                                    <div className="min-w-0">
                                        <div className="truncate font-medium">{judul?.nama || judul?.nomor}</div>
                                        <div className="text-muted-foreground truncate text-xs">
                                            {judul?.nomor}
                                            {judul?.device && ` · lewat ${judul.device}`}
                                            {judul?.kampanye && ` · dari kampanye ${judul.kampanye}`}
                                        </div>
                                    </div>
                                    {memuat && <LoaderCircle className="text-muted-foreground h-4 w-4 animate-spin" />}
                                </div>

                                <div className="min-h-0 flex-1 space-y-3 overflow-y-auto p-4">
                                    {thread.map((m) => (
                                        <div
                                            key={m.id}
                                            className={`flex ${m.arah === 'keluar' ? 'justify-end' : 'justify-start'}`}
                                        >
                                            <div
                                                className={`max-w-[75%] rounded-lg px-3 py-2 text-sm whitespace-pre-wrap ${
                                                    m.arah === 'keluar'
                                                        ? 'bg-primary text-primary-foreground'
                                                        : 'bg-muted'
                                                }`}
                                            >
                                                {m.media_url &&
                                                    (m.tipe === 'media' || m.tipe === 'stiker' ? (
                                                        <img
                                                            src={m.media_url}
                                                            alt={m.isi}
                                                            loading="lazy"
                                                            className="mb-1 max-h-56 rounded-md"
                                                            // Berkas non-gambar (video, dokumen) memakai URL
                                                            // yang sama tapi tidak bisa dirender <img>;
                                                            // tautannya di bawah yang tetap berguna.
                                                            onError={(e) => (e.currentTarget.style.display = 'none')}
                                                        />
                                                    ) : null)}

                                                {m.media_url && (
                                                    <a
                                                        href={m.media_url}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="mb-1 flex items-center gap-1 text-xs underline"
                                                    >
                                                        <Paperclip className="h-3 w-3" />
                                                        Buka lampiran
                                                    </a>
                                                )}

                                                {m.isi}
                                                <div
                                                    className={`mt-1 flex items-center gap-1 text-[10px] ${
                                                        m.arah === 'keluar'
                                                            ? 'text-primary-foreground/70'
                                                            : 'text-muted-foreground'
                                                    }`}
                                                >
                                                    {LABEL_SUMBER[m.sumber] && (
                                                        <>
                                                            <Bot className="h-3 w-3" />
                                                            {LABEL_SUMBER[m.sumber]} ·
                                                        </>
                                                    )}
                                                    {jam(m.pada)}
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                    <div ref={bawah} />
                                </div>

                                <form
                                    className="flex flex-col gap-2 border-t p-3"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        post(`/inbox/${aktif}/balas`, {
                                            preserveScroll: true,
                                            onSuccess: () => {
                                                reset();
                                                // Bentuk kerjanya ikut dikosongkan; `reset()` hanya
                                                // mengembalikan data form, dan tanpa ini kolom
                                                // lokasi/polling masih terisi kiriman sebelumnya.
                                                setIsi(isiKosong());
                                                if (aktif) void bukaThread(aktif);
                                            },
                                        });
                                    }}
                                >
                                    {/* Pemilih jenis di atas kolom ketik: kolom itu merangkap
                                        caption, jadi jenisnya harus sudah dipilih sebelum
                                        mengetik supaya labelnya tidak berubah di tengah jalan. */}
                                    <FlashPanel />
                                    {jenisDidukung.length > 1 && (
                                        <PenyusunPesan
                                            nilai={isi}
                                            onChange={ubahIsi}
                                            jenisDidukung={jenisDidukung}
                                            ringkas
                                            tanpaTeks
                                        />
                                    )}

                                    {isi.jenis !== 'teks' && <PratinjauPesan isi={isi} />}

                                    <div className="flex gap-2">
                                        {punyaTeks(isi.jenis) && (
                                            <Input
                                                value={isi.teks}
                                                onChange={(e) => ubahIsi({ ...isi, teks: e.target.value })}
                                                placeholder={
                                                    isi.jenis === 'media'
                                                        ? 'Caption (opsional)…'
                                                        : isi.jenis === 'saluran'
                                                          ? 'Isi pesan saluran…'
                                                          : 'Ketik balasan…'
                                                }
                                                autoComplete="off"
                                            />
                                        )}
                                        <Button
                                            type="submit"
                                            className={punyaTeks(isi.jenis) ? '' : 'w-full'}
                                            disabled={processing || galatIsi !== null}
                                            title={galatIsi ?? 'Kirim'}
                                        >
                                            {processing ? (
                                                <LoaderCircle className="h-4 w-4 animate-spin" />
                                            ) : (
                                                <Send className="h-4 w-4" />
                                            )}
                                            {punyaTeks(isi.jenis) ? '' : 'Kirim'}
                                        </Button>
                                    </div>
                                </form>
                            </>
                        )}
                    </Card>
                </div>
            </div>
        </AppLayout>
    );
}
