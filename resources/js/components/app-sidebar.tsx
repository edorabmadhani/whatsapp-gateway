import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type ItemMenu, type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { Activity, Bot, CalendarClock, History, LayoutGrid, Megaphone, MessageSquare, Plug, RefreshCw, Shield, SlidersHorizontal, Smartphone, UserCog, Users, UsersRound, type LucideIcon } from 'lucide-react';
import AppLogo from './app-logo';

/**
 * Menu TIDAK ditulis di sini.
 *
 * Daftar menu datang dari server (prop `menu`), hasil saring peran pengguna
 * memakai matriks yang sama dengan penjaga rute. Menaruh daftar tetap di sini
 * berarti dua sumber kebenaran yang cepat atau lambat berbeda — dan bedanya
 * selalu berupa menu yang tampil padahal rutenya ditolak, atau sebaliknya.
 *
 * Yang tersisa di sisi peramban hanyalah pemetaan nama ikon ke komponennya,
 * karena komponen React tidak bisa dikirim lewat JSON.
 */
const IKON: Record<string, LucideIcon> = {
    LayoutGrid,
    Smartphone,
    Users,
    Megaphone,
    MessageSquare,
    History,
    UsersRound,
    Shield,
    Bot,
    CalendarClock,
    RefreshCw,
    Plug,
    Activity,
    UserCog,
    SlidersHorizontal,
};

// Dua tautan bawaan starter kit ("Repository" & "Documentation" ke
// laravel/react-starter-kit) SUDAH DIBUANG. Keduanya bukan fitur: mereka
// membawa pengguna keluar aplikasi ke dokumentasi kerangka kerja, dan di
// sidebar operasional mereka terbaca seperti menu yang sah.

export function AppSidebar({ belumDibacaInbox = 0 }: { belumDibacaInbox?: number }) {
    const { menu } = usePage<SharedData>().props;

    const items: NavItem[] = (menu ?? []).map((m: ItemMenu) => ({
        title: m.judul,
        url: m.url,
        icon: IKON[m.ikon] ?? LayoutGrid,
        // Kalau lonceng berbunyi saat pengguna ada di halaman lain, dia perlu
        // tahu ke mana harus melihat.
        lencana: m.kunci === 'inbox' && belumDibacaInbox > 0 ? belumDibacaInbox : undefined,
    }));

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href="/dashboard" prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={items} />
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
