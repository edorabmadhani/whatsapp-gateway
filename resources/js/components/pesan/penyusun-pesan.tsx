import {
    BarChart3,
    Contact,
    Image as ImageIcon,
    Info,
    List,
    MapPin,
    MousePointerClick,
    Plus,
    Radio,
    ShoppingBag,
    Sticker,
    Trash2,
    Type,
    type LucideIcon,
} from 'lucide-react';
import { useState } from 'react';

import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

import {
    JENIS_PESAN,
    KATEGORI_UNTUK_MEDIA,
    LABEL_TIPE_MEDIA,
    LABEL_TIPE_TOMBOL,
    MAKS_PILIHAN_POLLING,
    periksaIsi,
    type IsiPesan,
    type JenisPesan,
    type TipeMedia,
    type TipeTombol,
} from './jenis';
import UnggahMedia from './unggah-media';

const IKON: Record<string, LucideIcon> = {
    Type,
    Image: ImageIcon,
    Sticker,
    MapPin,
    Contact,
    BarChart3,
    MousePointerClick,
    List,
    ShoppingBag,
    Radio,
};

const KELAS_TEXTAREA =
    'border-input bg-background focus-visible:ring-ring w-full rounded-md border p-3 text-sm focus-visible:ring-1 focus-visible:outline-none';

interface Props {
    nilai: IsiPesan;
    onChange: (isi: IsiPesan) => void;

    /**
     * Jenis yang boleh dipilih — dikirim SERVER, bukan ditulis tetap di sini.
     *
     * Antarmuka tidak boleh menawarkan jenis yang mesin kirimnya belum paham:
     * kampanye yang berjenis lokasi tapi dikirim mesin lama akan meledakkan
     * ringkasan "[lokasi] -6.2, 106.8" ke seluruh daftar kontak sebagai teks
     * biasa. Karena itu daftarnya datang dari pihak yang tahu — server.
     */
    jenisDidukung: JenisPesan[];

    /** Tata letak padat (Inbox); di halaman kampanye biarkan mati. */
    ringkas?: boolean;

    /**
     * Jangan render kolom teks utama — dipakai Inbox, yang sudah punya kolom
     * ketik sendiri di bawah thread dan memakainya sekaligus sebagai caption.
     */
    tanpaTeks?: boolean;

    labelTeks?: string;
    placeholderTeks?: string;
    galatTeks?: string;
    autoFocus?: boolean;
}

/**
 * Penyusun isi pesan: pemilih jenis + kolom yang berubah mengikuti jenisnya.
 *
 * Dipakai bersama halaman Kampanye dan Inbox. Satu komponen, bukan dua yang
 * mirip: jebakan gerbang yang harus dijaga di sini (gambar wajib untuk tombol,
 * koordinat tidak boleh nol, dokumen wajib bernama) sama untuk kedua tempat,
 * dan menyalinnya berarti dua versi yang cepat atau lambat berbeda.
 */
