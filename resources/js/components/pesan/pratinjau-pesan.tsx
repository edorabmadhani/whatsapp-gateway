import { LABEL_TIPE_MEDIA, type IsiPesan } from './jenis';

/**
 * Pratinjau tampilan WhatsApp untuk komposer kirim kaya (P2).
 * Mock gelembung pesan keluar — mendekati tampilan WA, bukan janji
 * piksel-per-piksel. Hanya render dari state form; tidak mengirim apa pun.
 */
export default function PratinjauPesan({ isi }: { isi: IsiPesan }) {
    if (isi.jenis === 'teks' && isi.teks.trim() === '') return null;

    return (
        <div className="grid gap-1.5">
            <span className="text-muted-foreground text-xs">Pratinjau tampilan WhatsApp</span>
            <div className="rounded-lg bg-[#e7dfd3] p-3 dark:bg-[#0b141a]">
                <div className="ml-auto max-w-[85%] rounded-lg rounded-tr-none bg-[#d9fdd3] px-3 py-2 text-sm text-[#111b21] shadow-sm dark:bg-[#005c4b] dark:text-[#e9edef]">
                    <IsiPratinjau isi={isi} />
                    <div className="mt-1 text-right text-[10px] opacity-60">
                        {new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })} ✓✓
                    </div>
                </div>
            </div>
        </div>
    );
}

