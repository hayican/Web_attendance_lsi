<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import CalendarCheck from '@lucide/svelte/icons/calendar-check';
    import ClipboardList from '@lucide/svelte/icons/clipboard-list';
    import Clock from '@lucide/svelte/icons/clock';
    import Database from '@lucide/svelte/icons/database';
    import FileCheck from '@lucide/svelte/icons/file-check';
    import History from '@lucide/svelte/icons/history';
    import LayoutDashboard from '@lucide/svelte/icons/layout-dashboard';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import Search from '@lucide/svelte/icons/search';
    import Shield from '@lucide/svelte/icons/shield';
    import User from '@lucide/svelte/icons/user';
    import { onMount, tick, type Component } from 'svelte';
    import Breadcrumbs from '@/components/Breadcrumbs.svelte';
    import { SidebarTrigger } from '@/components/ui/sidebar';
    import type { BreadcrumbItem } from '@/types';

    let {
        breadcrumbs = [],
    }: {
        breadcrumbs?: BreadcrumbItem[];
    } = $props();

    type CommandItem = {
        title: string;
        group: string;
        keywords: string;
        href: string;
        icon: Component;
    };

    const commands: CommandItem[] = [
        {
            title: 'Dashboard Rekap',
            group: 'Monitoring',
            keywords: 'dashboard rekap kehadiran harian ekspor antrean review',
            href: '/admin/dashboard',
            icon: LayoutDashboard,
        },
        {
            title: 'Persetujuan Cuti & Izin',
            group: 'Monitoring',
            keywords: 'cuti izin sakit dinas luar approval persetujuan skd',
            href: '/admin/leaves',
            icon: CalendarCheck,
        },
        {
            title: 'Data Master & Toko',
            group: 'Master Data',
            keywords: 'karyawan user shift pola jadwal kantor cabang outlet toko noo hari libur ganti hari',
            href: '/admin/master-data',
            icon: Database,
        },
        {
            title: 'Mapping Kode',
            group: 'Master Data',
            keywords: 'mapping kode ekspor csv excel',
            href: '/admin/export-mapping',
            icon: FileCheck,
        },
        {
            title: 'Absen Saya',
            group: 'Pribadi & Audit',
            keywords: 'absen clock in clock out selfie gps pribadi',
            href: '/admin/absen-saya',
            icon: MapPin,
        },
        {
            title: 'Riwayat Absensi',
            group: 'Pribadi & Audit',
            keywords: 'riwayat histori absen bulanan 30 hari',
            href: '/attendance/history',
            icon: Clock,
        },
        {
            title: 'Pengajuan Saya',
            group: 'Pribadi & Audit',
            keywords: 'pengajuan cuti izin sakit dinas pribadi saldo cuti',
            href: '/admin/pengajuan-saya',
            icon: ClipboardList,
        },
        {
            title: 'Riwayat Audit',
            group: 'Pribadi & Audit',
            keywords: 'audit log hash jejak perubahan',
            href: '/admin/audit-logs',
            icon: History,
        },
        {
            title: 'Profil Saya',
            group: 'Akun',
            keywords: 'profil akun info karyawan nik cabang',
            href: '/settings/profile',
            icon: User,
        },
        {
            title: 'Keamanan Akun (Ganti Password)',
            group: 'Akun',
            keywords: 'password sandi keamanan ubah reset',
            href: '/settings/security',
            icon: Shield,
        },
    ];

    let open = $state(false);
    let query = $state('');
    let activeIndex = $state(0);
    let inputEl = $state<HTMLInputElement | null>(null);

    const filtered = $derived.by(() => {
        const q = query.trim().toLowerCase();
        if (!q) {
            return commands;
        }
        return commands.filter(
            (item) =>
                item.title.toLowerCase().includes(q) ||
                item.group.toLowerCase().includes(q) ||
                item.keywords.includes(q),
        );
    });

    $effect(() => {
        if (activeIndex >= filtered.length) {
            activeIndex = 0;
        }
    });

    async function openPalette() {
        open = true;
        query = '';
        activeIndex = 0;
        await tick();
        inputEl?.focus();
    }

    function closePalette() {
        open = false;
        query = '';
    }

    function selectItem(item: CommandItem) {
        closePalette();
        router.visit(item.href);
    }

    function handleInputKeydown(event: KeyboardEvent) {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            if (filtered.length > 0) {
                activeIndex = (activeIndex + 1) % filtered.length;
            }
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            if (filtered.length > 0) {
                activeIndex = (activeIndex - 1 + filtered.length) % filtered.length;
            }
        } else if (event.key === 'Enter') {
            event.preventDefault();
            const target = filtered[activeIndex];
            if (target) {
                selectItem(target);
            }
        } else if (event.key === 'Escape') {
            event.preventDefault();
            closePalette();
        }
    }

    onMount(() => {
        const onKeydown = (event: KeyboardEvent) => {
            if (
                (event.ctrlKey || event.metaKey) &&
                (event.key.toLowerCase() === 'p' || event.key.toLowerCase() === 'k')
            ) {
                event.preventDefault();
                if (open) {
                    closePalette();
                } else {
                    void openPalette();
                }
            }
        };

        window.addEventListener('keydown', onKeydown);
        return () => window.removeEventListener('keydown', onKeydown);
    });
