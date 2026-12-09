<script lang="ts">
    import Plus from '@lucide/svelte/icons/plus';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import {
        BADGE_BASE,
        type HolidayItem,
        type JsonResponseData,
        type LocationItem,
        type SendJsonFn,
    } from './shared';

    let {
        holidays,
        offices,
        activeOffices,
        busy,
        sendJson,
    }: {
        holidays: HolidayItem[];
        offices: LocationItem[];
        activeOffices: LocationItem[];
        busy: boolean;
        sendJson: SendJsonFn;
    } = $props();

    let holidayYearFilter = $state('');
    let holidayModalOpen = $state(false);
    let modalError = $state<string | null>(null);
    let editingHoliday = $state<HolidayItem | null>(null);
    let deleteHolidayTarget = $state<HolidayItem | null>(null);
    let hDate = $state('');
    let hType = $state<'NATIONAL' | 'LOCAL' | 'COLLECTIVE_LEAVE'>('NATIONAL');
    let hLocationId = $state<number | ''>('');
    let hDesc = $state('');

    const holidayYears = $derived(
        Array.from(new Set(holidays.map((h) => h.holiday_date.slice(0, 4)))).sort((a, b) =>
            b.localeCompare(a),
        ),
    );

    const effectiveHolidayYear = $derived(
        holidayYears.includes(holidayYearFilter) ? holidayYearFilter : '',
    );

    const filteredHolidays = $derived(
        effectiveHolidayYear === ''
            ? holidays
            : holidays.filter((h) => h.holiday_date.startsWith(effectiveHolidayYear)),
    );

    function holidayTypeBadge(type: HolidayItem['holiday_type']): string {
        if (type === 'COLLECTIVE_LEAVE') {
            return `${BADGE_BASE} border-primary/30 bg-muted text-primary`;
        }
        if (type === 'LOCAL') {
            return `${BADGE_BASE} border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300`;
        }
        return `${BADGE_BASE} border-border bg-muted text-foreground`;
    }

    function holidayTypeLabel(type: HolidayItem['holiday_type']): string {
        if (type === 'COLLECTIVE_LEAVE') return 'Cuti Bersama';
        if (type === 'LOCAL') return 'Lokal';
        return 'Nasional';
    }

    function holidaySuccessText(base: string) {
        return (data: JsonResponseData): string => {
            const count = data.recalculated_leave_request_ids?.length ?? 0;
            return count > 0 ? `${base} ${count} pengajuan cuti/izin direkalkulasi.` : base;
        };
    }

    function openHolidayModal(h: HolidayItem | null) {
        editingHoliday = h;
        hDate = h ? h.holiday_date.slice(0, 10) : new Date().toISOString().slice(0, 10);
        hType = h?.holiday_type ?? 'NATIONAL';
        hLocationId = h?.location_id ?? activeOffices[0]?.id ?? '';
        hDesc = h?.description ?? '';
        modalError = null;
        holidayModalOpen = true;
    }

    async function submitHoliday() {
        modalError = null;
        const payload = {
            holiday_date: hDate,
            holiday_type: hType,
            location_id: hType === 'LOCAL' && hLocationId !== '' ? Number(hLocationId) : null,
            description: hDesc.trim(),
        };
        const onErr = (msg: string) => {
            modalError = msg;
        };
        const ok = editingHoliday
            ? await sendJson(
                  `/admin/holidays/${editingHoliday.id}`,
                  'PATCH',
                  payload,
                  holidaySuccessText(
                      'Hari libur diperbarui & pengajuan cuti/saldo terkait disinkronkan.',
                  ),
                  onErr,
              )
            : await sendJson(
                  '/admin/holidays',
                  'POST',
                  payload,
                  holidaySuccessText(
                      'Hari libur ditambahkan & pengajuan cuti/saldo terkait disinkronkan.',
                  ),
                  onErr,
              );
        if (ok) holidayModalOpen = false;
    }
</script>