function IsiPratinjau({ isi }: { isi: IsiPesan }) {
    switch (isi.jenis) {
        case 'teks':
        case 'saluran':
            return (
                <div className="grid gap-1">
                    {isi.jenis === 'saluran' && (
                        <div className="text-xs font-medium opacity-70">
                            Saluran {isi.saluran.saluran.trim() || '(id belum diisi)'} — bukan ke percakapan ini
                        </div>
                    )}
                    <p className="whitespace-pre-wrap">{isi.teks || '…'}</p>
                </div>
            );
        case 'media':
            return (
                <div className="grid gap-1">
                    {isi.media.tipe === 'image' && isi.media.url ? (
                        <img src={isi.media.url} alt="" className="max-h-48 rounded-md object-cover" />
                    ) : (
                        <div className="rounded-md bg-black/10 px-2 py-4 text-center text-xs dark:bg-white/10">
                            {LABEL_TIPE_MEDIA[isi.media.tipe]}
                            {isi.media.url ? '' : ' (berkas belum dipilih)'}
                        </div>
                    )}
                    {isi.teks && <p className="whitespace-pre-wrap">{isi.teks}</p>}
                </div>
            );
        case 'stiker':
            return isi.stiker.url ? (
                <img src={isi.stiker.url} alt="Stiker" className="h-32 w-32 object-contain" />
            ) : (
                <div className="px-2 py-4 text-center text-xs opacity-70">Stiker (berkas belum dipilih)</div>
            );
        case 'lokasi':
            return (
                <div className="grid gap-1">
                    <div className="rounded-md bg-black/10 px-2 py-4 text-center text-xs dark:bg-white/10">Peta lokasi</div>
                    <div className="font-medium">{isi.lokasi.nama.trim() || 'Lokasi'}</div>
                    <div className="text-xs opacity-70">
                        {isi.lokasi.latitude || '—'}, {isi.lokasi.longitude || '—'}
                    </div>
                </div>
            );
        case 'vcard':
            return (
                <div className="grid gap-0.5">
                    <div className="font-medium">{isi.vcard.nama.trim() || '(nama belum diisi)'}</div>
                    <div className="text-xs opacity-70">{isi.vcard.telepon.trim() || '(nomor belum diisi)'}</div>
                    <div className="mt-1 border-t border-black/10 pt-1 text-center text-xs font-medium text-[#00a5f4] dark:border-white/10">
                        Kirim pesan
                    </div>
                </div>
            );
        case 'polling':
            return (
                <div className="grid gap-1.5">
                    <div className="font-medium">{isi.polling.pertanyaan.trim() || '(pertanyaan belum diisi)'}</div>
                    <div className="text-xs opacity-70">{isi.polling.boleh_banyak ? 'Pilih satu atau lebih' : 'Pilih satu'}</div>
                    {isi.polling.pilihan
                        .map((p) => p.trim())
                        .filter(Boolean)
                        .map((p, i) => (
                            <div key={i} className="flex items-center gap-2">
                                <span className="inline-block h-4 w-4 rounded-full border border-current opacity-50" />
                                {p}
                            </div>
                        ))}
                </div>
            );
        case 'tombol':
            return (
                <div className="grid gap-1">
                    {isi.tombol.gambar.trim() && <img src={isi.tombol.gambar.trim()} alt="" className="max-h-40 rounded-md object-cover" />}
                    <p className="whitespace-pre-wrap">{isi.teks || '…'}</p>
                    {isi.tombol.footer.trim() && <div className="text-xs opacity-60">{isi.tombol.footer.trim()}</div>}
                    <div className="mt-1 grid gap-1">
                        {isi.tombol.tombol
                            .filter((t) => t.teks.trim())
                            .map((t, i) => (
                                <div key={i} className="border-t border-black/10 pt-1 text-center text-sm font-medium text-[#00a5f4] dark:border-white/10">
                                    {t.teks.trim()}
                                </div>
                            ))}
                    </div>
                </div>
            );
        case 'daftar':
            return (
                <div className="grid gap-1">
                    {isi.daftar.gambar.trim() && <img src={isi.daftar.gambar.trim()} alt="" className="max-h-40 rounded-md object-cover" />}
                    <p className="whitespace-pre-wrap">{isi.teks || '…'}</p>
                    {isi.daftar.footer.trim() && <div className="text-xs opacity-60">{isi.daftar.footer.trim()}</div>}
                    <div className="mt-1 border-t border-black/10 pt-1 text-center text-sm font-medium text-[#00a5f4] dark:border-white/10">
                        {isi.daftar.label_tombol.trim() || '(label tombol)'}
                    </div>
                    <div className="text-xs opacity-60">
                        {isi.daftar.bagian.reduce((t, b) => t + b.baris.filter((r) => r.judul.trim()).length, 0)} pilihan dalam{' '}
                        {isi.daftar.bagian.length} bagian
                    </div>
                </div>
            );
        case 'produk': {
            const harga = Number(isi.produk.harga);
            const coret = Number(isi.produk.harga_coret);
            const format = (n: number) => `${isi.produk.mata_uang.trim() || 'IDR'} ${n.toLocaleString('id-ID')}`;
            return (
                <div className="grid gap-1">
                    {isi.produk.gambar.trim() ? (
                        <img src={isi.produk.gambar.trim()} alt="" className="max-h-40 rounded-md object-cover" />
                    ) : (
                        <div className="rounded-md bg-black/10 px-2 py-4 text-center text-xs dark:bg-white/10">Gambar produk</div>
                    )}
                    <div className="font-medium">{isi.produk.judul.trim() || '(judul produk)'}</div>
                    {isi.produk.deskripsi.trim() && <div className="text-xs opacity-80">{isi.produk.deskripsi.trim()}</div>}
                    {Number.isFinite(harga) && isi.produk.harga.trim() !== '' && (
                        <div className="text-sm">
                            {Number.isFinite(coret) && isi.produk.harga_coret.trim() !== '' && coret > harga ? (
                                <>
                                    <span className="font-medium">{format(harga)}</span>{' '}
                                    <span className="text-xs line-through opacity-60">{format(coret)}</span>
                                </>
                            ) : (
                                <span className="font-medium">{format(harga)}</span>
                            )}
                        </div>
                    )}
                    <div className="mt-1 border-t border-black/10 pt-1 text-center text-sm font-medium text-[#00a5f4] dark:border-white/10">
                        Lihat produk
                    </div>
                </div>
            );
        }
    }
}
