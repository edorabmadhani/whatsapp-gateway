import { Link } from '@inertiajs/react';
import { AlertTriangle, Megaphone } from 'lucide-react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { type Kampanye } from './tipe';

const LABEL: Record<Kampanye['daftar'][number]['status'], { teks: string; kelas: string }> = {
    berjalan: { teks: 'Berjalan', kelas: 'bg-blue-500/15 text-blue-700 dark:text-blue-400' },
    jeda: { teks: 'Dijeda', kelas: 'bg-amber-500/15 text-amber-700 dark:text-amber-400' },
};

export default function KampanyeBerjalan({ kampanye }: { kampanye: Kampanye }) {
    return (
        <Card>
            <CardHeader className="pb-2">
                <CardTitle className="flex items-center justify-between text-base">
                    <span>Kampanye yang sedang bergerak</span>
                    <Link href="/kampanye" className="text-muted-foreground text-xs font-normal hover:underline">
                        Semua kampanye
                    </Link>
                </CardTitle>
            </CardHeader>

            <CardContent className="flex flex-col gap-4">
                {kampanye.daftar.length === 0 ? (
                    <div className="flex flex-col items-center gap-3 py-6 text-center">
                        <Megaphone className="text-muted-foreground h-8 w-8" />
                        <p className="text-muted-foreground text-sm">
                            Tidak ada kampanye yang berjalan atau dijeda saat ini.
                        </p>
                        <Button size="sm" asChild>
                            <Link href="/kampanye/baru">Kampanye baru</Link>
                        </Button>
                    </div>
                ) : (
                    kampanye.daftar.map((k) => {
                        const persen = k.total > 0 ? (k.terkirim / k.total) * 100 : 0;

                        return (
                            <div key={k.id}>
                                <div className="flex flex-wrap items-center gap-2">
                                    <Link href={`/kampanye/${k.id}`} className="font-medium hover:underline">
                                        {k.nama}
                                    </Link>
                                    <Badge className={`${LABEL[k.status].kelas} border-0`}>{LABEL[k.status].teks}</Badge>
                                </div>

                                <div className="text-muted-foreground mt-2 mb-1 flex justify-between text-xs">
                                    <span>
                                        {k.terkirim.toLocaleString('id-ID')} / {k.total.toLocaleString('id-ID')} terkirim
                                        {k.gagal > 0 && ` · ${k.gagal.toLocaleString('id-ID')} gagal`}
                                    </span>
                                    <span>{Math.round(persen)}%</span>
                                </div>
                                <div className="bg-muted h-2 overflow-hidden rounded-full">
                                    <div className="bg-primary h-full" style={{ width: `${persen}%` }} />
                                </div>

                                {/* Kampanye bisa dijeda SENDIRI oleh circuit
                                    breaker saat gagal beruntun, dan alasannya
                                    cuma tersimpan di sini. Tanpa ditampilkan,
                                    kampanye tampak "berhenti tanpa sebab". */}
                                {k.status === 'jeda' && k.alasan_jeda && (
                                    <div className="mt-2 flex items-start gap-2 rounded-md border border-amber-500/40 bg-amber-500/10 p-2 text-xs">
                                        <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0 text-amber-600" />
                                        <span>{k.alasan_jeda}</span>
                                    </div>
                                )}
                            </div>
                        );
                    })
                )}
            </CardContent>
        </Card>
    );
}
