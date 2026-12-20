/**
 * Lonceng notifikasi pesan masuk.
 *
 * Nadanya DIBANGKITKAN lewat Web Audio, bukan memutar berkas suara. Alasannya:
 * tidak ada aset yang perlu diunduh, tidak ada permintaan ke luar (aman untuk
 * CSP), dan nol tambahan di ukuran bundle.
 *
 * Soal kebijakan autoplay: peramban menolak memainkan suara sebelum pengguna
 * pernah berinteraksi dengan halaman, dan AudioContext yang dibuat lebih dulu
 * lahir dalam keadaan "suspended". Karena itu context baru dibuat saat
 * dibutuhkan, lalu dibangunkan pada sentuhan/ketikan pertama.
 */

const KUNCI_SIMPAN = 'danwa_lonceng';

let ctx: AudioContext | null = null;
let menungguGestur = false;

function ambilContext(): AudioContext | null {
    if (ctx) return ctx;

    const Konstruktor =
        window.AudioContext ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;

    if (!Konstruktor) return null; // peramban lama — diam saja, jangan melempar

    ctx = new Konstruktor();
    return ctx;
}

/**
 * Bangunkan audio pada interaksi pertama.
 *
 * Dipanggil sekali saat halaman inbox dipasang. Tanpa ini, lonceng pertama
 * setelah halaman dibuka langsung ditolak peramban dan hilang tanpa jejak.
 */
export function siapkanLonceng(): void {
    if (menungguGestur) return;
    menungguGestur = true;

    const bangunkan = () => {
        const c = ambilContext();
        if (c?.state === 'suspended') void c.resume();
    };

    window.addEventListener('pointerdown', bangunkan, { once: true });
    window.addEventListener('keydown', bangunkan, { once: true });
}

/** Satu ketukan nada dengan peluruhan cepat — bahan dasar bunyi lonceng. */
function ketuk(c: AudioContext, frekuensi: number, mulai: number, durasi: number, keras: number): void {
    const osc = c.createOscillator();
    const gain = c.createGain();

    osc.type = 'sine';
    osc.frequency.value = frekuensi;

    // Serangan sangat singkat lalu meluruh — ini yang membuatnya terdengar
    // seperti dentingan, bukan bunyi bip yang datar.
    gain.gain.setValueAtTime(0.0001, mulai);
    gain.gain.exponentialRampToValueAtTime(keras, mulai + 0.006);
    gain.gain.exponentialRampToValueAtTime(0.0001, mulai + durasi);

    osc.connect(gain);
    gain.connect(c.destination);

    osc.start(mulai);
    osc.stop(mulai + durasi);
}

/**
 * Bunyikan lonceng. Aman dipanggil kapan saja — kalau peramban menolak atau
 * pengguna mematikannya, fungsi ini diam tanpa melempar error.
 */
export function bunyikanLonceng(): void {
    if (!loncengMenyala()) return;

    const c = ambilContext();
    if (!c) return;

    if (c.state === 'suspended') {
        void c.resume();
        // Kalau belum ada gestur sama sekali, resume() tidak akan dikabulkan;
        // biarkan saja, bunyi berikutnya akan berhasil.
    }

    const t = c.currentTime;

    // Dua denting naik, plus satu nada atas tipis sebagai warna lonceng.
    ketuk(c, 987.77, t, 0.5, 0.18); // B5
    ketuk(c, 1318.51, t + 0.11, 0.6, 0.16); // E6
    ketuk(c, 2637.02, t + 0.11, 0.25, 0.04); // E7, pelan — kilau logam
}

export function loncengMenyala(): boolean {
    try {
        return localStorage.getItem(KUNCI_SIMPAN) !== '0';
    } catch {
        return true; // localStorage diblokir (mode privat) — anggap menyala
    }
}

export function setLonceng(nyala: boolean): void {
    try {
        localStorage.setItem(KUNCI_SIMPAN, nyala ? '1' : '0');
    } catch {
        /* diamkan — preferensi tidak tersimpan, tapi tombolnya tetap bekerja */
    }
}
