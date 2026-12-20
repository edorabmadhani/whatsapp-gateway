import { router } from '@inertiajs/react';
import { useState } from 'react';

import { BadgeStatus } from '@/components/panel/badge-status';
import { FlashPanel } from '@/components/panel/flash-panel';
import { KartuStatistik } from '@/components/panel/kartu-statistik';
import { KeadaanKosong } from '@/components/panel/keadaan-kosong';
import { TabelPanel } from '@/components/panel/tabel-panel';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { TableCell, TableRow } from '@/components/ui/table';

export interface EntriBank {
    nilai: string;
    aktif: boolean;
    sumber: string;
}

export interface BankData {
    domain: EntriBank[];
    frasa: EntriBank[];
    keterangan: string | null;
}

const LABEL_SUMBER: Record<string, string> = {
    manual: 'manual',
    'tier-a': 'Tier A (otomatis)',
    'tier-b': 'Tier B (disetujui)',
};

export function BankTab({ bank }: { bank: BankData }) {
    const [jenis, setJenis] = useState<'domain' | 'frasa'>('domain');
    const [cari, setCari] = useState('');
    const [baru, setBaru] = useState('');
    const [hapus, setHapus] = useState<EntriBank | null>(null);
    const [konfirmasi, setKonfirmasi] = useState('');

    const daftar = bank[jenis].filter((e) => e.nilai.includes(cari.toLowerCase()));
    const aktif = (d: EntriBank[]) => d.filter((e) => e.aktif).length;

    return (
        <div className="grid gap-4">
            <FlashPanel />
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <KartuStatistik label="Domain di bank" nilai={bank.domain.length} keterangan={`${aktif(bank.domain)} aktif`} />
                <KartuStatistik label="Frasa di bank" nilai={bank.frasa.length} keterangan={`${aktif(bank.frasa)} aktif`} />
                <KartuStatistik label="Sumber Tier A" nilai={[...bank.domain, ...bank.frasa].filter((e) => e.sumber === 'tier-a').length} />
                <KartuStatistik label="Nonaktif (soft-disable)" nilai={[...bank.domain, ...bank.frasa].filter((e) => !e.aktif).length} />
            </div>

            <p className="text-muted-foreground text-sm">
                Perubahan ditulis ke <code>gateway/server/lib/moderasi-data.json</code> (backup otomatis tiap tulis). Gateway memantau berkas itu dan
                memuat ulang sendiri — <strong>berlaku ≤30 detik, tanpa restart</strong>. Entri nonaktif tetap tercatat tapi diabaikan detektor.
            </p>

            <div className="flex flex-wrap items-center gap-2">
                {(['domain', 'frasa'] as const).map((j) => (
                    <Button key={j} variant={jenis === j ? 'default' : 'outline'} size="sm" onClick={() => setJenis(j)}>
                        {j === 'domain' ? `Domain (${bank.domain.length})` : `Frasa (${bank.frasa.length})`}
                    </Button>
                ))}
                <Input className="w-56" placeholder="Cari entri…" value={cari} onChange={(e) => setCari(e.target.value)} />
                <Button
                    variant="outline"
                    size="sm"
                    onClick={() => router.post('/moderasi/bank/muat-ulang', {}, { preserveScroll: true })}
                >
                    Muat ulang gateway
                </Button>
            </div>

            <Card>
                <CardContent className="flex flex-wrap items-end gap-3 py-4">
                    <div className="grid gap-1.5">
                        <Label className="text-xs">{jenis === 'domain' ? 'Domain baru (hostname saja)' : 'Frasa baru (2–80 karakter)'}</Label>
                        <Input
                            className="w-72"
                            placeholder={jenis === 'domain' ? 'mis. situs-judol-baru.com' : 'mis. bonus member baru'}
                            value={baru}
                            onChange={(e) => setBaru(e.target.value)}
                        />
                    </div>
                    <Button
                        disabled={baru.trim() === ''}
                        onClick={() =>
                            router.post(
                                '/moderasi/bank/tambah',
                                { jenis, nilai: baru.trim() },
                                { preserveScroll: true, onSuccess: () => setBaru('') },
                            )
                        }
                    >
                        Tambah {jenis}
                    </Button>
                </CardContent>
            </Card>

            {daftar.length === 0 ? (
                <KeadaanKosong judul="Tidak ada entri yang cocok" keterangan="Longgarkan pencarian, atau bank memang kosong untuk jenis ini." />
            ) : (
                <TabelPanel kolom={[jenis === 'domain' ? 'Domain' : 'Frasa', 'Status', 'Sumber', 'Aksi']}>
                    {daftar.map((e) => (
                        <TableRow key={e.nilai} className={e.aktif ? undefined : 'opacity-60'}>
                            <TableCell className="font-mono text-sm">{e.nilai}</TableCell>
                            <TableCell>
                                <BadgeStatus status={e.aktif ? 'ok' : 'netral'}>{e.aktif ? 'AKTIF' : 'NONAKTIF'}</BadgeStatus>
                            </TableCell>
                            <TableCell>
                                <BadgeStatus status={e.sumber === 'tier-a' ? 'peringatan' : 'netral'}>{LABEL_SUMBER[e.sumber] ?? e.sumber}</BadgeStatus>
                            </TableCell>
                            <TableCell>
                                <div className="flex gap-2">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            router.post('/moderasi/bank/aktif', { jenis, nilai: e.nilai, aktif: !e.aktif }, { preserveScroll: true })
                                        }
                                    >
                                        {e.aktif ? 'Nonaktifkan' : 'Aktifkan'}
                                    </Button>
                                    <Button
                                        variant="destructive"
                                        size="sm"
                                        onClick={() => {
                                            setHapus(e);
                                            setKonfirmasi('');
                                        }}
                                    >
                                        Hapus permanen
                                    </Button>
                                </div>
                            </TableCell>
                        </TableRow>
                    ))}
                </TabelPanel>
            )}

            <Dialog open={hapus !== null} onOpenChange={(buka) => !buka && setHapus(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Hapus permanen dari bank?</DialogTitle>
                        <DialogDescription>
                            Entri <code>{hapus?.nilai}</code> akan hilang dari bank moderasi dan tidak lagi memicu penghapusan. Ketik ulang nama entri
                            persis untuk mengonfirmasi. (Alternatif lebih aman: nonaktifkan saja.)
                        </DialogDescription>
                    </DialogHeader>
                    <Input placeholder={hapus?.nilai} value={konfirmasi} onChange={(e) => setKonfirmasi(e.target.value)} />
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setHapus(null)}>
                            Batal
                        </Button>
                        <Button
                            variant="destructive"
                            disabled={konfirmasi !== hapus?.nilai}
                            onClick={() =>
                                hapus &&
                                router.post(
                                    '/moderasi/bank/hapus',
                                    { jenis, nilai: hapus.nilai, konfirmasi },
                                    { preserveScroll: true, onSuccess: () => setHapus(null) },
                                )
                            }
                        >
                            Hapus permanen
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
