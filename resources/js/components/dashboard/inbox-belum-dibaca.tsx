import { Link } from '@inertiajs/react';
import { MessageSquare } from 'lucide-react';

import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { type Inbox, waktuRelatif } from './tipe';

export default function InboxBelumDibaca({ inbox }: { inbox: Inbox }) {
    return (
        <Card>
            <CardHeader className="pb-2">
                <CardTitle className="flex items-center justify-between text-base">
                    <span>Percakapan belum dibaca</span>
                    <Link href="/inbox" className="text-muted-foreground text-xs font-normal hover:underline">
                        Buka inbox
                    </Link>
                </CardTitle>
            </CardHeader>

            <CardContent>
                {inbox.percakapan === 0 ? (
                    <div className="flex flex-col items-center gap-2 py-6 text-center">
                        <MessageSquare className="text-muted-foreground h-8 w-8" />
                        <p className="text-muted-foreground text-sm">Semua chat sudah dibaca.</p>
                    </div>
                ) : (
                    <>
                        <p className="text-muted-foreground mb-3 text-sm">
                            {inbox.pesan.toLocaleString('id-ID')} pesan menunggu di{' '}
                            {inbox.percakapan.toLocaleString('id-ID')} percakapan.
                        </p>

                        <ul className="divide-border divide-y">
                            {inbox.terbaru.map((p) => (
                                <li key={p.id}>
                                    {/* Menuju thread yang bersangkutan, bukan
                                        cuma /inbox — inbox membuka percakapan
                                        lewat query `percakapan`. */}
                                    <Link
                                        href={`/inbox?percakapan=${p.id}`}
                                        className="hover:bg-muted/50 -mx-2 flex items-start gap-3 rounded-md px-2 py-2"
                                    >
                                        <div className="min-w-0 flex-1">
                                            <div className="flex items-baseline gap-2">
                                                <span className="truncate text-sm font-medium">
                                                    {p.nama ?? p.nomor}
                                                </span>
                                                {p.device && (
                                                    <span className="text-muted-foreground shrink-0 text-xs">
                                                        via {p.device}
                                                    </span>
                                                )}
                                            </div>
                                            {p.cuplikan && (
                                                <p className="text-muted-foreground truncate text-xs">{p.cuplikan}</p>
                                            )}
                                        </div>
                                        <div className="flex shrink-0 flex-col items-end gap-1">
                                            <Badge className="bg-primary text-primary-foreground border-0">
                                                {p.belum_dibaca}
                                            </Badge>
                                            <span className="text-muted-foreground text-[10px]">
                                                {waktuRelatif(p.pada)}
                                            </span>
                                        </div>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </CardContent>
        </Card>
    );
}