export default function PenyusunPesan({
    nilai,
    onChange,
    jenisDidukung,
    ringkas = false,
    tanpaTeks = false,
    labelTeks = 'Isi pesan',
    placeholderTeks,
    galatTeks,
    autoFocus = false,
}: Props) {
    // Peringatan baru muncul setelah pengguna menyentuh sesuatu — form yang
    // langsung merah sebelum diisi apa pun cuma bising.
    const [disentuh, setDisentuh] = useState(false);

    const ubah = <K extends keyof IsiPesan>(kunci: K, isiBaru: IsiPesan[K]) => {
        setDisentuh(true);
        onChange({ ...nilai, [kunci]: isiBaru });
    };

    const pilihan = JENIS_PESAN.filter((j) => jenisDidukung.includes(j.nilai));
    const peringatan = disentuh ? periksaIsi(nilai) : null;

    return (
        <div className="flex flex-col gap-4">
            <div className={ringkas ? 'flex flex-wrap gap-1' : 'grid gap-2'}>
                {!ringkas && <Label>Jenis pesan</Label>}

                <div className={ringkas ? 'flex flex-wrap gap-1' : 'flex flex-wrap gap-2'}>
                    {pilihan.map((j) => {
                        const Ikon = IKON[j.ikon] ?? Type;
                        const aktif = nilai.jenis === j.nilai;

                        return (
                            <button
                                key={j.nilai}
                                type="button"
                                title={j.keterangan}
                                onClick={() => ubah('jenis', j.nilai)}
                                className={`flex items-center gap-2 rounded-lg border transition-colors ${
                                    ringkas ? 'px-2 py-1 text-xs' : 'px-3 py-2 text-sm'
                                } ${aktif ? 'border-primary bg-primary/5 font-medium' : 'hover:bg-muted/50'}`}
                            >
                                <Ikon className={ringkas ? 'h-3.5 w-3.5' : 'h-4 w-4'} />
                                {j.label}
                            </button>
                        );
                    })}
                </div>

                {!ringkas && jenisDidukung.length <= 1 && (
                    <p className="text-muted-foreground flex items-start gap-1.5 text-xs">
                        <Info className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                        Baru jenis teks yang bisa dipakai di sini. Jenis lain muncul begitu mesin kirimnya
                        mendukungnya.
                    </p>
                )}
            </div>

            {!tanpaTeks && punyaKolomTeks(nilai.jenis) && (
                <div className="grid gap-2">
                    <Label htmlFor="isi-pesan">{labelUntuk(nilai.jenis, labelTeks)}</Label>
                    <textarea
                        id="isi-pesan"
                        value={nilai.teks}
                        onChange={(e) => ubah('teks', e.target.value)}
                        rows={ringkas ? 3 : 7}
                        className={KELAS_TEXTAREA}
                        placeholder={placeholderTeks ?? '{Halo|Hai|Selamat siang} {nama}, ada promo minggu ini…'}
                        autoFocus={autoFocus}
                    />
                    <InputError message={galatTeks} />
                </div>
            )}

            {nilai.jenis === 'media' && <BidangMedia nilai={nilai} ubah={ubah} />}
            {nilai.jenis === 'stiker' && <BidangStiker nilai={nilai} ubah={ubah} />}
            {nilai.jenis === 'lokasi' && <BidangLokasi nilai={nilai} ubah={ubah} />}
            {nilai.jenis === 'vcard' && <BidangVcard nilai={nilai} ubah={ubah} />}
            {nilai.jenis === 'polling' && <BidangPolling nilai={nilai} ubah={ubah} />}
            {nilai.jenis === 'tombol' && <BidangTombol nilai={nilai} ubah={ubah} />}
            {nilai.jenis === 'daftar' && <BidangDaftar nilai={nilai} ubah={ubah} />}
            {nilai.jenis === 'produk' && <BidangProduk nilai={nilai} ubah={ubah} />}
            {nilai.jenis === 'saluran' && <BidangSaluran nilai={nilai} ubah={ubah} />}

            {peringatan && <p className="text-destructive text-xs">{peringatan}</p>}
        </div>
    );
}

type Pengubah = <K extends keyof IsiPesan>(kunci: K, isiBaru: IsiPesan[K]) => void;

interface BidangProps {
    nilai: IsiPesan;
    ubah: Pengubah;
}

function punyaKolomTeks(jenis: JenisPesan): boolean {
    return jenis === 'teks' || jenis === 'media' || jenis === 'tombol' || jenis === 'daftar' || jenis === 'saluran';
}

function labelUntuk(jenis: JenisPesan, baku: string): string {
    if (jenis === 'media') return 'Caption (opsional)';
    if (jenis === 'tombol' || jenis === 'daftar') return 'Isi pesan';
    if (jenis === 'saluran') return 'Isi pesan saluran';

    return baku;
}

