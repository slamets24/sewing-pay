import { AppLogo } from '@/components/app-logo';
import { MobileBottomNav } from '@/components/mobile-bottom-nav';
import { FlashToaster } from '@/components/flash-toaster';
import { DisplaySettings } from '@/components/sewing/display-settings';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetTrigger } from '@/components/ui/sheet';
import { Navigation, type NavItem } from '@/lib/navigation';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { LogOut, Menu } from 'lucide-react';
import { useLayoutEffect, useMemo, useRef, type ReactNode } from 'react';

type AppLayoutProps = {
    title: string;
    /** Judul pendek untuk layar HP; bawaannya sama dengan title. */
    shortTitle?: string;
    children: ReactNode;
};

let memorySidebarScrollTop = 0;
const STORAGE_KEY = 'sweing-pay:sidebar-scroll';

/** Shell for every signed-in page: gradient sidebar on desktop, top bar + bottom tab bar on phones. */
export default function AppLayout({ title, shortTitle, children }: AppLayoutProps) {
    const page = usePage<SharedData>();
    const user = page.props.auth.user!;
    const navigation = useMemo(() => Navigation.forAbilities(user.abilities ?? []), [user.abilities]);
    const logout = () => router.post(route('logout'));

    const navRef = useRef<HTMLElement>(null);

    const onNavScroll = (e: React.UIEvent<HTMLElement>) => {
        const top = e.currentTarget.scrollTop;
        memorySidebarScrollTop = top;
        try {
            sessionStorage.setItem(STORAGE_KEY, String(top));
        } catch {}
    };

    useLayoutEffect(() => {
        const restoreScroll = () => {
            if (!navRef.current) return;
            let targetScroll = memorySidebarScrollTop;
            if (targetScroll === 0) {
                try {
                    const saved = sessionStorage.getItem(STORAGE_KEY);
                    if (saved !== null) {
                        targetScroll = Number(saved);
                        memorySidebarScrollTop = targetScroll;
                    }
                } catch {}
            }

            if (targetScroll > 0) {
                navRef.current.scrollTop = targetScroll;
            }

            const activeEl = navRef.current.querySelector<HTMLElement>('[aria-current="page"]');
            if (activeEl) {
                const navRect = navRef.current.getBoundingClientRect();
                const activeRect = activeEl.getBoundingClientRect();
                if (activeRect.top < navRect.top || activeRect.bottom > navRect.bottom) {
                    activeEl.scrollIntoView({ block: 'nearest' });
                    memorySidebarScrollTop = navRef.current.scrollTop;
                    try {
                        sessionStorage.setItem(STORAGE_KEY, String(navRef.current.scrollTop));
                    } catch {}
                }
            }
        };

        restoreScroll();
        const frameId = requestAnimationFrame(restoreScroll);
        return () => cancelAnimationFrame(frameId);
    }, [page.url]);

    return (
        <div className="min-h-screen overflow-x-clip bg-background lg:grid lg:grid-cols-[16.5rem_minmax(0,1fr)] lg:gap-0">
            <Head title={title} />

            <aside className="sticky top-0 hidden h-screen flex-col border-r border-border bg-card px-3.5 py-4 lg:flex">
                <Link href={route(user.home_route)} className="mb-4 px-1">
                    <AppLogo subtitle="Divisi jahit & gudang" variant="default" />
                </Link>
                <nav
                    ref={navRef}
                    onScroll={onNavScroll}
                    className="no-scrollbar flex flex-1 flex-col gap-4 overflow-y-auto pr-0.5"
                    aria-label="Menu utama"
                >
                    <NavGroups navigation={navigation} />
                </nav>
                <UserBox name={user.name} roleLabel={user.role_label} onLogout={logout} />
            </aside>

            <div className="flex min-w-0 flex-col lg:py-3 lg:pr-3">
                <header className="sticky top-0 z-30 border-b border-border bg-card text-foreground shadow-xs lg:top-3 lg:rounded-xl lg:border">
                    <div className="flex h-14 items-center gap-3 px-4 sm:px-6 lg:h-16">
                        <Link href={route(user.home_route)} className="lg:hidden" aria-label="Ke beranda">
                            <AppLogoMark />
                        </Link>
                        <h1 className="min-w-0 flex-1 truncate text-xl font-bold tracking-tight lg:text-2xl">
                            {shortTitle ? (
                                <>
                                    <span className="sm:hidden">{shortTitle}</span>
                                    <span className="hidden sm:inline">{title}</span>
                                </>
                            ) : (
                                title
                            )}
                        </h1>
                        <DisplaySettings />
                        <MobileMenu navigation={navigation} name={user.name} roleLabel={user.role_label} onLogout={logout} />
                    </div>
                </header>

                <main
                    className={cn(
                        'mx-auto w-full max-w-6xl flex-1 px-4 py-5 sm:px-6 lg:px-8 lg:py-8',
                        navigation.bottomBar.length > 0 ? 'pb-28 lg:pb-10' : 'pb-10',
                    )}
                >
                    {children}
                </main>
            </div>

            {navigation.bottomBar.length > 0 && <MobileBottomNav items={navigation.bottomBar} />}
            <FlashToaster />
        </div>
    );
}

