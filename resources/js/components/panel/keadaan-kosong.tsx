/** Keadaan kosong jujur: katakan apa yang belum ada dan kenapa, jangan pura-pura. */
export function KeadaanKosong({ judul, keterangan }: { judul: string; keterangan?: string }) {
    return (
        <div className="rounded-lg border border-dashed p-8 text-center">
            <p className="font-medium">{judul}</p>
            {keterangan && <p className="text-muted-foreground mt-1 text-sm">{keterangan}</p>}
        </div>
    );
}
