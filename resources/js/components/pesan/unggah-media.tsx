import { LoaderCircle, Paperclip, Upload, X } from 'lucide-react';
import { useId, useRef, useState } from 'react';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

import { MAKS_MB, type KategoriUnggah } from './jenis';
import { GagalUnggah, unggahBerkas } from './unggah';

/** Nilai atribut `accept`; menyempitkan dialog berkas, bukan menggantikan validasi. */
const TERIMA: Record<KategoriUnggah, string> = {
    gambar: 'image/jpeg,image/png,image/webp,image/gif',
    stiker: 'image/webp,image/png,image/jpeg',
    video: 'video/mp4,video/3gpp,video/quicktime',
    audio: 'audio/mpeg,audio/ogg,audio/mp4,audio/aac',
    dokumen: '.pdf,.xlsx,.xls,.docx,.doc,.csv,.txt',
};

interface Props {
    kategori: KategoriUnggah;
    nilai: string;
    onChange: (url: string) => void;
    label: string;
    /** Kalimat kecil di bawah kolom; dipakai untuk memperingatkan jebakan gerbang. */
    petunjuk?: string;
}

/**
 * Memilih berkas untuk dikirim: unggah, atau tempel URL yang sudah ada.
 *
 * Dua-duanya ditawarkan karena gerbang tidak peduli asal berkasnya — yang ia
 * terima cuma URL, lalu ia sendiri yang menembak HEAD + GET ke sana. Memaksa
 * unggah berarti menyalin ulang gambar yang sudah terpasang di situs sendiri.
 */
export default function UnggahMedia({ kategori, nilai, onChange, label, petunjuk }: Props) {
    const id = useId();
    const berkasRef = useRef<HTMLInputElement>(null);
    const [isLoading, setIsLoading] = useState(false);
    const [galat, setGalat] = useState<string | null>(null);
    const [namaTerunggah, setNamaTerunggah] = useState<string | null>(null);

    const handlePilih = async (berkas: File | undefined) => {
        if (!berkas) return;

        setGalat(null);
        setIsLoading(true);

        try {
            const hasil = await unggahBerkas(berkas, kategori);
            setNamaTerunggah(hasil.nama_asli);
            onChange(hasil.url);
        } catch (e) {
            setGalat(e instanceof GagalUnggah ? e.message : 'Unggahan gagal.');
        } finally {
            setIsLoading(false);
            // Direset supaya memilih berkas yang SAMA lagi tetap memicu
            // onChange — tanpa ini, mencoba ulang setelah gagal tidak berbuat
            // apa-apa dan terlihat seperti tombol yang macet.
            if (berkasRef.current) berkasRef.current.value = '';
        }
    };

    const pratinjauGambar = (kategori === 'gambar' || kategori === 'stiker') && nilai.trim() !== '';

    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>

            <div className="flex gap-2">
                <Input
                    id={id}
                    value={nilai}
                    onChange={(e) => onChange(e.target.value)}
                    placeholder="https://… atau unggah berkas"
                    autoComplete="off"
                />

                <input
                    ref={berkasRef}
                    type="file"
                    accept={TERIMA[kategori]}
                    className="hidden"
                    onChange={(e) => void handlePilih(e.target.files?.[0])}
                />

                <Button
                    type="button"
                    variant="outline"
                    className="shrink-0"
                    disabled={isLoading}
                    onClick={() => berkasRef.current?.click()}
                >
                    {isLoading ? <LoaderCircle className="h-4 w-4 animate-spin" /> : <Upload className="h-4 w-4" />}
                    <span className="hidden sm:inline">{isLoading ? 'Mengunggah…' : 'Unggah'}</span>
                </Button>

                {nilai.trim() !== '' && (
                    <Button
                        type="button"
                        variant="ghost"
                        className="text-muted-foreground shrink-0"
                        onClick={() => {
                            setNamaTerunggah(null);
                            onChange('');
                        }}
                        title="Kosongkan"
                    >
                        <X className="h-4 w-4" />
                    </Button>
                )}
            </div>

            {namaTerunggah && (
                <p className="text-muted-foreground flex items-center gap-1 text-xs">
                    <Paperclip className="h-3 w-3" />
                    {namaTerunggah} — disimpan dengan nama acak agar tautannya tidak bisa ditebak.
                </p>
            )}

            {pratinjauGambar && (
                <img
                    src={nilai}
                    alt="Pratinjau"
                    loading="lazy"
                    className="max-h-40 w-fit rounded-md border object-contain"
                    // Berkasnya dibaca gerbang lewat URL yang sama; kalau
                    // pratinjau ini gagal dimuat, gerbang juga akan gagal.
                    onError={(e) => (e.currentTarget.style.display = 'none')}
                />
            )}

            <p className="text-muted-foreground text-xs">
                {petunjuk ? `${petunjuk} ` : ''}Maksimal {MAKS_MB[kategori]} MB.
            </p>

            {galat && <p className="text-destructive text-xs">{galat}</p>}
        </div>
    );
}
