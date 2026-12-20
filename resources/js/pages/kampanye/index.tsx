import { Head, Link, router } from '@inertiajs/react';
import { Megaphone, Plus, Trash2 } from 'lucide-react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';

interface Kampanye {
    id: number;
    nama: string;
    status: 'draft' | 'berjalan' | 'jeda' | 'selesai' | 'gagal';
    sasaran_count: number;
    terkirim: number;
    gagal: number;
    created_at: string;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Kampanye', href: '/kampanye' }];

const LABEL: Record<Kampanye['status'], { teks: string; kelas: string }> = {
    draft: { teks: 'Draf', kelas: 'bg-muted text-muted-foreground' },
    berjalan: { teks: 'Berjalan', kelas: 'bg-blue-500/15 text-blue-700 dark:text-blue-400' },
    jeda: { teks: 'Dijeda', kelas: 'bg-amber-500/15 text-amber-700 dark:text-amber-400' },
    selesai: { teks: 'Selesai', kelas: 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400' },
    gagal: { teks: 'Gagal', kelas: 'bg-red-500/15 text-red-700 dark:text-red-400' },
};

export default function KampanyeIndex({ kampanye }: { kampanye: Kampanye[] }) {
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Kampanye" />

            <div className="flex flex-col gap-6 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-semibold">Kampanye</h1>
                        <p className="text-muted-foreground text-sm">{kampanye.length} kampanye</p>
                    </div>
                    <Button asChild>
                        <Link href="/kampanye/baru">
                            <Plus className="h-4 w-4" />
                            Kampanye baru
                        </Link>
                    </Button>
                </div>

                {kampanye.length === 0 ? (
                    <Card>
                        <CardContent className="flex flex-col items-center gap-3 py-12 text-center">
                            <Megaphone className="text-muted-foreground h-10 w-10" />
                            <div>
                                <p className="font-medium">Belum ada kampanye</p>
                                <p className="text-muted-foreground text-sm">
                                    Buat kampanye untuk mengirim pesan ke daftar kontak.
                                </p>
                            </div>
                            <Button asChild>
                                <Link href="/kampanye/baru">
                                    <Plus className="h-4 w-4" />
                                    Kampanye pertama
                                </Link>
                            </Button>
                        </CardContent>
                    </Card>
                ) : (
                    <div className="grid gap-4">
                        {kampanye.map((k) => {
                            const persen = k.sasaran_count > 0 ? (k.terkirim / k.sasaran_count) * 100 : 0;
                            return (
                                <Card key={k.id}>
                                    <CardContent className="flex flex-wrap items-center justify-between gap-4 py-4">
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Link href={`/kampanye/${k.id}`} className="font-medium hover:underline">
                                                    {k.nama}
                                                </Link>
                                                <Badge className={`${LABEL[k.status].kelas} border-0`}>
                                                    {LABEL[k.status].teks}
                                                </Badge>
                                            </div>
                                            <div className="mt-2 max-w-md">
                                                <div className="text-muted-foreground mb-1 flex justify-between text-xs">
                                                    <span>
                                                        {k.terkirim} / {k.sasaran_count} terkirim
                                                        {k.gagal > 0 && ` · ${k.gagal} gagal`}
                                                    </span>
                                                    <span>{Math.round(persen)}%</span>
                                                </div>
                                                <div className="bg-muted h-2 overflow-hidden rounded-full">
                                                    <div className="bg-primary h-full" style={{ width: `${persen}%` }} />
                                                </div>
                                            </div>
                                        </div>

                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            className="text-destructive"
                                            onClick={() => {
                                                if (confirm(`Hapus kampanye "${k.nama}" beserta seluruh sasarannya?`)) {
                                                    router.delete(`/kampanye/${k.id}`);
                                                }
                                            }}
                                        >
                                            <Trash2 className="h-4 w-4" />
                                        </Button>
                                    </CardContent>
                                </Card>
                            );
                        })}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
