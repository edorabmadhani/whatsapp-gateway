import { Head, usePage } from '@inertiajs/react';
import { Gauge, MailQuestion, Megaphone, Smartphone } from 'lucide-react';

import GrafikKiriman from '@/components/dashboard/grafik-kiriman';
import InboxBelumDibaca from '@/components/dashboard/inbox-belum-dibaca';
import KampanyeBerjalan from '@/components/dashboard/kampanye-berjalan';
import KartuAngka from '@/components/dashboard/kartu-angka';
import KesehatanArmada from '@/components/dashboard/kesehatan-armada';
import TekananKuota from '@/components/dashboard/tekanan-kuota';
import {
    type Armada,
    type Inbox as DataInbox,
    type Kampanye as DataKampanye,
    type Kirim,
    type Kuota,
} from '@/components/dashboard/tipe';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';

/**
 * Bagian yang bernilai `null` berarti peran ini memang TIDAK BOLEH melihatnya,
 * dan datanya tidak pernah dikirim ke peramban — bukan sekadar disembunyikan
 * CSS. Karena itu setiap bagian dijaga dengan pemeriksaan `null`, bukan dengan
 * membaca daftar izin di sisi klien: yang menentukan tetap server.
 */
interface Props {
    hari: number;
    pilihanHari: number[];
    armada: Armada | null;
    kuota: Kuota | null;
    kirim: Kirim | null;
    kampanye: DataKampanye | null;
    inbox: DataInbox | null;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Dashboard', href: '/dashboard' }];

export default function Dashboard({ hari, pilihanHari, armada, kuota, kirim, kampanye, inbox }: Props) {
    // Menu datang dari server (Peran::area()), jadi tautan "Kelola nomor" tidak
    // pernah muncul untuk peran yang rutenya akan menolaknya.
    const { menu } = usePage<SharedData>().props;
    const bolehBukaNomor = menu.some((m) => m.kunci === 'nomor');

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Dashboard" />

            <div className="flex flex-col gap-4 p-4">
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    {armada && (
                        <KartuAngka
                            ikon={Smartphone}
                            label="Nomor siap kirim"
                            nilai={armada.siap_kirim}
                            keterangan={`dari ${armada.total} nomor tertaut`}
                            nada={armada.siap_kirim === 0 ? 'bahaya' : 'baik'}
                        />
                    )}

                    {kuota && (
                        <KartuAngka
                            ikon={Gauge}
                            label="Terkirim hari ini"
                            nilai={kuota.terpakai_hari_ini}
                            keterangan={
                                // Nol pada kapasitas punya DUA arti yang berlawanan, dan yang
                                // membedakannya adalah ada_tanpa_batas. Kapasitas dijumlahkan
                                // hanya dari nomor yang TERSAMBUNG, jadi nol paling sering
                                // berarti armadanya tumbang — bukan bebas tanpa batas.
                                // Menampilkan "tanpa batas harian" tepat saat nol pesan bisa
                                // keluar menenangkan pemakainya dengan kalimat yang artinya
                                // justru kebalikannya.
                                kuota.kapasitas_hari_ini > 0
                                    ? `kapasitas ${kuota.kapasitas_hari_ini.toLocaleString('id-ID')}/hari`
                                    : kuota.ada_tanpa_batas
                                      ? 'tanpa batas harian'
                                      : 'tidak ada kapasitas — semua nomor terputus'
                            }
                            nada={
                                kuota.habis > 0 || (kuota.kapasitas_hari_ini === 0 && !kuota.ada_tanpa_batas)
                                    ? 'peringatan'
                                    : 'netral'
                            }
                        />
                    )}

                    {kampanye && (
                        <KartuAngka
                            ikon={Megaphone}
                            label="Kampanye berjalan"
                            nilai={kampanye.berjalan}
                            keterangan={kampanye.jeda > 0 ? `${kampanye.jeda} sedang dijeda` : undefined}
                            nada={kampanye.jeda > 0 ? 'peringatan' : 'netral'}
                        />
                    )}

                    {inbox && (
                        <KartuAngka
                            ikon={MailQuestion}
                            label="Pesan belum dibaca"
                            nilai={inbox.pesan}
                            keterangan={
                                inbox.percakapan > 0 ? `di ${inbox.percakapan} percakapan` : 'semua chat sudah dibaca'
                            }
                            nada={inbox.pesan > 0 ? 'peringatan' : 'netral'}
                        />
                    )}
                </div>

                {(armada || kuota) && (
                    <div className="grid gap-4 lg:grid-cols-2">
                        {armada && <KesehatanArmada armada={armada} bolehBukaNomor={bolehBukaNomor} />}
                        {kuota && <TekananKuota kuota={kuota} />}
                    </div>
                )}

                {kirim && <GrafikKiriman kirim={kirim} hari={hari} pilihanHari={pilihanHari} />}

                {(kampanye || inbox) && (
                    <div className="grid gap-4 lg:grid-cols-2">
                        {kampanye && <KampanyeBerjalan kampanye={kampanye} />}
                        {inbox && <InboxBelumDibaca inbox={inbox} />}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
