import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

import { apiGet } from '@/lib/api';
import { bunyikanLonceng, siapkanLonceng } from '@/lib/lonceng';
import { type SharedData } from '@/types';

interface Penanda {
    terbaru: string | null;
    belum_dibaca: number;
}

/**
 * Patokan "pesan masuk terbaru yang sudah kita ketahui", dalam milidetik.
 *
 * Sengaja di level MODUL, bukan useRef di dalam hook. Layout dipasang ulang tiap
 * kali pindah halaman, jadi ref akan ikut ter-reset — dan setiap reset berarti
 * satu putaran pertama yang tidak boleh berbunyi, sehingga pesan yang kebetulan
 * datang saat kita berpindah halaman hilang tanpa bunyi. Nilai di modul bertahan
 * selama tab-nya hidup.
 *
 * `null` = belum pernah memeriksa; putaran pertama hanya menetapkan patokan.
 */
let patokan: number | null = null;

const JEDA_MS = 10_000;

/**
 * Pantau pesan masuk dari HALAMAN MANA PUN.
 *
 * Sebelumnya lonceng hanya hidup di halaman Inbox, jadi begitu pindah ke
 * Dashboard tidak ada lagi yang mendengarkan. Hook ini dipanggil dari layout,
 * sehingga berlaku di seluruh aplikasi.
 */
export function usePantauInbox(): { belumDibaca: number; punyaInbox: boolean } {
    const { menu } = usePage<SharedData>().props;

    // Peran yang tidak punya menu Inbox (Penaut) tidak perlu memantau apa pun —
    // endpoint-nya pun akan menolak dia.
    const punyaInbox = (menu ?? []).some((m) => m.kunci === 'inbox');

    const [belumDibaca, setBelumDibaca] = useState(0);

    useEffect(() => {
        if (!punyaInbox) return;

        siapkanLonceng();

        let dibatalkan = false;

        const periksa = async () => {
            try {
                const hasil = await apiGet<Penanda>('/inbox/lonceng');
                if (dibatalkan) return;

                setBelumDibaca(hasil.belum_dibaca);

                const waktu = hasil.terbaru ? new Date(hasil.terbaru).getTime() : 0;

                if (patokan === null) {
                    patokan = waktu; // pemeriksaan pertama: tetapkan, jangan bunyikan
                    return;
                }

                // "Lebih baru", bukan "berbeda": saat kita membalas, percakapan
                // itu jadi arah keluar sehingga puncaknya bisa turun — dan itu
                // bukan pesan baru.
                if (waktu > patokan) {
                    patokan = waktu;
                    bunyikanLonceng();
                }
            } catch {
                /* diamkan — coba lagi di putaran berikutnya */
            }
        };

        void periksa();
        const jam = setInterval(periksa, JEDA_MS);

        return () => {
            dibatalkan = true;
            clearInterval(jam);
        };
    }, [punyaInbox]);

    return { belumDibaca, punyaInbox };
}
