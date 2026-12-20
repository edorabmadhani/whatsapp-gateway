import type { ReactNode } from 'react';

import { Card, CardContent } from '@/components/ui/card';
import { Table, TableBody, TableHead, TableHeader, TableRow } from '@/components/ui/table';

/**
 * Tabel sederhana panel: kepala kolom + baris (children = <TableRow>...).
 * Untuk tabel dengan paginasi/filter, halamannya yang mengatur; komponen ini
 * hanya membungkus gaya yang konsisten.
 */
export function TabelPanel({ kolom, children }: { kolom: string[]; children: ReactNode }) {
    return (
        <Card>
            <CardContent className="py-2">
                <Table>
                    <TableHeader>
                        <TableRow>
                            {kolom.map((k) => (
                                <TableHead key={k}>{k}</TableHead>
                            ))}
                        </TableRow>
                    </TableHeader>
                    <TableBody>{children}</TableBody>
                </Table>
            </CardContent>
        </Card>
    );
}
