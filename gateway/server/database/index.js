import mysql2 from 'mysql2';
import '../lib/env.js';

const db = mysql2.createPool({
    host: process.env.DB_HOST,
    user: process.env.DB_USERNAME,
    database: process.env.DB_DATABASE,
    password: process.env.DB_PASSWORD,
    waitForConnections: true,
    connectionLimit: 10,
    queueLimit: 0
});

const setStatus = (device, status) => {
    try {
        // Callback WAJIB ada. Tanpa argumen onResult, Pool.query mysql2
        // memanggil cmdQuery.emit('error', err) saat getConnection gagal
        // (mysql2/lib/base/pool.js) — dan EventEmitter tanpa listener 'error'
        // MELEMPAR, secara asinkron, di luar jangkauan try/catch di bawah ini.
        // Akibatnya proses Node mati justru ketika sistem sedang tertekan
        // (MySQL tak terjangkau / kolam koneksi habis), memutus seluruh sesi
        // WhatsApp sekaligus. Dengan callback, jalurnya pindah ke onResult(err)
        // yang aman. Jalur suksesnya tidak berubah sama sekali.
        db.query('UPDATE wa_devices SET status_gerbang = ?, status_gerbang_at = NOW() WHERE nama = ?', [status, device], (err) => {
            if (err) console.error('[db] setStatus gagal:', err?.code || err?.message, '| device:', device, '| status:', status);
        })
        return true;
    } catch (error) {
        return false
    }
}

function dbQuery(query, params = []) {
    return new Promise(selesai => {
        db.query(query, params, (err, res) => {
            if (err) {
                // JANGAN `throw`. Callback mysql2 dipanggil dari event loop,
                // bukan dari dalam eksekutor Promise, jadi lemparan di sini
                // menjadi uncaughtException dan MEMATIKAN SELURUH PROSES —
                // seluruh sesi WhatsApp putus serentak karena satu query gagal.
                //
                // Tapi mengembalikan array kosong begitu saja juga berbahaya:
                // itu menyatukan "tidak ada baris" dengan "query gagal". Yang
                // pertama fakta bisnis yang sah, yang kedua keadaan sementara.
                // Menyamakannya membuat gangguan DB sesaat menjelma jadi
                // keputusan permanen — webhook dilewati diam-diam, device
                // dianggap tidak ada, nomor tujuan divonis tidak terdaftar.
                //
                // Karena itu hasilnya array BERTANDA: pemanggil lama yang cuma
                // membaca `.length`/`[0]` tetap bekerja seperti dulu, sementara
                // pemanggil yang peduli bisa memeriksa `.gagal`.
                console.error('[db] query gagal:', err?.code || err?.message, '|', query);
                return selesai(Object.assign([], { gagal: true, galat: err }));
            }
            selesai(res ?? []);
        })
    })
}

export { setStatus, dbQuery, db };
