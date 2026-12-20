import AppLayout from '@/layouts/app-layout';
import { Head, Link } from '@inertiajs/react';
import { ShieldOff } from 'lucide-react';

/**
 * Ditampilkan saat peran pengguna tidak mengizinkan halaman yang diminta —
 * misalnya URL lama yang di-bookmark, atau tautan yang dikirim rekan kerja
 * dengan peran lebih tinggi.
 */
export default function ErrorAkses({ pesan }: { pesan: string }) {
    return (
        <AppLayout breadcrumbs={[{ title: 'Akses ditolak', href: '#' }]}>
            <Head title="Akses ditolak" />

            <div className="flex flex-1 flex-col items-center justify-center gap-4 p-8 text-center">
                <div className="rounded-full bg-muted p-4">
                    <ShieldOff className="size-8 text-muted-foreground" />
                </div>

                <div className="space-y-1">
                    <h1 className="text-xl font-semibold">Akses ditolak</h1>
                    <p className="max-w-md text-sm text-muted-foreground">{pesan}</p>
                </div>

                <p className="text-sm text-muted-foreground">
                    Kalau kamu merasa seharusnya bisa membuka ini, minta Pemilik menyesuaikan peranmu.
                </p>

                <Link
                    href="/dashboard"
                    className="mt-2 rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground hover:opacity-90"
                >
                    Kembali ke Dashboard
                </Link>
            </div>
        </AppLayout>
    );
}