function BidangMedia({ nilai, ubah }: BidangProps) {
    const m = nilai.media;

    return (
        <>
            <div className="grid gap-2">
                <Label>Tipe media</Label>
                <div className="flex flex-wrap gap-2">
                    {(Object.keys(LABEL_TIPE_MEDIA) as TipeMedia[]).map((t) => (
                        <button
                            key={t}
                            type="button"
                            onClick={() =>
                                // URL ikut dikosongkan: berkas video tidak bisa
                                // dikirim sebagai gambar, dan membiarkannya
                                // membuat kegagalan baru muncul jauh di gerbang.
                                ubah('media', { tipe: t, url: '' })
                            }
                            className={`rounded-lg border px-3 py-2 text-sm transition-colors ${
                                m.tipe === t ? 'border-primary bg-primary/5 font-medium' : 'hover:bg-muted/50'
                            }`}
                        >
                            {LABEL_TIPE_MEDIA[t]}
                        </button>
                    ))}
                </div>
                {m.tipe === 'audio' && (
                    <p className="text-muted-foreground text-xs">
                        Audio selalu terkirim sebagai <b>pesan suara</b> (bulat, sekali putar) — gerbang memaksa itu
                        dan tidak ada saklarnya.
                    </p>
                )}
            </div>

            <UnggahMedia
                kategori={KATEGORI_UNTUK_MEDIA[m.tipe]}
                nilai={m.url}
                label="Berkas"
                petunjuk={
                    m.tipe === 'image'
                        ? 'Berkas .webp otomatis dikonversi ke .jpg oleh gerbang.'
                        : 'URL harus bisa dibuka gerbang tanpa login.'
                }
                onChange={(url) => ubah('media', { ...m, url })}
            />

            {m.tipe === 'document' && (
                <p className="text-muted-foreground -mt-2 text-xs">
                    Nama yang dilihat penerima diambil dari nama berkas di URL. Berkas yang diunggah lewat sini
                    bernama acak, jadi tempel URL sendiri kalau namanya penting.
                </p>
            )}
        </>
    );
}

function BidangStiker({ nilai, ubah }: BidangProps) {
    return (
        <UnggahMedia
            kategori="stiker"
            nilai={nilai.stiker.url}
            label="Berkas stiker"
            petunjuk="Paling aman .webp 512×512. Format lain diubah ukurannya oleh gerbang — berat dan bisa menahan pengiriman lain."
            onChange={(url) => ubah('stiker', { url })}
        />
    );
}

function BidangLokasi({ nilai, ubah }: BidangProps) {
    const l = nilai.lokasi;

    return (
        <>
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-2">
                    <Label htmlFor="lat">Latitude</Label>
                    <Input
                        id="lat"
                        value={l.latitude}
                        onChange={(e) => ubah('lokasi', { ...l, latitude: e.target.value })}
                        placeholder="-6.914744"
                        inputMode="decimal"
                        autoComplete="off"
                    />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="lon">Longitude</Label>
                    <Input
                        id="lon"
                        value={l.longitude}
                        onChange={(e) => ubah('lokasi', { ...l, longitude: e.target.value })}
                        placeholder="107.609810"
                        inputMode="decimal"
                        autoComplete="off"
                    />
                </div>
            </div>
            <div className="grid gap-2">
                <Label htmlFor="lokasi-nama">Nama tempat (opsional)</Label>
                <Input
                    id="lokasi-nama"
                    value={l.nama}
                    onChange={(e) => ubah('lokasi', { ...l, nama: e.target.value })}
                    placeholder="mis. Kantor Pusat"
                    autoComplete="off"
                />
            </div>
            <p className="text-muted-foreground text-xs">
                Ambil dari Google Maps: klik kanan titiknya, angka pertama latitude, kedua longitude. Pakai titik
                sebagai pemisah desimal, bukan koma. Koordinat tepat 0 ditolak gerbang.
            </p>
        </>
    );
}

function BidangVcard({ nilai, ubah }: BidangProps) {
    const v = nilai.vcard;

    return (
        <>
            <div className="grid gap-2">
                <Label htmlFor="vcard-nama">Nama di kartu</Label>
                <Input
                    id="vcard-nama"
                    value={v.nama}
                    onChange={(e) => ubah('vcard', { ...v, nama: e.target.value })}
                    placeholder="Customer Service Dandy"
                    autoComplete="off"
                />
            </div>
            <div className="grid gap-2">
                <Label htmlFor="vcard-telepon">Nomor di kartu</Label>
                <Input
                    id="vcard-telepon"
                    value={v.telepon}
                    onChange={(e) => ubah('vcard', { ...v, telepon: e.target.value.replace(/[^\d]/g, '') })}
                    placeholder="628123456789"
                    inputMode="numeric"
                    autoComplete="off"
                />
                <p className="text-muted-foreground text-xs">
                    Ini nomor yang <b>ada di dalam kartu nama</b>, bukan nomor tujuan. Format internasional tanpa
                    tanda plus — gerbang menempelkannya mentah-mentah tanpa merapikan.
                </p>
            </div>
        </>
    );
}

