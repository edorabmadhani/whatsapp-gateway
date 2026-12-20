import { Head } from '@inertiajs/react';

import { KeadaanKosong } from '@/components/panel/keadaan-kosong';
import { PageShell } from '@/components/panel/page-shell';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';

/** Placeholder jujur area P1/P2 — menu & rute sudah ada, isi gelombang berikut. */
export default function SegeraIndex({ judul, keterangan }: { judul: string; keterangan: string }) {
    const breadcrumbs: BreadcrumbItem[] = [{ title: judul, href: '#' }];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={judul} />
            <PageShell judul={judul} deskripsi={keterangan}>
                <KeadaanKosong
                    judul="Segera dibangun — gelombang berikutnya"
                    keterangan="Menu, rute, dan penjaga perannya sudah terpasang di fondasi P0. Isi halamannya dibangun pada gelombang P1/P2."
                />
            </PageShell>
        </AppLayout>
    );
}