</script>

<header
    class="flex h-16 shrink-0 items-center justify-between gap-3 border-b border-border/70 bg-background px-6 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 md:px-6"
>
    <div class="flex min-w-0 items-center gap-2">
        <SidebarTrigger class="-ml-1" />
        {#if breadcrumbs && breadcrumbs.length > 0}
            <Breadcrumbs {breadcrumbs} />
        {/if}
    </div>

    <button
        type="button"
        class="flex h-9 w-52 cursor-pointer items-center justify-between gap-2 rounded-full border border-border bg-white px-3.5 text-xs text-muted-foreground transition-colors hover:border-primary/40 hover:text-foreground sm:w-64"
        onclick={openPalette}
        aria-label="Cari halaman atau menu (Ctrl+P)"
    >
        <span class="flex min-w-0 items-center gap-2">
            <Search class="size-3.5 shrink-0" strokeWidth={1.5} />
            <span class="truncate">Cari menu…</span>
        </span>
        <kbd
            class="hidden shrink-0 rounded-md border border-border bg-background px-1.5 py-0.5 text-[10px] font-medium text-muted-foreground sm:inline-block"
        >
            Ctrl P
        </kbd>
    </button>
</header>

{#if open}
    <div
        class="fixed inset-0 z-50 flex items-start justify-center bg-black/40 px-4 pt-[12vh]"
        role="dialog"
        aria-modal="true"
        aria-label="Pencarian cepat"
    >
        <button
            type="button"
            class="fixed inset-0 cursor-default"
            aria-label="Tutup pencarian cepat"
            onclick={closePalette}
        ></button>

        <div
            class="relative z-10 w-full max-w-lg overflow-hidden rounded-2xl border border-border bg-white shadow-xl"
        >
            <div class="flex items-center gap-2.5 border-b border-border px-4">
                <Search class="size-4 shrink-0 text-muted-foreground" strokeWidth={1.5} />
                <input
                    bind:this={inputEl}
                    bind:value={query}
                    type="text"
                    placeholder="Ketik nama halaman atau fitur (mis. cuti, toko, shift)…"
                    class="h-12 w-full bg-transparent text-sm text-foreground placeholder:text-muted-foreground focus:outline-none"
                    onkeydown={handleInputKeydown}
                />
                <kbd
                    class="shrink-0 rounded-md border border-border bg-background px-1.5 py-0.5 text-[10px] font-medium text-muted-foreground"
                >
                    Esc
                </kbd>
            </div>

            <div class="max-h-80 overflow-y-auto p-2">
                {#if filtered.length === 0}
                    <p class="py-8 text-center text-xs text-muted-foreground">
                        Menu tidak ditemukan untuk "{query}".
                    </p>
                {:else}
                    {#each filtered as item, idx (item.href)}
                        {@const isActive = idx === activeIndex}
                        <button
                            type="button"
                            class="flex w-full cursor-pointer items-center justify-between gap-3 rounded-xl px-3 py-2.5 text-left transition-colors {isActive
                                ? 'bg-primary text-white'
                                : 'text-foreground hover:bg-background'}"
                            onmouseenter={() => {
                                activeIndex = idx;
                            }}
                            onclick={() => selectItem(item)}
                        >
                            <span class="flex min-w-0 items-center gap-3">
                                <span
                                    class="flex size-8 shrink-0 items-center justify-center rounded-lg {isActive
                                        ? 'bg-white/15 text-white'
                                        : 'bg-muted text-muted-foreground'}"
                                >
                                    <item.icon class="size-4" strokeWidth={1.5} />
                                </span>
                                <span class="truncate text-sm font-medium">
                                    {item.title}
                                </span>
                            </span>
                            <span
                                class="shrink-0 text-[11px] {isActive
                                    ? 'text-white/80'
                                    : 'text-muted-foreground'}"
                            >
                                {item.group}
                            </span>
                        </button>
                    {/each}
                {/if}
            </div>

            <div
                class="flex items-center justify-between border-t border-border bg-background px-4 py-2 text-[11px] text-muted-foreground"
            >
                <span>Gunakan ↑ ↓ untuk memilih, Enter untuk buka</span>
                <span>Ctrl+P / Ctrl+K</span>
            </div>
        </div>
    </div>
{/if}
