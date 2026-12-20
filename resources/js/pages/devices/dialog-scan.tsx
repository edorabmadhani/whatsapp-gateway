import { router } from '@inertiajs/react';
import { LoaderCircle, QrCode, Smartphone } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { apiGet, apiPost } from '@/lib/api';
import { gerbang, hapusSesi, mulaiPairingKode, mulaiScan, type PesanKode, type PesanQr, type PesanTerhubung, type PesanUmum } from '@/lib/gerbang';

interface DevicePendek {
    id: number;
    nama: string;
    status: string;
}

type Mode = 'qr' | 'kode';

/**
 * Dialog penautan nomor.
 *
 * Seluruh alur berjalan di atas SATU sambungan socket.io yang tetap hidup —
 * lihat alasannya di `@/lib/gerbang`. Ringkasnya: WhatsApp memaksa restart
 * koneksi tepat setelah pairing, dan hanya sesi yang sama yang bisa menyimpan
 * kredensialnya. Cara HTTP satu-tembakan selalu gagal di titik itu.
 */
export default function DialogScan({ device, onClose }: { device: DevicePendek; onClose: () => void }) {
    // Kalau nama device kebetulan berupa nomor, pakai itu sebagai isian awal.
    const nomorDariNama = /^\d{8,15}$/.test(device.nama) ? device.nama : '';

    const [mode, setMode] = useState<Mode>('qr');
    const [qr, setQr] = useState<string | null>(null);
    const [kode, setKode] = useState<string | null>(null);
    const [pesan, setPesan] = useState<string | null>(null);
    const [gagal, setGagal] = useState(false);
    const [terhubung, setTerhubung] = useState(device.status === 'connected');
    const [menunggu, setMenunggu] = useState(false);
    const [detik, setDetik] = useState(0);
    const [nomor, setNomor] = useState(nomorDariNama);

    const sudahMulai = useRef(false);

    /**
     * Pindah tab tanpa memulai apa pun.
     *
     * Penting: saat dialog dibuka, mode QR langsung berjalan dan menyalakan
     * status "menunggu". Kalau pindah tab tidak membersihkannya, tombol
     * "Minta kode" ikut mati karena mengira masih ada permintaan berjalan.
     */
    const pindahMode = useCallback((m: Mode) => {
        setMode(m);
        setQr(null);
        setKode(null);
        setPesan(null);
        setGagal(false);
        setMenunggu(false);
        setDetik(0);
    }, []);

    /**
     * Buang kredensial sesi di gerbang — TINDAKAN TERPISAH, bukan otomatis.
     *
     * Dulu ini dijalankan otomatis sebelum tiap penautan untuk membersihkan
     * kredensial sisa pairing gagal. Itu keliru: penghapusannya kerap mendarat
     * SESUDAH kode pairing terbit dan langsung membunuh sesinya — di log
     * terlihat sebagai "Intentional Logout" satu detik setelah kode keluar,
     * dan di HP muncul "couldn't link device". Sekarang hanya dijalankan kalau
     * pengguna menekannya sendiri saat sebuah nomor benar-benar nyangkut.
     */
    const resetSesi = useCallback(async () => {
        setMenunggu(true);
        setQr(null);
        setKode(null);
        setGagal(false);
        setPesan('Membersihkan sesi lama…');

        hapusSesi(device.nama);
        await new Promise((r) => setTimeout(r, 3000));

        setMenunggu(false);
        setPesan('Sesi lama dibuang. Sekarang minta kode atau QR baru.');
    }, [device.nama]);

    const mulai = useCallback(
        async (m: Mode) => {
            setMode(m);
            setQr(null);
            setKode(null);
            setPesan(null);
            setGagal(false);
            setMenunggu(true);
            setDetik(0);

            // Pastikan device-nya ada di database gerbang lebih dulu. Kalau
            // belum ada, `StartConnection` berhenti diam-diam tanpa mengirim
            // event apa pun dan dialog ini berputar selamanya.
            try {
                await apiPost(`/nomor/${device.id}/siapkan`);
            } catch {
                setGagal(true);
                setMenunggu(false);
                setPesan('Tidak bisa menyiapkan nomor ini di gerbang. Coba lagi.');

                return;
            }

            if (m === 'kode') {
                // Nomor dirapikan di SERVER, memakai aturan yang sama dengan
                // impor kontak. Peramban tidak boleh punya versi normalisasi
                // sendiri — `081200001234` harus jadi `6281200001234`, dan
                // aturan itu sudah teruji di satu tempat.
                let rapi: string;
                try {
                    const hasil = await apiPost<{ ok: boolean; nomor: string | null; alasan: string | null }>(
                        `/nomor/normalisasi-nomor?nomor=${encodeURIComponent(nomor)}`,
                    );

                    if (!hasil.ok || !hasil.nomor) {
                        setGagal(true);
                        setMenunggu(false);
                        setPesan(hasil.alasan ?? 'Nomor tidak sah.');

                        return;
                    }

                    rapi = hasil.nomor;
                    setNomor(rapi);
                } catch {
                    setGagal(true);
                    setMenunggu(false);
                    setPesan('Tidak bisa memeriksa nomor. Coba lagi.');

                    return;
                }

                mulaiPairingKode(device.nama, rapi);
            } else {
                mulaiScan(device.nama);
            }
        },
        [device.id, device.nama, device.status, nomor],
    );

    // Pasang listener sekali, lalu mulai penautan.
    useEffect(() => {
        if (terhubung) return;

        const s = gerbang();
        const milikKita = (t: string) => t === device.nama;

        const onQr = (d: PesanQr) => {
            if (!milikKita(d.token)) return;
            setQr(d.data);
            setKode(null);
            setMenunggu(false);
            setDetik(0);
        };

        const onKode = (d: PesanKode) => {
            if (!milikKita(d.token)) return;
            setKode(d.data);
            setQr(null);
            setMenunggu(false);
        };

        const onTerhubung = (d: PesanTerhubung) => {
            if (!milikKita(d.token)) return;
            setTerhubung(true);
            setQr(null);
            setKode(null);
            setMenunggu(false);
            // Simpan status ke database aplikasi, lalu segarkan daftar.
            void apiGet(`/nomor/${device.id}/status`).finally(() => router.reload({ only: ['devices'] }));
        };

        const onPesan = (d: PesanUmum) => {
            if (!milikKita(d.token)) return;

            // Pesan "logged out"/401 yang datang SETELAH kode terbit hampir
            // selalu gema dari sesi lama yang baru saja ditutup — menampilkannya
            // hanya membuat pengguna mengira kodenya tidak sah.
            const gemaSesiLama = /logged out|401/i.test(d.message ?? '');
            if (gemaSesiLama && (qr || kode)) return;

            setPesan(d.message);
        };

        const onGagal = (d: PesanUmum) => {
            if (!milikKita(d.token)) return;
            setGagal(true);
            setMenunggu(false);
            setPesan(d.message ?? 'Penautan gagal. Coba mulai lagi.');
        };

        const onPutus = () => {
            setGagal(true);
            setMenunggu(false);
            setPesan('Sambungan ke gerbang terputus. Coba mulai lagi.');
        };

        s.on('qrcode', onQr);
        s.on('code', onKode);
        s.on('connection-open', onTerhubung);
        s.on('message', onPesan);
        s.on('rate-limit', onGagal);
        s.on('reconnect-exhausted', onGagal);
        s.on('disconnect', onPutus);

        if (!sudahMulai.current) {
            sudahMulai.current = true;
            void mulai('qr');
        }

        return () => {
            s.off('qrcode', onQr);
            s.off('code', onKode);
            s.off('connection-open', onTerhubung);
            s.off('message', onPesan);
            s.off('rate-limit', onGagal);
            s.off('reconnect-exhausted', onGagal);
            s.off('disconnect', onPutus);
        };
    }, [device.id, device.nama, mulai, terhubung, qr, kode]);

    // Jangan berputar selamanya. Kalau gerbang tidak mengirim apa pun dalam
    // 25 detik, tampilkan sebabnya supaya pengguna tidak menunggu sia-sia.
    useEffect(() => {
        if (!menunggu) return;

        const t = setTimeout(() => {
            setMenunggu(false);
            setGagal(true);
            setPesan('Gerbang tidak mengirim kode dalam 25 detik. Coba tekan Mulai ulang.');
        }, 25000);

        return () => clearTimeout(t);
    }, [menunggu]);

    // Penghitung waktu sekadar memberi tahu pengguna QR sudah tampil berapa lama.
    useEffect(() => {
        if (terhubung || (!qr && !kode)) return;
        const t = setInterval(() => setDetik((d) => d + 1), 1000);
        return () => clearInterval(t);
    }, [qr, kode, terhubung]);

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Tautkan {device.nama}</DialogTitle>
                    <DialogDescription>
                        {mode === 'qr'
                            ? 'Buka WhatsApp di HP → Perangkat tertaut → Tautkan perangkat, lalu arahkan kamera ke kode di bawah.'
                            : 'Buka WhatsApp → Perangkat tertaut → Tautkan dengan nomor telepon, lalu masukkan kode di bawah.'}
                    </DialogDescription>
                </DialogHeader>

                {!terhubung && (
                    <div className="flex gap-2">
                        <Button
                            size="sm"
                            variant={mode === 'qr' ? 'default' : 'outline'}
                            className="flex-1"
                            onClick={() => {
                                pindahMode('qr');
                                void mulai('qr');
                            }}
                        >
                            <QrCode className="h-4 w-4" />
                            Kode QR
                        </Button>
                        <Button
                            size="sm"
                            variant={mode === 'kode' ? 'default' : 'outline'}
                            className="flex-1"
                            onClick={() => pindahMode('kode')}
                        >
                            <Smartphone className="h-4 w-4" />
                            Nomor HP
                        </Button>
                    </div>
                )}

                {!terhubung && mode === 'kode' && (
                    <div className="grid gap-2">
                        <Label htmlFor="nomor-pair">Nomor WhatsApp yang mau ditautkan</Label>
                        <div className="flex gap-2">
                            <Input
                                id="nomor-pair"
                                value={nomor}
                                onChange={(e) => setNomor(e.target.value)}
                                placeholder="6281234567890"
                                inputMode="numeric"
                            />
                            <Button
                                onClick={() => void mulai('kode')}
                                disabled={nomor.replace(/\D+/g, '').length < 8 || menunggu}
                            >
                                Minta kode
                            </Button>
                        </div>
                        <p className="text-muted-foreground text-xs">
                            Nomor Indonesia boleh ditulis 08…, +62…, atau 628…. Negara lain WAJIB pakai
                            tanda plus dan kode negaranya, misalnya +55 21 98410-3616. Dirapikan otomatis.
                        </p>
                    </div>
                )}

                <div className="flex min-h-56 flex-col items-center justify-center gap-3">
                    {terhubung ? (
                        <div className="text-center">
                            <div className="mb-2 text-4xl">✅</div>
                            <p className="font-medium">Nomor berhasil ditautkan.</p>
                        </div>
                    ) : mode === 'kode' && !kode && !menunggu && !gagal ? (
                        <p className="text-muted-foreground max-w-xs text-center text-sm">
                            Isi nomornya di atas lalu tekan <b>Minta kode</b>.
                        </p>
                    ) : menunggu ? (
                        <div className="text-muted-foreground flex flex-col items-center gap-2">
                            <LoaderCircle className="h-6 w-6 animate-spin" />
                            <p className="text-sm">Menyiapkan sesi di gerbang…</p>
                        </div>
                    ) : qr ? (
                        <>
                            <img src={qr} alt="Kode QR WhatsApp" className="h-56 w-56 rounded-md border bg-white p-2" />
                            <p className="text-muted-foreground text-xs">Tampil {detik} detik — kode menyegarkan sendiri.</p>
                        </>
                    ) : kode ? (
                        <>
                            <div className="bg-muted rounded-lg px-6 py-4 font-mono text-3xl font-semibold tracking-[0.3em]">
                                {kode}
                            </div>
                            <p className="text-muted-foreground text-xs">Masukkan kode ini di HP dalam ±60 detik.</p>
                        </>
                    ) : (
                        <p className={`max-w-xs text-center text-sm ${gagal ? 'text-destructive' : 'text-muted-foreground'}`}>
                            {pesan ?? 'Menunggu gerbang…'}
                        </p>
                    )}
                </div>

                {!terhubung && pesan && (qr || kode) && (
                    <p className="text-muted-foreground text-center text-xs">{pesan}</p>
                )}

                {!terhubung && mode === 'kode' && kode && (
                    <p className="text-muted-foreground rounded-md bg-muted p-3 text-xs leading-relaxed">
                        Di HP: <b>WhatsApp → Perangkat tertaut → Tautkan perangkat → Tautkan dengan nomor telepon</b>,
                        lalu masukkan kode di atas.
                    </p>
                )}

                {!terhubung && (
                    <button
                        type="button"
                        onClick={() => void resetSesi()}
                        disabled={menunggu}
                        className="text-muted-foreground hover:text-foreground text-xs underline disabled:opacity-50"
                    >
                        Nomor ini nyangkut? Buang sesi lamanya dulu
                    </button>
                )}

                <DialogFooter className="gap-2 sm:justify-between">
                    {!terhubung && mode === 'qr' && (
                        <Button variant="outline" onClick={() => void mulai('qr')} disabled={menunggu}>
                            Minta kode baru
                        </Button>
                    )}
                    <Button onClick={onClose}>{terhubung ? 'Selesai' : 'Tutup'}</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
