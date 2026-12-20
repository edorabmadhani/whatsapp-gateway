import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Check, Copy, KeyRound, LoaderCircle, Mail, Plus, ShieldCheck, Terminal, Trash2, UserPlus } from 'lucide-react';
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
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';

interface Pengguna {
    id: number;
    name: string;
    email: string;
    peran: string;
    peran_label: string;
    punya_sandi: boolean;
    punya_kunci_api: boolean;
    terhubung_google: boolean;
    avatar: string | null;
    dibuat: string | null;
    diri_sendiri: boolean;
}

interface OpsiPeran {
    nilai: string;
    label: string;
    keterangan: string;
    area: string[];
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Pengguna', href: '/pengguna' }];

const WARNA_PERAN: Record<string, string> = {
    pemilik: 'bg-amber-500/15 text-amber-700 dark:text-amber-400',
    admin: 'bg-blue-500/15 text-blue-700 dark:text-blue-400',
    operator: 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400',
    agen: 'bg-muted text-muted-foreground',
};

function DialogTambah({ onClose, daftarPeran }: { onClose: () => void; daftarPeran: OpsiPeran[] }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        name: '',
        email: '',
        password: '',
        password_confirmation: '',
        // Default ke peran paling terbatas: menaikkan peran itu mudah dan
        // disadari, sedangkan akun yang tanpa sengaja berkuasa penuh tidak.
        peran: 'agen',
    });

    const terpilih = daftarPeran.find((p) => p.nilai === data.peran);

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="sm:max-w-md">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        post('/pengguna', { onSuccess: () => { reset(); onClose(); } });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Tambah pengguna</DialogTitle>
                        <DialogDescription>
                            Tidak ada pendaftaran mandiri — akun hanya bisa dibuat dari sini. Login Google juga
                            menolak email yang belum terdaftar.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 py-4">
                        <div className="grid gap-2">
                            <Label htmlFor="name">Nama</Label>
                            <Input
                                id="name"
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                placeholder="Dandy"
                                autoFocus
                            />
                            <InputError message={errors.name} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="email">Email</Label>
                            <Input
                                id="email"
                                type="email"
                                value={data.email}
                                onChange={(e) => setData('email', e.target.value)}
                                placeholder="dandy@contoh.com"
                            />
                            <p className="text-muted-foreground text-xs">
                                Email ini juga yang dipakai kalau dia masuk lewat Google.
                            </p>
                            <InputError message={errors.email} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="peran">Peran</Label>
                            <Select value={data.peran} onValueChange={(v) => setData('peran', v)}>
                                <SelectTrigger id="peran">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {daftarPeran.map((p) => (
                                        <SelectItem key={p.nilai} value={p.nilai}>
                                            {p.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {terpilih && (
                                <div className="text-muted-foreground space-y-1 text-xs">
                                    <p>{terpilih.keterangan}</p>
                                    <p>
                                        Bisa membuka:{' '}
                                        <span className="text-foreground">{terpilih.area.join(', ')}</span>
                                    </p>
                                </div>
                            )}
                            <InputError message={errors.peran} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="password">Kata sandi (opsional)</Label>
                            <Input
                                id="password"
                                type="password"
                                value={data.password}
                                onChange={(e) => setData('password', e.target.value)}
                                placeholder="Minimal 8 karakter"
                                autoComplete="new-password"
                            />
                            <p className="text-muted-foreground text-xs">
                                Kosongkan kalau dia cukup masuk lewat Google.
                            </p>
                            <InputError message={errors.password} />
                        </div>

                        {data.password !== '' && (
                            <div className="grid gap-2">
                                <Label htmlFor="password_confirmation">Ulangi kata sandi</Label>
                                <Input
                                    id="password_confirmation"
                                    type="password"
                                    value={data.password_confirmation}
                                    onChange={(e) => setData('password_confirmation', e.target.value)}
                                    autoComplete="new-password"
                                />
                            </div>
                        )}
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            Batal
                        </Button>
                        <Button type="submit" disabled={processing || data.name === '' || data.email === ''}>
                            {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                            Tambah
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function DialogSandi({ pengguna, onClose }: { pengguna: Pengguna; onClose: () => void }) {
    const { data, setData, post, processing, errors } = useForm({
        password: '',
        password_confirmation: '',
    });

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="sm:max-w-md">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        post(`/pengguna/${pengguna.id}/sandi`, { onSuccess: onClose });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Kata sandi {pengguna.name}</DialogTitle>
                        <DialogDescription>
                            {pengguna.terhubung_google
                                ? 'Boleh dikosongkan — akun ini sudah tertaut Google.'
                                : 'Akun ini belum tertaut Google, jadi sandinya tidak boleh dikosongkan.'}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 py-4">
                        <div className="grid gap-2">
                            <Label htmlFor="p">Kata sandi baru</Label>
                            <Input
                                id="p"
                                type="password"
                                value={data.password}
                                onChange={(e) => setData('password', e.target.value)}
                                autoComplete="new-password"
                                autoFocus
                            />
                            <InputError message={errors.password} />
                        </div>
                        {data.password !== '' && (
                            <div className="grid gap-2">
                                <Label htmlFor="pc">Ulangi</Label>
                                <Input
                                    id="pc"
                                    type="password"
                                    value={data.password_confirmation}
                                    onChange={(e) => setData('password_confirmation', e.target.value)}
                                    autoComplete="new-password"
                                />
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

/**
 * Menampilkan kunci API MENTAH — satu-satunya kesempatan menyalinnya.
 *
 * Kunci mentah datang lewat flash `api_key_baru` (dititipkan ApiKeyController,
 * diteruskan HandleInertiaRequests). Ia TIDAK tersimpan di mana pun — begitu
 * dialog ini ditutup dan halaman dimuat ulang, kunci itu lenyap. Karena itu
 * dialognya tidak bisa dibatalkan diam-diam: satu tombol, "Sudah saya salin".
 */
function DialogKunciBaru({ kunci, onTutup }: { kunci: string; onTutup: () => void }) {
    const [tersalin, setTersalin] = useState(false);

    const salin = async () => {
        try {
            await navigator.clipboard.writeText(kunci);
            setTersalin(true);
        } catch {
            // Sebagian peramban menolak clipboard tanpa gestur/HTTPS — biarkan
            // pengguna menyalin manual dari kotak yang sudah terseleksi.
        }
    };

    return (
        <Dialog open onOpenChange={(o) => !o && onTutup()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Kunci API baru</DialogTitle>
                    <DialogDescription>
                        Salin sekarang. Kunci ini <strong>tidak bisa ditampilkan lagi</strong> — yang
                        tersimpan hanya sidiknya. Kalau hilang, terbitkan yang baru (kunci lama otomatis batal).
                    </DialogDescription>
                </DialogHeader>

                <div className="flex items-center gap-2">
                    <Input
                        readOnly
                        value={kunci}
                        className="font-mono text-xs"
                        onFocus={(e) => e.currentTarget.select()}
                    />
                    <Button type="button" variant="outline" size="icon" onClick={salin} title="Salin">
                        {tersalin ? <Check className="h-4 w-4 text-emerald-600" /> : <Copy className="h-4 w-4" />}
                    </Button>
                </div>

                <DialogFooter>
                    <Button onClick={onTutup}>Sudah saya salin</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function PenggunaIndex({
    pengguna,
    daftar_peran,
}: {
    pengguna: Pengguna[];
    daftar_peran: OpsiPeran[];
}) {
    const [tambah, setTambah] = useState(false);
    const [sandi, setSandi] = useState<Pengguna | null>(null);

    // Kunci mentah yang baru diterbitkan, hanya ada di permintaan ini.
    const flash = usePage<{ flash?: { api_key_baru?: string } }>().props.flash;
    const [kunciBaru, setKunciBaru] = useState<string | null>(flash?.api_key_baru ?? null);

    const jumlahPemilik = pengguna.filter((u) => u.peran === 'pemilik').length;

    const terbitkanKunci = (u: Pengguna) => {
        const pesan = u.punya_kunci_api
            ? `Terbitkan ulang kunci API untuk ${u.email}? Kunci lamanya langsung berhenti berlaku.`
            : `Terbitkan kunci API untuk ${u.email}? Kunci ini bisa mengirim WhatsApp tanpa layar.`;
        if (confirm(pesan)) {
            router.post(`/pengguna/${u.id}/api-key`, {}, { preserveScroll: true });
        }
    };

    const cabutKunci = (u: Pengguna) => {
        if (confirm(`Cabut kunci API ${u.email}? Permintaan yang memakainya langsung ditolak.`)) {
            router.delete(`/pengguna/${u.id}/api-key`, { preserveScroll: true });
        }
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Pengguna" />

            <div className="flex flex-col gap-6 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-semibold">Pengguna</h1>
                        <p className="text-muted-foreground text-sm">
                            {pengguna.length} akun bisa masuk ke sistem
                        </p>
                    </div>
                    <Button onClick={() => setTambah(true)}>
                        <Plus className="h-4 w-4" />
                        Tambah pengguna
                    </Button>
                </div>

                <div className="grid gap-3">
                    {pengguna.map((u) => (
                        <Card key={u.id}>
                            <CardContent className="flex flex-wrap items-center justify-between gap-4 py-4">
                                <div className="flex min-w-0 items-center gap-3">
                                    <div className="bg-muted flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-full">
                                        {u.avatar ? (
                                            <img src={u.avatar} alt="" className="h-full w-full object-cover" />
                                        ) : (
                                            <UserPlus className="text-muted-foreground h-4 w-4" />
                                        )}
                                    </div>
                                    <div className="min-w-0">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-medium">{u.name}</span>
                                            {u.diri_sendiri && (
                                                <Badge variant="outline" className="text-[10px]">
                                                    akun kamu
                                                </Badge>
                                            )}
                                        </div>
                                        <div className="text-muted-foreground truncate text-xs">{u.email}</div>
                                        <div className="mt-1 flex flex-wrap gap-1.5">
                                            <Badge className={`border-0 text-[10px] ${WARNA_PERAN[u.peran] ?? ''}`}>
                                                <ShieldCheck className="h-3 w-3" />
                                                {u.peran_label}
                                            </Badge>
                                            <Badge
                                                className={`border-0 text-[10px] ${
                                                    u.punya_sandi
                                                        ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400'
                                                        : 'bg-muted text-muted-foreground'
                                                }`}
                                            >
                                                <KeyRound className="h-3 w-3" />
                                                {u.punya_sandi ? 'punya sandi' : 'tanpa sandi'}
                                            </Badge>
                                            <Badge
                                                className={`border-0 text-[10px] ${
                                                    u.terhubung_google
                                                        ? 'bg-blue-500/15 text-blue-700 dark:text-blue-400'
                                                        : 'bg-muted text-muted-foreground'
                                                }`}
                                            >
                                                <Mail className="h-3 w-3" />
                                                {u.terhubung_google ? 'Google tertaut' : 'Google belum dipakai'}
                                            </Badge>
                                            {u.punya_kunci_api && (
                                                <Badge className="border-0 bg-violet-500/15 text-[10px] text-violet-700 dark:text-violet-400">
                                                    <Terminal className="h-3 w-3" />
                                                    kunci API aktif
                                                </Badge>
                                            )}
                                        </div>
                                    </div>
                                </div>

                                <div className="flex items-center gap-1">
                                    {/* Peran sendiri tidak bisa diubah — kalau Pemilik terakhir
                                        menurunkan dirinya, tak ada lagi yang bisa mengelola akun
                                        dan tidak ada pendaftaran mandiri untuk memulihkannya.
                                        Server menolak hal yang sama; ini cuma supaya jelas. */}
                                    <Select
                                        value={u.peran}
                                        disabled={u.diri_sendiri || (u.peran === 'pemilik' && jumlahPemilik <= 1)}
                                        onValueChange={(v) => router.post(`/pengguna/${u.id}/peran`, { peran: v })}
                                    >
                                        <SelectTrigger
                                            className="h-8 w-[130px] text-xs"
                                            title={
                                                u.diri_sendiri
                                                    ? 'Peran sendiri tidak bisa diubah'
                                                    : u.peran === 'pemilik' && jumlahPemilik <= 1
                                                      ? 'Satu-satunya Pemilik'
                                                      : 'Ubah peran'
                                            }
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {daftar_peran.map((p) => (
                                                <SelectItem key={p.nilai} value={p.nilai}>
                                                    {p.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>

                                    <Button size="sm" variant="outline" onClick={() => setSandi(u)}>
                                        <KeyRound className="h-4 w-4" />
                                        Sandi
                                    </Button>

                                    {/* Kunci API. Terbit/terbitkan-ulang selalu tersedia;
                                        Cabut hanya kalau memang ada kunci. Penjaga peran
                                        ada di server (rute di area Pengguna); ini cuma UI. */}
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() => terbitkanKunci(u)}
                                        title={u.punya_kunci_api ? 'Terbitkan ulang kunci API' : 'Terbitkan kunci API'}
                                    >
                                        <Terminal className="h-4 w-4" />
                                        {u.punya_kunci_api ? 'Kunci ulang' : 'Kunci API'}
                                    </Button>
                                    {u.punya_kunci_api && (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            className="text-destructive"
                                            onClick={() => cabutKunci(u)}
                                            title="Cabut kunci API"
                                        >
                                            Cabut kunci
                                        </Button>
                                    )}
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        className="text-destructive"
                                        disabled={u.diri_sendiri || pengguna.length <= 1}
                                        title={
                                            u.diri_sendiri
                                                ? 'Tidak bisa menghapus akun sendiri'
                                                : pengguna.length <= 1
                                                  ? 'Akun terakhir tidak bisa dihapus'
                                                  : 'Hapus akun'
                                        }
                                        onClick={() => {
                                            if (confirm(`Hapus akun ${u.email}? Dia tidak bisa masuk lagi.`)) {
                                                router.delete(`/pengguna/${u.id}`);
                                            }
                                        }}
                                    >
                                        <Trash2 className="h-4 w-4" />
                                    </Button>
                                </div>
                            </CardContent>
                        </Card>
                    ))}
                </div>

                <Card>
                    <CardContent className="py-4">
                        <h2 className="mb-3 text-sm font-medium">Apa yang bisa dibuka tiap peran</h2>
                        <div className="grid gap-3 sm:grid-cols-2">
                            {daftar_peran.map((p) => (
                                <div key={p.nilai} className="space-y-1">
                                    <Badge className={`border-0 text-[10px] ${WARNA_PERAN[p.nilai] ?? ''}`}>
                                        {p.label}
                                    </Badge>
                                    <p className="text-muted-foreground text-xs">{p.keterangan}</p>
                                    <p className="text-xs">{p.area.join(' · ')}</p>
                                </div>
                            ))}
                        </div>
                    </CardContent>
                </Card>

                <p className="text-muted-foreground max-w-2xl text-xs leading-relaxed">
                    Tidak ada halaman pendaftaran mandiri. Siapa pun yang mencoba masuk dengan Google memakai email
                    yang belum terdaftar di sini akan ditolak — jadi daftar ini benar-benar menentukan siapa saja yang
                    punya akses. Menu yang tidak boleh dibuka bukan sekadar disembunyikan: URL-nya pun ditolak server.
                </p>
            </div>

            {tambah && <DialogTambah onClose={() => setTambah(false)} daftarPeran={daftar_peran} />}
            {sandi && <DialogSandi pengguna={sandi} onClose={() => setSandi(null)} />}
            {kunciBaru && <DialogKunciBaru kunci={kunciBaru} onTutup={() => setKunciBaru(null)} />}
        </AppLayout>
    );
}
