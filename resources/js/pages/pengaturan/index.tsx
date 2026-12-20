import { Head, router, useForm } from '@inertiajs/react';
import { Flame, LoaderCircle, Save, Users, User, Wand2 } from 'lucide-react';
import { useState } from 'react';

import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';

interface Nilai {
    kuota_harian_baku: number;
    warmup_otomatis: boolean;
    warmup_target: number;
    mode_kirim: string;
    jatah_giliran: number;
}

interface BarisJadwal {
    rentang: string;
    batas: number;
}

interface RingkasNomor {
    id: number;
    nama: string;
    kuota_harian: number;
    kuota_efektif: number;
    warmup: { aktif: boolean; hari: number; batas: number; target: number };
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Pengaturan', href: '/pengaturan' }];

/** Ambang aman praktis per nomor untuk cold outreach; lihat config/whatsapp.php. */
const AMBANG_AMAN = 50;

const MODE = [
    {
        nilai: 'bergiliran',
        judul: 'Bergiliran',
        ikon: User,
        keterangan:
            'Satu nomor bekerja sampai jatahnya habis, baru nomor berikutnya. Pada satu saat cuma satu nomor yang terpapar — kalau ada masalah, yang lain tidak ikut terseret. Lebih lambat.',
    },
    {
        nilai: 'serentak',
        judul: 'Serentak',
        ikon: Users,
        keterangan:
            'Semua nomor jalan berbarengan, waktunya tetap disebar supaya tidak ada dua nomor menembak di detik yang sama. Lebih cepat, tapi seluruh armada terpapar bersamaan.',
    },
] as const;

export default function PengaturanIndex({
    nilai,
    jadwalWarmup,
    nomor,
}: {
    nilai: Nilai;
    jadwalWarmup: BarisJadwal[];
    nomor: RingkasNomor[];
}) {
    const { data, setData, post, processing, errors } = useForm({ ...nilai });

    const [samakanKuota, setSamakanKuota] = useState(true);
    const [nyalakanWarmup, setNyalakanWarmup] = useState(true);
    const [menerapkan, setMenerapkan] = useState(false);

    // Dihitung dari data yang ADA, bukan ditebak: kalau nol, tombolnya memang
    // tidak akan mengubah apa-apa dan lebih jujur mengatakannya di muka.
    const akanBerubahKuota = nomor.filter((n) => n.kuota_harian !== data.kuota_harian_baku).length;
    const akanMulaiWarmup = nomor.filter((n) => n.warmup.hari === 0).length;

    const tanpaBatas = nomor.filter((n) => n.kuota_efektif === 0);
    const diAtasAmbang = nomor.filter((n) => n.kuota_efektif > AMBANG_AMAN);

    const terapkan = () => {
        const rincian = [
            samakanKuota && `${akanBerubahKuota} nomor disamakan kuotanya jadi ${data.kuota_harian_baku || 'tanpa batas'}`,
            nyalakanWarmup && `${akanMulaiWarmup} nomor mulai dipanaskan dari hari ke-1`,
        ].filter(Boolean);

        if (!confirm(`Terapkan ke semua nomor?\n\n${rincian.join('\n')}\n\nKampanye yang sedang berjalan ikut terpengaruh.`)) {
            return;
        }

        setMenerapkan(true);
        router.post(
            '/pengaturan/terapkan',
            { samakan_kuota: samakanKuota, nyalakan_warmup: nyalakanWarmup },
            { onFinish: () => setMenerapkan(false) },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Pengaturan" />

            <div className="flex max-w-4xl flex-col gap-6 p-4">
                <div>
                    <h1 className="text-xl font-semibold">Pengaturan</h1>
                    <p className="text-muted-foreground text-sm">
                        Batas kirim untuk semua nomor, tanpa perlu mengatur satu per satu.
                    </p>
                </div>

                {(tanpaBatas.length > 0 || diAtasAmbang.length > 0) && (
                    <Card className="border-amber-500/40 bg-amber-500/5">
                        <CardContent className="space-y-1 py-4 text-sm">
                            <p className="font-medium text-amber-900 dark:text-amber-300">Perlu diperiksa</p>
                            {tanpaBatas.length > 0 && (
                                <p className="text-muted-foreground">
                                    <span className="text-foreground font-medium">{tanpaBatas.length} nomor tanpa batas sama sekali</span>{' '}
                                    ({tanpaBatas.map((n) => n.nama).join(', ')}) — tidak ada yang menahan kalau kampanye terus memilihnya.
                                </p>
                            )}
                            {diAtasAmbang.length > 0 && (
                                <p className="text-muted-foreground">
                                    <span className="text-foreground font-medium">{diAtasAmbang.length} nomor di atas {AMBANG_AMAN}/hari</span> —
                                    ambang aman praktis untuk cold outreach. Untuk volume lebih besar, tambah nomor, bukan naikkan satu nomor.
                                </p>
                            )}
                        </CardContent>
                    </Card>
                )}

                {/* ------------------------------------------------ nilai baku */}
                <Card>
                    <CardContent className="py-5">
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                post('/pengaturan');
                            }}
                            className="space-y-5"
                        >
                            <div>
                                <h2 className="font-medium">Cara nomor dipakai</h2>
                                <p className="text-muted-foreground text-sm">
                                    Menentukan berapa nomor yang mengirim pada satu saat. Berlaku untuk semua kampanye.
                                </p>
                            </div>

                            <div className="grid gap-3 sm:grid-cols-2">
                                {MODE.map((m) => {
                                    const dipilih = data.mode_kirim === m.nilai;

                                    return (
                                        <button
                                            key={m.nilai}
                                            type="button"
                                            onClick={() => setData('mode_kirim', m.nilai)}
                                            className={`rounded-lg border p-4 text-left transition ${
                                                dipilih
                                                    ? 'border-primary bg-primary/5 ring-primary/20 ring-2'
                                                    : 'border-border hover:border-muted-foreground/40'
                                            }`}
                                        >
                                            <span className="flex items-center gap-2 font-medium">
                                                <m.ikon className="h-4 w-4" />
                                                {m.judul}
                                            </span>
                                            <span className="text-muted-foreground mt-1 block text-xs">{m.keterangan}</span>
                                        </button>
                                    );
                                })}
                            </div>
                            <InputError message={errors.mode_kirim} />

                            {data.mode_kirim === 'bergiliran' && (
                                <div className="grid max-w-xs gap-2">
                                    <Label htmlFor="jatah">Jatah satu giliran</Label>
                                    <Input
                                        id="jatah"
                                        type="number"
                                        min={0}
                                        max={1000}
                                        value={data.jatah_giliran}
                                        onChange={(e) => setData('jatah_giliran', Number(e.target.value))}
                                    />
                                    <p className="text-muted-foreground text-xs">
                                        Berapa pesan dikerjakan satu nomor sebelum giliran pindah.{' '}
                                        <span className="text-foreground">0 = sampai kuota hariannya habis</span> — itu
                                        yang paling maksimal untuk tiap nomor.
                                    </p>
                                    <InputError message={errors.jatah_giliran} />
                                </div>
                            )}

                            <div className="border-t pt-5">
                                <h2 className="font-medium">Baku untuk nomor baru</h2>
                                <p className="text-muted-foreground text-sm">
                                    Dipakai otomatis setiap kali kamu menambah nomor. Nomor yang sudah ada tidak ikut berubah —
                                    itu urusan tombol di bawah.
                                </p>
                            </div>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label htmlFor="kuota">Kuota harian per nomor</Label>
                                    <Input
                                        id="kuota"
                                        type="number"
                                        min={0}
                                        max={1000}
                                        value={data.kuota_harian_baku}
                                        onChange={(e) => setData('kuota_harian_baku', Number(e.target.value))}
                                    />
                                    <p className="text-muted-foreground text-xs">
                                        0 = tanpa batas. Disarankan {AMBANG_AMAN} atau kurang.{' '}
                                        <span className="text-foreground">
                                            Angka ini DIABAIKAN selama nomor masih dalam masa pemanasan.
                                        </span>
                                    </p>
                                    <InputError message={errors.kuota_harian_baku} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="target">Batas penuh setelah pemanasan</Label>
                                    <Input
                                        id="target"
                                        type="number"
                                        min={1}
                                        max={1000}
                                        value={data.warmup_target}
                                        onChange={(e) => setData('warmup_target', Number(e.target.value))}
                                    />
                                    <p className="text-muted-foreground text-xs">
                                        Plafon yang dicapai nomor setelah masa pemanasan selesai. Seluruh tanjakan
                                        ikut diskalakan — lihat jadwalnya di bawah.
                                    </p>
                                    {data.warmup_target > AMBANG_AMAN && (
                                        <p className="text-xs text-amber-700 dark:text-amber-400">
                                            Di atas {AMBANG_AMAN}/hari melewati ambang aman cold outreach, dan hari
                                            pertama pun ikut naik jadi{' '}
                                            {Math.max(1, Math.round((5 * data.warmup_target) / AMBANG_AMAN))}/hari.
                                        </p>
                                    )}
                                    <InputError message={errors.warmup_target} />
                                </div>
                            </div>

                            <label className="flex items-start gap-3 text-sm">
                                <Checkbox
                                    checked={data.warmup_otomatis}
                                    onCheckedChange={(v) => setData('warmup_otomatis', v === true)}
                                    className="mt-0.5"
                                />
                                <span>
                                    <span className="font-medium">Nyalakan pemanasan untuk nomor baru</span>
                                    <span className="text-muted-foreground block text-xs">
                                        Nomor baru mulai dari 5 pesan/hari lalu naik bertahap. Ini pengaman utama terhadap
                                        logout 401 di minggu-minggu pertama.
                                    </span>
                                </span>
                            </label>

                            <Button type="submit" disabled={processing}>
                                {processing ? <LoaderCircle className="h-4 w-4 animate-spin" /> : <Save className="h-4 w-4" />}
                                Simpan
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                {/* ------------------------------------- terapkan ke semua nomor */}
                <Card>
                    <CardContent className="space-y-4 py-5">
                        <div>
                            <h2 className="font-medium">Terapkan ke semua nomor</h2>
                            <p className="text-muted-foreground text-sm">
                                Menyamakan nomor yang sudah ada dengan pengaturan di atas. Sengaja tombol terpisah, bukan
                                efek samping dari menyimpan — ini mengubah batas kirim nomor yang mungkin sedang dipakai
                                kampanye berjalan.
                            </p>
                        </div>

                        <div className="space-y-2">
                            <label className="flex items-start gap-3 text-sm">
                                <Checkbox checked={samakanKuota} onCheckedChange={(v) => setSamakanKuota(v === true)} className="mt-0.5" />
                                <span>
                                    Samakan kuota harian semua nomor
                                    <span className="text-muted-foreground block text-xs">
                                        {akanBerubahKuota === 0
                                            ? 'Semua nomor sudah sesuai — tidak ada yang berubah.'
                                            : `${akanBerubahKuota} nomor akan berubah.`}
                                    </span>
                                </span>
                            </label>

                            <label className="flex items-start gap-3 text-sm">
                                <Checkbox checked={nyalakanWarmup} onCheckedChange={(v) => setNyalakanWarmup(v === true)} className="mt-0.5" />
                                <span>
                                    Mulai pemanasan untuk nomor yang belum dipanaskan
                                    <span className="text-muted-foreground block text-xs">
                                        {akanMulaiWarmup === 0
                                            ? 'Semua nomor sudah dipanaskan.'
                                            : `${akanMulaiWarmup} nomor akan mulai dari hari ke-1.`}{' '}
                                        Nomor yang pemanasannya sedang berjalan TIDAK disentuh — mengulanginya justru
                                        menurunkan batasnya kembali ke hari pertama.
                                    </span>
                                </span>
                            </label>
                        </div>

                        <Button
                            variant="outline"
                            onClick={terapkan}
                            disabled={menerapkan || (!samakanKuota && !nyalakanWarmup)}
                        >
                            {menerapkan ? <LoaderCircle className="h-4 w-4 animate-spin" /> : <Wand2 className="h-4 w-4" />}
                            Terapkan ke {nomor.length} nomor
                        </Button>
                    </CardContent>
                </Card>

                {/* ------------------------------------------- jadwal pemanasan */}
                <Card>
                    <CardContent className="py-5">
                        <h2 className="mb-1 flex items-center gap-2 font-medium">
                            <Flame className="h-4 w-4" />
                            Jadwal pemanasan
                        </h2>
                        <p className="text-muted-foreground mb-3 text-sm">
                            Berlaku untuk nomor yang pemanasannya menyala. Selama masa ini, kuota harian manual diabaikan.
                        </p>
                        <div className="flex flex-wrap gap-2">
                            {jadwalWarmup.map((j) => (
                                <Badge key={j.rentang} variant="outline" className="font-normal">
                                    {j.rentang}: {j.batas}/hari
                                </Badge>
                            ))}
                        </div>
                    </CardContent>
                </Card>

                {/* ------------------------------------------ keadaan tiap nomor */}
                <Card className="overflow-hidden py-0">
                    <Table>
                        <TableHeader>
                            <TableRow className="hover:bg-transparent">
                                <TableHead>Nomor</TableHead>
                                <TableHead>Kuota tersetel</TableHead>
                                <TableHead>Pemanasan</TableHead>
                                <TableHead>Batas berlaku hari ini</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {nomor.map((n) => (
                                <TableRow key={n.id}>
                                    <TableCell className="font-medium">{n.nama}</TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {n.kuota_harian === 0 ? 'tanpa batas' : `${n.kuota_harian}/hari`}
                                        {/* Sumber kebingungan paling besar: kuota tersetel 500 tapi yang
                                            berlaku 5. Sebabnya disebut langsung di barisnya, bukan
                                            disembunyikan di catatan kaki. */}
                                        {n.warmup.aktif && n.kuota_harian !== 0 && (
                                            <span className="block text-[11px] text-amber-700 dark:text-amber-400">
                                                diabaikan — pemanasan
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {n.warmup.hari === 0
                                            ? 'mati'
                                            : n.warmup.aktif
                                              ? `hari ke-${n.warmup.hari}`
                                              : 'selesai'}
                                    </TableCell>
                                    <TableCell
                                        className={
                                            n.kuota_efektif === 0 || n.kuota_efektif > AMBANG_AMAN
                                                ? 'font-medium text-amber-700 dark:text-amber-400'
                                                : 'font-medium'
                                        }
                                    >
                                        {n.kuota_efektif === 0 ? 'tanpa batas' : `${n.kuota_efektif}/hari`}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </Card>
            </div>
        </AppLayout>
    );
}
