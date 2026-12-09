<script module lang="ts">
    export const layout = {
        breadcrumbs: [
            {
                title: 'Rekap Harian',
                href: '/admin/rekap-harian',
            },
        ],
    };
</script>

<script lang="ts">
    import { Link, page, router } from '@inertiajs/svelte';
    import { onDestroy, untrack } from 'svelte';
    import { SvelteURL } from 'svelte/reactivity';
    import ExternalLink from '@lucide/svelte/icons/external-link';
    import Search from '@lucide/svelte/icons/search';
    import X from '@lucide/svelte/icons/x';
    import AttendanceDetailModal, {
        fetchRecapDetail,
        verificationLabel,
        type AttendanceDetailItem,
    } from '@/components/admin/AttendanceDetailModal.svelte';
    import AppHead from '@/components/AppHead.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';

    type RecapRow = {
        user_id: number;
        nik: string;
        name: string;
        role: string;
        branch: string;
        shift: string;
        clock_in: string | null;
        clock_out: string | null;
        late_minutes: number;
        attendance_status: string;
        verification_status: string;
        flags: string[];
        source: string;
    };

    type DailyVisitRow = {
        id: number;
        user_id: number;
        nik: string;
        name: string;
        branch: string | null;
        outlet_name: string;
        outlet_code: string | null;
        activity_category: string | null;
        activity_categories?: string[];
        visit_in: string | null;
        visit_out: string | null;
        visit_status: string;
        is_within_radius: boolean;
        radius_label: string;
        distance_m: number | null;
        visit_in_notes: string | null;
        visit_out_notes: string | null;
    };

    type VisitDetailData = DailyVisitRow & {
        activity_categories?: string[];
        visit_date: string;
        visit_in_at: string | null;
        visit_out_at: string | null;
        visit_in_photo_url: string | null;
        visit_out_photo_url: string | null;
        visit_in_lat: number | null;
        visit_in_lng: number | null;
        visit_out_lat: number | null;
        visit_out_lng: number | null;
        outlet_address: string | null;
        outlet_radius_m: number | null;
        cancel_reason: string | null;
        cancelled_at: string | null;
    };

    type RecapTab = 'clock' | 'visit';

    let {
        selectedDate,
        todayDate,
        dailyRecap,
        dailyVisits = [],
    }: {
        selectedDate: string;
        todayDate: string;
        dailyRecap: RecapRow[];
        dailyVisits?: DailyVisitRow[];
    } = $props();

    let activeTab = $state<RecapTab>('clock');

    // Clock filters
    let filterDate = $derived(selectedDate);
    let filterBranch = $state('');
    let filterRole = $state('');
    let filterStatus = $state('');
    let filterFlag = $state('');
    let filterSource = $state('');

    // Visit filters
    let visitSearch = $state('');
    let visitBranchFilter = $state('');
    let visitCategoryFilter = $state('');
    let visitRadiusFilter = $state<'' | 'in' | 'out'>('');
    let visitStatusFilter = $state('');

    $effect(() => {
        const parsed = new SvelteURL(page.url, 'http://localhost');
        const tabParam = parsed.searchParams.get('tab');
        if (tabParam === 'visit' || tabParam === 'clock') {
            untrack(() => {
                activeTab = tabParam;
            });
        }
    });

    function switchTab(nextTab: RecapTab) {
        activeTab = nextTab;
        if (typeof window !== 'undefined') {
            const url = new SvelteURL(window.location.href);
            url.searchParams.set('tab', nextTab);
            window.history.replaceState(window.history.state, '', url.toString());
        }
    }

    const branches = $derived(
        Array.from(new Set(dailyRecap.map((r) => r.branch))).sort(),
    );

    const visitBranches = $derived(
        Array.from(
            new Set(
                dailyVisits
                    .map((v) => v.branch)
                    .filter((b): b is string => Boolean(b)),
            ),
        ).sort(),
    );

    function visitCategoriesOf(row: {
        activity_categories?: string[];
        activity_category?: string | null;
    }): string[] {
        if (Array.isArray(row.activity_categories)) {
            return row.activity_categories.filter(
                (part) => part !== '' && part !== '-',
            );
        }
        if (row.activity_category && row.activity_category !== '-') {
            return [row.activity_category];
        }
        return [];
    }

    const visitCategories = $derived(
        Array.from(
            new Set(dailyVisits.flatMap((v) => visitCategoriesOf(v))),
        ).sort(),
    );

    const filteredRecap = $derived(
        dailyRecap.filter((r) => {
            if (filterBranch && r.branch !== filterBranch) return false;
            if (filterRole && r.role !== filterRole) return false;
            if (filterStatus && !r.attendance_status.includes(filterStatus))
                return false;
            if (filterFlag && !(r.flags ?? []).includes(filterFlag))
                return false;
            if (filterSource && r.source !== filterSource) return false;
            return true;
        }),
    );

    const filteredVisits = $derived(
        dailyVisits.filter((v) => {
            if (visitBranchFilter && v.branch !== visitBranchFilter) return false;
            if (
                visitCategoryFilter &&
                !visitCategoriesOf(v).includes(visitCategoryFilter)
            ) {
                return false;
            }
            if (visitRadiusFilter === 'in' && !v.is_within_radius) return false;
            if (visitRadiusFilter === 'out' && v.is_within_radius) return false;
            if (visitStatusFilter && v.visit_status !== visitStatusFilter)
                return false;
            if (visitSearch.trim()) {
                const q = visitSearch.trim().toLowerCase();
                if (
                    !v.name.toLowerCase().includes(q) &&
                    !v.nik.toLowerCase().includes(q) &&
                    !v.outlet_name.toLowerCase().includes(q) &&
                    !(v.outlet_code ?? '').toLowerCase().includes(q)
                ) {
                    return false;
                }
            }
            return true;
        }),
    );

    const badgeBase =
        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium border whitespace-nowrap';

    function statusBadgeClass(status: string): string {
        if (
            status === 'Hadir' ||
            status === 'AUTO_APPROVED' ||
            status === 'APPROVED'
        ) {
            return `${badgeBase} border-[#77b93f]/40 bg-[#F1F8EA] text-[#4A7D1E] dark:border-[#77b93f]/40 dark:bg-[#77b93f]/15 dark:text-[#77b93f]`;
        }
        if (
            status === 'MANUAL_HR' ||
            status === 'PARTIALLY_CANCELLED'
        ) {
            return `${badgeBase} border-[#00aaba]/35 bg-[#E6F6F8] text-[#006E7A] dark:border-[#00aaba]/40 dark:bg-[#00aaba]/15 dark:text-[#00aaba]`;
        }
        if (status.startsWith('Alpa') || status === 'REJECTED') {
            return `${badgeBase} text-red-700 bg-red-50 border-red-200 dark:text-red-300 dark:bg-red-950/50 dark:border-red-800/60`;
        }
        if (
            status === 'Terlambat' ||
            status.startsWith('Belum Absen') ||
            status === 'PENDING_REVIEW'
        ) {
            return `${badgeBase} border-[#f49201]/40 bg-[#FEF4E6] text-[#995800] dark:border-[#f49201]/40 dark:bg-[#f49201]/15 dark:text-[#f49201]`;
        }
        return `${badgeBase} border-border bg-muted text-secondary dark:text-[#A89A8B]`;
    }

    function visitStatusBadgeClass(status: string): string {
        if (status === 'COMPLETED') {
            return `${badgeBase} border-[#77b93f]/40 bg-[#F1F8EA] text-[#4A7D1E] dark:border-[#77b93f]/40 dark:bg-[#77b93f]/15 dark:text-[#77b93f]`;
        }
        if (status === 'CANCELLED') {
            return `${badgeBase} text-red-700 bg-red-50 border-red-200 dark:text-red-300 dark:bg-red-950/50 dark:border-red-800/60`;
        }
        return `${badgeBase} border-[#f49201]/40 bg-[#FEF4E6] text-[#995800] dark:border-[#f49201]/40 dark:bg-[#f49201]/15 dark:text-[#f49201]`;
    }

    function visitStatusLabel(status: string): string {
        if (status === 'IN_PROGRESS') return 'Berlangsung';
        if (status === 'COMPLETED') return 'Selesai';
        if (status === 'AUTO_CLOSED') return 'Ditutup otomatis';
        if (status === 'CANCELLED') return 'Dibatalkan';
        return status;
    }

    function radiusBadgeClass(isWithin: boolean): string {
        if (isWithin) {
            return `${badgeBase} border-[#77b93f]/40 bg-[#F1F8EA] text-[#4A7D1E] dark:border-[#77b93f]/40 dark:bg-[#77b93f]/15 dark:text-[#77b93f]`;
        }
        return `${badgeBase} border-[#f49201]/40 bg-[#FEF4E6] text-[#995800] dark:border-[#f49201]/40 dark:bg-[#f49201]/15 dark:text-[#f49201]`;
    }

    function mapsUrl(lat: number | null, lng: number | null): string | null {
        if (lat === null || lng === null) return null;
        return `https://www.google.com/maps?q=${lat},${lng}`;
    }

    function formatIsoDateTime(value: string | null): string {
        if (!value) return '—';
        const d = new Date(value);
        if (Number.isNaN(d.getTime())) return value;
        return new Intl.DateTimeFormat('id-ID', {
            dateStyle: 'medium',
            timeStyle: 'short',
        }).format(d);
    }

    function applyDateFilter() {
        if (filterDate && filterDate !== selectedDate) {
            router.get('/admin/rekap-harian', {
                date: filterDate,
                tab: activeTab,
            });
        }
    }

    let detailItem = $state<AttendanceDetailItem | null>(null);
    let detailLoading = $state(false);
    let detailNotFound = $state<string | null>(null);
    let detailError = $state<string | null>(null);
    let detailSubject = $state<string | null>(null);
    let detailController: AbortController | null = null;

    function closeDetailModal() {
        detailController?.abort();
        detailController = null;
        detailLoading = false;
        detailItem = null;
        detailNotFound = null;
        detailError = null;
        detailSubject = null;
    }

    async function openRecapDetail(row: RecapRow) {
        detailController?.abort();
        const controller = new AbortController();
        detailController = controller;

        detailItem = null;
        detailNotFound = null;
        detailError = null;
        detailSubject = `${row.nik} — ${row.name} (${selectedDate})`;
        detailLoading = true;

        try {
            const result = await fetchRecapDetail(
                row.user_id,
                selectedDate,
                controller.signal,
            );
            if (controller.signal.aborted) return;

            if (result.status === 'found') {
                detailItem = result.item;
            } else if (result.status === 'not_found') {
                detailNotFound = result.message;
            } else {
                detailError = result.message;
            }
        } catch (err) {
            if ((err as { name?: string })?.name === 'AbortError') return;
            detailError = 'Gagal memuat detail absensi.';
        } finally {
            if (detailController === controller) {
                detailLoading = false;
            }
        }
    }

    let visitDetailOpen = $state(false);
    let visitDetailLoading = $state(false);
    let visitDetailError = $state<string | null>(null);
    let visitDetailSubject = $state<string | null>(null);
    let visitDetail = $state<VisitDetailData | null>(null);
    let visitDetailController: AbortController | null = null;

    function closeVisitDetailModal() {
        visitDetailController?.abort();
        visitDetailController = null;
        visitDetailOpen = false;
        visitDetailLoading = false;
        visitDetailError = null;
        visitDetailSubject = null;
        visitDetail = null;
    }

    async function openVisitDetail(row: DailyVisitRow) {
        visitDetailController?.abort();
        const controller = new AbortController();
        visitDetailController = controller;

        visitDetail = null;
        visitDetailError = null;
        visitDetailSubject = `${row.nik} — ${row.name} · ${row.outlet_name}`;
        visitDetailLoading = true;
        visitDetailOpen = true;

        try {
            const res = await fetch(`/admin/recap/visit-detail/${row.id}`, {
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                },
                signal: controller.signal,
            });
            if (controller.signal.aborted) return;

            const data = (await res.json().catch(() => ({}))) as VisitDetailData & {
                message?: string;
            };

            if (!res.ok) {
                visitDetailError =
                    data.message ?? 'Gagal memuat detail kunjungan.';
                return;
            }

            visitDetail = data;
        } catch (err) {
            if ((err as { name?: string })?.name === 'AbortError') return;
            visitDetailError = 'Koneksi bermasalah. Gagal memuat detail kunjungan.';
        } finally {
            if (visitDetailController === controller) {
                visitDetailLoading = false;
            }
        }
    }

    onDestroy(() => {
        detailController?.abort();
        visitDetailController?.abort();
    });
