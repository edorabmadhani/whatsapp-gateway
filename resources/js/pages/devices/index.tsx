import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { LoaderCircle, MoreHorizontal, Plus, QrCode, RefreshCw, Settings2, Trash2, Unplug } from 'lucide-react';

import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Checkbox } from '@/components/ui/checkbox';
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
import { apiPost } from '@/lib/api';
import { gerbang, mulaiScan } from '@/lib/gerbang';
import DialogScan from './dialog-scan';
import { type BreadcrumbItem, type SharedData } from '@/types';

interface StatusWarmup {
    aktif: boolean;
    hari: number;
    batas: number;
    target: number;
}

interface Device {
    id: number;
    nama: string;
    label: string | null;
    nomor: string | null;
    nama_profil: string | null;
    avatar: string | null;
    status: 'pending' | 'connected' | 'disconnected' | 'banned';
    aktif: boolean;
    kuota_harian: number;
    kuota_efektif: number;
    terpakai_hari_ini: number;
    sisa_hari_ini: number | null;
    warmup: StatusWarmup;
    terakhir_kirim_at: string | null;
    terakhir_terhubung_at: string | null;
}

interface Props {
    devices: Device[];
    targetWarmup: number;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Nomor WhatsApp', href: '/nomor' }];

/**
 * Vonis pemeriksaan nomor.
 *
 * `meragukan` adalah yang paling penting dan paling mudah disalahpahami:
 * gerbang mengaku tersambung tapi sesinya tidak menjawab saat diuji. Persis
 * keadaan inilah yang dulu membuat seluruh kampanye gagal diam-diam sementara
 * layar menampilkan "Tersambung" dengan tenang. Karena itu ia diberi warna
 * peringatan, bukan warna netral.
 */
interface HasilPeriksa {
    hasil: 'aktif' | 'meragukan' | 'terputus' | 'tidak_diuji' | 'gagal';
    pesan: string;
}

/** Versi pendek untuk sel tabel; kalimat lengkapnya jadi tooltip. */
const RINGKAS_VONIS: Record<HasilPeriksa['hasil'], string> = {
    aktif: 'Sesi menjawab',
    meragukan: 'Tidak menjawab saat diuji',
    terputus: 'Gerbang: tidak tersambung',
    tidak_diuji: 'Belum bisa diuji',
    gagal: 'Gagal memeriksa',
};

const GAYA_VONIS: Record<HasilPeriksa['hasil'], string> = {
    aktif: 'border-emerald-500/30 bg-emerald-500/10 text-emerald-800 dark:text-emerald-300',
    meragukan: 'border-amber-500/40 bg-amber-500/10 text-amber-900 dark:text-amber-300',
    terputus: 'border-destructive/30 bg-destructive/10 text-destructive',
    tidak_diuji: 'border-amber-500/40 bg-amber-500/10 text-amber-900 dark:text-amber-300',
    gagal: 'border-muted-foreground/30 bg-muted text-muted-foreground',
};

const LABEL_STATUS: Record<Device['status'], { teks: string; kelas: string }> = {
    connected: { teks: 'Tersambung', kelas: 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400' },
    disconnected: { teks: 'Terputus', kelas: 'bg-amber-500/15 text-amber-700 dark:text-amber-400' },
    pending: { teks: 'Belum ditautkan', kelas: 'bg-muted text-muted-foreground' },
    banned: { teks: 'Diblokir', kelas: 'bg-red-500/15 text-red-700 dark:text-red-400' },
};

function LencanaStatus({ status }: { status: Device['status'] }) {
    const s = LABEL_STATUS[status] ?? LABEL_STATUS.pending;
    return <Badge className={`${s.kelas} border-0 font-medium`}>{s.teks}</Badge>;
}

function DialogTambah({ onClose }: { onClose: () => void }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        nama: '',
        label: '',
        kuota_harian: 0,
        mulai_warmup: true as boolean,
    });

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="sm:max-w-md">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        post('/nomor', { onSuccess: () => { reset(); onClose(); } });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Tambah nomor</DialogTitle>
                        <DialogDescription>
                            Nama dipakai sebagai identitas nomor di gerbang dan <b>tidak bisa diubah</b> setelah
                            ditautkan.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 py-4">
                        <div className="grid gap-2">
                            <Label htmlFor="nama">Nama</Label>
                            <Input
                                id="nama"
                                value={data.nama}
                                onChange={(e) => setData('nama', e.target.value)}
                                placeholder="dandy-01"
                                autoFocus
                            />
                            <p className="text-muted-foreground text-xs">Huruf, angka, titik, garis bawah, strip.</p>
                            <InputError message={errors.nama} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="label">Label (opsional)</Label>
                            <Input
                                id="label"
                                value={data.label}
                                onChange={(e) => setData('label', e.target.value)}
                                placeholder="Nomor utama"
                            />
                            <InputError message={errors.label} />
                        </div>

