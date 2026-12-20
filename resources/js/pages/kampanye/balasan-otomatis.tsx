import { router } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowDown, LoaderCircle, Plus, Trash2 } from 'lucide-react';

import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';

interface Skrip {
    id?: number;
    urutan?: number;
    isi: string;
    aktif: boolean;
}

/**
 * Penyunting corong balasan otomatis.
 *
 * Urutannya bermakna: langkah 1 dikirim saat penerima MEMBALAS pesan kampanye,
 * langkah 2 saat dia membalas lagi, dan seterusnya. Pemicunya jumlah balasan,
 * bukan isi pesannya — jadi tidak perlu menebak kata kunci.
 */
export default function BalasanOtomatis({
    kampanyeId,
    awal,
    jumlahMembalas,
}: {
    kampanyeId: number;
    awal: Skrip[];
    jumlahMembalas: number;
}) {
    // Tipe useForm Inertia tidak menangani array objek bersarang, jadi daftar
    // langkah dikelola dengan state biasa dan dikirim lewat router.post.
    const [balasan, setBalasan] = useState<Skrip[]>(
        awal.map((b) => ({ isi: b.isi, aktif: b.aktif })),
    );
    const [processing, setProcessing] = useState(false);

    const ubah = (i: number, bagian: Partial<Skrip>) =>
        setBalasan((d) => d.map((b, j) => (j === i ? { ...b, ...bagian } : b)));

    const simpan = () => {
        setProcessing(true);
        router.post(`/kampanye/${kampanyeId}/balasan`, { balasan } as never, {
            preserveScroll: true,
            onFinish: () => setProcessing(false),
        });
    };

    return (
        <Card>
            <CardContent className="flex flex-col gap-4 py-4">
                <div>
                    <div className="font-medium">Balasan otomatis bertingkat</div>
                    <p className="text-muted-foreground mt-1 text-xs leading-relaxed">
                        Dikirim berdasarkan <b>balasan ke berapa</b> dari penerima, bukan isi pesannya. Tiap orang
                        berjalan di langkahnya sendiri. Kalau langkahnya habis, percakapan diteruskan ke Inbox untuk
                        dibalas manual.
                    </p>
                    {jumlahMembalas > 0 && (
                        <p className="text-muted-foreground mt-1 text-xs">
                            {jumlahMembalas} penerima sudah pernah membalas.
                        </p>
                    )}
                </div>

                <div className="flex flex-col gap-3">
                    <div className="bg-muted/50 text-muted-foreground rounded-md border border-dashed p-3 text-xs">
                        Langkah 0 — pesan kampanye (sudah diatur di atas)
                    </div>

                    {balasan.map((b, i) => (
                        <div key={i}>
                            <div className="text-muted-foreground mb-1 flex items-center gap-1 text-xs">
                                <ArrowDown className="h-3 w-3" />
                                kalau dia membalas {i === 0 ? '' : `untuk ke-${i + 1} kali`}
                            </div>
                            <div className="rounded-lg border p-3">
                                <div className="mb-2 flex items-center justify-between">
                                    <span className="text-sm font-medium">Balasan {i + 1}</span>
                                    <div className="flex items-center gap-3">
                                        <label className="flex cursor-pointer items-center gap-1.5 text-xs">
                                            <Checkbox
                                                checked={b.aktif}
                                                onCheckedChange={(v) => ubah(i, { aktif: v === true })}
                                            />
                                            aktif
                                        </label>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            className="text-destructive h-7 w-7 p-0"
                                            onClick={() =>
                                                setBalasan(balasan.filter((_, j) => j !== i))
                                            }
                                        >
                                            <Trash2 className="h-3.5 w-3.5" />
                                        </Button>
                                    </div>
                                </div>
                                <textarea
                                    value={b.isi}
                                    onChange={(e) => ubah(i, { isi: e.target.value })}
                                    rows={3}
                                    className="border-input bg-background focus-visible:ring-ring w-full rounded-md border p-2 text-sm focus-visible:ring-1 focus-visible:outline-none"
                                    placeholder={
                                        i === 0
                                            ? '{Terima kasih|Makasih} {nama}, ini detail lengkapnya…'
                                            : 'Mau saya kirimkan brosurnya?'
                                    }
                                />
                            </div>
                        </div>
                    ))}

                    {balasan.length < 10 && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => setBalasan([...balasan, { isi: '', aktif: true }])}
                        >
                            <Plus className="h-4 w-4" />
                            Tambah langkah
                        </Button>
                    )}
                </div>

                <div className="flex justify-end">
                    <Button
                        onClick={simpan}
                        disabled={processing || balasan.some((b) => b.isi.trim() === '')}
                    >
                        {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                        Simpan skrip
                    </Button>
                </div>
            </CardContent>
        </Card>
    );
}
