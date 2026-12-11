<script lang="ts">
    import { untrack } from 'svelte';
    import { SvelteURLSearchParams } from 'svelte/reactivity';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import Download from '@lucide/svelte/icons/download';
    import RefreshCw from '@lucide/svelte/icons/refresh-cw';
    import X from '@lucide/svelte/icons/x';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';

    export type ExportFilterOption = {
        id: number;
        name: string;
    };

    export type ExportReportType = 'office' | 'sales';
    export type ExportFormat = 'xlsx' | 'csv';
    export type ExportSortBy = 'date' | 'employee' | 'branch' | 'division';

    let {
        open = $bindable(false),
        defaultType = 'office',
        defaultDate,
        todayDate,
        offices = [],
        divisions = [],
        onExported,
    }: {
        open: boolean;
        defaultType?: ExportReportType;
        defaultDate: string;
        todayDate: string;
        offices?: ExportFilterOption[];
        divisions?: ExportFilterOption[];
        onExported?: (message: string) => void;
    } = $props();

    let reportType = $state<ExportReportType>('office');
    let format = $state<ExportFormat>('xlsx');
    let startDate = $state('');
    let endDate = $state('');
    let officeLocationId = $state('');
    let divisionId = $state('');
    let sortBy = $state<ExportSortBy>('date');

    let busy = $state(false);
    let errorMessage = $state<string | null>(null);
    let pendingConfirm = $state<{ url: string; message: string } | null>(null);
    let wasOpen = false;

    $effect(() => {
        const isOpen = open;
        const initType = defaultType;
        const initDate = defaultDate;

        if (isOpen && !wasOpen) {
            untrack(() => {
                reportType = initType;
                format = 'xlsx';
                startDate = initDate;
                endDate = initDate;
                officeLocationId = '';
                divisionId = '';
                sortBy = 'date';
                errorMessage = null;
                pendingConfirm = null;
            });
        }
        wasOpen = isOpen;
    });

    function clearPendingState() {
        errorMessage = null;
        pendingConfirm = null;
    }

    function closeModal() {
        if (busy) return;
        open = false;
    }

    function buildExportUrl(confirmPending = false): string {
        const basePath =
            reportType === 'sales'
                ? '/admin/exports/sales-visits'
                : '/admin/exports/office-attendance';
        const params = new SvelteURLSearchParams({
            start_date: startDate,
            end_date: endDate,
            format,
            sort_by: sortBy,
        });
        if (officeLocationId !== '') {
            params.set('office_location_id', officeLocationId);
        }
        if (divisionId !== '') {
            params.set('division_id', divisionId);
        }
        if (confirmPending) {
            params.set('confirm_pending', '1');
        }
        return `${basePath}?${params.toString()}`;
    }

    async function saveDownloadedResponse(res: Response): Promise<void> {
        const disposition = res.headers.get('Content-Disposition') ?? '';
        const filename =
            /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition)?.[1] ??
            `laporan-${reportType}.${format}`;
        const link = document.createElement('a');
        link.href = URL.createObjectURL(await res.blob());
        link.download = filename;
        link.click();
        URL.revokeObjectURL(link.href);
    }

    async function readErrorMessage(res: Response): Promise<string> {
        const payload = (await res.json().catch(() => ({}))) as {
            message?: string;
            errors?: Record<string, string[]>;
        };
        const firstErr = payload.errors
            ? Object.values(payload.errors).flat()[0]
            : undefined;
        return (
            firstErr ??
            payload.message ??
            'Unduhan gagal. Periksa pengaturan lalu coba lagi.'
        );
    }

    async function submitExport(confirmPending = false) {
        if (busy) return;

        if (!startDate || !endDate) {
            errorMessage = 'Tanggal mulai dan sampai tanggal wajib diisi.';
            return;
        }
        if (endDate < startDate) {
            errorMessage =
                'Sampai tanggal tidak boleh lebih awal dari tanggal mulai.';
            return;
        }

        const url =
            confirmPending && pendingConfirm
                ? `${pendingConfirm.url}&confirm_pending=1`
                : buildExportUrl(false);

        busy = true;
        errorMessage = null;
        if (confirmPending) {
            pendingConfirm = null;
        }

        try {
            const res = await fetch(url, { credentials: 'same-origin' });
            if (res.status === 409 && !confirmPending) {
                const payload = (await res.json().catch(() => ({}))) as {
                    message?: string;
                };
                pendingConfirm = {
                    url,
                    message:
                        payload.message ??
                        'Masih ada data menunggu persetujuan atau periode hari berjalan. Tetap ekspor?',
                };
                return;
            }
            if (!res.ok) {
                errorMessage = await readErrorMessage(res);
                return;
            }

            await saveDownloadedResponse(res);
            const label = reportType === 'sales' ? 'Kunjungan' : 'Absensi';
            open = false;
            onExported?.(`Laporan ${label} (${format.toUpperCase()}) selesai diunduh.`);
        } catch {
            errorMessage = 'Koneksi bermasalah. Gagal mengunduh laporan.';
        } finally {
            busy = false;
        }
    }
