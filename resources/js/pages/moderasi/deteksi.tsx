import { router } from '@inertiajs/react';
import { useState } from 'react';

import { BadgeStatus } from '@/components/panel/badge-status';
import { FlashPanel } from '@/components/panel/flash-panel';
import { KartuStatistik } from '@/components/panel/kartu-statistik';
import { TabelPanel } from '@/components/panel/tabel-panel';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { TableCell, TableRow } from '@/components/ui/table';

export interface DeteksiData {
    admin_dikecualikan: boolean;
    berkas_ada: boolean;
    grup: { jid: string; nama: string; kategori: Record<string, boolean> }[];
    kategori: string[];
    label: Record<string, string>;
}

export function DeteksiTab({ data }: { data: DeteksiData }) {
    const [matikanAdmin, setMatikanAdmin] = useState(false);
    const [konfirmasi, setKonfirmasi] = useState('');

    const totalSel = data.grup.length * data.kategori.length;
    const aktifSel = data.grup.reduce((t, g) => t + data.kategori.filter((k) => g.kategori[k]).length, 0);

    return (
        <div className="grid gap-4">
            <FlashPanel />
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-3">
                <KartuStatistik label="Grup termoderasi" nilai={data.grup.length} />
                <KartuStatistik label="Kategori aktif" nilai={`${aktifSel}/${totalSel}`} keterangan="sel grup × kategori" />
                <KartuStatistik
                    label="Pengecualian admin"
                    nilai={data.admin_dikecualikan ? 'AKTIF' : 'MATI'}
                    keterangan={data.admin_dikecualikan ? 'pesan admin tidak dihapus' : 'pesan admin ikut dihapus'}
                />
            </div>

            <p className="text-muted-foreground text-sm">
                Toggle ditulis ke <code>storage/deteksi-config.json</code> dan dibaca gateway ≤5 detik, tanpa restart. Berkas absen = semua kategori
                aktif + admin dikecualikan (perilaku lama). Kategori yang dimatikan tidak menghapus pesan, tapi tetap dicatat di Log Moderasi sebagai{' '}
                <code>dilewati-deteksi-nonaktif</code>. <strong>Ambang strict detektor tidak berubah</strong> — kata lemah tunggal (mis. “gacor”) tanpa
                tautan tetap tidak menghapus, sesuai keputusan pemilik. Kategori <strong>tag-story eksperimental</strong>: toggle-nya nyata, tapi
                deteksinya belum pernah terbukti menyala pada kasus nyata pertama; story milik pengirim sendiri tidak bisa dihapus siapa pun.
            </p>

            <TabelPanel kolom={['Grup', ...data.kategori.map((k) => data.label[k] ?? k)]}>
                {data.grup.map((g) => (
                    <TableRow key={g.jid}>
                        <TableCell>
                            <span className="font-medium">{g.nama}</span>
                            <div className="text-muted-foreground text-xs">{g.jid}</div>
                        </TableCell>
                        {data.kategori.map((k) => (
                            <TableCell key={k}>
                                <Button
                                    variant={g.kategori[k] ? 'default' : 'outline'}
                                    size="sm"
                                    title={`${data.label[k] ?? k} di ${g.nama}: ${g.kategori[k] ? 'aktif' : 'mati'} — klik untuk ${g.kategori[k] ? 'mematikan' : 'mengaktifkan'}`}
                                    onClick={() =>
                                        router.post('/moderasi/deteksi/kategori', { jid: g.jid, kategori: k, aktif: !g.kategori[k] }, { preserveScroll: true })
                                    }
                                >
                                    {g.kategori[k] ? 'Aktif' : 'Mati'}
                                </Button>
                            </TableCell>
                        ))}
                    </TableRow>
                ))}
            </TabelPanel>

            <Card>
                <CardHeader>
                    <CardTitle className="flex items-center gap-3 text-base">
                        Pengecualian admin grup
                        <BadgeStatus status={data.admin_dikecualikan ? 'ok' : 'galat'}>{data.admin_dikecualikan ? 'AKTIF' : 'MATI'}</BadgeStatus>
                    </CardTitle>
                </CardHeader>
                <CardContent className="grid gap-3 text-sm">
                    <p className="text-muted-foreground">
                        Selama aktif, pesan dari admin/pengurus grup tidak pernah dihapus detektor (dicatat <code>dilewati-admin</code>). Mematikannya
                        berarti pesan admin yang terdeteksi judol/porno/vulgar/scam/stiker/tag-story ikut dihapus di semua grup termoderasi. Grup uji
                        “Test Hapus Link” selalu tanpa pengecualian, apa pun pengaturan ini.
                    </p>
                    {data.admin_dikecualikan ? (
                        <div>
                            <Button
                                variant="destructive"
                                size="sm"
                                onClick={() => {
                                    setMatikanAdmin(true);
                                    setKonfirmasi('');
                                }}
                            >
                                Matikan pengecualian admin…
                            </Button>
                        </div>
                    ) : (
                        <div>
                            <Button
                                size="sm"
                                onClick={() => router.post('/moderasi/deteksi/admin', { dikecualikan: true }, { preserveScroll: true })}
                            >
                                Hidupkan lagi pengecualian admin
                            </Button>
                        </div>
                    )}
                </CardContent>
            </Card>

            <Dialog open={matikanAdmin} onOpenChange={(buka) => !buka && setMatikanAdmin(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Matikan pengecualian admin?</DialogTitle>
                        <DialogDescription>
                            Pesan admin/pengurus di semua grup termoderasi akan ikut dihapus bila terdeteksi. Ketik ulang{' '}
                            <strong>Pengecualian admin</strong> persis untuk mengonfirmasi. Tercatat di audit.
                        </DialogDescription>
                    </DialogHeader>
                    <Input placeholder="Pengecualian admin" value={konfirmasi} onChange={(e) => setKonfirmasi(e.target.value)} />
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setMatikanAdmin(false)}>
                            Batal
                        </Button>
                        <Button
                            variant="destructive"
                            disabled={konfirmasi !== 'Pengecualian admin'}
                            onClick={() =>
                                router.post(
                                    '/moderasi/deteksi/admin',
                                    { dikecualikan: false, konfirmasi },
                                    { preserveScroll: true, onSuccess: () => setMatikanAdmin(false) },
                                )
                            }
                        >
                            Matikan sekarang
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
