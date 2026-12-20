import type { ReactNode } from 'react';

/** Kartu angka ringkasan di atas tabel panel. */
export function KartuStatistik({ label, nilai, keterangan }: { label: string; nilai: ReactNode; keterangan?: string }) {
    return (
        <div className="rounded-lg border p-3">
            <div className="text-lg font-semibold">{nilai}</div>
            <div className="text-muted-foreground text-xs">{label}</div>
            {keterangan && <div className="text-muted-foreground mt-1 text-xs">{keterangan}</div>}
        </div>
    );
}
