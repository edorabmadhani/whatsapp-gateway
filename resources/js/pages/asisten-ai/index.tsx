import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

import { BadgeStatus } from '@/components/panel/badge-status';
import { FlashPanel } from '@/components/panel/flash-panel';
import { KartuStatistik } from '@/components/panel/kartu-statistik';
import { KeadaanKosong } from '@/components/panel/keadaan-kosong';
import { PageShell } from '@/components/panel/page-shell';
import { TabelPanel } from '@/components/panel/tabel-panel';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { TableCell, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';

interface SelConfig {
    device_id: number;
    device_nama: string;
    device_peran: string;
    batas_per_jam: number;
    group_jid: string;
    grup_nama: string;
    source: string;
    staging: boolean;
    aktif: boolean;
    persona: string;
    nada: string;
}

interface Config {
    sumber: string;
    sel: SelConfig[];
    batas: { per_wake: number };
    berkas_ada: boolean;
}

interface Balasan {
    kunci: string;
    waktu: string | null;
    grup: string;
    cuplikan: string;
    sumber: string;
    ditandai_buruk: boolean;
}

interface LogData {
    balasan: Balasan[];
    kuota: { terpakai_sejam: number; cap: number };
    pending: { jenis: string; waktu: string; grup: string; pengirim: string; cuplikan: string }[];
}

interface Props {
    tab: string;
    config?: Config;
    dryRun?: { device_id: number; jid: string; teks: string };
    log?: LogData;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Asisten AI', href: '/asisten-ai' }];

function tabAsisten(aktif: string) {
    return [
        { label: 'Konfigurasi Richard', href: '/asisten-ai?tab=konfigurasi', aktif: aktif === 'konfigurasi' },
        { label: 'Log Balasan', href: '/asisten-ai?tab=log', aktif: aktif === 'log' },
    ];
}

function waktu(iso: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString('id-ID', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

export default function AsistenAiIndex({ tab, config, dryRun, log }: Props) {
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Asisten AI" />
            <PageShell
                judul="Asisten AI — Richard"
                deskripsi={
                    tab === 'log'
                        ? 'Log balasan Richard dari sumber yang terjangkau panel.'
                        : 'Konfigurasi Richard per device × grup yang dibaca mention-ai.py (DB richard_config; berkas JSON hanya fallback beku).'
                }
                tab={tabAsisten(tab)}
            >
                {tab === 'log' && log ? <LogTab log={log} /> : config && dryRun ? <KonfigurasiTab config={config} dryRun={dryRun} /> : null}
            </PageShell>
        </AppLayout>
    );
}

function KonfigurasiTab({ config, dryRun }: { config: Config; dryRun: { device_id: number; jid: string; teks: string } }) {
    const [sel, setSel] = useState(config.sel);
    const [batasPerJam, setBatasPerJam] = useState<Record<number, number>>(() =>
        Object.fromEntries(config.sel.map((x) => [x.device_id, x.batas_per_jam])),
    );
    const devices = [...new Map(config.sel.map((x) => [x.device_id, x])).values()];

    const ubahSel = (i: number, bagian: Partial<SelConfig>) =>
        setSel(sel.map((x, j) => (j === i ? { ...x, ...bagian } : x)));

    const simpan = () =>
        router.post(
            '/asisten-ai/config',
            {
                sel: sel.map((x) => ({
                    device_id: x.device_id,
                    group_jid: x.group_jid,
                    aktif: x.aktif,
                    persona: x.persona,
                    nada: x.nada,
                })),
                batas_per_jam: batasPerJam,
            } as never,
            { preserveScroll: true },
        );

    return (
        <div className="grid gap-4">
            <FlashPanel />
            {config.sumber === 'file' ? (
                <p className="text-muted-foreground text-sm">
                    Tabel <code>richard_config</code> kosong/tidak terbaca — menampilkan fallback berkas <code>richard-config.json</code> (sel
                    warisan WA-Asisten). Menyimpan akan menulis ke DB; berkas dibiarkan beku sebagai fallback.
                </p>
            ) : (
                <p className="text-muted-foreground text-sm">
                    Sumber: DB <code>richard_config</code> per device × grup. Menyimpan menulis ke DB dan menyelaraskan kapabilitas{' '}
                    <code>richard</code> di matriks Grup; berkas JSON lama tidak diubah (fallback beku).
                </p>
            )}
            <p className="text-muted-foreground text-sm">
                Sel aktif &amp; cap per jam per device ditegakkan mention-ai.py pada check berikutnya (≤60 detik). Menyalakan sel baru hanya boleh
                Pemilik. Persona/nada disertakan di output check agar worker membacanya — tetapi prompt hook runtime mungkin masih memakai teks
                persona hardcode-nya sendiri, jadi perubahan persona belum tentu langsung mengubah gaya balasan sampai prompt hook membaca field itu.
            </p>

            {sel.length === 0 && (
                <KeadaanKosong
                    judul="Belum ada sel Richard"
                    keterangan="Nyalakan kapabilitas Richard pada satu sel di halaman Grup, atau simpan config warisan dari fallback berkas."
                />
            )}

            {sel.map((x, i) => (
                <Card key={`${x.device_id}-${x.group_jid}`}>
                    <CardHeader>
                        <CardTitle className="flex flex-wrap items-center gap-2 text-base">
                            {x.grup_nama}
                            <BadgeStatus status={x.device_peran === 'prospek' ? 'peringatan' : 'ok'}>
                                {x.device_nama} · {x.device_peran}
                            </BadgeStatus>
                            {x.source === 'third_party_group' && <BadgeStatus status="peringatan">Grup pihak ketiga</BadgeStatus>}
                            {x.staging && <BadgeStatus status="netral">Staging</BadgeStatus>}
                            <BadgeStatus status={x.aktif ? 'ok' : 'netral'}>{x.aktif ? 'AKTIF' : 'NONAKTIF'}</BadgeStatus>
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-3">
                        {x.device_peran === 'prospek' && x.aktif && (
                            <p className="text-sm text-amber-700 dark:text-amber-400">
                                Richard menyala sebagai device prospek di grup ini — pastikan pemilik grup mengizinkan bot menjawab di grupnya.
                            </p>
                        )}
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox checked={x.aktif} onCheckedChange={(v) => ubahSel(i, { aktif: v === true })} />
                            Richard menjawab mention/reply sebagai {x.device_nama} di grup ini
                        </label>
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Persona</Label>
                            <textarea
                                className="border-input bg-background min-h-20 rounded-md border px-3 py-2 text-sm"
                                value={x.persona}
                                onChange={(e) => ubahSel(i, { persona: e.target.value })}
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Nada khusus grup</Label>
                            <textarea
                                className="border-input bg-background min-h-14 rounded-md border px-3 py-2 text-sm"
                                placeholder="(kosong = nada umum persona)"
                                value={x.nada}
                                onChange={(e) => ubahSel(i, { nada: e.target.value })}
                            />
                        </div>
                    </CardContent>
                </Card>
            ))}

            <Card>
                <CardHeader>
                    <CardTitle className="text-base">Batas laju</CardTitle>
                </CardHeader>
                <CardContent className="grid gap-3">
                    <div className="flex flex-wrap items-end gap-4">
                        {devices.map((d) => (
                            <div key={d.device_id} className="grid gap-1.5">
                                <Label className="text-xs">Maks balasan/jam — {d.device_nama} (1–60, DB)</Label>
                                <Input
                                    type="number"
                                    min={1}
                                    max={60}
                                    className="w-32"
                                    value={batasPerJam[d.device_id] ?? d.batas_per_jam}
                                    onChange={(e) => setBatasPerJam({ ...batasPerJam, [d.device_id]: Number(e.target.value) })}
                                />
                            </div>
                        ))}
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Maks balasan per wake (berkas beku, read-only)</Label>
                            <Input type="number" className="w-32" value={config.batas.per_wake} disabled />
                        </div>
                        <Button onClick={simpan}>Simpan konfigurasi ke DB</Button>
                    </div>
                    <p className="text-muted-foreground text-xs">
                        Batas per wake hanya ada di berkas fallback beku dan tidak lagi ditulis panel.
                    </p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle className="text-base">Dry-run konteks (tanpa mengirim apa pun)</CardTitle>
                </CardHeader>
                <CardContent className="grid gap-3">
                    <div className="flex flex-wrap items-center gap-2">
                        <Select
                            value={`${dryRun.device_id}|${dryRun.jid}`}
                            onValueChange={(v) => {
                                const [device, jid] = v.split('|');
                                router.get(
                                    '/asisten-ai',
                                    { tab: 'konfigurasi', dry_device: device, dry_run: jid },
                                    { preserveState: true, preserveScroll: true },
                                );
                            }}
                        >
                            <SelectTrigger className="w-96">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {config.sel.map((x) => (
                                    <SelectItem key={`${x.device_id}|${x.group_jid}`} value={`${x.device_id}|${x.group_jid}`}>
                                        {x.device_nama} — {x.grup_nama}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <span className="text-muted-foreground text-xs">Menampilkan config tersimpan, bukan suntingan yang belum disimpan.</span>
                    </div>
                    <pre className="bg-muted/50 overflow-auto rounded-lg p-3 font-mono text-xs whitespace-pre-wrap">{dryRun.teks}</pre>
                </CardContent>
            </Card>
        </div>
    );
}

function LogTab({ log }: { log: LogData }) {
    const persen = log.kuota.cap > 0 ? Math.min(100, Math.round((log.kuota.terpakai_sejam / log.kuota.cap) * 100)) : 0;

    return (
        <div className="grid gap-4">
            <FlashPanel />
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-3">
                <KartuStatistik
                    label="Pesan keluar grup utama 60 menit terakhir"
                    nilai={`${log.kuota.terpakai_sejam}/${log.kuota.cap}`}
                    keterangan="Meter kuota turunan — hanya grup utama yang direkam DB; kuota asli mention-ai.py ada di state host (tak terjangkau panel)."
                />
                <KartuStatistik label="Balasan tercatat ditampilkan" nilai={log.balasan.length} />
                <KartuStatistik label="Event pemicu 24 jam terakhir" nilai={log.pending.length} />
            </div>
            <div className="bg-muted h-2 overflow-hidden rounded-full">
                <div className={`h-full ${persen >= 100 ? 'bg-red-500' : persen >= 70 ? 'bg-amber-500' : 'bg-emerald-500'}`} style={{ width: `${persen}%` }} />
            </div>

            <p className="text-muted-foreground text-sm">
                Sumber: DB pesan keluar grup utama (balasan Richard + laporan terjadwal tercampur) dan balasan Richard yang dikutip anggota (
                <code>reply-events.jsonl</code>, semua grup). Grup selain utama tidak direkam panel, jadi daftar ini tidak lengkap — label sumber di
                tiap baris menyatakannya.
            </p>

            {log.balasan.length === 0 ? (
                <KeadaanKosong judul="Belum ada balasan tercatat" keterangan="Tidak ada pesan keluar grup utama maupun kutipan balasan Richard." />
            ) : (
                <TabelPanel kolom={['Waktu', 'Grup', 'Cuplikan balasan', 'Sumber', 'Tandai buruk']}>
                    {log.balasan.map((b) => (
                        <TableRow key={b.kunci} className={b.ditandai_buruk ? 'opacity-60' : undefined}>
                            <TableCell className="whitespace-nowrap">{waktu(b.waktu)}</TableCell>
                            <TableCell>{b.grup}</TableCell>
                            <TableCell className="max-w-md">
                                <span className="line-clamp-3">{b.cuplikan}</span>
                            </TableCell>
                            <TableCell className="text-muted-foreground text-xs">{b.sumber}</TableCell>
                            <TableCell>
                                <Button
                                    variant={b.ditandai_buruk ? 'secondary' : 'outline'}
                                    size="sm"
                                    onClick={() =>
                                        router.post(
                                            '/asisten-ai/log/tandai-buruk',
                                            { kunci: b.kunci, grup: b.grup, cuplikan: b.cuplikan.slice(0, 500) },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    {b.ditandai_buruk ? 'Ditandai buruk' : 'Tandai buruk'}
                                </Button>
                            </TableCell>
                        </TableRow>
                    ))}
                </TabelPanel>
            )}

            <h2 className="text-base font-semibold">Antrean pending (turunan, belum terkonfirmasi)</h2>
            <p className="text-muted-foreground text-sm">
                State antrean mention-ai.py ada di host dan tidak terjangkau panel, jadi status terjawab <strong>tidak bisa diturunkan andal</strong>{' '}
                dari sini. Di bawah ini event pemicu (mention/reply/laporan) 24 jam terakhir — sebagian besar kemungkinan sudah dijawab; jangan dianggap
                antrean pasti. <Link href="/asisten-ai?tab=konfigurasi" className="underline">Lihat konfigurasi</Link>
            </p>
            {log.pending.length === 0 ? (
                <KeadaanKosong judul="Tidak ada event pemicu 24 jam terakhir" />
            ) : (
                <TabelPanel kolom={['Waktu', 'Jenis', 'Grup', 'Pengirim', 'Cuplikan']}>
                    {log.pending.map((p, i) => (
                        <TableRow key={`${p.waktu}-${i}`}>
                            <TableCell className="whitespace-nowrap">{waktu(p.waktu)}</TableCell>
                            <TableCell>
                                <BadgeStatus status="netral">{p.jenis}</BadgeStatus>
                            </TableCell>
                            <TableCell>{p.grup}</TableCell>
                            <TableCell>{p.pengirim}</TableCell>
                            <TableCell className="max-w-md">
                                <span className="line-clamp-2">{p.cuplikan}</span>
                            </TableCell>
                        </TableRow>
                    ))}
                </TabelPanel>
            )}
        </div>
    );
}