function BidangPolling({ nilai, ubah }: BidangProps) {
    const p = nilai.polling;

    const ubahPilihan = (i: number, teks: string) =>
        ubah('polling', { ...p, pilihan: p.pilihan.map((x, j) => (j === i ? teks : x)) });

    return (
        <>
            <div className="grid gap-2">
                <Label htmlFor="polling-tanya">Pertanyaan</Label>
                <Input
                    id="polling-tanya"
                    value={p.pertanyaan}
                    onChange={(e) => ubah('polling', { ...p, pertanyaan: e.target.value })}
                    placeholder="Kapan waktu paling pas kami hubungi?"
                    autoComplete="off"
                />
            </div>

            <div className="grid gap-2">
                <Label>Pilihan jawaban</Label>
                {p.pilihan.map((teks, i) => (
                    <div key={i} className="flex gap-2">
                        <Input
                            value={teks}
                            onChange={(e) => ubahPilihan(i, e.target.value)}
                            placeholder={`Pilihan ${i + 1}`}
                            autoComplete="off"
                        />
                        <Button
                            type="button"
                            variant="ghost"
                            className="text-destructive shrink-0"
                            disabled={p.pilihan.length <= 2}
                            onClick={() => ubah('polling', { ...p, pilihan: p.pilihan.filter((_, j) => j !== i) })}
                            title={p.pilihan.length <= 2 ? 'Polling butuh minimal 2 pilihan' : 'Hapus pilihan'}
                        >
                            <Trash2 className="h-4 w-4" />
                        </Button>
                    </div>
                ))}

                {p.pilihan.length < MAKS_PILIHAN_POLLING && (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="w-fit"
                        onClick={() => ubah('polling', { ...p, pilihan: [...p.pilihan, ''] })}
                    >
                        <Plus className="h-4 w-4" />
                        Tambah pilihan
                    </Button>
                )}
                <p className="text-muted-foreground text-xs">
                    Maksimal {MAKS_PILIHAN_POLLING} pilihan, dan tidak boleh ada dua yang bunyinya sama persis —
                    suara yang masuk dikenali dari teks pilihannya, bukan nomor urut.
                </p>
            </div>

            <label className="hover:bg-muted/50 flex cursor-pointer items-start gap-3 rounded-lg border p-3">
                <input
                    type="checkbox"
                    className="mt-0.5"
                    checked={p.boleh_banyak}
                    onChange={(e) => ubah('polling', { ...p, boleh_banyak: e.target.checked })}
                />
                <span className="text-sm">
                    Boleh pilih lebih dari satu
                    <span className="text-muted-foreground block text-xs">
                        Polling yang keluar <b>tidak tercatat di Inbox</b> — gerbang tidak melewatkannya ke pencatat
                        riwayat.
                    </span>
                </span>
            </label>
        </>
    );
}

function BidangTombol({ nilai, ubah }: BidangProps) {
    const t = nilai.tombol;

    const ubahTombol = (i: number, baru: Partial<{ tipe: TipeTombol; teks: string; nilai: string }>) =>
        ubah('tombol', { ...t, tombol: t.tombol.map((x, j) => (j === i ? { ...x, ...baru } : x)) });

    return (
        <>
            <UnggahMedia
                kategori="gambar"
                nilai={t.gambar}
                label="Gambar pesan (opsional)"
                petunjuk="Gerbang mewajibkan gambar walau tombol tidak membutuhkannya; kalau dikosongkan dipakai gambar putih polos."
                onChange={(url) => ubah('tombol', { ...t, gambar: url })}
            />

            <div className="grid gap-2">
                <Label>Tombol</Label>
                {t.tombol.map((b, i) => (
                    <div key={i} className="grid gap-2 rounded-lg border p-3">
                        <div className="flex items-center justify-between">
                            <span className="text-sm font-medium">Tombol {i + 1}</span>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                className="text-destructive h-7 w-7 p-0"
                                disabled={t.tombol.length <= 1}
                                onClick={() => ubah('tombol', { ...t, tombol: t.tombol.filter((_, j) => j !== i) })}
                            >
                                <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                        </div>

                        <div className="flex flex-wrap gap-2">
                            {(Object.keys(LABEL_TIPE_TOMBOL) as TipeTombol[]).map((tp) => (
                                <button
                                    key={tp}
                                    type="button"
                                    onClick={() => ubahTombol(i, { tipe: tp, nilai: '' })}
                                    className={`rounded-md border px-2 py-1 text-xs transition-colors ${
                                        b.tipe === tp ? 'border-primary bg-primary/5 font-medium' : 'hover:bg-muted/50'
                                    }`}
                                >
                                    {LABEL_TIPE_TOMBOL[tp]}
                                </button>
                            ))}
                        </div>

                        <Input
                            value={b.teks}
                            onChange={(e) => ubahTombol(i, { teks: e.target.value })}
                            placeholder="Tulisan di tombol, mis. Mau info lengkap"
                            autoComplete="off"
                        />

                        {b.tipe !== 'balas' && (
                            <Input
                                value={b.nilai}
                                onChange={(e) => ubahTombol(i, { nilai: e.target.value })}
                                placeholder={
                                    b.tipe === 'tautan'
                                        ? 'https://contoh.com/promo'
                                        : b.tipe === 'salin'
                                          ? 'KODE-PROMO-10'
                                          : '628123456789'
                                }
                                autoComplete="off"
                            />
                        )}
                    </div>
                ))}

                {t.tombol.length < 5 && (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="w-fit"
                        onClick={() =>
                            ubah('tombol', { ...t, tombol: [...t.tombol, { tipe: 'balas', teks: '', nilai: '' }] })
                        }
                    >
                        <Plus className="h-4 w-4" />
                        Tambah tombol
                    </Button>
                )}
            </div>

            <div className="grid gap-2">
                <Label htmlFor="tombol-footer">Footer (opsional)</Label>
                <Input
                    id="tombol-footer"
                    value={t.footer}
                    onChange={(e) => ubah('tombol', { ...t, footer: e.target.value })}
                    placeholder="Balas STOP untuk berhenti"
                    autoComplete="off"
                />
                <p className="text-muted-foreground text-xs">
                    Balasan tombol masuk ke Inbox, tapi pesan tombol yang <b>keluar</b> tidak tercatat di riwayat
                    percakapan.
                </p>
            </div>
        </>
    );
}