                        <div className="flex items-start gap-3 rounded-md border p-3">
                            <Checkbox
                                id="warmup"
                                checked={data.mulai_warmup}
                                onCheckedChange={(v) => setData('mulai_warmup', v === true)}
                            />
                            <div className="grid gap-1">
                                <Label htmlFor="warmup" className="font-medium">
                                    Mulai pemanasan
                                </Label>
                                <p className="text-muted-foreground text-xs leading-relaxed">
                                    Batas kirim naik bertahap 5 → 50 pesan/hari selama 18 hari. Untuk nomor baru,
                                    langsung blast volume penuh hampir pasti kena blokir.
                                </p>
                            </div>
                        </div>

                        {!data.mulai_warmup && (
                            <div className="grid gap-2">
                                <Label htmlFor="kuota">Kuota harian</Label>
                                <Input
                                    id="kuota"
                                    type="number"
                                    min={0}
                                    max={1000}
                                    value={data.kuota_harian}
                                    onChange={(e) => setData('kuota_harian', Number(e.target.value))}
                                />
                                <p className="text-muted-foreground text-xs">0 = tanpa batas. Aman: 50 per nomor.</p>
                                <InputError message={errors.kuota_harian} />
                            </div>
                        )}
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            Batal
                        </Button>
                        <Button type="submit" disabled={processing}>
                            {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                            Tambah
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function DialogAtur({ device, onClose }: { device: Device; onClose: () => void }) {
    const { data, setData, put, processing, errors } = useForm({
        label: device.label ?? '',
        kuota_harian: device.kuota_harian,
        aktif: device.aktif,
        warmup: device.warmup.hari > 0,
    });

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="sm:max-w-md">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        put(`/nomor/${device.id}`, { onSuccess: onClose });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Atur {device.nama}</DialogTitle>
                    </DialogHeader>

                    <div className="grid gap-4 py-4">
                        <div className="grid gap-2">
                            <Label htmlFor="e-label">Label</Label>
                            <Input id="e-label" value={data.label} onChange={(e) => setData('label', e.target.value)} />
                            <InputError message={errors.label} />
                        </div>

                        <div className="flex items-start gap-3 rounded-md border p-3">
                            <Checkbox
                                id="e-aktif"
                                checked={data.aktif}
                                onCheckedChange={(v) => setData('aktif', v === true)}
                            />
                            <div className="grid gap-1">
                                <Label htmlFor="e-aktif" className="font-medium">
                                    Ikut dipakai broadcast
                                </Label>
                                <p className="text-muted-foreground text-xs">
                                    Matikan untuk mengistirahatkan nomor tanpa memutus sesinya.
                                </p>
                            </div>
                        </div>

                        <div className="flex items-start gap-3 rounded-md border p-3">
                            <Checkbox
                                id="e-warmup"
                                checked={data.warmup}
                                onCheckedChange={(v) => setData('warmup', v === true)}
                            />
                            <div className="grid gap-1">
                                <Label htmlFor="e-warmup" className="font-medium">
                                    Pemanasan bertahap
                                </Label>
                                <p className="text-muted-foreground text-xs leading-relaxed">
                                    {device.warmup.hari > 0
                                        ? `Sedang berjalan — hari ke-${device.warmup.hari}, batas hari ini ${device.warmup.batas}.`
                                        : 'Menyalakan ini memulai hitungan dari hari ke-1, jadi batasnya turun ke 5/hari.'}
                                </p>
                            </div>
                        </div>

                        {!data.warmup && (
                            <div className="grid gap-2">
                                <Label htmlFor="e-kuota">Kuota harian</Label>
                                <Input
                                    id="e-kuota"
                                    type="number"
                                    min={0}
                                    max={1000}
                                    value={data.kuota_harian}
                                    onChange={(e) => setData('kuota_harian', Number(e.target.value))}
                                />
                                <p className="text-muted-foreground text-xs">0 = tanpa batas. Aman: 50 per nomor.</p>
                                <InputError message={errors.kuota_harian} />
                            </div>
                        )}
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            Batal
                        </Button>
                        <Button type="submit" disabled={processing}>
                            {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                            Simpan
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function DevicesIndex({ devices, targetWarmup }: Props) {
    // Peran Penaut boleh menautkan nomor baru tapi tidak membongkar yang sudah
    // ada. Menyembunyikan tombolnya hanya supaya tidak menawarkan hal yang pasti
    // ditolak — penolakan sebenarnya ada di middleware `aksi:nomor_kelola`.
    const { izin } = usePage<SharedData>().props;
    const bolehKelola = (izin ?? []).includes('nomor_kelola');

    // Identitas WhatsApp (nomor + nama profil) hanya tersedia lewat event
    // socket.io `connection-open` — tidak ada endpoint HTTP MPWA yang
    // menyediakannya. Karena gerbang menyiarkan event itu ke SEMUA klien,
    // satu pendengar di halaman ini menangkap penautan dari mana pun,
    // termasuk dari dialog scan.
    // Nomor yang identitasnya sudah diminta ke gerbang — supaya tidak
    // ditembaki berulang (lihat efek di bawah).
    const sudahDiminta = useRef<Set<string>>(new Set());

    useEffect(() => {
        const s = gerbang();

        const onTerhubung = (d: { token: string; user?: { id?: string; name?: string }; ppUrl?: string }) => {
            const device = devices.find((x) => x.nama === d.token);
            if (!device) return;

            void apiPost(
                `/nomor/${device.id}/profil?${new URLSearchParams({
                    nomor: d.user?.id ?? '',
                    nama_profil: d.user?.name ?? '',
                    avatar: d.ppUrl ?? '',
                }).toString()}`,
            )
                .catch((e: unknown) => {
                    // Penolakan akun kembar (409) datang lewat sini. Tanpa
                    // penangkap ini, kesalahannya jadi rejeksi yang tidak
                    // tertangani: pengguna melihat penautan "berhasil" padahal
                    // nomornya justru dinonaktifkan karena bentrok — persis
                    // keadaan yang paling membingungkan.
                    setBentrok(e instanceof Error ? e.message : 'Nomor ini tidak bisa dipakai.');
                })
                .finally(() => router.reload({ only: ['devices'] }));
        };

        s.on('connection-open', onTerhubung);

        // Nomor yang sudah tersambung tapi identitasnya belum tersimpan:
        // minta gerbang menyebutkannya SEKALI.
        //
        // SEKALI ITU PENTING. Efek ini bergantung `[devices]`, dan
        // `connection-open` memicu `router.reload({ only: ['devices'] })` — jadi
        // tiap jawaban mengubah `devices` lalu menjalankan efek ini lagi. Tanpa
        // penjaga, ia menembak StartConnection BERULANG untuk nomor yang
        // identitasnya tak kunjung tersimpan (jawaban tanpa user.id, atau simpan
        // profil gagal). Beberapa nomor ditembak serentak berkali-kali,
        // membebani gerbang sampai probe keaktifannya gagal dan sesinya
        // dirobohkan — conflict -> device_removed berjamaah TANPA restart. Ref
        // ini membatasi tiap nomor paling banyak sekali per pemuatan halaman.
        devices
            .filter((d) => d.status === 'connected' && !d.nomor && !sudahDiminta.current.has(d.nama))
            .forEach((d) => {
                sudahDiminta.current.add(d.nama);
                mulaiScan(d.nama);
            });

        return () => {
            s.off('connection-open', onTerhubung);
        };
    }, [devices]);

    // Pesan bentrok akun kembar. Ditaruh di halaman, bukan di dialog scan,
    // karena event `connection-open` bisa datang dari penautan mana pun —
    // termasuk saat dialognya sudah ditutup.
    const [bentrok, setBentrok] = useState<string | null>(null);

    const [scan, setScan] = useState<Device | null>(null);
    const [atur, setAtur] = useState<Device | null>(null);
    const [tambah, setTambah] = useState(false);

    const tersambung = devices.filter((d) => d.status === 'connected' && d.aktif);
    const kapasitas = tersambung.reduce((t, d) => t + d.kuota_efektif, 0);
    const terpakai = tersambung.reduce((t, d) => t + d.terpakai_hari_ini, 0);

    // Hasil pemeriksaan per nomor, disimpan di halaman (bukan di server) karena
    // ini potret sesaat: begitu halaman dimuat ulang, ia harus hilang daripada
    // menampilkan vonis basi yang belum tentu masih benar.
    const [sedangPeriksa, setSedangPeriksa] = useState<Set<number>>(new Set());
    const [vonis, setVonis] = useState<Record<number, HasilPeriksa>>({});

    const periksaSatu = useCallback(async (id: number) => {
        setSedangPeriksa((s) => new Set(s).add(id));
        try {
            const h = await apiPost<HasilPeriksa>(`/nomor/${id}/periksa`);
            setVonis((v) => ({ ...v, [id]: h }));
        } catch {
            setVonis((v) => ({
                ...v,
                [id]: { hasil: 'gagal', pesan: 'Tidak bisa menghubungi gerbang. Coba lagi sebentar lagi.' },
            }));
        } finally {
            setSedangPeriksa((s) => {
                const b = new Set(s);
                b.delete(id);
                return b;
            });
        }
    }, []);

    /**
     * Diperiksa berbarengan, bukan berurutan: tiap nomor menempuh jalur
     * WhatsApp sungguhan dan bisa memakan beberapa detik. Kalau diantre, lima
     * nomor saja sudah membuat satu permintaan panjang yang berisiko timeout.
     *
     * Datanya disegarkan SEKALI di akhir, bukan tiap nomor selesai — pemeriksaan
     * bisa mengubah status di server (nomor mati jadi "terputus"), dan lima
     * reload beruntun hanya membuat halaman berkedip tanpa guna.
     */
    const periksa = useCallback(
        async (ids: number[]) => {
            await Promise.all(ids.map(periksaSatu));
            router.reload({ only: ['devices'] });
        },
        [periksaSatu],
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Nomor WhatsApp" />

            <div className="flex flex-col gap-6 p-4">
                {bentrok && (
                    <div className="flex items-start justify-between gap-4 rounded-lg border border-amber-500/40 bg-amber-500/5 p-4 text-sm">
                        <div>
                            <p className="font-medium text-amber-900 dark:text-amber-300">Akun WhatsApp kembar</p>
                            <p className="text-muted-foreground mt-0.5">{bentrok}</p>
                        </div>
                        <Button variant="ghost" size="sm" onClick={() => setBentrok(null)}>
                            Tutup
                        </Button>
                    </div>
                )}

                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-semibold">Nomor WhatsApp</h1>
                        <p className="text-muted-foreground text-sm">
                            {tersambung.length} nomor siap pakai · kapasitas hari ini {terpakai}/
                            {kapasitas || '∞'} pesan
                        </p>
                    </div>
                    <div className="flex gap-2">
                        {devices.length > 0 && (
                            <Button
                                variant="outline"
                                onClick={() => void periksa(devices.map((d) => d.id))}
                                disabled={sedangPeriksa.size > 0}
                                title="Buktikan tiap sesi masih hidup — bukan sekadar membaca status yang dilaporkan gerbang"
                            >
                                {sedangPeriksa.size > 0 ? (
                                    <LoaderCircle className="h-4 w-4 animate-spin" />
                                ) : (
                                    <RefreshCw className="h-4 w-4" />
                                )}
                                Periksa semua
                            </Button>
                        )}
                        <Button onClick={() => setTambah(true)}>
                            <Plus className="h-4 w-4" />
                            Tambah nomor
                        </Button>
                    </div>
                </div>

                {devices.length === 0 ? (
                    <Card>
                        <CardContent className="flex flex-col items-center gap-3 py-12 text-center">
                            <QrCode className="text-muted-foreground h-10 w-10" />
                            <div>
                                <p className="font-medium">Belum ada nomor</p>
                                <p className="text-muted-foreground text-sm">
                                    Tambahkan nomor lalu tautkan lewat kode QR untuk mulai broadcast.
                                </p>
                            </div>
                            <Button onClick={() => setTambah(true)}>
                                <Plus className="h-4 w-4" />
                                Tambah nomor pertama
                            </Button>
                        </CardContent>
                    </Card>
                ) : (
                    <Card className="overflow-hidden py-0">
                        <Table>
                            <TableHeader>
                                <TableRow className="hover:bg-transparent">
                                    <TableHead className="min-w-[220px]">Nomor</TableHead>
                                    <TableHead className="min-w-[150px]">Status</TableHead>
                                    <TableHead className="min-w-[140px]">Terpakai hari ini</TableHead>
                                    <TableHead className="min-w-[150px]">Pemanasan</TableHead>
                                    <TableHead className="w-px text-right">Aksi</TableHead>
                                </TableRow>
                            </TableHeader>

                            <TableBody>
                                {devices.map((d) => (
                                    <TableRow key={d.id} className={d.aktif ? '' : 'opacity-60'}>
                                        <TableCell>
                                            <div className="flex min-w-0 items-center gap-3">
                                                {d.avatar && (
                                                    <img
                                                        src={d.avatar}
                                                        alt=""
                                                        className="h-8 w-8 shrink-0 rounded-full object-cover"
                                                        onError={(e) => (e.currentTarget.style.display = 'none')}
                                                    />
                                                )}
                                                <div className="min-w-0">
                                                    <div className="truncate font-medium">{d.nama}</div>
                                                    {d.nomor ? (
                                                        <div className="text-muted-foreground truncate text-xs">
                                                            <span className="font-mono">+{d.nomor}</span>
                                                            {d.nama_profil && ` · ${d.nama_profil}`}
                                                            {d.label && ` · ${d.label}`}
                                                        </div>
                                                    ) : (
                                                        <div className="text-muted-foreground truncate text-xs">
                                                            {d.label || 'Tanpa label'}
                                                        </div>
                                                    )}
                                                </div>
                                            </div>
                                        </TableCell>

                                        <TableCell>
                                            <LencanaStatus status={d.status} />
                                            {/* Vonis pemeriksaan ditaruh tepat di bawah status supaya
                                                "meragukan" tidak tenggelam — justru saat status tertulis
                                                Tersambung-lah peringatan itu paling perlu terlihat. */}
                                            {vonis[d.id] && (
                                                <div
                                                    className={`mt-1 inline-block rounded border px-1.5 py-0.5 text-[11px] ${GAYA_VONIS[vonis[d.id].hasil]}`}
                                                    title={vonis[d.id].pesan}
                                                >
                                                    {RINGKAS_VONIS[vonis[d.id].hasil]}
                                                </div>
                                            )}
                                        </TableCell>

                                        <TableCell>
                                            <div className="text-sm">
                                                {d.terpakai_hari_ini}
                                                {d.kuota_efektif > 0 ? (
                                                    <span className="text-muted-foreground"> / {d.kuota_efektif}</span>
                                                ) : (
                                                    <span className="text-muted-foreground"> · tanpa batas</span>
                                                )}
                                            </div>
                                            {d.kuota_efektif > 0 && (
                                                <div className="bg-muted mt-1 h-1.5 w-full overflow-hidden rounded-full">
                                                    <div
                                                        className="bg-primary h-full rounded-full transition-all"
                                                        style={{
                                                            width: `${Math.min(100, (d.terpakai_hari_ini / d.kuota_efektif) * 100)}%`,
                                                        }}
                                                    />
                                                </div>
                                            )}
                                        </TableCell>

                                        <TableCell className="text-muted-foreground text-xs">
                                            {d.warmup.hari > 0
                                                ? d.warmup.aktif
                                                    ? `Hari ke-${d.warmup.hari} — naik bertahap sampai ${targetWarmup}/hari`
                                                    : `Selesai — batas penuh ${d.warmup.batas}/hari`
                                                : '—'}
                                        </TableCell>

                                        <TableCell className="text-right">
                                            <div className="flex items-center justify-end gap-1">
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() => void periksa([d.id])}
                                                    disabled={sedangPeriksa.has(d.id)}
                                                    title="Buktikan sesi nomor ini masih hidup"
                                                >
                                                    {sedangPeriksa.has(d.id) ? (
                                                        <LoaderCircle className="h-4 w-4 animate-spin" />
                                                    ) : (
                                                        <RefreshCw className="h-4 w-4" />
                                                    )}
                                                    Periksa
                                                </Button>

                                                {/* Scan tetap sebagai tombol tersendiri, tidak ikut masuk
                                                    menu: untuk nomor yang belum ditautkan, inilah satu-satunya
                                                    aksi yang berarti. */}
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() => setScan(d)}
                                                    title={d.status === 'connected' ? 'Tautkan ulang' : 'Scan kode QR'}
                                                >
                                                    <QrCode className="h-4 w-4" />
                                                </Button>

                                                {bolehKelola && (
                                                    <DropdownMenu>
                                                        <DropdownMenuTrigger asChild>
                                                            <Button size="sm" variant="ghost" title="Aksi lain">
                                                                <MoreHorizontal className="h-4 w-4" />
                                                            </Button>
                                                        </DropdownMenuTrigger>
                                                        <DropdownMenuContent align="end">
                                                            <DropdownMenuItem onClick={() => setAtur(d)}>
                                                                <Settings2 className="h-4 w-4" />
                                                                Atur kuota & pemanasan
                                                            </DropdownMenuItem>

                                                            {d.status === 'connected' && (
                                                                <DropdownMenuItem
                                                                    onClick={() => {
                                                                        if (
                                                                            confirm(
                                                                                `Putuskan ${d.nama}?\n\nGerbang MENGHAPUS sesi WhatsApp-nya, bukan sekadar memutus. Nomor ini harus discan ulang untuk dipakai lagi.`,
                                                                            )
                                                                        ) {
                                                                            router.post(`/nomor/${d.id}/logout`);
                                                                        }
                                                                    }}
                                                                >
                                                                    <Unplug className="h-4 w-4" />
                                                                    Putuskan
                                                                </DropdownMenuItem>
                                                            )}

                                                            <DropdownMenuItem
                                                                className="text-destructive focus:text-destructive"
                                                                onClick={() => {
                                                                    if (
                                                                        confirm(
                                                                            `Hapus ${d.nama}? Sesi WhatsApp-nya ikut dihapus di gerbang dan nomor harus discan ulang.`,
                                                                        )
                                                                    ) {
                                                                        router.delete(`/nomor/${d.id}`);
                                                                    }
                                                                }}
                                                            >
                                                                <Trash2 className="h-4 w-4" />
                                                                Hapus nomor
                                                            </DropdownMenuItem>
                                                        </DropdownMenuContent>
                                                    </DropdownMenu>
                                                )}
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </Card>
                )}

                <p className="text-muted-foreground max-w-2xl text-xs leading-relaxed">
                    Ambang aman praktis adalah sekitar {targetWarmup} pesan per nomor per hari. Untuk volume lebih
                    besar, tambah nomor — menaikkan kuota satu nomor jauh lebih berisiko diblokir daripada membagi
                    beban ke beberapa nomor.
                </p>
            </div>

            {tambah && <DialogTambah onClose={() => setTambah(false)} />}
            {scan && <DialogScan device={scan} onClose={() => setScan(null)} />}
            {atur && <DialogAtur device={atur} onClose={() => setAtur(null)} />}
        </AppLayout>
    );
}