<section class="rounded-2xl border border-border bg-card">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border p-3">
        <div>
            <h2 class="text-sm font-semibold">Kalender Hari Libur &amp; Cuti Bersama</h2>
            <p class="text-[11px] text-muted-foreground">
                Tambah/ubah/hapus otomatis merekalkulasi pengajuan cuti/izin (&gt;= hari ini); Cuti Bersama hanya memotong saldo masa kerja &ge; 1 tahun.
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <select
                value={effectiveHolidayYear}
                onchange={(e) => (holidayYearFilter = e.currentTarget.value)}
                class="h-8 rounded-md border border-input bg-background px-2 text-xs text-foreground"
            >
                <option value="">Semua Tahun</option>
                {#each holidayYears as year (year)}
                    <option value={year}>{year}</option>
                {/each}
            </select>
            <Button
                size="sm"
                class="h-8 cursor-pointer bg-primary text-xs text-primary-foreground hover:bg-primary/90"
                onclick={() => openHolidayModal(null)}
            >
                <Plus class="mr-1 size-3.5" /> Tambah Hari Libur
            </Button>
        </div>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-left text-[13px]">
            <thead class="h-10 bg-background text-xs font-medium text-muted-foreground">
                <tr>
                    <th class="px-2.5">Tanggal</th>
                    <th class="px-2.5">Tipe</th>
                    <th class="px-2.5">Cabang</th>
                    <th class="px-2.5">Keterangan</th>
                    <th class="px-2.5">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                {#if filteredHolidays.length === 0}
                    <tr>
                        <td colspan="5" class="px-2.5 py-6 text-center text-xs text-muted-foreground">
                            Tidak ada hari libur tercatat untuk filter tahun ini.
                        </td>
                    </tr>
                {/if}
                {#each filteredHolidays as h (h.id)}
                    <tr class="hover:bg-muted/40">
                        <td class="px-2.5 py-2 font-mono text-xs tabular-nums">{h.holiday_date.slice(0, 10)}</td>
                        <td class="px-2.5 py-2">
                            <span class={holidayTypeBadge(h.holiday_type)}>
                                {holidayTypeLabel(h.holiday_type)}
                            </span>
                        </td>
                        <td class="px-2.5 py-2 text-xs">{h.location?.name ?? 'Semua Cabang'}</td>
                        <td class="px-2.5 py-2">{h.description}</td>
                        <td class="px-2.5 py-2">
                            <div class="flex gap-1.5">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    class="h-7 cursor-pointer px-2 text-[11px]"
                                    onclick={() => openHolidayModal(h)}
                                >
                                    Edit
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy}
                                    class="h-7 cursor-pointer border-red-300 px-2 text-[11px] text-red-700 hover:bg-red-50 dark:border-red-800/60 dark:text-red-400 dark:hover:bg-red-950/50"
                                    onclick={() => {
                                        modalError = null;
                                        deleteHolidayTarget = h;
                                    }}
                                >
                                    Hapus
                                </Button>
                            </div>
                        </td>
                    </tr>
                {/each}
            </tbody>
        </table>
    </div>
</section>

{#if holidayModalOpen}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">
                {editingHoliday ? 'Edit Hari Libur / Cuti Bersama' : 'Tambah Hari Libur / Cuti Bersama'}
            </h3>
            <div class="mt-3 space-y-2 text-xs">
                <label class="block">
                    <span class="mb-1 block font-medium">Tanggal</span>
                    <Input bind:value={hDate} type="date" class="h-8 text-xs" />
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Tipe Libur</span>
                    <select bind:value={hType} class="h-8 w-full rounded-md border border-input bg-background px-2 text-xs text-foreground">
                        <option value="NATIONAL">NATIONAL (Nasional)</option>
                        <option value="LOCAL">LOCAL (Cabang Tertentu)</option>
                        <option value="COLLECTIVE_LEAVE">COLLECTIVE_LEAVE (Cuti Bersama)</option>
                    </select>
                </label>
                {#if hType === 'LOCAL'}
                    <label class="block">
                        <span class="mb-1 block font-medium">Pilih Cabang</span>
                        <select bind:value={hLocationId} class="h-8 w-full rounded-md border border-input bg-background px-2 text-xs text-foreground">
                            {#each offices as o (o.id)}
                                <option value={o.id}>{o.name}</option>
                            {/each}
                        </select>
                    </label>
                {/if}
                <label class="block">
                    <span class="mb-1 block font-medium">Keterangan</span>
                    <Input bind:value={hDesc} placeholder="Contoh: Cuti Bersama Idul Fitri" class="h-8 text-xs" />
                </label>
            </div>
            {#if modalError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    onclick={() => {
                        holidayModalOpen = false;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button size="sm" disabled={busy} class="bg-primary text-primary-foreground hover:bg-primary/90" onclick={submitHoliday}>
                    Simpan
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if deleteHolidayTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Hapus Hari Libur?</h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Tanggal <span class="font-mono font-semibold tabular-nums">{deleteHolidayTarget.holiday_date.slice(0, 10)}</span>
                ({deleteHolidayTarget.description}) akan dihapus dan pengajuan cuti/saldo terkait akan dihitung ulang.
            </p>
            {#if modalError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    onclick={() => {
                        deleteHolidayTarget = null;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="bg-red-700 text-white hover:bg-red-800"
                    onclick={async () => {
                        if (!deleteHolidayTarget) return;
                        modalError = null;
                        const ok = await sendJson(
                            `/admin/holidays/${deleteHolidayTarget.id}`,
                            'DELETE',
                            {},
                            holidaySuccessText(
                                'Hari libur dihapus & saldo/cuti disinkronkan.',
                            ),
                            (msg) => {
                                modalError = msg;
                            },
                        );
                        if (ok) deleteHolidayTarget = null;
                    }}
                >
                    Hapus
                </Button>
            </div>
        </div>
    </div>
{/if}
