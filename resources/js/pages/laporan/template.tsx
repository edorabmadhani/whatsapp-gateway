import { router } from '@inertiajs/react';
import { useMemo, useState, type ReactNode } from 'react';

import { BadgeStatus } from '@/components/panel/badge-status';
import { FlashPanel } from '@/components/panel/flash-panel';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';

export interface TemplateData {
    ada: boolean;
    isi: string;
    diubah: string | null;
    ukuran: number;
    placeholder: string[];
}

/**
 * Render markdown SEDERHANA dan aman: baris diurai jadi node React,
 * tidak ada HTML mentah yang dieksekusi (tanpa dangerouslySetInnerHTML).
 * Mendukung judul #, daftar -/•/angka, **tebal**, *miring*, `kode`.
 */
function inline(teks: string, kunci: string): ReactNode[] {
    const bagian: ReactNode[] = [];
    const pola = /(\*\*[^*]+\*\*|\*[^*]+\*|`[^`]+`)/g;
    let sisa = teks;
    let i = 0;
    let m: RegExpExecArray | null;
    let terakhir = 0;
    while ((m = pola.exec(sisa)) !== null) {
        if (m.index > terakhir) bagian.push(sisa.slice(terakhir, m.index));
        const t = m[0];
        if (t.startsWith('**')) bagian.push(<strong key={`${kunci}-${i++}`}>{t.slice(2, -2)}</strong>);
        else if (t.startsWith('`')) bagian.push(<code key={`${kunci}-${i++}`}>{t.slice(1, -1)}</code>);
        else bagian.push(<em key={`${kunci}-${i++}`}>{t.slice(1, -1)}</em>);
        terakhir = m.index + t.length;
    }
    if (terakhir < sisa.length) bagian.push(sisa.slice(terakhir));
    return bagian;
}

function PratinjauMarkdown({ isi }: { isi: string }) {
    const blok = useMemo(() => {
        const hasil: ReactNode[] = [];
        const baris = isi.split('\n');
        let daftar: string[] = [];
        const tutupDaftar = (k: number) => {
            if (daftar.length > 0) {
                hasil.push(
                    <ul key={`ul-${k}`} className="list-disc pl-5">
                        {daftar.map((d, i) => (
                            <li key={i}>{inline(d, `li-${k}-${i}`)}</li>
                        ))}
                    </ul>,
                );
                daftar = [];
            }
        };
        baris.forEach((b, i) => {
            const judul = b.match(/^(#{1,4})\s+(.*)$/);
            const item = b.match(/^\s*(?:[-*•]|\d+\.)\s+(.*)$/);
            if (judul) {
                tutupDaftar(i);
                const tingkat = judul[1].length;
                const kelas = tingkat === 1 ? 'text-lg font-bold' : tingkat === 2 ? 'text-base font-semibold' : 'text-sm font-semibold';
                hasil.push(
                    <div key={i} className={kelas}>
                        {inline(judul[2], `h-${i}`)}
                    </div>,
                );
            } else if (item) {
                daftar.push(item[1]);
            } else if (b.trim() === '') {
                tutupDaftar(i);
            } else {
                tutupDaftar(i);
                hasil.push(<p key={i}>{inline(b, `p-${i}`)}</p>);
            }
        });
        tutupDaftar(baris.length);
        return hasil;
    }, [isi]);

    return <div className="grid gap-2 text-sm break-words">{blok}</div>;
}

export function TemplateTab({ template }: { template: TemplateData }) {
    const [isi, setIsi] = useState(template.isi);
    const berubah = isi !== template.isi;

    return (
        <div className="grid gap-4">
            <FlashPanel />

            <div className="rounded-lg border border-amber-600/30 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-400">
                <strong>Batas jujur:</strong> template ini tersimpan di <code>storage/template-laporan.md</code> (disalin dari{' '}
                <code>report-template.md</code> di host). Laporan 06:00/12:00 disusun agen cron runtime Muse dari prompt-nya —{' '}
                <strong>mengedit di sini belum mengubah laporan berikutnya</strong> sampai prompt cron diarahkan membaca berkas ini. Tidak ada skrip host
                yang membacanya saat ini.
            </div>

            <div className="flex flex-wrap items-center gap-3 text-sm">
                <BadgeStatus status={template.ada ? 'ok' : 'galat'}>{template.ada ? 'Berkas template ada' : 'Berkas belum ada'}</BadgeStatus>
                <span className="text-muted-foreground">
                    {template.ukuran.toLocaleString('id-ID')} byte
                    {template.diubah ? ` · diubah ${new Date(template.diubah).toLocaleString('id-ID')}` : ''}
                </span>
                {berubah && <BadgeStatus status="peringatan">belum disimpan</BadgeStatus>}
            </div>

            <Card>
                <CardHeader>
                    <CardTitle className="text-base">Variabel / placeholder</CardTitle>
                </CardHeader>
                <CardContent className="grid gap-2 text-sm">
                    {template.placeholder.length === 0 ? (
                        <p className="text-muted-foreground">
                            Template asli <strong>tidak memakai placeholder</strong> <code>{'{{...}}'}</code> — isinya instruksi struktur 14 bagian +
                            contoh verbatim, dan agen cron mengisi datanya dari percakapan terekam. Baris penutup wajib:{' '}
                            <code>Jangan Lupa untuk register di https://situs-komunitas.example</code>. Placeholder yang kamu tulis sendiri akan muncul terdaftar di
                            sini, tapi belum ada mesin yang menggantinya.
                        </p>
                    ) : (
                        <ul className="list-disc pl-5">
                            {template.placeholder.map((p) => (
                                <li key={p}>
                                    <code>{`{{${p}}}`}</code>
                                </li>
                            ))}
                        </ul>
                    )}
                </CardContent>
            </Card>

            <div className="grid gap-4 lg:grid-cols-2">
                <div className="grid content-start gap-2">
                    <Label htmlFor="template-isi">Editor markdown</Label>
                    <textarea
                        id="template-isi"
                        className="border-input bg-background focus-visible:ring-ring min-h-[480px] w-full rounded-md border p-3 font-mono text-xs focus-visible:ring-1 focus-visible:outline-none"
                        value={isi}
                        onChange={(e) => setIsi(e.target.value)}
                        spellCheck={false}
                    />
                    <div className="flex gap-2">
                        <Button
                            disabled={!berubah || isi.trim() === ''}
                            onClick={() => router.post('/laporan/template', { isi }, { preserveScroll: true })}
                        >
                            Simpan template
                        </Button>
                        <Button variant="outline" disabled={!berubah} onClick={() => setIsi(template.isi)}>
                            Batalkan perubahan
                        </Button>
                    </div>
                    <p className="text-muted-foreground text-xs">Menyimpan membuat backup versi lama di storage/template-backup/ dan tercatat di audit.</p>
                </div>
                <div className="grid content-start gap-2">
                    <Label>Pratinjau (render aman, HTML mentah tidak dieksekusi)</Label>
                    <Card>
                        <CardContent className="max-h-[560px] overflow-y-auto py-4">
                            <PratinjauMarkdown isi={isi} />
                        </CardContent>
                    </Card>
                </div>
            </div>
        </div>
    );
}