function AppLogoMark() {
    return (
        <span className="flex size-9 items-center justify-center rounded-lg overflow-hidden border border-border/80 bg-white p-0.5 shadow-xs">
            <img src="/images/azflow-icon-192.png" alt="OPSEW" className="size-full object-contain" />
        </span>
    );
}

function NavGroups({ navigation, onNavigate }: { navigation: Navigation; onNavigate?: () => void }) {
    return (
        <div className="flex flex-col gap-3.5">
            {navigation.topItem && (
                <div className="flex flex-col">
                    <SideLink item={navigation.topItem} onNavigate={onNavigate} />
                </div>
            )}
            {navigation.groups.map((group) => (
                <div key={group.label} className="flex flex-col gap-0.5">
                    <p className="px-2.5 text-[10.5px] font-bold tracking-wider text-muted-foreground/75 uppercase mb-1">
                        {group.label}
                    </p>
                    {group.items.map((item) => (
                        <SideLink key={item.routeName} item={item} onNavigate={onNavigate} />
                    ))}
                </div>
            ))}
        </div>
    );
}

function SideLink({ item, onNavigate }: { item: NavItem; onNavigate?: () => void }) {
    const active = Navigation.isActive(item);
    const Icon = item.icon;

    return (
        <Link
            href={route(item.routeName)}
            onClick={onNavigate}
            aria-current={active ? 'page' : undefined}
            className={cn(
                'relative flex min-h-9 items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-sm font-medium transition-colors',
                active
                    ? 'bg-primary/10 text-primary font-bold shadow-2xs before:absolute before:left-0 before:top-2 before:bottom-2 before:w-1 before:rounded-r-full before:bg-primary'
                    : 'text-muted-foreground hover:bg-muted/60 hover:text-foreground',
            )}
        >
            <Icon className={cn('size-4.5 shrink-0', active ? 'text-primary' : 'text-muted-foreground')} strokeWidth={active ? 2.25 : 1.75} />
            <span className="truncate">{item.label}</span>
        </Link>
    );
}

function UserBox({ name, roleLabel, onLogout }: { name: string; roleLabel: string; onLogout: () => void }) {
    return (
        <div className="mt-auto border-t border-border pt-3">
            <div className="flex items-center gap-2.5 rounded-lg border border-border/80 bg-muted/30 p-2">
                <div className="flex size-8 shrink-0 items-center justify-center rounded-md bg-primary/10 text-xs font-bold text-primary">
                    {name.charAt(0).toUpperCase()}
                </div>
                <div className="min-w-0 flex-1">
                    <p className="truncate text-xs font-semibold text-foreground leading-tight">{name}</p>
                    <p className="truncate text-[10px] text-muted-foreground mt-0.5">{roleLabel}</p>
                </div>
                <Button variant="ghost" size="icon" className="size-8 text-muted-foreground hover:bg-muted hover:text-foreground" onClick={onLogout} aria-label="Keluar">
                    <LogOut className="size-4" strokeWidth={1.75} />
                </Button>
            </div>
        </div>
    );
}

function MobileMenu({ navigation, name, roleLabel, onLogout }: { navigation: Navigation; name: string; roleLabel: string; onLogout: () => void }) {
    return (
        <Sheet>
            <SheetTrigger asChild>
                <Button variant="ghost" size="icon" className="lg:hidden" aria-label="Buka menu">
                    <Menu className="size-6" strokeWidth={1.75} />
                </Button>
            </SheetTrigger>
            <SheetContent side="right" className="w-[min(20rem,85vw)] max-w-none gap-0 border-l border-border bg-card p-0 text-foreground sm:max-w-none">
                <SheetHeader className="min-w-0 py-5 pr-14 pl-5">
                    <SheetTitle>
                        <AppLogo subtitle="Divisi jahit & gudang" variant="default" />
                    </SheetTitle>
                </SheetHeader>
                <nav className="no-scrollbar flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto px-4 py-2" aria-label="Menu">
                    <NavGroups navigation={navigation} />
                </nav>
                <div className="px-4 pb-5">
                    <UserBox name={name} roleLabel={roleLabel} onLogout={onLogout} />
                </div>
            </SheetContent>
        </Sheet>
    );
}

