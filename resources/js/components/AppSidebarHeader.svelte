<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import CalendarCheck from '@lucide/svelte/icons/calendar-check';
    import CalendarDays from '@lucide/svelte/icons/calendar-days';
    import Clock from '@lucide/svelte/icons/clock';
    import Compass from '@lucide/svelte/icons/compass';
    import CornerDownLeft from '@lucide/svelte/icons/corner-down-left';
    import LoaderCircle from '@lucide/svelte/icons/loader-circle';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import Search from '@lucide/svelte/icons/search';
    import Tag from '@lucide/svelte/icons/tag';
    import Users from '@lucide/svelte/icons/users';
    import X from '@lucide/svelte/icons/x';
    import Breadcrumbs from '@/components/Breadcrumbs.svelte';
    import { SidebarTrigger } from '@/components/ui/sidebar';
    import type { BreadcrumbItem } from '@/types';

    let {
        breadcrumbs = [],
    }: {
        breadcrumbs?: BreadcrumbItem[];
    } = $props();

    type BadgeTone = 'neutral' | 'primary' | 'success' | 'warning' | 'danger';

    type ResultBadge = {
        label: string;
        tone?: BadgeTone;
        mono?: boolean;
    };

    type SearchGroupKey =
        | 'menus'
        | 'users'
        | 'locations'
        | 'shifts'
        | 'holidays'
        | 'categories'
        | 'leaves';

    type SearchResultItem = {
        id: string;
        group: SearchGroupKey;
        title: string;
        subtitle?: string;
        badges: ResultBadge[];
        href: string;
    };

    type StaticMenuItem = {
        id: string;
        title: string;
        section: 'Monitoring' | 'Master Data' | 'Pribadi & Audit';
        href: string;
        keywords: string;
    };

    type RawSearchItem = {
        id?: number | string;
        href?: string;
        title?: string;
        label?: string;
        name?: string;
        description?: string;
        subtitle?: string;
        badge?: string;
        nik?: string;
        user_nik?: string;
        user_name?: string;
        employee_name?: string;
        email?: string;
        role?: string;
        organization?: string | null;
        job_position?: string | null;
        code?: string | null;
        type?: string;
        leave_type?: string;
        holiday_type?: string;
        kind?: string;
        address?: string | null;
        start_time?: string | null;
        end_time?: string | null;
        holiday_date?: string;
        date?: string;
        start_date?: string;
        end_date?: string;
        date_range?: string;
        location_name?: string | null;
        status?: string;
        is_active?: boolean;
        exempt_short_duration?: boolean;
    };

    type SearchApiResponse = {
        query?: string;
        results?: {
            users?: RawSearchItem[];
            locations?: RawSearchItem[];
            shifts?: RawSearchItem[];
            holidays?: RawSearchItem[];
            categories?: RawSearchItem[];
            leaves?: RawSearchItem[];
        };
    };

    const STATIC_HR_MENUS: readonly StaticMenuItem[] = [
        // Monitoring
        {
            id: 'menu-dashboard',
            title: 'Dashboard Rekap',
            section: 'Monitoring',
            href: '/admin/dashboard',
            keywords: 'dashboard rekap kehadiran monitoring laporan export ekspor',
        },
        {
            id: 'menu-leaves',
            title: 'Persetujuan Cuti & Izin',
            section: 'Monitoring',
            href: '/admin/leaves',
            keywords: 'persetujuan cuti izin leave approval pengajuan sakit',
        },
        // Master Data
        {
            id: 'menu-master-users',
            title: 'Data Karyawan',
            section: 'Master Data',
            href: '/admin/master-data?tab=users',
            keywords: 'master data karyawan user pegawai nik akun saldo cuti staff',
        },
        {
            id: 'menu-master-shifts',
            title: 'Master Shift & Pola',
            section: 'Master Data',
            href: '/admin/master-data?tab=shifts',
            keywords: 'master shift pola jadwal jam kerja pattern',
        },
        {
            id: 'menu-master-offices',
            title: 'Lokasi Kantor',
            section: 'Master Data',
            href: '/admin/master-data?tab=offices',
            keywords: 'lokasi kantor office geofence gps cabang',
        },
        {
            id: 'menu-master-outlets',
            title: 'Daftar Toko & NOO',
            section: 'Master Data',
            href: '/admin/master-data?tab=outlets',
            keywords: 'daftar toko outlet noo sales kunjungan verifikasi',
        },
        {
            id: 'menu-master-categories',
            title: 'Kategori Aktivitas',
            section: 'Master Data',
            href: '/admin/master-data?tab=categories',
            keywords: 'kategori aktivitas sales kunjungan',
        },
        {
            id: 'menu-master-holidays',
            title: 'Hari Libur & Cuti Bersama',
            section: 'Master Data',
            href: '/admin/master-data?tab=holidays',
            keywords: 'hari libur holiday cuti bersama tanggal merah nasional',
        },
        {
            id: 'menu-export-mapping',
            title: 'Mapping Kode Ekspor',
            section: 'Master Data',
            href: '/admin/export-mapping',
            keywords: 'mapping kode ekspor export talenta payroll',
        },
        // Pribadi & Audit
        {
            id: 'menu-absen-saya',
            title: 'Absen Saya',
            section: 'Pribadi & Audit',
            href: '/admin/absen-saya',
            keywords: 'absen saya clock in clock out kehadiran pribadi',
        },
        {
            id: 'menu-riwayat-absensi',
            title: 'Riwayat Absensi',
            section: 'Pribadi & Audit',
            href: '/attendance/history',
            keywords: 'riwayat absensi history log kehadiran catatan',
        },
        {
            id: 'menu-pengajuan-saya',
            title: 'Pengajuan Saya',
            section: 'Pribadi & Audit',
            href: '/admin/pengajuan-saya',
            keywords: 'pengajuan saya cuti izin pribadi',
        },
        {
            id: 'menu-audit-logs',
            title: 'Riwayat Audit',
            section: 'Pribadi & Audit',
            href: '/admin/audit-logs',
            keywords: 'riwayat audit log aktivitas sistem jejak',
        },
        {
            id: 'menu-profil-saya',
            title: 'Profil Saya',
            section: 'Pribadi & Audit',
            href: '/settings/profile',
            keywords: 'profil saya profile pengaturan akun nama email',
        },
        {
            id: 'menu-keamanan-akun',
            title: 'Keamanan Akun',
            section: 'Pribadi & Audit',
            href: '/settings/security',
            keywords: 'keamanan akun security password kata sandi sandi',
        },
    ];

    const GROUP_META: Record<SearchGroupKey, { label: string; icon: typeof Compass }> = {
        menus: { label: 'Menu HR', icon: Compass },
        users: { label: 'Karyawan', icon: Users },
        locations: { label: 'Kantor & Toko', icon: MapPin },
        shifts: { label: 'Shift & Pola', icon: Clock },
        holidays: { label: 'Hari Libur', icon: CalendarDays },
        categories: { label: 'Kategori Aktivitas', icon: Tag },
        leaves: { label: 'Pengajuan Cuti/Izin', icon: CalendarCheck },
    };

    const GROUP_ORDER: readonly SearchGroupKey[] = [
        'menus',
        'users',
        'locations',
        'shifts',
        'holidays',
        'categories',
        'leaves',
    ];

    const LISTBOX_ID = 'hr-global-search-listbox';

    let searchQuery = $state('');
    let isOpen = $state(false);
    let isLoading = $state(false);
    let activeIndex = $state(0);
    let liveResults = $state<Record<Exclude<SearchGroupKey, 'menus'>, SearchResultItem[]>>({
        users: [],
        locations: [],
        shifts: [],
        holidays: [],
        categories: [],
        leaves: [],
    });

    let containerEl = $state<HTMLDivElement | null>(null);
    let inputEl = $state<HTMLInputElement | null>(null);
    let listboxEl = $state<HTMLDivElement | null>(null);

    function formatRoleBadge(role: string): ResultBadge {
        switch (role.toUpperCase()) {
            case 'HR_ADMIN':
                return { label: 'HR Admin', tone: 'primary' };
            case 'EMPLOYEE_SALES':
                return { label: 'Sales', tone: 'warning' };
            case 'EMPLOYEE_OFFICE':
                return { label: 'Office', tone: 'neutral' };
            default:
                return { label: role, tone: 'neutral' };
        }
    }

    function formatStatusBadge(status: string): ResultBadge {
        switch (status.toUpperCase()) {
            case 'ACTIVE':
            case 'APPROVED':
                return {
                    label: status.toUpperCase() === 'APPROVED' ? 'Disetujui' : 'Aktif',
                    tone: 'success',
                };
            case 'PENDING':
            case 'PENDING_VERIFICATION':
                return {
                    label:
                        status.toUpperCase() === 'PENDING_VERIFICATION'
                            ? 'Menunggu NOO'
                            : 'Menunggu',
                    tone: 'warning',
                };
            case 'REJECTED':
            case 'CANCELLED':
            case 'INACTIVE':
                return {
                    label:
                        status.toUpperCase() === 'REJECTED'
                            ? 'Ditolak'
                            : status.toUpperCase() === 'CANCELLED'
                              ? 'Dibatalkan'
                              : 'Nonaktif',
                    tone: 'danger',
                };
            default:
                return { label: status, tone: 'neutral' };
        }
    }

    function formatActiveBadge(isActive: boolean): ResultBadge {
        return isActive
            ? { label: 'Aktif', tone: 'success' }
            : { label: 'Nonaktif', tone: 'danger' };
    }

    function normalizeUsers(items: RawSearchItem[] | undefined): SearchResultItem[] {
        return (items ?? [])
            .filter((item): item is RawSearchItem & { href: string } => Boolean(item.href))
            .map((item, idx) => {
                const badges: ResultBadge[] = [];
                if (item.nik) {
                    badges.push({ label: item.nik, tone: 'neutral', mono: true });
                }
                if (item.role) {
                    badges.push(formatRoleBadge(item.role));
                }
                if (item.status) {
                    badges.push(formatStatusBadge(item.status));
                } else if (typeof item.is_active === 'boolean') {
                    badges.push(formatActiveBadge(item.is_active));
                } else if (item.badge) {
                    badges.push({ label: item.badge, tone: 'neutral' });
                }

                const subtitleParts = [item.subtitle, item.organization, item.job_position, item.email]
                    .filter((part): part is string => Boolean(part && part.trim() !== ''))
                    .filter((part, i, arr) => arr.indexOf(part) === i);

                return {
                    id: `user-${item.id ?? idx}`,
                    group: 'users',
                    title: item.name ?? item.title ?? item.label ?? 'Karyawan',
                    subtitle: subtitleParts.slice(0, 2).join(' · ') || undefined,
                    badges,
                    href: item.href,
                };
            });
    }

    function normalizeLocations(items: RawSearchItem[] | undefined): SearchResultItem[] {
        return (items ?? [])
            .filter((item): item is RawSearchItem & { href: string } => Boolean(item.href))
            .map((item, idx) => {
                const badges: ResultBadge[] = [];
                if (item.code) {
                    badges.push({ label: item.code, tone: 'neutral', mono: true });
                }
                if (item.type) {
                    const upper = item.type.toUpperCase();
                    badges.push({
                        label: upper === 'OFFICE' ? 'Kantor' : upper === 'OUTLET' ? 'Toko' : item.type,
                        tone: upper === 'OFFICE' ? 'primary' : 'neutral',
                    });
                }
                if (item.status) {
                    badges.push(formatStatusBadge(item.status));
                } else if (item.badge) {
                    badges.push({ label: item.badge, tone: 'neutral' });
                }

                return {
                    id: `location-${item.id ?? idx}`,
                    group: 'locations',
                    title: item.name ?? item.title ?? item.label ?? 'Lokasi',
                    subtitle: item.subtitle ?? item.address ?? undefined,
                    badges,
                    href: item.href,
                };
            });
    }

    function normalizeShifts(items: RawSearchItem[] | undefined): SearchResultItem[] {
        return (items ?? [])
            .filter((item): item is RawSearchItem & { href: string } => Boolean(item.href))
            .map((item, idx) => {
                const badges: ResultBadge[] = [];
                if (item.code) {
                    badges.push({ label: item.code, tone: 'neutral', mono: true });
                }
                const kind = item.kind ?? item.type;
                if (kind) {
                    badges.push({
                        label: kind.toLowerCase() === 'pattern' ? 'Pola' : kind,
                        tone: 'primary',
                    });
                }
                if (item.status) {
                    badges.push(formatStatusBadge(item.status));
                } else if (typeof item.is_active === 'boolean') {
                    badges.push(formatActiveBadge(item.is_active));
                } else if (item.badge) {
                    badges.push({ label: item.badge, tone: 'neutral' });
                }

                const timeRange =
                    item.start_time && item.end_time
                        ? `${item.start_time.slice(0, 5)}–${item.end_time.slice(0, 5)}`
                        : undefined;

                return {
                    id: `shift-${item.id ?? idx}`,
                    group: 'shifts',
                    title: item.name ?? item.title ?? item.label ?? 'Shift',
                    subtitle: item.subtitle ?? timeRange,
                    badges,
                    href: item.href,
                };
            });
    }

    function normalizeHolidays(items: RawSearchItem[] | undefined): SearchResultItem[] {
        return (items ?? [])
            .filter((item): item is RawSearchItem & { href: string } => Boolean(item.href))
            .map((item, idx) => {
                const badges: ResultBadge[] = [];
                const dateLabel = item.holiday_date ?? item.date;
                if (dateLabel) {
                    badges.push({ label: dateLabel, tone: 'neutral', mono: true });
                }
                const hType = item.holiday_type ?? item.type;
                if (hType) {
                    const upper = hType.toUpperCase();
                    badges.push({
                        label:
                            upper === 'NATIONAL'
                                ? 'Nasional'
                                : upper === 'COLLECTIVE_LEAVE'
                                  ? 'Cuti Bersama'
                                  : upper === 'LOCAL'
                                    ? 'Lokal'
                                    : hType,
                        tone: upper === 'COLLECTIVE_LEAVE' ? 'warning' : 'primary',
                    });
                } else if (item.badge) {
                    badges.push({ label: item.badge, tone: 'neutral' });
                }

                return {
                    id: `holiday-${item.id ?? idx}`,
                    group: 'holidays',
                    title: item.description ?? item.name ?? item.title ?? item.label ?? 'Hari Libur',
                    subtitle: item.subtitle ?? item.location_name ?? undefined,
                    badges,
                    href: item.href,
                };
            });
    }

    function normalizeCategories(items: RawSearchItem[] | undefined): SearchResultItem[] {
        return (items ?? [])
            .filter((item): item is RawSearchItem & { href: string } => Boolean(item.href))
            .map((item, idx) => {
                const badges: ResultBadge[] = [];
                if (item.exempt_short_duration) {
                    badges.push({ label: 'Bebas Durasi Singkat', tone: 'primary' });
                }
                if (item.status) {
                    badges.push(formatStatusBadge(item.status));
                } else if (typeof item.is_active === 'boolean') {
                    badges.push(formatActiveBadge(item.is_active));
                } else if (item.badge) {
                    badges.push({ label: item.badge, tone: 'neutral' });
                }

                return {
                    id: `category-${item.id ?? idx}`,
                    group: 'categories',
                    title: item.name ?? item.title ?? item.label ?? 'Kategori',
                    subtitle: item.subtitle ?? undefined,
                    badges,
                    href: item.href,
                };
            });
    }

    function normalizeLeaves(items: RawSearchItem[] | undefined): SearchResultItem[] {
        return (items ?? [])
            .filter((item): item is RawSearchItem & { href: string } => Boolean(item.href))
            .map((item, idx) => {
                const badges: ResultBadge[] = [];
                const nik = item.user_nik ?? item.nik;
                if (nik) {
                    badges.push({ label: nik, tone: 'neutral', mono: true });
                }
                const lType = item.leave_type ?? item.type;
                if (lType) {
                    badges.push({ label: lType, tone: 'primary' });
                }
                if (item.status) {
                    badges.push(formatStatusBadge(item.status));
                } else if (item.badge) {
                    badges.push({ label: item.badge, tone: 'neutral' });
                }

                const dateRange =
                    item.date_range ??
                    (item.start_date && item.end_date
                        ? item.start_date === item.end_date
                            ? item.start_date
                            : `${item.start_date} s/d ${item.end_date}`
                        : item.start_date);

                return {
                    id: `leave-${item.id ?? idx}`,
                    group: 'leaves',
                    title:
                        item.title ??
                        item.user_name ??
                        item.employee_name ??
                        item.name ??
                        item.label ??
                        'Pengajuan Cuti/Izin',
                    subtitle: item.subtitle ?? dateRange ?? undefined,
                    badges,
                    href: item.href,
                };
            });
    }

    const trimmedQuery = $derived(searchQuery.trim());

    const filteredMenus = $derived.by<SearchResultItem[]>(() => {
        const q = trimmedQuery.toLowerCase();
        const matched = q
            ? STATIC_HR_MENUS.filter(
                  (menu) =>
                      menu.title.toLowerCase().includes(q) ||
                      menu.section.toLowerCase().includes(q) ||
                      menu.keywords.includes(q) ||
                      menu.href.toLowerCase().includes(q),
              )
            : STATIC_HR_MENUS;

        return matched.map((menu) => ({
            id: menu.id,
            group: 'menus',
            title: menu.title,
            subtitle: menu.section,
            badges: [],
            href: menu.href,
        }));
    });

    const groupedResults = $derived.by(() => {
        const byGroup: Record<SearchGroupKey, SearchResultItem[]> = {
            menus: filteredMenus,
            users: liveResults.users,
            locations: liveResults.locations,
            shifts: liveResults.shifts,
            holidays: liveResults.holidays,
            categories: liveResults.categories,
            leaves: liveResults.leaves,
        };

        let runningIndex = 0;
        return GROUP_ORDER.map((key) => {
            const items = byGroup[key].map((item) => ({
                item,
                flatIndex: runningIndex++,
            }));
            return {
                key,
                label: GROUP_META[key].label,
                icon: GROUP_META[key].icon,
                items,
            };
        }).filter((group) => group.items.length > 0);
    });

    const flatItems = $derived(
        groupedResults.flatMap((group) => group.items.map((entry) => entry.item)),
    );

    const activeOptionId = $derived(
        isOpen && flatItems[activeIndex] ? `hr-search-opt-${flatItems[activeIndex].id}` : undefined,
    );

    // Reset active highlight when result set changes
    $effect(() => {
        const count = flatItems.length;
        if (count === 0) {
            activeIndex = -1;
        } else if (activeIndex < 0 || activeIndex >= count) {
            activeIndex = 0;
        }
    });

    // Keep keyboard-selected item scrolled into view
    $effect(() => {
        if (!isOpen || activeIndex < 0 || !listboxEl) {
            return;
        }
        const activeEl = listboxEl.querySelector<HTMLElement>(`[data-flat-index="${activeIndex}"]`);
        activeEl?.scrollIntoView({ block: 'nearest' });
    });

    // Debounced (~200ms) live search to GET /admin/search?q=<encoded>
    $effect(() => {
        const q = trimmedQuery;
        if (q.length < 2) {
            liveResults = {
                users: [],
                locations: [],
                shifts: [],
                holidays: [],
                categories: [],
                leaves: [],
            };
            isLoading = false;
            return;
        }

        const controller = new AbortController();
        isLoading = true;

        const timer = setTimeout(async () => {
            try {
                const response = await fetch(`/admin/search?q=${encodeURIComponent(q)}`, {
                    method: 'GET',
                    headers: {
                        Accept: 'application/json',
                    },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });

                if (!response.ok) {
                    if (!controller.signal.aborted) {
                        liveResults = {
                            users: [],
                            locations: [],
                            shifts: [],
                            holidays: [],
                            categories: [],
                            leaves: [],
                        };
                    }
                    return;
                }

                const data = (await response.json()) as SearchApiResponse;
                if (controller.signal.aborted) {
                    return;
                }

                liveResults = {
                    users: normalizeUsers(data.results?.users),
                    locations: normalizeLocations(data.results?.locations),
                    shifts: normalizeShifts(data.results?.shifts),
                    holidays: normalizeHolidays(data.results?.holidays),
                    categories: normalizeCategories(data.results?.categories),
                    leaves: normalizeLeaves(data.results?.leaves),
                };
                activeIndex = 0;
            } catch (error) {
                if (error instanceof DOMException && error.name === 'AbortError') {
                    return;
                }
                liveResults = {
                    users: [],
                    locations: [],
                    shifts: [],
                    holidays: [],
                    categories: [],
                    leaves: [],
                };
            } finally {
                if (!controller.signal.aborted) {
                    isLoading = false;
                }
            }
        }, 200);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    });

    function navigateTo(href: string): void {
        isOpen = false;
        searchQuery = '';
        inputEl?.blur();
        router.visit(href);
    }

    function handleInputKeydown(event: KeyboardEvent): void {
        if (event.key === 'Escape') {
            event.preventDefault();
            isOpen = false;
            inputEl?.blur();
            return;
        }

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            if (!isOpen) {
                isOpen = true;
                activeIndex = flatItems.length > 0 ? 0 : -1;
                return;
            }
            if (flatItems.length > 0) {
                activeIndex = (activeIndex + 1) % flatItems.length;
            }
            return;
        }

        if (event.key === 'ArrowUp') {
            event.preventDefault();
            if (!isOpen) {
                isOpen = true;
                activeIndex = flatItems.length > 0 ? flatItems.length - 1 : -1;
                return;
            }
            if (flatItems.length > 0) {
                activeIndex = (activeIndex - 1 + flatItems.length) % flatItems.length;
            }
            return;
        }

        if (event.key === 'Enter' && isOpen && activeIndex >= 0 && flatItems[activeIndex]) {
            event.preventDefault();
            navigateTo(flatItems[activeIndex].href);
        }
    }

    function handleWindowKeydown(event: KeyboardEvent): void {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            inputEl?.focus();
            inputEl?.select();
            isOpen = true;
        }
    }

    function handleWindowClick(event: MouseEvent): void {
        if (!isOpen || !containerEl) {
            return;
        }
        if (event.target instanceof Node && !containerEl.contains(event.target)) {
            isOpen = false;
        }
    }

    function badgeClasses(tone: BadgeTone = 'neutral', mono = false): string {
        const base =
            'inline-flex shrink-0 items-center rounded-md border px-1.5 py-0.5 text-[11px] font-medium leading-none';
        const toneMap: Record<BadgeTone, string> = {
            neutral: 'border-border bg-muted/80 text-muted-foreground',
            primary: 'border-primary/25 bg-primary/10 text-primary',
            success: 'border-success/30 bg-success/10 text-success',
            warning: 'border-warning/35 bg-warning/15 text-[#8a5d00]',
            danger: 'border-danger/30 bg-danger/10 text-danger',
        };
        return `${base} ${toneMap[tone]}${mono ? ' tabular-nums' : ''}`;
    }
