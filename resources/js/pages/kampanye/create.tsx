import { Head, Link, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowDown,
    ArrowLeft,
    ArrowRight,
    Check,
    CheckSquare,
    LoaderCircle,
    Plus,
    Square,
    Trash2,
} from 'lucide-react';
import { useEffect, useState } from 'react';

import InputError from '@/components/input-error';
import PenyusunPesan from '@/components/pesan/penyusun-pesan';
import {
    JENIS_PESAN,
    isiDariMuatan,
    footerTerkirim,
    mendukungSpintax,
    muatanUntukKirim,
    periksaIsi,
    teksUntukKirim,
    type IsiPesan,
    type JenisPesan,
    type MuatanPesan,
} from '@/components/pesan/jenis';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { apiPost } from '@/lib/api';
import { type BreadcrumbItem } from '@/types';

interface Daftar {
    id: number;
    nama: string;
    siap_kirim: number;
    belum_dicek: number;
}

interface Device {
    id: number;
    nama: string;
    label: string | null;
    status: string;
    kuota_efektif: number;
    terpakai_hari_ini: number;
    warmup: { aktif: boolean; hari: number; batas: number; target: number };
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Kampanye', href: '/kampanye' },
    { title: 'Baru', href: '/kampanye/baru' },
];

const LANGKAH = ['Kontak', 'Pesan', 'Balasan otomatis', 'Nomor pengirim', 'Jadwal'];

/** Kampanye yang sedang disunting; tidak ada = sedang membuat baru. */
interface KampanyeDraf {
    id: number;
    nama: string;
    daftar_kontak_id: number;
    pesan: string;
    jenis_pesan?: JenisPesan;
    pesan_media?: MuatanPesan;
    footer: string | null;
    devices: number[];
    jam_mulai: string;
    jam_selesai: string;
    jeda_min: number;
    jeda_maks: number;
    kuota_harian: number;
    balasan: { isi: string; aktif: boolean }[];
}

/**
 * Dipakai untuk MEMBUAT dan MENYUNTING kampanye.
 *
 * Sengaja satu komponen, bukan dua halaman kembar: form kampanye punya banyak
 * aturan halus (kapasitas, pratinjau spintax, corong balasan) dan menyalinnya
 * ke halaman kedua berarti dua versi yang cepat atau lambat berbeda.
 */
