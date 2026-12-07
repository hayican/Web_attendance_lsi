<script module lang="ts">
    export const layout = {
        breadcrumbs: [
            {
                title: 'Data Master & Toko',
                href: '/admin/master-data',
            },
        ],
    };
</script>

<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { SvelteURL } from 'svelte/reactivity';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import AppHead from '@/components/AppHead.svelte';
    import { readXsrfToken } from '@/lib/gpsClient';
    import CategoriesTab from './master-data/CategoriesTab.svelte';
    import HolidaysTab from './master-data/HolidaysTab.svelte';
    import OfficesTab from './master-data/OfficesTab.svelte';
    import OutletsTab from './master-data/OutletsTab.svelte';
    import {
        extractError,
        VALID_TABS,
        type JsonResponseData,
        type MasterDataProps,
        type TabKey,
    } from './master-data/shared';
    import ShiftsTab from './master-data/ShiftsTab.svelte';
    import UsersTab from './master-data/UsersTab.svelte';

    let {
        currentYear,
        activeHrCount,
        users,
        locations,
        shifts,
        patterns,
        holidays,
        categories,
        eligibleGantiHariOrigins = [],
        upcomingGantiHari = [],
    }: MasterDataProps = $props();

    const currentUserId = $derived(page.props.auth.user?.id ?? 0);
    const currentUserNik = $derived(
        (page.props.auth.user as { nik?: string } | undefined)?.nik?.toUpperCase() ?? '',
    );

    let activeTab = $state<TabKey>('users');
    let busy = $state(false);
    let errorMsg = $state<string | null>(null);
    let successMsg = $state<string | null>(null);
    let userSearch = $state('');
    let outletSearch = $state('');

    $effect(() => {
        const parsed = new SvelteURL(page.url, 'http://localhost');
        const tabParam = parsed.searchParams.get('tab');
        const qParam = parsed.searchParams.get('q');

        let resolvedTab: TabKey | null = null;
        if (tabParam && VALID_TABS.includes(tabParam as TabKey)) {
            resolvedTab = tabParam as TabKey;
            activeTab = resolvedTab;
        }

        if (qParam !== null) {
            const targetTab = resolvedTab ?? 'users';
            if (targetTab === 'users') {
                userSearch = qParam;
            } else if (targetTab === 'outlets') {
                outletSearch = qParam;
            }
        }
    });

    const offices = $derived(locations.filter((l) => l.type === 'OFFICE'));
    const outlets = $derived(locations.filter((l) => l.type === 'OUTLET'));
    const pendingNooCount = $derived(
        outlets.filter((o) => o.status === 'PENDING_VERIFICATION').length,
    );
    const activeOffices = $derived(offices.filter((o) => o.status === 'ACTIVE'));
    const activeShifts = $derived(shifts.filter((s) => s.is_active));
    const activePatterns = $derived(patterns.filter((p) => p.is_active));

    async function sendJson(
        url: string,
        method: 'POST' | 'PATCH' | 'DELETE',
        payload: unknown,
        okText: string | ((data: JsonResponseData) => string),
        onError?: (message: string) => void,
    ): Promise<boolean> {
        busy = true;
        if (!onError) errorMsg = null;
        successMsg = null;
        try {
            const res = await fetch(url, {
                method,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify(payload),
            });
            const data = (await res.json().catch(() => ({}))) as JsonResponseData;
            if (!res.ok) {
                const msg = extractError(data, 'Operasi gagal diproses.');
                if (onError) onError(msg);
                else errorMsg = msg;
                return false;
            }
            errorMsg = null;
            successMsg = typeof okText === 'function' ? okText(data) : okText;
            router.reload();
            return true;
        } catch {
            const msg = 'Koneksi bermasalah. Operasi gagal diproses.';
            if (onError) onError(msg);
            else errorMsg = msg;
            return false;
        } finally {
            busy = false;
        }
    }

    async function sendForm(
        url: string,
        formData: FormData,
        okText: string,
        onError?: (message: string) => void,
    ): Promise<boolean> {
        busy = true;
        if (!onError) errorMsg = null;
        successMsg = null;
        try {
            const res = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: formData,
            });
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
            };
            if (!res.ok) {
                const msg = extractError(data, 'Operasi gagal diproses.');
                if (onError) onError(msg);
                else errorMsg = msg;
                return false;
            }
            errorMsg = null;
            successMsg = okText;
            router.reload();
            return true;
        } catch {
            const msg = 'Koneksi bermasalah. Operasi gagal diproses.';
            if (onError) onError(msg);
            else errorMsg = msg;
            return false;
        } finally {
            busy = false;
        }
    }
