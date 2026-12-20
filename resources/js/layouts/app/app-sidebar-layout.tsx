import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { usePantauInbox } from '@/hooks/use-pantau-inbox';
import { type BreadcrumbItem } from '@/types';

export default function AppSidebarLayout({ children, breadcrumbs = [] }: { children: React.ReactNode; breadcrumbs?: BreadcrumbItem[] }) {
    // Dipasang di layout, bukan di halaman Inbox — supaya lonceng tetap berbunyi
    // saat pengguna sedang membuka halaman lain.
    const { belumDibaca } = usePantauInbox();

    return (
        <AppShell variant="sidebar">
            <AppSidebar belumDibacaInbox={belumDibaca} />
            <AppContent variant="sidebar">
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                {children}
            </AppContent>
        </AppShell>
    );
}