export default function KampanyeCreate({
    daftarKontak,
    devices,
    kampanye,
    modeKirim,
    jarakMinDetik,
    jenisDidukung = ['teks'],
}: {
    daftarKontak: Daftar[];
    devices: Device[];
    kampanye?: KampanyeDraf;
    modeKirim: string;
    jarakMinDetik: number;
    /**
     * Jenis pesan yang MESIN KIRIMNYA sudah paham — dikirim server.
     *
     * Bakunya sengaja cuma 'teks'. Kampanye menembak ratusan sampai ribuan
     * nomor sekaligus, jadi menawarkan jenis yang belum didukung job pengirim
     * bukan sekadar tombol yang tidak berfungsi: ringkasannya akan terkirim
     * sebagai teks biasa ke seluruh daftar, dan itu tidak bisa ditarik kembali.
     */
    jenisDidukung?: JenisPesan[];
}) {
    const menyunting = kampanye !== undefined;

    const [langkah, setLangkah] = useState(0);
    const [pratinjau, setPratinjau] = useState<{ contoh: string[]; variasi: number } | null>(null);
    const [memuatPratinjau, setMemuatPratinjau] = useState(false);

    const [isi, setIsi] = useState<IsiPesan>(() =>
        isiDariMuatan(kampanye?.jenis_pesan ?? 'teks', kampanye?.pesan ?? '', kampanye?.pesan_media ?? null),
    );

    const { data, setData, post, put, processing, errors } = useForm({
        nama: kampanye?.nama ?? '',
        daftar_kontak_id: kampanye?.daftar_kontak_id ?? 0,
        // `pesan` tetap berisi TEKS dan tetap jadi satu-satunya yang dibaca
        // mesin kirim untuk kampanye teks — bentuknya tidak diubah supaya
        // kampanye lama yang sedang berjalan tidak ikut terpengaruh.
        pesan: kampanye?.pesan ?? '',
        jenis_pesan: (kampanye?.jenis_pesan ?? 'teks') as JenisPesan,
        pesan_media: (kampanye?.pesan_media ?? null) as MuatanPesan,
        footer: kampanye?.footer ?? '',
        balasan: (kampanye?.balasan ?? []) as { isi: string; aktif: boolean }[],
        devices: (kampanye?.devices ?? []) as number[],
        jam_mulai: kampanye?.jam_mulai ?? '09:00',
        jam_selesai: kampanye?.jam_selesai ?? '17:00',
        jeda_min: kampanye?.jeda_min ?? 45,
        jeda_maks: kampanye?.jeda_maks ?? 120,
        kuota_harian: kampanye?.kuota_harian ?? 0,
        mulai_pada: '',
    });

    // Isi pesan disimpan DUA KALI: sebagai `isi` (bentuk kerja komponen) dan
    // sebagai tiga field di form. Dijaga selaras di satu tempat ini, bukan
    // ditransformasi saat submit — supaya validasi server yang gagal
    // mengembalikan pesan ke field yang memang dikirim, dan pratinjau spintax
    // membaca teks yang sama persis dengan yang akan disimpan.
    const ubahIsi = (baru: IsiPesan) => {
        setIsi(baru);
        setData({
            ...data,
            pesan: teksUntukKirim(baru),
            jenis_pesan: baru.jenis,
            pesan_media: muatanUntukKirim(baru),
            // Footer DIKOSONGKAN saat pindah ke jenis yang tidak mengirimnya.
            //
            // Kolomnya cuma disembunyikan, nilainya tetap tersimpan di form —
            // jadi footer yang diketik saat jenis masih Teks ikut tersimpan ke
            // kampanye berjenis Tombol, lalu MENANG atas footer yang diketik
            // pengguna di panel Tombol. Ribuan penerima melihat footer yang
            // salah, dan yang diketik terakhir tidak muncul di mana pun.
            footer: footerTerkirim(baru.jenis) ? data.footer : '',
        });
    };

    const daftarTerpilih = daftarKontak.find((d) => d.id === data.daftar_kontak_id);
    const tersambung = devices.filter((d) => d.status === 'connected');

    // Daftar kosong SUDAH berarti "semua nomor" — tombolnya bukan sekadar
    // menghemat klik, tapi juga membuat pilihan itu terlihat satu per satu.
    // Bedanya nyata: daftar kosong ikut memakai nomor yang ditautkan NANTI,
    // sedangkan daftar yang diisi terkunci pada nomor yang ada sekarang.
    const semuaTerpilih = tersambung.length > 0 && data.devices.length === tersambung.length;
    const dipakai = data.devices.length > 0 ? tersambung.filter((d) => data.devices.includes(d.id)) : tersambung;
    const kapasitas = dipakai.reduce((t, d) => t + d.kuota_efektif, 0);
    const kapasitasKuota = data.kuota_harian > 0 ? Math.min(kapasitas, data.kuota_harian) : kapasitas;

    // JAM KIRIM IKUT MEMBATASI, bukan cuma kuota nomor.
    //
    // Rumus lama hanya menjumlahkan kuota, dan angkanya bisa jauh meleset:
    // 6 nomor x kuota 100 dilaporkan 600 pesan/hari padahal jam kirimnya
    // 16:25–17:00 (35 menit) dengan jeda ~25 detik — yang benar-benar muat 84.
    // Cerminan dari Kampanye::kapasitasJendela() di sisi server, yang tetap
    // jadi acuan sebenarnya.
    const kapasitasEfektif = (() => {
        const menit = (jam: string) => {
            const [h, m] = jam.split(':').map(Number);
            return Number.isFinite(h) && Number.isFinite(m) ? h * 60 + m : null;
        };

        const mulai = menit(data.jam_mulai);
        const selesai = menit(data.jam_selesai);

        if (mulai === null || selesai === null) return kapasitasKuota;

        const detik = ((selesai > mulai ? selesai - mulai : selesai + 1440 - mulai) || 1440) * 60;
        const jedaRata = Math.max(1, (Number(data.jeda_min) + Number(data.jeda_maks)) / 2);
        const n = Math.max(1, dipakai.length);

        const jarak = modeKirim === 'bergiliran' ? jedaRata : Math.max(jedaRata / n, jarakMinDetik);
        const muat = Math.floor(detik / jarak);

        return kapasitasKuota > 0 ? Math.min(kapasitasKuota, muat) : muat;
    })();
    const sasaran = daftarTerpilih?.siap_kirim ?? 0;
    const perkiraanHari = kapasitasEfektif > 0 ? Math.ceil(sasaran / kapasitasEfektif) : null;

    // Pratinjau pesan diambil dari server supaya aturan spintax-nya sama persis
    // dengan yang dipakai saat mengirim — bukan implementasi kedua di peramban
    // yang bisa berbeda diam-diam.
    useEffect(() => {
        // Spintax dan penanda {nama} hanya diurai untuk teks dan caption media.
        // Untuk jenis lain kurung kurawal terkirim apa adanya, jadi menampilkan
        // pratinjau di sana justru menjanjikan sesuatu yang tidak terjadi.
        if (langkah !== 1 || !mendukungSpintax(isi.jenis) || data.pesan.trim() === '') {
            setPratinjau(null);
            return;
        }

        const t = setTimeout(async () => {
            setMemuatPratinjau(true);
            try {
                const hasil = await apiPost<{ contoh: string[]; variasi: number }>(
                    `/kampanye/pratinjau?pesan=${encodeURIComponent(data.pesan)}`,
                );
                setPratinjau(hasil);
            } catch {
                setPratinjau(null);
            } finally {
                setMemuatPratinjau(false);
            }
        }, 400);

        return () => clearTimeout(t);
    }, [data.pesan, isi.jenis, langkah]);

    const galatIsi = periksaIsi(isi);

    const bisaLanjut = [
        data.nama.trim() !== '' && data.daftar_kontak_id > 0 && sasaran > 0,
        galatIsi === null,
        // Balasan otomatis boleh dilewati; yang tidak boleh cuma langkah kosong.
        data.balasan.every((b) => b.isi.trim() !== ''),
        true, // kolam nomor boleh kosong = pakai semua yang tersambung
        data.jam_mulai < data.jam_selesai && data.jeda_min <= data.jeda_maks,
    ][langkah];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={menyunting ? `Sunting ${kampanye.nama}` : 'Kampanye baru'} />

            <div className="mx-auto flex w-full max-w-3xl flex-col gap-6 p-4">
                <div className="flex items-center gap-2">
                    {LANGKAH.map((l, i) => (
                        <div key={l} className="flex flex-1 items-center gap-2">
                            <div
                                className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-medium ${
                                    i < langkah
                                        ? 'bg-primary text-primary-foreground'
                                        : i === langkah
                                          ? 'bg-primary text-primary-foreground'
                                          : 'bg-muted text-muted-foreground'
                                }`}
                            >
                                {i < langkah ? <Check className="h-3.5 w-3.5" /> : i + 1}
                            </div>
                            <span className={`hidden text-sm sm:inline ${i === langkah ? 'font-medium' : 'text-muted-foreground'}`}>
                                {l}
                            </span>
                            {i < LANGKAH.length - 1 && <div className="bg-border h-px flex-1" />}
                        </div>
                    ))}
                </div>

                <Card>
                    <CardContent className="flex flex-col gap-5 py-6">
                        {langkah === 0 && (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="nama">Nama kampanye</Label>
                                    <Input
                                        id="nama"
                                        value={data.nama}
                                        onChange={(e) => setData('nama', e.target.value)}
                                        placeholder="Promo Agustus"
                                        autoFocus
                                    />
                                    <InputError message={errors.nama} />
                                </div>

                                <div className="grid gap-2">
                                    <Label>Daftar kontak</Label>
                                    {daftarKontak.length === 0 ? (
                                        <p className="text-muted-foreground text-sm">
                                            Belum ada daftar kontak.{' '}
                                            <Link href="/kontak" className="underline">
                                                Unggah dulu
                                            </Link>
                                            .
                                        </p>
                                    ) : (
                                        <div className="grid gap-2">
                                            {daftarKontak.map((d) => (
                                                <button
                                                    key={d.id}
                                                    type="button"
                                                    onClick={() => setData('daftar_kontak_id', d.id)}
                                                    className={`rounded-lg border p-3 text-left transition-colors ${
                                                        data.daftar_kontak_id === d.id
                                                            ? 'border-primary bg-primary/5'
                                                            : 'hover:bg-muted/50'
                                                    }`}
                                                >
                                                    <div className="font-medium">{d.nama}</div>
                                                    <div className="text-muted-foreground text-xs">
                                                        {d.siap_kirim} nomor siap kirim
                                                        {d.belum_dicek > 0 && ` · ${d.belum_dicek} belum dicek`}
                                                    </div>
                                                </button>
                                            ))}
                                        </div>
                                    )}
                                    <InputError message={errors.daftar_kontak_id} />
                                </div>

                                {daftarTerpilih && daftarTerpilih.siap_kirim === 0 && (
                                    <p className="text-destructive flex items-start gap-2 text-sm">
                                        <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                                        Daftar ini belum punya nomor terverifikasi. Jalankan “Cek ke WhatsApp” dulu —
                                        mengirim ke nomor tak terdaftar menaikkan rasio gagal, dan itu yang membuat
                                        nomor pengirim dibatasi.
                                    </p>
                                )}

                                {daftarTerpilih && daftarTerpilih.belum_dicek > 0 && daftarTerpilih.siap_kirim > 0 && (
                                    <p className="text-muted-foreground text-sm">
                                        {daftarTerpilih.belum_dicek} nomor belum dicek dan tidak akan ikut dikirimi.
                                    </p>
                                )}
                            </>
                        )}

                        {langkah === 1 && (
                            <>
                                <PenyusunPesan
                                    nilai={isi}
                                    onChange={ubahIsi}
                                    jenisDidukung={jenisDidukung}
                                    galatTeks={errors.pesan}
                                    autoFocus
                                />

                                {mendukungSpintax(isi.jenis) && (
                                    <p className="text-muted-foreground -mt-2 text-xs leading-relaxed">
                                        <b>{'{nama}'}</b> diganti nama penerima. <b>{'{halo|hai|hi}'}</b> dipilih acak
                                        tiap pesan — variasi kalimat membuat pengiriman tidak terlihat seperti mesin.
                                    </p>
                                )}

                                <InputError message={errors.jenis_pesan ?? errors.pesan_media} />

                                {footerTerkirim(isi.jenis) && (
                                    <div className="grid gap-2">
                                        <Label htmlFor="footer">Footer (opsional)</Label>
                                        <Input
                                            id="footer"
                                            value={data.footer}
                                            onChange={(e) => setData('footer', e.target.value)}
                                            placeholder="Balas STOP untuk berhenti"
                                        />
                                        <InputError message={errors.footer} />
                                    </div>
                                )}

                                {(pratinjau || memuatPratinjau) && (
                                    <div className="bg-muted/50 rounded-lg border p-4">
                                        <div className="mb-2 flex items-center justify-between">
                                            <span className="text-sm font-medium">Contoh hasil</span>
                                            {pratinjau && (
                                                <Badge variant="outline">
                                                    {pratinjau.variasi.toLocaleString('id-ID')} variasi
                                                </Badge>
                                            )}
                                        </div>
                                        {memuatPratinjau ? (
                                            <LoaderCircle className="text-muted-foreground h-4 w-4 animate-spin" />
                                        ) : (
                                            <div className="flex flex-col gap-2">
                                                {pratinjau?.contoh.map((c, i) => (
                                                    <div key={i} className="bg-background rounded-md border p-2 text-sm whitespace-pre-wrap">
                                                        {c}
                                                        {data.footer && (
                                                            <div className="text-muted-foreground mt-2 text-xs italic">
                                                                {data.footer}
                                                            </div>
                                                        )}
                                                    </div>
                                                ))}
                                            </div>
                                        )}
                                        {pratinjau && pratinjau.variasi === 1 && (
                                            <p className="text-muted-foreground mt-2 text-xs">
                                                Semua penerima akan menerima kalimat yang sama persis. Tambahkan
                                                pilihan seperti {'{Halo|Hai}'} agar lebih bervariasi.
                                            </p>
                                        )}
                                    </div>
                                )}
                            </>
                        )}

                        {langkah === 2 && (
                            <>
                                <div>
                                    <Label>Balasan otomatis bertingkat</Label>
                                    <p className="text-muted-foreground mt-1 text-xs leading-relaxed">
                                        Dikirim berdasarkan <b>balasan ke berapa</b> dari penerima, bukan isi pesannya.
                                        Tiap orang berjalan di langkahnya sendiri. Boleh dikosongkan — bisa diatur
                                        belakangan di halaman kampanye.
                                    </p>
                                </div>

                                <div className="flex flex-col gap-3">
                                    <div className="bg-muted/50 text-muted-foreground rounded-md border border-dashed p-3 text-xs">
                                        Langkah 0 — pesan kampanye (sudah diisi di langkah sebelumnya)
                                    </div>

                                    {data.balasan.map((b, i) => (
                                        <div key={i}>
                                            <div className="text-muted-foreground mb-1 flex items-center gap-1 text-xs">
                                                <ArrowDown className="h-3 w-3" />
                                                kalau dia membalas{i === 0 ? '' : ` untuk ke-${i + 1} kali`}
                                            </div>
                                            <div className="rounded-lg border p-3">
                                                <div className="mb-2 flex items-center justify-between">
                                                    <span className="text-sm font-medium">Balasan {i + 1}</span>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="ghost"
                                                        className="text-destructive h-7 w-7 p-0"
                                                        onClick={() =>
                                                            setData(
                                                                'balasan',
                                                                data.balasan.filter((_, j) => j !== i),
                                                            )
                                                        }
                                                    >
                                                        <Trash2 className="h-3.5 w-3.5" />
                                                    </Button>
                                                </div>
                                                <textarea
                                                    value={b.isi}
                                                    onChange={(e) =>
                                                        setData(
                                                            'balasan',
                                                            data.balasan.map((x, j) =>
                                                                j === i ? { ...x, isi: e.target.value } : x,
                                                            ),
                                                        )
                                                    }
                                                    rows={3}
                                                    className="border-input bg-background focus-visible:ring-ring w-full rounded-md border p-2 text-sm focus-visible:ring-1 focus-visible:outline-none"
                                                    placeholder={
                                                        i === 0
                                                            ? '{Terima kasih|Makasih} {nama}, ini detail lengkapnya…'
                                                            : 'Mau saya kirimkan brosurnya?'
                                                    }
                                                />
                                            </div>
                                        </div>
                                    ))}

                                    {data.balasan.length < 10 && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setData('balasan', [...data.balasan, { isi: '', aktif: true }])
                                            }
                                        >
                                            <Plus className="h-4 w-4" />
                                            {data.balasan.length === 0 ? 'Tambah balasan otomatis' : 'Tambah langkah'}
                                        </Button>
                                    )}

                                    {data.balasan.length === 0 && (
                                        <p className="text-muted-foreground text-xs">
                                            Tanpa balasan otomatis, setiap balasan penerima langsung masuk ke Inbox
                                            untuk dijawab manual.
                                        </p>
                                    )}
                                </div>
                            </>
                        )}

                        {langkah === 3 && (
                            <>
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div>
                                        <Label>Nomor pengirim</Label>
                                        <p className="text-muted-foreground mt-1 max-w-xl text-xs">
                                            Kosongkan untuk memakai semua nomor tersambung. Pengirim dipilih bergiliran
                                            — yang paling sedikit mengirim hari ini didahulukan.
                                        </p>
                                    </div>

                                    {tersambung.length > 0 && (
                                        <div className="flex shrink-0 items-center gap-2">
                                            <span className="text-muted-foreground text-xs">
                                                {data.devices.length === 0
                                                    ? `semua (${tersambung.length})`
                                                    : `${data.devices.length} dari ${tersambung.length}`}
                                            </span>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    setData(
                                                        'devices',
                                                        semuaTerpilih ? [] : tersambung.map((d) => d.id),
                                                    )
                                                }
                                            >
                                                {semuaTerpilih ? (
                                                    <>
                                                        <Square className="h-4 w-4" />
                                                        Kosongkan
                                                    </>
                                                ) : (
                                                    <>
                                                        <CheckSquare className="h-4 w-4" />
                                                        Pilih semua
                                                    </>
                                                )}
                                            </Button>
                                        </div>
                                    )}
                                </div>

                                {tersambung.length === 0 ? (
                                    <p className="text-destructive text-sm">
                                        Tidak ada nomor tersambung.{' '}
                                        <Link href="/nomor" className="underline">
                                            Tautkan nomor dulu
                                        </Link>
                                        .
                                    </p>
                                ) : (
                                    <div className="grid gap-2">
                                        {tersambung.map((d) => (
                                            <label
                                                key={d.id}
                                                className="hover:bg-muted/50 flex cursor-pointer items-center gap-3 rounded-lg border p-3"
                                            >
                                                <Checkbox
                                                    checked={data.devices.includes(d.id)}
                                                    onCheckedChange={(v) =>
                                                        setData(
                                                            'devices',
                                                            v === true
                                                                ? [...data.devices, d.id]
                                                                : data.devices.filter((x) => x !== d.id),
                                                        )
                                                    }
                                                />
                                                <div className="min-w-0 flex-1">
                                                    <div className="font-medium">{d.nama}</div>
                                                    <div className="text-muted-foreground text-xs">
                                                        {d.label ? `${d.label} · ` : ''}
                                                        sisa {Math.max(0, d.kuota_efektif - d.terpakai_hari_ini)} dari{' '}
                                                        {d.kuota_efektif} hari ini
                                                        {d.warmup.aktif && ` · pemanasan hari ke-${d.warmup.hari}`}
                                                    </div>
                                                </div>
                                            </label>
                                        ))}
                                    </div>
                                )}

                                <div className="grid gap-2">
                                    <Label htmlFor="kuota">Batas kirim kampanye ini per hari</Label>
                                    <Input
                                        id="kuota"
                                        type="number"
                                        min={0}
                                        value={data.kuota_harian}
                                        onChange={(e) => setData('kuota_harian', Number(e.target.value))}
                                    />
                                    <p className="text-muted-foreground text-xs">
                                        0 = ikut kapasitas nomor. Batas ini berlaku di atas kuota tiap nomor, tidak
                                        bisa melampauinya.
                                    </p>
                                    <InputError message={errors.kuota_harian} />
                                </div>
                            </>
                        )}

                        {langkah === 4 && (
                            <>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="jam_mulai">Jam mulai kirim</Label>
                                        <Input
                                            id="jam_mulai"
                                            type="time"
                                            value={data.jam_mulai}
                                            onChange={(e) => setData('jam_mulai', e.target.value)}
                                        />
                                        <InputError message={errors.jam_mulai} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="jam_selesai">Jam berhenti</Label>
                                        <Input
                                            id="jam_selesai"
                                            type="time"
                                            value={data.jam_selesai}
                                            onChange={(e) => setData('jam_selesai', e.target.value)}
                                        />
                                        <InputError message={errors.jam_selesai} />
                                    </div>
                                </div>
                                <p className="text-muted-foreground -mt-2 text-xs">
                                    Di luar jam ini pengiriman ditahan sampai besok. Blast tengah malam adalah cara
                                    tercepat dilaporkan sebagai spam.
                                </p>

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="jeda_min">Jeda minimal (detik)</Label>
                                        <Input
                                            id="jeda_min"
                                            type="number"
                                            min={2}
                                            value={data.jeda_min}
                                            onChange={(e) => setData('jeda_min', Number(e.target.value))}
                                        />
                                        <InputError message={errors.jeda_min} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="jeda_maks">Jeda maksimal (detik)</Label>
                                        <Input
                                            id="jeda_maks"
                                            type="number"
                                            min={2}
                                            value={data.jeda_maks}
                                            onChange={(e) => setData('jeda_maks', Number(e.target.value))}
                                        />
                                        <InputError message={errors.jeda_maks} />
                                    </div>
                                </div>
                                <p className="text-muted-foreground -mt-2 text-xs">
                                    Jeda diacak di antara dua angka ini. Interval tetap membuat pola pengiriman
                                    terlihat otomatis.
                                </p>

                                <div className="grid gap-2">
                                    <Label htmlFor="mulai_pada">Mulai pada (opsional)</Label>
                                    <Input
                                        id="mulai_pada"
                                        type="datetime-local"
                                        value={data.mulai_pada}
                                        onChange={(e) => setData('mulai_pada', e.target.value)}
                                    />
                                    <p className="text-muted-foreground text-xs">Kosongkan untuk mulai sekarang.</p>
                                    <InputError message={errors.mulai_pada} />
                                </div>

                                <div className="bg-muted/50 rounded-lg border p-4 text-sm">
                                    <div className="mb-2 font-medium">Ringkasan</div>
                                    <ul className="text-muted-foreground space-y-1">
                                        <li>{sasaran.toLocaleString('id-ID')} nomor sasaran</li>
                                        <li>
                                            Jenis pesan:{' '}
                                            {JENIS_PESAN.find((j) => j.nilai === isi.jenis)?.label ?? isi.jenis}
                                        </li>
                                        <li>
                                            {dipakai.length} nomor pengirim · kapasitas{' '}
                                            {kapasitasEfektif.toLocaleString('id-ID')} pesan/hari
                                        </li>
                                        <li>
                                            {perkiraanHari === null
                                                ? 'Kapasitas nol — tidak ada yang bisa dikirim'
                                                : `Perkiraan selesai dalam ${perkiraanHari} hari`}
                                        </li>
                                        <li>
                                            {data.balasan.length === 0
                                                ? 'Tanpa balasan otomatis — balasan masuk ke Inbox'
                                                : `${data.balasan.length} langkah balasan otomatis`}
                                        </li>
                                    </ul>
                                    {perkiraanHari !== null && perkiraanHari > 14 && (
                                        <p className="mt-2 text-xs">
                                            Butuh lebih dari dua minggu. Menambah nomor jauh lebih aman daripada
                                            menaikkan kuota per nomor.
                                        </p>
                                    )}
                                </div>
                            </>
                        )}
                    </CardContent>
                </Card>

                <div className="flex items-center justify-between">
                    <Button
                        variant="outline"
                        onClick={() => setLangkah((l) => Math.max(0, l - 1))}
                        disabled={langkah === 0}
                    >
                        <ArrowLeft className="h-4 w-4" />
                        Kembali
                    </Button>

                    {langkah < LANGKAH.length - 1 ? (
                        <Button onClick={() => setLangkah((l) => l + 1)} disabled={!bisaLanjut}>
                            Lanjut
                            <ArrowRight className="h-4 w-4" />
                        </Button>
                    ) : (
                        <Button
                            onClick={() => (menyunting ? put(`/kampanye/${kampanye.id}`) : post('/kampanye'))}
                            disabled={processing || !bisaLanjut}
                        >
                            {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                            {menyunting ? 'Simpan perubahan' : 'Buat kampanye'}
                        </Button>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
