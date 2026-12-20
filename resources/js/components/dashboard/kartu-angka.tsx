import { type LucideIcon } from 'lucide-react';

import { Card, CardContent } from '@/components/ui/card';
import { cn } from '@/lib/utils';

interface Props {
    ikon: LucideIcon;
    label: string;
    nilai: number | string;
    /** Baris kecil di bawah angka: satuan, pembanding, atau peringatan. */
    keterangan?: string;
    /** `peringatan` dan `bahaya` hanya dipakai kalau angkanya memang menuntut tindakan. */
    nada?: 'netral' | 'baik' | 'peringatan' | 'bahaya';
}

const NADA: Record<NonNullable<Props['nada']>, string> = {
    netral: 'text-muted-foreground',
    baik: 'text-emerald-600 dark:text-emerald-400',
    peringatan: 'text-amber-600 dark:text-amber-400',
    bahaya: 'text-red-600 dark:text-red-400',
};

export default function KartuAngka({ ikon: Ikon, label, nilai, keterangan, nada = 'netral' }: Props) {
    return (
        <Card>
            <CardContent className="flex items-start gap-3 py-4">
                <Ikon className={cn('mt-0.5 h-5 w-5 shrink-0', NADA[nada])} />
                <div className="min-w-0">
                    <div className="text-2xl leading-tight font-semibold">
                        {typeof nilai === 'number' ? nilai.toLocaleString('id-ID') : nilai}
                    </div>
                    <div className="text-sm font-medium">{label}</div>
                    {keterangan && <div className="text-muted-foreground mt-0.5 text-xs">{keterangan}</div>}
                </div>
            </CardContent>
        </Card>
    );
}
