import { Head, router } from '@inertiajs/react';
import { useState } from 'react';

import { BadgeStatus } from '@/components/panel/badge-status';
import { FlashPanel } from '@/components/panel/flash-panel';
import { KeadaanKosong } from '@/components/panel/keadaan-kosong';
import { PageShell } from '@/components/panel/page-shell';
import { TabelPanel } from '@/components/panel/tabel-panel';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { TableCell, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';

interface Grup {
    jid: string;
    nama: string;
    peserta: number;
    source: string;
    staging: boolean;
    is_admin: boolean;
}

interface Device {
    id: number;
    nama: string;
    peran: string;
    nomor: string | null;
    enabled: boolean;
}

interface Kandidat {
    nama: string | null;
    lid: string;
    nomor: string | null;
    grup: string;
    device_nama: string | null;
    kategori: string;
    jumlah: number;
    terakhir: string | null;
}

interface Props {
    devices: Device[];
    deviceTerpilih: Device | null;
    grup: Grup[];
    kandidat: Kandidat[];
    linkGrup: { jid: string; nama: string; device_nama: string; link: string; diregenerasi: boolean } | null;
    hasilCek: {
        device_nama: string;
        nama: string;
        peserta: number | null;
        sudah_anggota: boolean;
        pengumuman: boolean;
        persetujuan_admin: boolean;
    } | null;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Grup', href: '/grup' }];

function salin(teks: string) {
    void navigator.clipboard?.writeText(teks);
}

function maskLink(link: string): string {
    const kode = link.split('/').pop() ?? '';
    return `https://chat.whatsapp.com/${kode.slice(0, 4)}••••••••${kode.slice(-2)}`;
}

export default function GrupAksi({ devices, deviceTerpilih, grup, kandidat, linkGrup, hasilCek }: Props) {
    const [jidTerpilih, setJidTerpilih] = useState(grup[0]?.jid ?? '');
    const [tampilLink, setTampilLink] = useState(false);
    const [regenerasi, setRegenerasi] = useState<Grup | null>(null);
    const [konfirmasiRegen, setKonfirmasiRegen] = useState('');
    const [linkCek, setLinkCek] = useState('');
    const [linkJoin, setLinkJoin] = useState('');
    const [joinModal, setJoinModal] = useState(false);
    const [konfirmasiJoin, setKonfirmasiJoin] = useState('');
    const [nomorInvite, setNomorInvite] = useState('');

    const grupTerpilih = grup.find((g) => g.jid === jidTerpilih);
    const nomorInviteBersih = nomorInvite.replace(/\D/g, '').replace(/^0/, '62');

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Grup — Aksi" />
            <PageShell
                judul="Grup"
                deskripsi="Aksi asistif saja, selalu atas nama SATU device eksplisit dari selector di bawah. Kick & invite MANUAL aturan pemilik — panel hanya membantu menyiapkan (link, cek-link, kandidat, salin nomor), eksekusinya tetap tangan pemilik."
                tab={[
                    { label: 'Daftar Grup', href: '/grup' },
                    { label: 'Aksi Grup', href: '/grup?tab=aksi', aktif: true },
                ]}
            >
                <FlashPanel />

                <div className="flex flex-wrap items-center gap-2">
                    <span className="text-sm font-medium">Bertindak sebagai:</span>
                    {devices.map((d) => (
                        <Button
                            key={d.id}
                            variant={deviceTerpilih?.id === d.id ? 'default' : 'outline'}
                            size="sm"
                            onClick={() =>
                                // Navigasi penuh: daftar grup/kandidat harus
                                // dimuat ulang untuk device yang dipilih.
                                window.location.assign(`/grup?tab=aksi&device=${d.id}`)
                            }
                        >
                            {d.nama} · {d.peran}
                            {!d.enabled ? ' · otomasi MATI' : ''}
                        </Button>
                    ))}
                    {deviceTerpilih && (
                        <BadgeStatus status={deviceTerpilih.peran === 'prospek' ? 'peringatan' : 'ok'}>
                            Device aktif: {deviceTerpilih.nama} ({deviceTerpilih.nomor ?? '—'})
                        </BadgeStatus>
                    )}
                </div>
                {deviceTerpilih?.peran === 'prospek' && (
                    <div className="rounded-lg border border-amber-600/40 bg-amber-500/10 p-3 text-sm text-amber-800 dark:text-amber-300">
                        <strong>Peringatan device prospek:</strong> semua aksi di halaman ini berjalan sebagai <strong>{deviceTerpilih.nama}</strong>{' '}
                        di grup pihak ketiga. Link undang hanya bisa diambil bila device ini admin grup (server menolak bila bukan), dan join manual
                        tercatat di audit atas nama device ini.
                    </div>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Link undang grup — sebagai {deviceTerpilih?.nama ?? '—'}</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-3 text-sm">
                        <p className="text-muted-foreground">
                            Link undang adalah rahasia grup: tampil ter-mask secara bawaan, hanya dibuka per klik eksplisit, dan tidak pernah ditulis
                            ke log/audit. Regenerasi mematikan link lama seketika (konfirmasi 2 langkah + ketik ulang nama grup).
                        </p>
                        <div className="flex flex-wrap items-center gap-2">
                            <Select value={jidTerpilih} onValueChange={setJidTerpilih}>
                                <SelectTrigger className="w-72">
                                    <SelectValue placeholder="Pilih grup" />
                                </SelectTrigger>
                                <SelectContent>
                                    {grup.map((g) => (
                                        <SelectItem key={g.jid} value={g.jid}>
                                            {g.nama} ({g.peserta.toLocaleString('id-ID')} peserta)
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Button
                                variant="outline"
                                disabled={!jidTerpilih || !grupTerpilih?.is_admin || !deviceTerpilih}
                                title={
                                    grupTerpilih && !grupTerpilih.is_admin
                                        ? `${deviceTerpilih?.nama ?? 'Device ini'} bukan admin di grup ini — server menolak mengambil link undang.`
                                        : undefined
                                }
                                onClick={() => {
                                    setTampilLink(false);
                                    router.post(
                                        '/grup/aksi/link',
                                        { device_id: deviceTerpilih?.id, jid: jidTerpilih },
                                        { preserveScroll: true },
                                    );
                                }}
                            >
                                Ambil link (klik eksplisit)
                            </Button>
                            <Button
                                variant="destructive"
                                disabled={!grupTerpilih || !grupTerpilih.is_admin}
                                title={
                                    grupTerpilih && !grupTerpilih.is_admin
                                        ? `${deviceTerpilih?.nama ?? 'Device ini'} bukan admin di grup ini — regenerasi link ditolak server.`
                                        : undefined
                                }
                                onClick={() => {
                                    setRegenerasi(grupTerpilih ?? null);
                                    setKonfirmasiRegen('');
                                }}
                            >
                                Regenerasi link…
                            </Button>
                        </div>

                        {linkGrup && (
                            <div className="grid gap-2 rounded-lg border p-3">
                                <div>
                                    Link <strong>{linkGrup.nama}</strong> (diambil sebagai {linkGrup.device_nama})
                                    {linkGrup.diregenerasi ? ' (baru diregenerasi — link lama mati)' : ''}:
                                </div>
                                <code className="break-all">{tampilLink ? linkGrup.link : maskLink(linkGrup.link)}</code>
                                <div className="flex flex-wrap gap-2">
                                    <Button variant="outline" size="sm" onClick={() => setTampilLink(!tampilLink)}>
                                        {tampilLink ? 'Sembunyikan' : 'Tampilkan'}
                                    </Button>
                                    <Button variant="outline" size="sm" onClick={() => salin(linkGrup.link)}>
                                        Salin link
                                    </Button>
                                </div>
                            </div>
                        )}
                    </CardContent>
                </Card>

                <div className="grid gap-4 lg:grid-cols-2">
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Cek link undangan (read-only) — sebagai {deviceTerpilih?.nama ?? '—'}</CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-3 text-sm">
                            <p className="text-muted-foreground">Validasi format + info grup tujuan tanpa bergabung.</p>
                            <Input
                                value={linkCek}
                                onChange={(e) => setLinkCek(e.target.value)}
                                placeholder="https://chat.whatsapp.com/…"
                            />
                            <div>
                                <Button
                                    variant="outline"
                                    disabled={!linkCek.trim()}
                                    onClick={() => router.post('/grup/aksi/cek-link', { device_id: deviceTerpilih?.id, link: linkCek.trim() }, { preserveScroll: true })}
                                >
                                    Cek link
                                </Button>
                            </div>
                            {hasilCek && (
                                <div className="grid gap-1 rounded-lg border p-3">
                                    <div>
                                        Grup: <strong>{hasilCek.nama}</strong>
                                    </div>
                                    <div>Peserta: {hasilCek.peserta?.toLocaleString('id-ID') ?? '—'}</div>
                                    <div className="flex flex-wrap gap-2">
                                        <BadgeStatus status={hasilCek.sudah_anggota ? 'ok' : 'netral'}>
                                            {hasilCek.sudah_anggota ? `${hasilCek.device_nama} sudah anggota` : 'Belum anggota'}
                                        </BadgeStatus>
                                        {hasilCek.pengumuman && <BadgeStatus status="netral">Grup pengumuman</BadgeStatus>}
                                        {hasilCek.persetujuan_admin && <BadgeStatus status="peringatan">Join perlu persetujuan admin</BadgeStatus>}
                                    </div>
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Join grup manual (satu per aksi) — sebagai {deviceTerpilih?.nama ?? '—'}</CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-3 text-sm">
                            <p className="text-muted-foreground">
                                Satu link, satu grup, satu klik konfirmasi. Batas server 3 join/jam, tercatat di audit. Cek link dulu di sebelah kiri
                                supaya tahu grup tujuannya.
                            </p>
                            <Input
                                value={linkJoin}
                                onChange={(e) => setLinkJoin(e.target.value)}
                                placeholder="https://chat.whatsapp.com/…"
                            />
                            <div>
                                <Button
                                    disabled={!linkJoin.trim()}
                                    onClick={() => {
                                        setKonfirmasiJoin('');
                                        setJoinModal(true);
                                    }}
                                >
                                    Join grup ini…
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Kandidat kick (asistif — eksekusi manual)</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-3 text-sm">
                        <p className="text-muted-foreground">
                            Pengirim berulang kategori berat (judol/porno/scam, ≥2 pesan dihapus) dari log moderasi, grup tes dan pemilik
                            dikecualikan. Periksa manual dulu — sebagian bisa jadi pesan tes. Panel tidak menyediakan tombol kick.
                        </p>
                        {kandidat.length === 0 ? (
                            <KeadaanKosong judul="Tidak ada kandidat kick" keterangan="Belum ada pengirim berulang kategori berat di log moderasi." />
                        ) : (
                            <TabelPanel kolom={['Nama', 'Grup', 'Device', 'Kategori', 'Pesan dihapus', 'Nomor', 'Aksi asistif']}>
                                {kandidat.map((k) => (
                                    <TableRow key={`${k.grup}-${k.lid}-${k.kategori}`}>
                                        <TableCell className="font-medium">{k.nama ?? '—'}</TableCell>
                                        <TableCell>{k.grup}</TableCell>
                                        <TableCell>{k.device_nama ?? '—'}</TableCell>
                                        <TableCell>
                                            <BadgeStatus status="galat">{k.kategori}</BadgeStatus>
                                        </TableCell>
                                        <TableCell>{k.jumlah}</TableCell>
                                        <TableCell>{k.nomor ?? `LID ${k.lid}`}</TableCell>
                                        <TableCell>
                                            <div className="flex flex-wrap gap-2">
                                                {k.nomor && (
                                                    <>
                                                        <Button variant="outline" size="sm" onClick={() => salin(k.nomor!)}>
                                                            Salin nomor
                                                        </Button>
                                                        <Button variant="outline" size="sm" asChild>
                                                            <a href={`https://wa.me/${k.nomor}`} target="_blank" rel="noreferrer">
                                                                Buka chat
                                                            </a>
                                                        </Button>
                                                    </>
                                                )}
                                                <Button variant="destructive" size="sm" disabled title="Kick manual aturan pemilik — lakukan sendiri di WhatsApp.">
                                                    Kick (manual, aturan pemilik)
                                                </Button>
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TabelPanel>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Invite (asistif — eksekusi manual)</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-3 text-sm">
                        <p className="text-muted-foreground">
                            Satu nomor sekali proses, hanya untuk salin/buka chat — undang sendiri di WhatsApp atau kirimi link undang grup di atas.
                            Tanpa bulk, tanpa CSV, tanpa penjadwalan.
                        </p>
                        <div className="flex flex-wrap items-center gap-2">
                            <Input
                                value={nomorInvite}
                                onChange={(e) => setNomorInvite(e.target.value)}
                                placeholder="08… / 62…"
                                className="max-w-xs"
                            />
                            <Button variant="outline" disabled={!nomorInviteBersih} onClick={() => salin(nomorInviteBersih)}>
                                Salin nomor
                            </Button>
                            <Button variant="outline" disabled={!nomorInviteBersih} asChild={!!nomorInviteBersih}>
                                {nomorInviteBersih ? (
                                    <a href={`https://wa.me/${nomorInviteBersih}`} target="_blank" rel="noreferrer">
                                        Buka chat
                                    </a>
                                ) : (
                                    <span>Buka chat</span>
                                )}
                            </Button>
                            <Button disabled title="Invite manual aturan pemilik — lakukan sendiri di WhatsApp.">
                                Invite (manual, aturan pemilik)
                            </Button>
                        </div>
                    </CardContent>
                </Card>

                <Dialog open={regenerasi !== null} onOpenChange={(buka) => !buka && setRegenerasi(null)}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>Regenerasi link undang {regenerasi?.nama}?</DialogTitle>
                            <DialogDescription>
                                Sebagai {deviceTerpilih?.nama}. Link lama langsung mati — siapa pun yang memegangnya tidak bisa lagi meminta masuk, termasuk yang belum sempat join.
                                Ketik ulang nama grup persis untuk mengonfirmasi. Tercatat di audit (tanpa isi link).
                            </DialogDescription>
                        </DialogHeader>
                        <Input placeholder={regenerasi?.nama} value={konfirmasiRegen} onChange={(e) => setKonfirmasiRegen(e.target.value)} />
                        <DialogFooter>
                            <Button variant="outline" onClick={() => setRegenerasi(null)}>
                                Batal
                            </Button>
                            <Button
                                variant="destructive"
                                disabled={konfirmasiRegen !== regenerasi?.nama}
                                onClick={() =>
                                    regenerasi &&
                                    router.post(
                                        '/grup/aksi/link/regenerasi',
                                        { device_id: deviceTerpilih?.id, jid: regenerasi.jid, konfirmasi: konfirmasiRegen },
                                        {
                                            preserveScroll: true,
                                            onSuccess: () => {
                                                setRegenerasi(null);
                                                setTampilLink(false);
                                            },
                                        },
                                    )
                                }
                            >
                                Regenerasi sekarang
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>

                <Dialog open={joinModal} onOpenChange={setJoinModal}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>Join grup lewat link ini?</DialogTitle>
                            <DialogDescription>
                                {deviceTerpilih?.nama} akan bergabung ke grup tujuan link <code>{maskLink(linkJoin.trim())}</code> sekarang. Satu aksi = satu grup,
                                maks 3/jam, tercatat di audit. Ketik <strong>GABUNG</strong> untuk mengonfirmasi.
                            </DialogDescription>
                        </DialogHeader>
                        <Input placeholder="GABUNG" value={konfirmasiJoin} onChange={(e) => setKonfirmasiJoin(e.target.value)} />
                        <DialogFooter>
                            <Button variant="outline" onClick={() => setJoinModal(false)}>
                                Batal
                            </Button>
                            <Button
                                disabled={konfirmasiJoin !== 'GABUNG'}
                                onClick={() =>
                                    router.post(
                                        '/grup/aksi/gabung',
                                        { device_id: deviceTerpilih?.id, link: linkJoin.trim(), konfirmasi: konfirmasiJoin },
                                        { preserveScroll: true, onSuccess: () => setJoinModal(false) },
                                    )
                                }
                            >
                                Join sekarang
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </PageShell>
        </AppLayout>
    );
}