function BidangDaftar({ nilai, ubah }: BidangProps) {
    const d = nilai.daftar;

    const ubahBagian = (i: number, baru: Partial<(typeof d.bagian)[number]>) =>
        ubah('daftar', { ...d, bagian: d.bagian.map((s, j) => (j === i ? { ...s, ...baru } : s)) });

    return (
        <>
            <UnggahMedia
                kategori="gambar"
                nilai={d.gambar}
                label="Gambar pesan (opsional)"
                petunjuk="Sama seperti pesan tombol: gerbang mewajibkannya, dan kalau dikosongkan dipakai gambar putih polos."
                onChange={(url) => ubah('daftar', { ...d, gambar: url })}
            />

            <div className="grid gap-2">
                <Label htmlFor="daftar-tombol">Tulisan tombol pembuka</Label>
                <Input
                    id="daftar-tombol"
                    value={d.label_tombol}
                    onChange={(e) => ubah('daftar', { ...d, label_tombol: e.target.value })}
                    placeholder="Lihat menu"
                    autoComplete="off"
                />
                <p className="text-muted-foreground text-xs">
                    Tulisan ini juga dipakai sebagai <b>judul daftarnya</b> — gerbang mengabaikan judul terpisah.
                </p>
            </div>

            <div className="grid gap-2">
                <Label>Isi daftar</Label>
                {d.bagian.map((s, i) => (
                    <div key={i} className="grid gap-2 rounded-lg border p-3">
                        <div className="flex items-center gap-2">
                            <Input
                                value={s.judul}
                                onChange={(e) => ubahBagian(i, { judul: e.target.value })}
                                placeholder={`Judul kelompok ${i + 1}, mis. Paket hemat`}
                                autoComplete="off"
                            />
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                className="text-destructive h-8 w-8 shrink-0 p-0"
                                disabled={d.bagian.length <= 1}
                                onClick={() => ubah('daftar', { ...d, bagian: d.bagian.filter((_, j) => j !== i) })}
                            >
                                <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                        </div>

                        {s.baris.map((b, k) => (
                            <div key={k} className="grid gap-2 sm:grid-cols-[1fr_1fr_auto]">
                                <Input
                                    value={b.judul}
                                    onChange={(e) =>
                                        ubahBagian(i, {
                                            baris: s.baris.map((x, y) =>
                                                y === k ? { ...x, judul: e.target.value } : x,
                                            ),
                                        })
                                    }
                                    placeholder="Nama item"
                                    autoComplete="off"
                                />
                                <Input
                                    value={b.keterangan}
                                    onChange={(e) =>
                                        ubahBagian(i, {
                                            baris: s.baris.map((x, y) =>
                                                y === k ? { ...x, keterangan: e.target.value } : x,
                                            ),
                                        })
                                    }
                                    placeholder="Keterangan singkat (opsional)"
                                    autoComplete="off"
                                />
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    className="text-destructive h-9 w-9 shrink-0 p-0"
                                    disabled={s.baris.length <= 1}
                                    onClick={() => ubahBagian(i, { baris: s.baris.filter((_, y) => y !== k) })}
                                >
                                    <Trash2 className="h-3.5 w-3.5" />
                                </Button>
                            </div>
                        ))}

                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="w-fit"
                            onClick={() => ubahBagian(i, { baris: [...s.baris, { judul: '', keterangan: '' }] })}
                        >
                            <Plus className="h-4 w-4" />
                            Tambah item
                        </Button>
                    </div>
                ))}

                {d.bagian.length < 5 && (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="w-fit"
                        onClick={() =>
                            ubah('daftar', {
                                ...d,
                                bagian: [...d.bagian, { judul: '', baris: [{ judul: '', keterangan: '' }] }],
                            })
                        }
                    >
                        <Plus className="h-4 w-4" />
                        Tambah kelompok
                    </Button>
                )}
            </div>

            <div className="grid gap-2">
                <Label htmlFor="daftar-footer">Footer (opsional)</Label>
                <Input
                    id="daftar-footer"
                    value={d.footer}
                    onChange={(e) => ubah('daftar', { ...d, footer: e.target.value })}
                    placeholder="Balas STOP untuk berhenti"
                    autoComplete="off"
                />
            </div>
        </>
    );
}
function BidangProduk({ nilai, ubah }: BidangProps) {
    const p = nilai.produk;
    const set = (bagian: Partial<typeof p>) => ubah('produk', { ...p, ...bagian });
    const kolom = (label: string, kunci: keyof typeof p, placeholder: string, tipe = 'text') => (
        <div className="grid gap-1.5">
            <Label className="text-xs">{label}</Label>
            <Input type={tipe} value={p[kunci]} placeholder={placeholder} onChange={(e) => set({ [kunci]: e.target.value })} />
        </div>
    );

    return (
        <div className="grid gap-3">
            <p className="text-muted-foreground text-xs">
                Kartu produk katalog ke percakapan terpilih saja (satu tujuan per aksi). Harga ditulis rupiah penuh (10000 = Rp10.000); harga coret
                opsional untuk diskon.
            </p>
            <div className="grid gap-3 sm:grid-cols-2">
                {kolom('ID produk (wajib)', 'id_produk', 'mis. 123456789012345')}
                {kolom('Nomor toko pemilik katalog (wajib)', 'nomor_toko', '628123456789')}
                {kolom('Judul produk', 'judul', 'Nama produk')}
                {kolom('Perusahaan / retailer', 'perusahaan', 'Nama toko')}
                {kolom('Harga (Rp)', 'harga', '10000', 'number')}
                {kolom('Harga coret (Rp, opsional)', 'harga_coret', '15000', 'number')}
                {kolom('Mata uang', 'mata_uang', 'IDR')}
                {kolom('URL gambar (opsional)', 'gambar', 'https://…')}
            </div>
            <div className="grid gap-1.5">
                <Label className="text-xs">Deskripsi</Label>
                <textarea
                    className={KELAS_TEXTAREA}
                    rows={2}
                    value={p.deskripsi}
                    placeholder="Deskripsi singkat produk…"
                    onChange={(e) => set({ deskripsi: e.target.value })}
                />
            </div>
        </div>
    );
}

function BidangSaluran({ nilai, ubah }: BidangProps) {
    return (
        <div className="grid gap-2">
            <div className="grid gap-1.5">
                <Label className="text-xs">ID saluran / JID @newsletter (wajib)</Label>
                <Input
                    value={nilai.saluran.saluran}
                    placeholder="mis. 120363000000000000 atau 120363000000000000@newsletter"
                    onChange={(e) => ubah('saluran', { saluran: e.target.value })}
                />
            </div>
            <p className="text-muted-foreground text-xs">
                Pesan TIDAK dikirim ke percakapan ini — tujuannya satu saluran di atas, memakai nomor device percakapan terpilih (harus admin
                saluran itu). Jalur gateway eksperimental dan belum terverifikasi kirim nyata dari panel; kegagalan akan dilaporkan apa adanya.
            </p>
        </div>
    );
}
