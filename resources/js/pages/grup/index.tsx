import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';

import { BadgeStatus } from '@/components/panel/badge-status';
import { FlashPanel } from '@/components/panel/flash-panel';
import { KartuStatistik } from '@/components/panel/kartu-statistik';
import { KeadaanKosong } from '@/components/panel/keadaan-kosong';
import { PageShell } from '@/components/panel/page-shell';
import { TabelPanel } from '@/components/panel/tabel-panel';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { TableCell, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';

interface Device {
    id: number;
    nama: string;
    label: string;
    nomor: string | null;
    peran: string;
    status: string;
    enabled: boolean;
}

interface SelDevice {
    device_id: number;
    device_nama: string;
    device_peran: string;
    device_enabled: boolean;
    is_admin: boolean;
    last_seen_at: string | null;
    kapabilitas: Record<string, boolean>;
}

interface Grup {
    jid: string;
    nama: string;
    source: string;
    staging: boolean;
    peserta: number | null;
    devices: SelDevice[];
}

interface Terpilih {
    jid: string;
    nama: string;
    device_nama: string;
    source: string;
    tersensor: boolean;
    galat: string | null;
    peserta: { nomor: string | null; lid: string | null; admin: string | null }[];
}

interface Props {
    devices: Device[];
    deviceFilter: number | null;
    grup: Grup[];
    labelKapabilitas: Record<string, string>;
    terpilih: Terpilih | null;
    galat: string | null;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Grup', href: '/grup' }];
const KAPABILITAS = ['moderation', 'richard', 'report', 'member_sync', 'prospect_capture', 'listening'];

interface KonfirmasiToggle {
    grup: Grup;
    sel: SelDevice;
    capability: string;
    enabled: boolean;
}

export default function GrupIndex({ devices, deviceFilter, grup, labelKapabilitas, terpilih, galat }: Props) {
    const [cari, setCari] = useState('');
    const [cariPeserta, setCariPeserta] = useState('');
    const [konfirmasi, setKonfirmasi] = useState<KonfirmasiToggle | null>(null);

    const deviceAktif = devices.find((d) => d.id === deviceFilter) ?? null;
    const grupTampil = useMemo(() => {
        const kata = cari.toLowerCase();
        return grup.filter((g) => !kata || g.nama.toLowerCase().includes(kata) || g.jid.includes(kata));
    }, [grup, cari]);
    const pesertaTampil = useMemo(() => {
        if (!terpilih) return [];
        const kata = cariPeserta.toLowerCase();
        return terpilih.peserta.filter((p) => !kata || (p.nomor ?? '').includes(kata) || (p.lid ?? '').includes(kata));
    }, [terpilih, cariPeserta]);

    const totalSel = grup.reduce((n, g) => n + g.devices.length, 0);
    const kapAktif = grup.reduce(
        (n, g) => n + g.devices.reduce((m, s) => m + Object.values(s.kapabilitas).filter(Boolean).length, 0),
        0,
    );

    const kirimToggle = (k: KonfirmasiToggle) => {
        router.post(
            '/grup/kapabilitas',
            { device_id: k.sel.device_id, jid: k.grup.jid, capability: k.capability, enabled: k.enabled },
            { preserveScroll: true, onSuccess: () => setKonfirmasi(null) },
        );
    };

    const mintaToggle = (g: Grup, sel: SelDevice, capability: string, enabled: boolean) => {
        // Menyalakan di grup pihak ketiga/staging atau prospect_capture
        // selalu lewat konfirmasi eksplisit; mematikan langsung.
        if (enabled && (g.source === 'third_party_group' || g.staging || capability === 'prospect_capture')) {
            setKonfirmasi({ grup: g, sel, capability, enabled });
            return;
        }
        kirimToggle({ grup: g, sel, capability, enabled });
    };

    const alasanTerkunci = (g: Grup, sel: SelDevice, capability: string): string | null => {
        if (sel.kapabilitas[capability]) return null; // mematikan selalu boleh
        if (capability === 'moderation' && !sel.is_admin)
            return `${sel.device_nama} bukan admin di grup ini — moderasi tidak bisa dinyalakan (tidak bisa menghapus pesan orang lain).`;
        if (capability === 'member_sync' && g.source === 'third_party_group')
            return 'Sinkron anggota dilarang untuk grup pihak ketiga — roster grup orang lain tidak masuk basis komunitas.';
        return null;
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Grup" />
            <PageShell
                judul="Grup"
                deskripsi="Registry grup lintas nomor (DB) + matriks kapabilitas per device × grup. Kapabilitas tidak menyala otomatis — kecuali Listening (rekam-saja) yang lahir ON untuk device prospek atas perintah Pemilik. Menyalakan lewat panel hanya Pemilik, tercatat di audit; Admin hanya boleh mematikan."
                tab={[
                    { label: 'Daftar Grup', href: '/grup', aktif: true },
                    { label: 'Aksi Grup', href: `/grup?tab=aksi${deviceFilter ? `&device=${deviceFilter}` : ''}` },
                ]}
            >
                <FlashPanel />
                {galat && (
                    <div className="rounded-lg border border-amber-600/30 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-400">{galat}</div>
                )}
                {deviceAktif?.peran === 'prospek' && (
                    <div className="rounded-lg border border-amber-600/40 bg-amber-500/10 p-3 text-sm text-amber-800 dark:text-amber-300">
                        <strong>Peringatan device prospek:</strong> kamu melihat sebagai <strong>{deviceAktif.nama}</strong> ({deviceAktif.nomor}) —
                        nomor untuk grup pihak ketiga. Di grup orang lain: jangan menyalakan otomasi tanpa izin pemilik grup, nomor peserta
                        tersensor, dan tidak ada ekspor roster. Prospect capture hanya metadata (tanpa isi pesan/roster).
                    </div>
                )}

                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        variant={deviceFilter === null ? 'default' : 'outline'}
                        size="sm"
                        onClick={() => router.get('/grup', {}, { preserveScroll: true })}
                    >
                        Semua device
                    </Button>
                    {devices.map((d) => (
                        <Button
                            key={d.id}
                            variant={deviceFilter === d.id ? 'default' : 'outline'}
                            size="sm"
                            onClick={() => router.get('/grup', { device: d.id }, { preserveScroll: true })}
                        >
                            {d.nama} · {d.peran}
                            {!d.enabled ? ' · otomasi MATI' : ''}
                        </Button>
                    ))}
                    <span className="mx-1 hidden h-6 w-px bg-border sm:block" />
                    {devices.map((d) => (
                        <Button
                            key={`sinkron-${d.id}`}
                            variant="outline"
                            size="sm"
                            title="Tarik daftar grup dari gateway device ini ke registry. Grup baru masuk staging, semua kapabilitas OFF."
                            onClick={() => router.post('/grup/sinkron-registry', { device_id: d.id }, { preserveScroll: true })}
                        >
                            Sinkronkan registry {d.nama}
                        </Button>
                    ))}
                </div>

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <KartuStatistik label="Grup di registry" nilai={grup.length.toLocaleString('id-ID')} />
                    <KartuStatistik label="Sel device × grup" nilai={totalSel.toLocaleString('id-ID')} />
                    <KartuStatistik label="Grup staging" nilai={grup.filter((g) => g.staging).length} keterangan="belum diklasifikasikan, kapabilitas OFF" />
                    <KartuStatistik label="Kapabilitas menyala" nilai={kapAktif} />
                </div>

                <Input value={cari} onChange={(e) => setCari(e.target.value)} placeholder="Cari nama grup / JID…" className="max-w-sm" />

                {grupTampil.length === 0 ? (
                    <KeadaanKosong judul="Tidak ada grup yang cocok" keterangan="Longgarkan pencarian/saringan device, atau sinkronkan registry device." />
                ) : (
                    <div className="grid gap-3">
                        {grupTampil.map((g) => (
                            <Card key={g.jid}>
                                <CardHeader className="pb-2">
                                    <CardTitle className="flex flex-wrap items-center gap-2 text-base">
                                        {g.nama}
                                        {g.source === 'own' ? (
                                            <BadgeStatus status="ok">Grup komunitas</BadgeStatus>
                                        ) : (
                                            <BadgeStatus status="peringatan">Grup pihak ketiga</BadgeStatus>
                                        )}
                                        {g.staging && <BadgeStatus status="netral">Staging</BadgeStatus>}
                                        <span className="text-muted-foreground text-xs font-normal">
                                            {g.peserta !== null ? `${g.peserta.toLocaleString('id-ID')} peserta · ` : ''}
                                            {g.jid}
                                        </span>
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="grid gap-3">
                                    {g.devices.length === 0 && (
                                        <p className="text-muted-foreground text-sm">Tidak ada device tercatat mengikuti grup ini pada saringan sekarang.</p>
                                    )}
                                    {g.devices.map((sel) => (
                                        <div key={sel.device_id} className="grid gap-2 rounded-lg border p-3">
                                            <div className="flex flex-wrap items-center gap-2 text-sm">
                                                <BadgeStatus status={sel.device_peran === 'prospek' ? 'peringatan' : 'ok'}>
                                                    {sel.device_nama} · {sel.device_peran}
                                                </BadgeStatus>
                                                <BadgeStatus status={sel.is_admin ? 'ok' : 'netral'}>
                                                    {sel.is_admin ? 'Admin grup' : 'Bukan admin'}
                                                </BadgeStatus>
                                                {!sel.device_enabled && <BadgeStatus status="galat">Otomasi device MATI</BadgeStatus>}
                                                <Link
                                                    href={`/grup?grup=${encodeURIComponent(g.jid)}&device=${sel.device_id}`}
                                                    className="ml-auto text-sm underline"
                                                >
                                                    Peserta (sebagai {sel.device_nama})
                                                </Link>
                                            </div>
                                            <div className="flex flex-wrap gap-x-5 gap-y-2">
                                                {KAPABILITAS.map((cap) => {
                                                    const terkunci = alasanTerkunci(g, sel, cap);
                                                    return (
                                                        <label
                                                            key={cap}
                                                            className={`flex items-center gap-2 text-sm ${terkunci ? 'text-muted-foreground' : ''}`}
                                                            title={terkunci ?? undefined}
                                                        >
                                                            <Checkbox
                                                                checked={!!sel.kapabilitas[cap]}
                                                                disabled={!!terkunci}
                                                                onCheckedChange={(v) => mintaToggle(g, sel, cap, v === true)}
                                                            />
                                                            {labelKapabilitas[cap] ?? cap}
                                                            {cap === 'prospect_capture' && (
                                                                <span className="text-muted-foreground text-xs">(metadata saja, tanpa isi/roster)</span>
                                                            )}
                                                            {cap === 'listening' && (
                                                                <span className="text-muted-foreground text-xs">
                                                                    (pesan direkam, tanpa tindakan ke grup; lahir ON untuk device prospek)
                                                                </span>
                                                            )}
                                                        </label>
                                                    );
                                                })}
                                            </div>
                                            {KAPABILITAS.map((cap) => {
                                                const terkunci = alasanTerkunci(g, sel, cap);
                                                return terkunci ? (
                                                    <p key={cap} className="text-muted-foreground text-xs">
                                                        {labelKapabilitas[cap] ?? cap} terkunci: {terkunci}
                                                    </p>
                                                ) : null;
                                            })}
                                        </div>
                                    ))}
                                    {g.staging && (
                                        <div className="flex flex-wrap items-center gap-2 text-sm">
                                            <span className="text-muted-foreground">Klasifikasi Pemilik:</span>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    router.post('/grup/klasifikasi', { jid: g.jid, source: 'own' }, { preserveScroll: true })
                                                }
                                            >
                                                Grup komunitas (own)
                                            </Button>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    router.post(
                                                        '/grup/klasifikasi',
                                                        { jid: g.jid, source: 'third_party_group' },
                                                        { preserveScroll: true },
                                                    )
                                                }
                                            >
                                                Grup pihak ketiga
                                            </Button>
                                        </div>
                                    )}
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                )}

                {terpilih && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                Peserta {terpilih.nama} — dilihat sebagai {terpilih.device_nama} ({terpilih.peserta.length.toLocaleString('id-ID')})
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-3">
                            {terpilih.tersensor && (
                                <p className="text-muted-foreground text-sm">
                                    Grup pihak ketiga: nomor &amp; LID peserta tersensor sebagian dan roster tidak bisa diekspor dari panel.
                                </p>
                            )}
                            {terpilih.galat && <p className="text-sm text-amber-700 dark:text-amber-400">{terpilih.galat}</p>}
                            <Input
                                value={cariPeserta}
                                onChange={(e) => setCariPeserta(e.target.value)}
                                placeholder="Cari nomor / LID peserta…"
                                className="max-w-sm"
                            />
                            <TabelPanel kolom={['Nomor', 'LID', 'Peran']}>
                                {pesertaTampil.slice(0, 200).map((p, i) => (
                                    <TableRow key={`${p.nomor ?? ''}-${p.lid ?? ''}-${i}`}>
                                        <TableCell>{p.nomor ?? '—'}</TableCell>
                                        <TableCell>{p.lid ?? '—'}</TableCell>
                                        <TableCell>
                                            {p.admin ? (
                                                <BadgeStatus status="ok">{p.admin === 'superadmin' ? 'Superadmin' : 'Admin'}</BadgeStatus>
                                            ) : (
                                                'Anggota'
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TabelPanel>
                            {pesertaTampil.length > 200 && (
                                <p className="text-muted-foreground text-sm">
                                    Menampilkan 200 dari {pesertaTampil.length.toLocaleString('id-ID')} hasil — persempit pencarian.
                                </p>
                            )}
                            {pesertaTampil.length === 0 && !terpilih.galat && <KeadaanKosong judul="Tidak ada peserta yang cocok" />}
                        </CardContent>
                    </Card>
                )}

                <Dialog open={konfirmasi !== null} onOpenChange={(buka) => !buka && setKonfirmasi(null)}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                Nyalakan {konfirmasi ? (labelKapabilitas[konfirmasi.capability] ?? konfirmasi.capability) : ''}?
                            </DialogTitle>
                            <DialogDescription>
                                {konfirmasi && (
                                    <>
                                        Device <strong>{konfirmasi.sel.device_nama}</strong> ({konfirmasi.sel.device_peran}) di grup{' '}
                                        <strong>{konfirmasi.grup.nama}</strong>
                                        {konfirmasi.grup.source === 'third_party_group'
                                            ? ' — ini grup PIHAK KETIGA'
                                            : konfirmasi.grup.staging
                                              ? ' — grup ini masih STAGING'
                                              : ''}
                                        .
                                        {konfirmasi.capability === 'prospect_capture' &&
                                            ' Prospect capture hanya mencatat metadata (jenis + jumlah + waktu), tanpa isi pesan dan tanpa roster.'}
                                        {konfirmasi.capability === 'listening' &&
                                            ' Listening hanya merekam pesan grup ke panel — tidak membalas, tidak moderasi, tidak menandai dibaca.'}{' '}
                                        Hanya Pemilik yang bisa menyalakan; aksi ini tercatat di audit panel dengan device-nya.
                                    </>
                                )}
                            </DialogDescription>
                        </DialogHeader>
                        <DialogFooter>
                            <Button variant="outline" onClick={() => setKonfirmasi(null)}>
                                Batal
                            </Button>
                            <Button onClick={() => konfirmasi && kirimToggle(konfirmasi)}>Nyalakan sekarang</Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </PageShell>
        </AppLayout>
    );
}
