import { Link } from '@inertiajs/react';

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { cn } from '@/lib/utils';
import { type Kirim, LABEL_GAGAL } from './tipe';

/**
 * Grafik batang bertumpuk berhasil/gagal — digambar langsung dengan SVG.
 *
 * KENAPA TANPA PUSTAKA GRAFIK
 *
 * .claude/rules/performance.md menargetkan < 200KB JS awal dan melarang memuat
 * pustaka berat di halaman yang tidak membutuhkannya. Recharts (+ D3) sekitar
 * 300–400KB sebelum gzip — lebih besar daripada seluruh bundel aplikasi ini
 * sekarang, dan itu untuk satu bar chart dua seri. React.lazy memang bisa
 * memindahkannya ke luar bundel awal, tapi tetap menambah satu dependensi,
 * satu keadaan memuat, dan satu tema yang harus disamakan dengan mode gelap.
 * Batang persegi tanpa sumbu miring tidak menuntut apa pun yang tidak bisa
 * dilakukan `<rect>`, jadi tidak ada yang perlu dibayar.
 *
 * CARA MENSKALAKANNYA
 *
 * `preserveAspectRatio="none"` membuat lebar dan tinggi diregangkan sendiri-
 * sendiri, sehingga grafik mengisi lebar kartu berapa pun ukurannya. Itu hanya
 * aman selama isinya cuma persegi tanpa garis tepi: teks, lingkaran, atau
 * `stroke` akan ikut gepeng. Karena itu label tanggal dan garis bantu ditaruh
 * di HTML/CSS di luar SVG, bukan di dalamnya.
 */

/** Lebar satu hari di ruang koordinat SVG; tingginya selalu 100. */
const SLOT = 10;

const BATANG = 6;

export default function GrafikKiriman({
    kirim,
    hari,
    pilihanHari,
}: {
    kirim: Kirim;
    hari: number;
    pilihanHari: number[];
}) {
    const total = kirim.total_berhasil + kirim.total_gagal;
    const puncak = Math.max(1, ...kirim.hari.map((h) => h.berhasil + h.gagal));

    // Label tanggal dijarangkan supaya tidak bertumpuk di rentang 30 hari.
    const setiap = Math.ceil(kirim.hari.length / 7);

    const lebar = kirim.hari.length * SLOT;

    return (
        <Card>
            <CardHeader className="pb-2">
                <CardTitle className="flex flex-wrap items-center justify-between gap-2 text-base">
                    <span>Kiriman {hari} hari terakhir</span>
                    <span className="flex gap-1">
                        {pilihanHari.map((h) => (
                            <Link
                                key={h}
                                href={`/dashboard?hari=${h}`}
                                preserveScroll
                                className={cn(
                                    'rounded-md px-2 py-1 text-xs font-normal',
                                    h === hari
                                        ? 'bg-primary text-primary-foreground'
                                        : 'text-muted-foreground hover:bg-muted',
                                )}
                            >
                                {h}h
                            </Link>
                        ))}
                    </span>
                </CardTitle>
            </CardHeader>

            <CardContent className="flex flex-col gap-4">
                {total === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        Belum ada kiriman dalam {hari} hari terakhir. Grafik ini terisi begitu kampanye pertama berjalan.
                    </p>
                ) : (
                    <>
                        <div className="flex flex-wrap items-baseline gap-x-6 gap-y-1 text-sm">
                            <span>
                                <span className="text-lg font-semibold">
                                    {kirim.total_berhasil.toLocaleString('id-ID')}
                                </span>{' '}
                                <span className="text-muted-foreground">berhasil</span>
                            </span>
                            <span>
                                <span className="text-lg font-semibold">{kirim.total_gagal.toLocaleString('id-ID')}</span>{' '}
                                <span className="text-muted-foreground">gagal</span>
                            </span>
                            <span className="text-muted-foreground">
                                {Math.round((kirim.total_berhasil / total) * 100)}% sampai
                            </span>
                        </div>

                        <div className="relative h-40">
                            {/* Garis bantu digambar CSS, bukan di dalam SVG:
                                lihat catatan soal preserveAspectRatio di atas. */}
                            {[0, 50].map((atas) => (
                                <div
                                    key={atas}
                                    className="border-border absolute inset-x-0 border-t"
                                    style={{ top: `${atas}%` }}
                                />
                            ))}
                            <div className="border-border absolute inset-x-0 bottom-0 border-t" />

                            <svg
                                viewBox={`0 0 ${lebar} 100`}
                                preserveAspectRatio="none"
                                className="absolute inset-0 h-full w-full"
                                role="img"
                                aria-label={`Kiriman ${hari} hari terakhir: ${kirim.total_berhasil} berhasil, ${kirim.total_gagal} gagal.`}
                            >
                                {kirim.hari.map((h, i) => {
                                    const tinggiBerhasil = (h.berhasil / puncak) * 100;
                                    const tinggiGagal = (h.gagal / puncak) * 100;
                                    const x = i * SLOT + (SLOT - BATANG) / 2;

                                    return (
                                        <g key={h.tanggal}>
                                            <title>{`${h.label}: ${h.berhasil} berhasil, ${h.gagal} gagal`}</title>

                                            {/* Kolom transparan selebar slot supaya
                                                tooltip tetap muncul pada hari yang
                                                batangnya nol. */}
                                            <rect x={i * SLOT} y={0} width={SLOT} height={100} fill="transparent" />

                                            <rect
                                                className="text-emerald-500"
                                                fill="currentColor"
                                                x={x}
                                                y={100 - tinggiBerhasil}
                                                width={BATANG}
                                                height={tinggiBerhasil}
                                            />
                                            <rect
                                                className="text-red-500"
                                                fill="currentColor"
                                                x={x}
                                                y={100 - tinggiBerhasil - tinggiGagal}
                                                width={BATANG}
                                                height={tinggiGagal}
                                            />
                                        </g>
                                    );
                                })}
                            </svg>
                        </div>

                        <div className="text-muted-foreground flex text-[10px]">
                            {kirim.hari.map((h, i) => (
                                <span key={h.tanggal} className="flex-1 text-center">
                                    {i % setiap === 0 || i === kirim.hari.length - 1 ? h.label : ''}
                                </span>
                            ))}
                        </div>

                        <div className="flex flex-wrap items-center gap-x-5 gap-y-2 text-xs">
                            <span className="flex items-center gap-2">
                                <span className="h-2.5 w-2.5 rounded-sm bg-emerald-500" />
                                Berhasil
                            </span>
                            <span className="flex items-center gap-2">
                                <span className="h-2.5 w-2.5 rounded-sm bg-red-500" />
                                Gagal
                            </span>

                            {/* Sebab kegagalan hanya muncul kalau memang pernah
                                terjadi — daftar tetap berisi nol cuma derau. */}
                            {Object.entries(kirim.rincian_gagal).map(([sebab, jumlah]) => (
                                <span key={sebab} className="text-muted-foreground">
                                    {LABEL_GAGAL[sebab] ?? sebab}: {jumlah.toLocaleString('id-ID')}
                                </span>
                            ))}
                        </div>
                    </>
                )}
            </CardContent>
        </Card>
    );
}