</script>

<AppHead title="Rekap Harian" />

<div class="flex flex-1 flex-col gap-5 p-6 text-foreground">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl leading-8 font-medium text-foreground">
                Rekap kehadiran &amp; kunjungan harian
            </h1>
            <p class="mt-1.5 text-xs text-muted-foreground">
                Periode: <span class="tabular-nums">{selectedDate}</span> ·
                {#if activeTab === 'clock'}
                    Menampilkan {filteredRecap.length} dari {dailyRecap.length} karyawan
                {:else}
                    Menampilkan {filteredVisits.length} dari {dailyVisits.length} kunjungan
                {/if}
            </p>
        </div>
        <Link
            href={`/admin/dashboard?date=${selectedDate}`}
            class="inline-flex h-10 items-center rounded-[10px] border border-border bg-card px-4 text-xs font-medium text-foreground transition-colors hover:border-primary/40"
        >
            Kembali ke dashboard
        </Link>
    </div>

    <!-- Tabs -->
    <div class="flex flex-wrap gap-1.5 rounded-2xl border border-border bg-card p-2">
        <button
            type="button"
            class={`cursor-pointer rounded-full px-4 py-1.5 text-xs font-medium transition-colors ${
                activeTab === 'clock'
                    ? 'bg-primary text-primary-foreground'
                    : 'text-muted-foreground hover:bg-muted hover:text-foreground'
            }`}
            onclick={() => switchTab('clock')}
        >
            Kehadiran (Clock) · {dailyRecap.length}
        </button>
        <button
            type="button"
            class={`cursor-pointer rounded-full px-4 py-1.5 text-xs font-medium transition-colors ${
                activeTab === 'visit'
                    ? 'bg-primary text-primary-foreground'
                    : 'text-muted-foreground hover:bg-muted hover:text-foreground'
            }`}
            onclick={() => switchTab('visit')}
        >
            Kunjungan (Visit) · {dailyVisits.length}
        </button>
    </div>

    {#if activeTab === 'clock'}
        <section class="rounded-2xl border border-border bg-card">
        <div class="space-y-3 border-b border-border p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs font-medium text-foreground">Filter rekap</p>
                {#if filterBranch || filterRole || filterStatus || filterFlag || filterSource}
                    <button
                        type="button"
                        class="cursor-pointer text-xs font-medium text-primary underline-offset-2 hover:underline"
                        onclick={() => {
                            filterBranch = '';
                            filterRole = '';
                            filterStatus = '';
                            filterFlag = '';
                            filterSource = '';
                        }}
                    >
                        Reset filter
                    </button>
                {/if}
            </div>

            <div class="flex flex-wrap items-end gap-2.5">
                <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                    <span>Tanggal rekap</span>
                    <Input
                        type="date"
                        bind:value={filterDate}
                        max={todayDate}
                        onchange={applyDateFilter}
                        class="h-9 w-40 rounded-[10px] bg-background text-xs tabular-nums"
                    />
                </label>
                <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                    <span>Cabang</span>
                    <select
                        bind:value={filterBranch}
                        class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                    >
                        <option value="">Semua cabang</option>
                        {#each branches as b (b)}
                            <option value={b}>{b}</option>
                        {/each}
                    </select>
                </label>
                <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                    <span>Peran</span>
                    <select
                        bind:value={filterRole}
                        class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                    >
                        <option value="">Semua peran</option>
                        <option value="EMPLOYEE">Karyawan</option>
                        <option value="HR_ADMIN">HR Admin</option>
                    </select>
                </label>
                <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                    <span>Status</span>
                    <select
                        bind:value={filterStatus}
                        class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                    >
                        <option value="">Semua status</option>
                        <option value="Hadir">Hadir</option>
                        <option value="Terlambat">Terlambat</option>
                        <option value="Belum Absen">Belum Absen</option>
                        <option value="Alpa">Alpa</option>
                        <option value="Cuti">Cuti</option>
                        <option value="Izin">Izin</option>
                        <option value="Sakit">Sakit</option>
                        <option value="Libur">Libur</option>
                    </select>
                </label>
                <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                    <span>Anomali</span>
                    <select
                        bind:value={filterFlag}
                        class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                    >
                        <option value="">Semua catatan anomali</option>
                        <option value="OUT_OF_RADIUS">Di luar radius</option>
                        <option value="UNCERTAIN_ACCURACY">Akurasi GPS meragukan</option>
                        <option value="LOW_ACCURACY">Sinyal GPS lemah</option>
                        <option value="SHARED_DEVICE">Perangkat dipakai bersama</option>
                        <option value="IMPOSSIBLE_TRAVEL">Perpindahan lokasi terlalu cepat</option>
                        <option value="REPEATED_COORDS">Titik GPS berulang</option>
                        <option value="CONSTANT_ACCURACY">Akurasi GPS selalu sama</option>
                        <option value="STALE_TIMESTAMP">Data GPS kedaluwarsa</option>
                        <option value="EARLY_LEAVE">Pulang lebih awal</option>
                        <option value="MISSED_CLOCK_OUT">Belum Clock-Out</option>
                        <option value="MISSED_VISIT_OUT">Belum Visit Out</option>
                        <option value="UNVERIFIED_OUTLET">Toko baru belum diverifikasi</option>
                        <option value="SHORT_DURATION">Kunjungan terlalu singkat</option>
                        <option value="OFF_DAY_ATTENDANCE">Hadir di hari libur</option>
                    </select>
                </label>
                <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                    <span>Sumber</span>
                    <select
                        bind:value={filterSource}
                        aria-label="Filter sumber kehadiran"
                        class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                    >
                        <option value="">Semua sumber</option>
                        <option value="APP">Aplikasi</option>
                        <option value="MANUAL_HR">Manual HR</option>
                    </select>
                </label>
            </div>
        </div>

        <div class="overflow-x-auto">
            <div class="border-b border-border px-4 py-3">
                <h2 class="text-base font-medium text-foreground">
                    Rekap kehadiran harian ({filteredRecap.length})
                </h2>
            </div>
            <table class="w-full text-left">
                <thead>
                    <tr class="h-10 bg-background text-xs font-medium text-muted-foreground">
                        <th class="sticky left-0 bg-background px-3 font-medium">NIK / Nama</th>
                        <th class="px-3 font-medium">Cabang</th>
                        <th class="px-3 font-medium">Shift</th>
                        <th class="px-3 font-medium">Masuk</th>
                        <th class="px-3 font-medium">Pulang</th>
                        <th class="px-3 font-medium">Status</th>
                        <th class="px-3 font-medium">Verifikasi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border text-[13px] text-foreground">
                    {#each filteredRecap as row (row.user_id)}
                        <tr
                            class="group cursor-pointer transition-colors hover:bg-muted"
                            tabindex="0"
                            onclick={() => openRecapDetail(row)}
                            onkeydown={(e) => {
                                if (e.key === 'Enter' || e.key === ' ') {
                                    e.preventDefault();
                                    void openRecapDetail(row);
                                }
                            }}
                        >
                            <td class="sticky left-0 bg-card px-3 py-2.5 whitespace-nowrap transition-colors group-hover:bg-muted">
                                <span class="text-xs tabular-nums text-muted-foreground">
                                    {row.nik}
                                </span>
                                <span class="ml-1.5 font-medium text-foreground">
                                    {row.name}
                                </span>
                            </td>
                            <td class="px-2.5 py-1.5 text-xs text-muted-foreground">
                                {row.branch}
                            </td>
                            <td class="px-2.5 py-1.5 font-mono text-xs tabular-nums">
                                {row.shift}
                            </td>
                            <td class="px-2.5 py-1.5 font-mono tabular-nums">
                                {row.clock_in ?? '-'}
                            </td>
                            <td class="px-2.5 py-1.5 font-mono tabular-nums">
                                {row.clock_out ?? '-'}
                            </td>
                            <td class="px-2.5 py-1.5">
                                <span class={statusBadgeClass(row.attendance_status)}>
                                    {row.attendance_status}
                                </span>
                            </td>
                            <td class="px-2.5 py-1.5">
                                <span class={statusBadgeClass(row.verification_status)}>
                                    {verificationLabel(row.verification_status)}
                                </span>
                            </td>
                        </tr>
                    {:else}
                        <tr>
                            <td colspan="7" class="px-4 py-6 text-center text-xs text-muted-foreground">
                                Tidak ada karyawan yang cocok dengan filter.
                            </td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        </div>

        {#if filteredRecap.length > 0}
            <div class="border-t border-border px-4 py-3 text-xs text-muted-foreground">
                <span class="tabular-nums">
                    Menampilkan semua {filteredRecap.length} karyawan
                </span>
            </div>
        {/if}
    </section>
    {:else}
        <section class="rounded-2xl border border-border bg-card">
            <div class="space-y-3 border-b border-border p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs font-medium text-foreground">Filter kunjungan</p>
                    {#if visitSearch || visitBranchFilter || visitCategoryFilter || visitRadiusFilter || visitStatusFilter}
                        <button
                            type="button"
                            class="cursor-pointer text-xs font-medium text-primary underline-offset-2 hover:underline"
                            onclick={() => {
                                visitSearch = '';
                                visitBranchFilter = '';
                                visitCategoryFilter = '';
                                visitRadiusFilter = '';
                                visitStatusFilter = '';
                            }}
                        >
                            Reset filter
                        </button>
                    {/if}
                </div>

                <div class="flex flex-wrap items-end gap-2.5">
                    <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                        <span>Tanggal rekap</span>
                        <Input
                            type="date"
                            bind:value={filterDate}
                            max={todayDate}
                            onchange={applyDateFilter}
                            class="h-9 w-40 rounded-[10px] bg-background text-xs tabular-nums"
                        />
                    </label>
                    <label class="flex min-w-52 flex-1 flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                        <span>Cari nama / NIK / outlet</span>
                        <div class="relative">
                            <Search class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                bind:value={visitSearch}
                                placeholder="Nama, NIK, atau nama/kode outlet…"
                                class="h-9 rounded-[10px] bg-background pl-8 text-xs text-foreground"
                            />
                        </div>
                    </label>
                    <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                        <span>Cabang</span>
                        <select
                            bind:value={visitBranchFilter}
                            class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            <option value="">Semua cabang</option>
                            {#each visitBranches as branch (branch)}
                                <option value={branch}>{branch}</option>
                            {/each}
                        </select>
                    </label>
                    <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                        <span>Kategori</span>
                        <select
                            bind:value={visitCategoryFilter}
                            class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            <option value="">Semua kategori</option>
                            {#each visitCategories as category (category)}
                                <option value={category}>{category}</option>
                            {/each}
                        </select>
                    </label>
                    <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                        <span>Radius</span>
                        <select
                            bind:value={visitRadiusFilter}
                            class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            <option value="">Semua radius</option>
                            <option value="in">Di dalam radius</option>
                            <option value="out">Di luar radius</option>
                        </select>
                    </label>
                    <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                        <span>Status visit</span>
                        <select
                            bind:value={visitStatusFilter}
                            class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            <option value="">Semua status</option>
                            <option value="IN_PROGRESS">IN_PROGRESS (Berlangsung)</option>
                            <option value="COMPLETED">COMPLETED (Selesai)</option>
                            <option value="AUTO_CLOSED">AUTO_CLOSED (Ditutup otomatis)</option>
                            <option value="CANCELLED">CANCELLED (Dibatalkan)</option>
                        </select>
                    </label>
                </div>
            </div>

            <div class="overflow-x-auto">
                <div class="border-b border-border px-4 py-3">
                    <h2 class="text-base font-medium text-foreground">
                        Rekap kunjungan harian ({filteredVisits.length})
                    </h2>
                </div>
                <table class="w-full text-left">
                    <thead>
                        <tr class="h-10 bg-background text-xs font-medium text-muted-foreground">
                            <th class="px-3 font-medium">Karyawan</th>
                            <th class="px-3 font-medium">Cabang</th>
                            <th class="px-3 font-medium">Outlet</th>
                            <th class="px-3 font-medium">Kategori</th>
                            <th class="px-3 font-medium">Visit-In / Out</th>
                            <th class="px-3 font-medium">Radius</th>
                            <th class="px-3 font-medium">Status</th>
                            <th class="px-3 text-right font-medium">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border text-[13px] text-foreground">
                        {#each filteredVisits as v (v.id)}
                            <tr class="transition-colors hover:bg-muted/40">
                                <td class="px-3 py-2.5 whitespace-nowrap">
                                    <span class="font-mono text-xs tabular-nums text-muted-foreground">
                                        {v.nik}
                                    </span>
                                    <span class="ml-1.5 font-medium text-foreground">
                                        {v.name}
                                    </span>
                                </td>
                                <td class="px-3 py-2.5 text-xs text-muted-foreground">
                                    {v.branch ?? '—'}
                                </td>
                                <td class="px-3 py-2.5 text-xs">
                                    <p class="font-medium text-foreground">{v.outlet_name}</p>
                                    {#if v.outlet_code}
                                        <p class="font-mono text-[11px] text-muted-foreground">
                                            {v.outlet_code}
                                        </p>
                                    {/if}
                                </td>
                                <td class="px-3 py-2.5 text-xs text-muted-foreground">
                                    {visitCategoriesOf(v).join(', ') || '—'}
                                </td>
                                <td class="px-3 py-2.5 font-mono text-xs whitespace-nowrap tabular-nums">
                                    {v.visit_in ?? '-'} — {v.visit_out ?? '-'}
                                </td>
                                <td class="px-3 py-2.5 text-xs">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class={radiusBadgeClass(v.is_within_radius)}>
                                            {v.radius_label}
                                        </span>
                                        {#if v.distance_m !== null}
                                            <span class="font-mono text-[11px] tabular-nums text-muted-foreground">
                                                {v.distance_m} m
                                            </span>
                                        {/if}
                                    </div>
                                </td>
                                <td class="px-3 py-2.5">
                                    <span class={visitStatusBadgeClass(v.visit_status)}>
                                        {visitStatusLabel(v.visit_status)}
                                    </span>
                                </td>
                                <td class="px-3 py-2.5 text-right">
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        class="h-7 cursor-pointer px-2.5 text-[11px]"
                                        onclick={() => openVisitDetail(v)}
                                    >
                                        Detail
                                    </Button>
                                </td>
                            </tr>
                        {:else}
                            <tr>
                                <td colspan="8" class="px-4 py-6 text-center text-xs text-muted-foreground">
                                    Tidak ada data kunjungan yang sesuai filter.
                                </td>
                            </tr>
                        {/each}
                    </tbody>
                </table>
            </div>

            {#if filteredVisits.length > 0}
                <div class="border-t border-border px-4 py-3 text-xs text-muted-foreground">
                    <span class="tabular-nums">
                        Menampilkan {filteredVisits.length} kunjungan
                    </span>
                </div>
            {/if}
        </section>
    {/if}
</div>

<AttendanceDetailModal
    item={detailItem}
    readonly={true}
    loading={detailLoading}
    notFoundMessage={detailNotFound}
    errorMessage={detailError}
    subjectLabel={detailSubject}
    onClose={closeDetailModal}
/>

{#if visitDetailOpen}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="visit-detail-title"
    >
        <div
            class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-border bg-card p-5 text-foreground shadow-xl"
        >
            <div class="mb-4 flex items-start justify-between gap-3 border-b border-border pb-3">
                <div>
                    <h3 id="visit-detail-title" class="text-base font-semibold">
                        Detail Kunjungan Sales
                    </h3>
                    {#if visitDetailSubject}
                        <p class="text-xs text-muted-foreground">{visitDetailSubject}</p>
                    {/if}
                </div>
                <button
                    type="button"
                    aria-label="Tutup detail kunjungan"
                    class="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                    onclick={closeVisitDetailModal}
                >
                    <X class="size-4" />
                </button>
            </div>

            {#if visitDetailLoading}
                <p class="py-8 text-center text-xs text-muted-foreground">
                    Memuat detail kunjungan…
                </p>
            {:else if visitDetailError}
                <div
                    role="alert"
                    class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {visitDetailError}
                </div>
            {:else if visitDetail}
                {@const inMap = mapsUrl(visitDetail.visit_in_lat, visitDetail.visit_in_lng)}
                {@const outMap = mapsUrl(visitDetail.visit_out_lat, visitDetail.visit_out_lng)}
                {@const detailCats = visitCategoriesOf(visitDetail)}
                <div class="space-y-4 text-xs">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class={visitStatusBadgeClass(visitDetail.visit_status)}>
                            {visitStatusLabel(visitDetail.visit_status)} ({visitDetail.visit_status})
                        </span>
                        <span class={radiusBadgeClass(visitDetail.is_within_radius)}>
                            {visitDetail.radius_label}
                            {#if visitDetail.distance_m !== null}
                                · {visitDetail.distance_m} m
                            {/if}
                        </span>
                    </div>

                    <dl class="grid grid-cols-1 gap-x-4 gap-y-2.5 rounded-xl border border-border bg-background p-3.5 sm:grid-cols-2">
                        <div>
                            <dt class="text-muted-foreground">Karyawan</dt>
                            <dd class="mt-0.5 font-medium">
                                <span class="font-mono text-muted-foreground">{visitDetail.nik}</span> — {visitDetail.name}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Cabang</dt>
                            <dd class="mt-0.5 font-medium">{visitDetail.branch ?? '—'}</dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Outlet</dt>
                            <dd class="mt-0.5 font-medium">
                                {visitDetail.outlet_name}
                                {#if visitDetail.outlet_code}
                                    <span class="font-mono text-muted-foreground">({visitDetail.outlet_code})</span>
                                {/if}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Radius Outlet</dt>
                            <dd class="mt-0.5 font-mono font-medium tabular-nums">
                                {visitDetail.outlet_radius_m !== null ? `${visitDetail.outlet_radius_m} m` : '—'}
                            </dd>
                        </div>
                        <div class="sm:col-span-2">
                            <dt class="text-muted-foreground">Alamat Outlet</dt>
                            <dd class="mt-0.5 font-medium">{visitDetail.outlet_address ?? '—'}</dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Kategori Aktivitas</dt>
                            <dd class="mt-1">
                                {#if detailCats.length > 0}
                                    <div class="flex flex-wrap gap-1.5">
                                        {#each detailCats as cat (cat)}
                                            <span
                                                class="{badgeBase} border-primary/25 bg-muted text-primary"
                                            >
                                                {cat}
                                            </span>
                                        {/each}
                                    </div>
                                {:else}
                                    <span class="font-medium">-</span>
                                {/if}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Waktu Visit-In / Out</dt>
                            <dd class="mt-0.5 font-mono font-medium tabular-nums">
                                {visitDetail.visit_in ?? '-'} — {visitDetail.visit_out ?? '-'}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Koordinat Visit-In</dt>
                            <dd class="mt-0.5 font-mono tabular-nums">
                                {#if visitDetail.visit_in_lat !== null && visitDetail.visit_in_lng !== null}
                                    <span>{visitDetail.visit_in_lat}, {visitDetail.visit_in_lng}</span>
                                    {#if inMap}
                                        <a
                                            href={inMap}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="ml-1.5 inline-flex items-center gap-0.5 font-sans font-medium text-primary underline underline-offset-2"
                                        >
                                            Maps <ExternalLink class="size-3" />
                                        </a>
                                    {/if}
                                {:else}
                                    —
                                {/if}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Koordinat Visit-Out</dt>
                            <dd class="mt-0.5 font-mono tabular-nums">
                                {#if visitDetail.visit_out_lat !== null && visitDetail.visit_out_lng !== null}
                                    <span>{visitDetail.visit_out_lat}, {visitDetail.visit_out_lng}</span>
                                    {#if outMap}
                                        <a
                                            href={outMap}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="ml-1.5 inline-flex items-center gap-0.5 font-sans font-medium text-primary underline underline-offset-2"
                                        >
                                            Maps <ExternalLink class="size-3" />
                                        </a>
                                    {/if}
                                {:else}
                                    —
                                {/if}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Catatan Visit-In</dt>
                            <dd class="mt-0.5 font-medium">{visitDetail.visit_in_notes ?? '—'}</dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Catatan Visit-Out</dt>
                            <dd class="mt-0.5 font-medium">{visitDetail.visit_out_notes ?? '—'}</dd>
                        </div>
                    </dl>

                    {#if visitDetail.visit_status === 'CANCELLED'}
                        <div class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                            <p class="font-semibold">Kunjungan Dibatalkan</p>
                            <p class="mt-1">Alasan: {visitDetail.cancel_reason ?? '—'}</p>
                            <p class="mt-0.5 tabular-nums">
                                Waktu batal: {formatIsoDateTime(visitDetail.cancelled_at)}
                            </p>
                        </div>
                    {/if}

                    <div class="grid gap-3 sm:grid-cols-2">
                        {#if visitDetail.visit_in_photo_url}
                            <div class="rounded-xl border border-border bg-background p-2.5">
                                <p class="mb-2 font-medium text-muted-foreground">Foto Visit-In</p>
                                <img
                                    src={visitDetail.visit_in_photo_url}
                                    alt={`Foto Visit-In ${visitDetail.name}`}
                                    class="max-h-60 w-full rounded-lg object-cover"
                                />
                            </div>
                        {/if}
                        {#if visitDetail.visit_out_photo_url}
                            <div class="rounded-xl border border-border bg-background p-2.5">
                                <p class="mb-2 font-medium text-muted-foreground">Foto Visit-Out</p>
                                <img
                                    src={visitDetail.visit_out_photo_url}
                                    alt={`Foto Visit-Out ${visitDetail.name}`}
                                    class="max-h-60 w-full rounded-lg object-cover"
                                />
                            </div>
                        {/if}
                    </div>
                </div>
            {/if}

            <div class="mt-5 flex justify-end border-t border-border pt-3">
                <Button type="button" size="sm" variant="outline" onclick={closeVisitDetailModal}>
                    Tutup
                </Button>
            </div>
        </div>
    </div>
{/if}

<AttendanceDetailModal
    item={detailItem}
    readonly={true}
    loading={detailLoading}
    notFoundMessage={detailNotFound}
    errorMessage={detailError}
    subjectLabel={detailSubject}
    onClose={closeDetailModal}
/>