</script>

<AppHead title="Master Data HR" />

<div class="space-y-5 p-6 text-foreground">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl leading-8 font-medium text-foreground">
                Master data HR &amp; operasional
            </h1>
            <p class="mt-1 text-xs text-muted-foreground">
                Kelola karyawan, pola jadwal &amp; jam shift, kantor cabang, outlet NOO, kategori aktivitas, dan hari libur.
            </p>
        </div>
        <div class="rounded-full border border-border bg-card px-3.5 py-1.5 text-xs text-muted-foreground">
            HR Admin aktif: <span class="font-medium tabular-nums text-foreground">{activeHrCount}</span>
        </div>
    </div>

    {#if activeHrCount < 2}
        <div
            class="flex items-center gap-2.5 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200"
        >
            <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
            <span>
                Perhatian: Baru terdapat {activeHrCount} HR Admin aktif. Minimal wajib 2 HR Admin aktif agar proses saling verifikasi berjalan.
            </span>
        </div>
    {/if}

    {#if errorMsg}
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
            {errorMsg}
        </div>
    {/if}
    {#if successMsg}
        <div class="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300">
            {successMsg}
        </div>
    {/if}

    <!-- Tabs -->
    <div class="flex flex-wrap gap-1.5 rounded-2xl border border-border bg-card p-2">
        {#each [
            { key: 'users', label: `Karyawan (${users.length})` },
            { key: 'shifts', label: `Pola & Jam Shift (${patterns.length}/${shifts.length})` },
            { key: 'offices', label: `Kantor (${offices.length})` },
            {
                key: 'outlets',
                label: `Outlet & NOO (${outlets.length})${pendingNooCount ? `, ${pendingNooCount} NOO` : ''}`,
            },
            { key: 'categories', label: `Kategori Aktivitas (${categories.length})` },
            { key: 'holidays', label: `Hari Libur (${holidays.length})` },
        ] as tab (tab.key)}
            <button
                type="button"
                class={`cursor-pointer rounded-full px-3.5 py-1.5 text-xs font-medium transition-colors ${
                    activeTab === tab.key
                        ? 'bg-primary text-white'
                        : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                }`}
                onclick={() => {
                    activeTab = tab.key as TabKey;
                }}
            >
                {tab.label}
            </button>
        {/each}
    </div>

    {#if activeTab === 'users'}
        <UsersTab
            {users}
            {offices}
            {activeOffices}
            {activeShifts}
            {activePatterns}
            {currentYear}
            {currentUserId}
            {currentUserNik}
            {eligibleGantiHariOrigins}
            {upcomingGantiHari}
            {busy}
            {sendJson}
            {sendForm}
            bind:search={userSearch}
        />
    {:else if activeTab === 'shifts'}
        <ShiftsTab {shifts} {patterns} {activeShifts} {busy} {sendJson} />
    {:else if activeTab === 'offices'}
        <OfficesTab {offices} {busy} {sendJson} />
    {:else if activeTab === 'outlets'}
        <OutletsTab {outlets} {busy} {sendJson} bind:search={outletSearch} />
    {:else if activeTab === 'categories'}
        <CategoriesTab {categories} {busy} {sendJson} />
    {:else if activeTab === 'holidays'}
        <HolidaysTab {holidays} {offices} {activeOffices} {busy} {sendJson} />
    {/if}
</div>
