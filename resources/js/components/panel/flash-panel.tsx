import { usePage } from '@inertiajs/react';

/** Pesan flash sukses/galat + error validasi untuk halaman panel baru. */
export function FlashPanel() {
    const props = usePage<{
        flash?: { success?: string | null; error?: string | null };
        errors?: Record<string, string>;
    }>().props;
    const sukses = props.flash?.success;
    const galat = props.flash?.error;
    const errors = Object.values(props.errors ?? {});

    if (!sukses && !galat && errors.length === 0) return null;

    return (
        <div className="grid gap-2">
            {sukses && (
                <div className="rounded-lg border border-emerald-600/30 bg-emerald-500/10 p-3 text-sm text-emerald-700 dark:text-emerald-400">{sukses}</div>
            )}
            {galat && <div className="rounded-lg border border-red-600/30 bg-red-500/10 p-3 text-sm text-red-700 dark:text-red-400">{galat}</div>}
            {errors.map((e) => (
                <div key={e} className="rounded-lg border border-red-600/30 bg-red-500/10 p-3 text-sm text-red-700 dark:text-red-400">
                    {e}
                </div>
            ))}
        </div>
    );
}