</script>

<svelte:window onkeydown={handleWindowKeydown} onclick={handleWindowClick} />

<header
    class="flex h-16 shrink-0 items-center justify-between gap-3 border-b border-sidebar-border/70 px-6 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 md:px-4"
>
    <div class="flex min-w-0 items-center gap-2">
        <SidebarTrigger class="-ml-1 shrink-0" />
        {#if breadcrumbs && breadcrumbs.length > 0}
            <div class="min-w-0 truncate">
                <Breadcrumbs {breadcrumbs} />
            </div>
        {/if}
    </div>

    <div bind:this={containerEl} class="relative ml-auto w-full max-w-md min-w-0">
        <div
            class="flex h-9 items-center gap-2 rounded-xl border border-border bg-muted/55 px-3 transition-colors focus-within:border-primary/60 focus-within:bg-card focus-within:ring-2 focus-within:ring-primary/15"
        >
            {#if isLoading}
                <LoaderCircle class="size-4 shrink-0 animate-spin text-primary" />
            {:else}
                <Search class="size-4 shrink-0 text-muted-foreground" />
            {/if}

            <input
                bind:this={inputEl}
                bind:value={searchQuery}
                type="text"
                role="combobox"
                aria-expanded={isOpen}
                aria-controls={LISTBOX_ID}
                aria-activedescendant={activeOptionId}
                aria-autocomplete="list"
                aria-label="Pencarian global HR"
                autocomplete="off"
                placeholder="Cari menu, karyawan (NIK/nama), toko, shift, libur..."
                onfocus={() => {
                    isOpen = true;
                }}
                oninput={() => {
                    isOpen = true;
                    activeIndex = 0;
                }}
                onkeydown={handleInputKeydown}
                class="h-full w-full min-w-0 bg-transparent text-sm text-foreground placeholder:text-muted-foreground/85 focus:outline-none"
            />

            {#if searchQuery.length > 0}
                <button
                    type="button"
                    aria-label="Hapus pencarian"
                    onclick={() => {
                        searchQuery = '';
                        activeIndex = 0;
                        inputEl?.focus();
                    }}
                    class="inline-flex size-5 shrink-0 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                >
                    <X class="size-3.5" />
                </button>
            {:else}
                <kbd
                    class="hidden shrink-0 rounded-md border border-border bg-card px-1.5 py-0.5 text-[10px] font-medium text-muted-foreground sm:inline-block"
                >
                    Ctrl K
                </kbd>
            {/if}
        </div>

        {#if isOpen}
            <div
                id={LISTBOX_ID}
                role="listbox"
                aria-label="Hasil pencarian HR"
                class="animate-pop-in absolute top-[calc(100%+0.5rem)] right-0 z-50 w-[min(92vw,31rem)] overflow-hidden rounded-2xl border border-border bg-popover text-popover-foreground shadow-xl shadow-black/10"
            >
                <div
                    bind:this={listboxEl}
                    class="max-h-[min(70vh,28rem)] overflow-y-auto overscroll-contain p-1.5"
                >
                    {#if groupedResults.length > 0}
                        {#each groupedResults as group, groupIdx (group.key)}
                            {@const GroupIcon = group.icon}
                            <div class={groupIdx > 0 ? 'mt-1.5 border-t border-border/70 pt-1.5' : ''}>
                                <div
                                    class="flex items-center justify-between px-2.5 py-1 text-xs font-semibold text-muted-foreground"
                                >
                                    <span class="inline-flex items-center gap-1.5">
                                        <GroupIcon class="size-3.5 text-primary/80" />
                                        <span>{group.label}</span>
                                    </span>
                                    <span class="tabular-nums text-[11px] font-normal text-muted-foreground/80">
                                        {group.items.length}
                                    </span>
                                </div>

                                <div class="space-y-0.5">
                                    {#each group.items as entry (entry.item.id)}
                                        {@const isActive = entry.flatIndex === activeIndex}
                                        <button
                                            id={`hr-search-opt-${entry.item.id}`}
                                            type="button"
                                            role="option"
                                            aria-selected={isActive}
                                            data-flat-index={entry.flatIndex}
                                            onmousedown={(e) => e.preventDefault()}
                                            onmouseenter={() => {
                                                activeIndex = entry.flatIndex;
                                            }}
                                            onclick={() => navigateTo(entry.item.href)}
                                            class="relative flex w-full items-center justify-between gap-2.5 rounded-xl px-2.5 py-2 text-left transition-colors {isActive
                                                ? 'bg-primary/10 text-foreground'
                                                : 'text-foreground hover:bg-muted/70'}"
                                        >
                                            {#if isActive}
                                                <span
                                                    aria-hidden="true"
                                                    class="absolute top-2 bottom-2 left-0 w-0.5 rounded-full bg-primary"
                                                ></span>
                                            {/if}

                                            <div class="min-w-0 flex-1">
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <span class="truncate text-sm font-medium text-foreground">
                                                        {entry.item.title}
                                                    </span>
                                                    {#each entry.item.badges as badge, bIdx (`${entry.item.id}-b-${bIdx}`)}
                                                        <span class={badgeClasses(badge.tone, badge.mono)}>
                                                            {badge.label}
                                                        </span>
                                                    {/each}
                                                </div>
                                                {#if entry.item.subtitle}
                                                    <p class="mt-0.5 truncate text-xs text-muted-foreground">
                                                        {entry.item.subtitle}
                                                    </p>
                                                {/if}
                                            </div>

                                            {#if isActive}
                                                <CornerDownLeft class="size-3.5 shrink-0 text-primary" />
                                            {/if}
                                        </button>
                                    {/each}
                                </div>
                            </div>
                        {/each}

                        {#if isLoading}
                            <div
                                class="mt-1.5 flex items-center gap-2 border-t border-border/70 px-3 py-2 text-xs text-muted-foreground"
                            >
                                <LoaderCircle class="size-3.5 animate-spin text-primary" />
                                <span>Mencari data karyawan, lokasi, shift, dan pengajuan...</span>
                            </div>
                        {/if}
                    {:else if isLoading}
                        <div class="flex items-center justify-center gap-2 px-4 py-8 text-sm text-muted-foreground">
                            <LoaderCircle class="size-4 animate-spin text-primary" />
                            <span>Mencari "{trimmedQuery}"...</span>
                        </div>
                    {:else}
                        <div class="px-4 py-7 text-center">
                            <p class="text-sm font-medium text-foreground">
                                Tidak ada hasil untuk "{trimmedQuery}"
                            </p>
                            <p class="mt-1 text-xs text-muted-foreground">
                                {#if trimmedQuery.length < 2}
                                    Ketik minimal 2 karakter untuk mencari karyawan, toko, shift, hari libur, atau pengajuan.
                                {:else}
                                    Coba cari dengan NIK, nama karyawan, kode toko, nama shift, atau nama menu HR.
                                {/if}
                            </p>
                        </div>
                    {/if}
                </div>

                <div
                    class="flex items-center justify-between border-t border-border/80 bg-muted/35 px-3 py-1.5 text-[11px] text-muted-foreground"
                >
                    <div class="flex items-center gap-3">
                        <span class="inline-flex items-center gap-1">
                            <kbd class="rounded border border-border bg-card px-1 py-0.5 text-[10px]">↑↓</kbd>
                            <span>Navigasi</span>
                        </span>
                        <span class="inline-flex items-center gap-1">
                            <kbd class="rounded border border-border bg-card px-1 py-0.5 text-[10px]">Enter</kbd>
                            <span>Buka</span>
                        </span>
                        <span class="inline-flex items-center gap-1">
                            <kbd class="rounded border border-border bg-card px-1 py-0.5 text-[10px]">Esc</kbd>
                            <span>Tutup</span>
                        </span>
                    </div>
                    {#if trimmedQuery.length === 1}
                        <span class="text-[10px] text-muted-foreground/80">Min. 2 karakter untuk live search</span>
                    {/if}
                </div>
            </div>
        {/if}
    </div>
</header>
