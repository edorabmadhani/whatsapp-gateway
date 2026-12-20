import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';

/**
 * Kerangka halaman panel baru (gelombang UI 2026-12-11).
 *
 * KONVENSI untuk gelombang berikut:
 * - Satu area sidebar = satu halaman dengan TAB di sini untuk sub-halamannya
 *   (mis. Moderasi: Log | Bank Kata | Persetujuan). Sidebar tetap flat satu
 *   sumber dari enum Area; jangan membuat menu sidebar baru untuk sub-halaman.
 * - Tab yang belum dibangun tetap ditampilkan tapi nonaktif (label + "segera"),
 *   bukan disembunyikan — supaya peta fiturnya terlihat jujur.
 */
export interface TabPanel {
    label: string;
    href?: string;
    aktif?: boolean;
    segera?: boolean;
}

export function PageShell({
    judul,
    deskripsi,
    tab,
    aksi,
    children,
}: {
    judul: string;
    deskripsi?: string;
    tab?: TabPanel[];
    aksi?: ReactNode;
    children: ReactNode;
}) {
    return (
        <div className="flex flex-col gap-6 p-4">
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h1 className="text-xl font-semibold">{judul}</h1>
                    {deskripsi && <p className="text-muted-foreground text-sm">{deskripsi}</p>}
                </div>
                {aksi}
            </div>

            {tab && tab.length > 0 && (
                <nav className="flex flex-wrap gap-1 border-b">
                    {tab.map((t) =>
                        t.href && !t.segera ? (
                            <Link
                                key={t.label}
                                href={t.href}
                                className={`-mb-px border-b-2 px-3 py-2 text-sm ${
                                    t.aktif
                                        ? 'border-primary font-medium'
                                        : 'text-muted-foreground hover:text-foreground border-transparent'
                                }`}
                            >
                                {t.label}
                            </Link>
                        ) : (
                            <span key={t.label} className="text-muted-foreground/60 -mb-px border-b-2 border-transparent px-3 py-2 text-sm">
                                {t.label}
                                {t.segera && <span className="ml-1 text-xs">(segera)</span>}
                            </span>
                        ),
                    )}
                </nav>
            )}

            {children}
        </div>
    );
}
