import type { ReactNode } from 'react';

/** Badge status panel: ok (hijau) / peringatan (kuning) / galat (merah) / netral. */
export type StatusPanel = 'ok' | 'peringatan' | 'galat' | 'netral';

const GAYA: Record<StatusPanel, string> = {
    ok: 'border-emerald-600/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-400',
    peringatan: 'border-amber-600/30 bg-amber-500/10 text-amber-700 dark:text-amber-400',
    galat: 'border-red-600/30 bg-red-500/10 text-red-700 dark:text-red-400',
    netral: 'text-muted-foreground',
};

export function BadgeStatus({ status, children }: { status: StatusPanel; children: ReactNode }) {
    return (
        <span className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-semibold ${GAYA[status]}`}>
            <span className="h-1.5 w-1.5 rounded-full bg-current" />
            {children}
        </span>
    );
}