</script>

<svelte:window
    onkeydown={(e) => {
        if (open && e.key === 'Escape') {
            closeModal();
        }
    }}
/>

{#if open}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="export-report-title"
    >
        <button
            type="button"
            aria-label="Tutup pengaturan ekspor"
            class="fixed inset-0 cursor-default bg-black/50"
            onclick={closeModal}
        ></button>

        <div
            class="relative z-10 max-h-[92vh] w-full max-w-lg overflow-y-auto rounded-2xl border border-border bg-card p-5 text-foreground shadow-xl"
        >
            <div class="mb-4 flex items-start justify-between gap-3 border-b border-border pb-3">
                <div>
                    <h2 id="export-report-title" class="text-base font-semibold">
                        Pengaturan Ekspor Laporan
                    </h2>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        Pilih jenis laporan, rentang tanggal, filter unit, dan urutan baris.
                    </p>
                </div>
                <button
                    type="button"
                    aria-label="Tutup modal ekspor"
                    disabled={busy}
                    class="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-foreground disabled:opacity-50"
                    onclick={closeModal}
                >
                    <X class="size-4" />
                </button>
            </div>

            <form
                class="space-y-4 text-xs"
                onsubmit={(e) => {
                    e.preventDefault();
                    void submitExport(false);
                }}
            >
                <div>
                    <span class="mb-1.5 block font-medium text-foreground">
                        Jenis Laporan
                    </span>
                    <div
                        role="radiogroup"
                        aria-label="Jenis laporan"
                        class="grid grid-cols-2 gap-2"
                    >
                        {#each [
                            {
                                value: 'office' as const,
                                label: 'Absensi',
                                desc: 'Gabungan kehadiran & audit',
                            },
                            {
                                value: 'sales' as const,
                                label: 'Kunjungan',
                                desc: 'Rekap kunjungan toko',
                            },
                        ] as item (item.value)}
                            <button
                                type="button"
                                role="radio"
                                aria-checked={reportType === item.value}
                                disabled={busy}
                                onclick={() => {
                                    reportType = item.value;
                                    clearPendingState();
                                }}
                                class="cursor-pointer rounded-xl border px-3 py-2 text-left transition-colors {reportType ===
                                item.value
                                    ? 'border-primary bg-primary/10 text-foreground dark:bg-primary/20'
                                    : 'border-border bg-background text-muted-foreground hover:bg-muted/50 hover:text-foreground'}"
                            >
                                <span class="block font-medium text-foreground">
                                    {item.label}
                                </span>
                                <span class="block text-[11px] text-muted-foreground">
                                    {item.desc}
                                </span>
                            </button>
                        {/each}
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label
                            for="export-start-date"
                            class="mb-1 block font-medium text-foreground"
                        >
                            Dari Tanggal
                        </label>
                        <Input
                            id="export-start-date"
                            type="date"
                            bind:value={startDate}
                            max={endDate || todayDate || undefined}
                            oninput={clearPendingState}
                            class="h-9 rounded-lg bg-background font-mono text-xs tabular-nums"
                        />
                    </div>
                    <div>
                        <label
                            for="export-end-date"
                            class="mb-1 block font-medium text-foreground"
                        >
                            Sampai Tanggal
                        </label>
                        <Input
                            id="export-end-date"
                            type="date"
                            bind:value={endDate}
                            min={startDate || undefined}
                            max={todayDate || undefined}
                            oninput={clearPendingState}
                            class="h-9 rounded-lg bg-background font-mono text-xs tabular-nums"
                        />
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label
                            for="export-office-id"
                            class="mb-1 block font-medium text-foreground"
                        >
                            Filter Cabang
                        </label>
                        <select
                            id="export-office-id"
                            bind:value={officeLocationId}
                            onchange={clearPendingState}
                            class="h-9 w-full rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            <option value="">Semua Cabang</option>
                            {#each offices as office (office.id)}
                                <option value={String(office.id)}>
                                    {office.name}
                                </option>
                            {/each}
                        </select>
                    </div>
                    <div>
                        <label
                            for="export-division-id"
                            class="mb-1 block font-medium text-foreground"
                        >
                            Filter Divisi
                        </label>
                        <select
                            id="export-division-id"
                            bind:value={divisionId}
                            onchange={clearPendingState}
                            class="h-9 w-full rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            <option value="">Semua Divisi</option>
                            {#each divisions as division (division.id)}
                                <option value={String(division.id)}>
                                    {division.name}
                                </option>
                            {/each}
                        </select>
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label
                            for="export-format"
                            class="mb-1 block font-medium text-foreground"
                        >
                            Format File
                        </label>
                        <select
                            id="export-format"
                            bind:value={format}
                            onchange={clearPendingState}
                            class="h-9 w-full rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            <option value="xlsx">Excel (.xlsx)</option>
                            <option value="csv">CSV (.csv)</option>
                        </select>
                    </div>
                    <div>
                        <label
                            for="export-sort-by"
                            class="mb-1 block font-medium text-foreground"
                        >
                            Urutan Baris
                        </label>
                        <select
                            id="export-sort-by"
                            bind:value={sortBy}
                            onchange={clearPendingState}
                            class="h-9 w-full rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            <option value="date">
                                Tanggal (Hari dulu, lalu Karyawan)
                            </option>
                            <option value="employee">
                                Karyawan (Per NIK, lalu Tanggal)
                            </option>
                            <option value="branch">
                                Cabang (Per Cabang, lalu Tanggal)
                            </option>
                            <option value="division">
                                Divisi (Per Divisi, lalu Tanggal)
                            </option>
                        </select>
                    </div>
                </div>

                {#if errorMessage}
                    <div
                        role="alert"
                        class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                    >
                        {errorMessage}
                    </div>
                {/if}

                {#if pendingConfirm}
                    <div
                        role="alert"
                        class="space-y-3 rounded-xl border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/50 dark:text-amber-200"
                    >
                        <div class="flex items-start gap-2">
                            <AlertTriangle class="mt-0.5 size-4 shrink-0 text-amber-700 dark:text-amber-400" />
                            <div>
                                <p class="font-semibold">Konfirmasi Ekspor Data</p>
                                <p class="mt-0.5 leading-relaxed">
                                    {pendingConfirm.message}
                                </p>
                            </div>
                        </div>
                        <div class="flex justify-end gap-2">
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={busy}
                                class="h-8 bg-card px-3 text-xs"
                                onclick={() => {
                                    pendingConfirm = null;
                                }}
                            >
                                Batal
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                disabled={busy}
                                class="h-8 bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                                onclick={() => void submitExport(true)}
                            >
                                {#if busy}
                                    <RefreshCw class="mr-1.5 size-3.5 animate-spin" />
                                    Mengunduh…
                                {:else}
                                    Tetap Ekspor
                                {/if}
                            </Button>
                        </div>
                    </div>
                {/if}

                <div class="flex justify-end gap-2 border-t border-border pt-3">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={busy}
                        class="h-9 px-3 text-xs"
                        onclick={closeModal}
                    >
                        Batal
                    </Button>
                    {#if !pendingConfirm}
                        <Button
                            type="submit"
                            size="sm"
                            disabled={busy}
                            class="h-9 bg-primary px-3.5 text-xs font-medium text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                        >
                            {#if busy}
                                <RefreshCw class="mr-1.5 size-3.5 animate-spin" />
                                Mengunduh…
                            {:else}
                                <Download class="mr-1.5 size-3.5" />
                                Unduh Laporan
                            {/if}
                        </Button>
                    {/if}
                </div>
            </form>
        </div>
    </div>
{/if}
