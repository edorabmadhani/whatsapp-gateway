import { LucideIcon } from 'lucide-react';

export interface Auth {
    user: User;
    peran: Peran | null;
}

export type Peran = 'pemilik' | 'admin' | 'operator' | 'agen' | 'penaut';

/** Izin aksi berbahaya di dalam area; lihat App\Enums\Aksi. */
export type Aksi = 'nomor_kelola';

/** Satu menu sidebar. Dibangkitkan server dari peran; lihat App\Enums\Area. */
export interface ItemMenu {
    kunci: string;
    judul: string;
    url: string;
    ikon: string;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavGroup {
    title: string;
    items: NavItem[];
}

export interface NavItem {
    title: string;
    url: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
    /** Angka kecil di kanan menu, mis. jumlah pesan belum dibaca. */
    lencana?: number;
}

export interface SharedData {
    name: string;
    quote: { message: string; author: string };
    auth: Auth;
    menu: ItemMenu[];
    izin: Aksi[];
    [key: string]: unknown;
}

export interface User {
    id: number;
    name: string;
    email: string;
    peran: Peran;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    [key: string]: unknown; // This allows for additional properties...
}
