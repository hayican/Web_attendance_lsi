<script lang="ts">
    import Plus from '@lucide/svelte/icons/plus';
    import { Button } from '@/components/ui/button';
    import { timezoneLabel } from '@/lib/timezone';
    import LocationModal from './LocationModal.svelte';
    import {
        locStatusBadge,
        locStatusLabel,
        type LocationItem,
        type PatternItem,
        type SendJsonFn,
    } from './shared';

    let {
        offices,
        activePatterns,
        busy,
        sendJson,
    }: {
        offices: LocationItem[];
        activePatterns: PatternItem[];
        busy: boolean;
        sendJson: SendJsonFn;
    } = $props();

    let locModal = $state<ReturnType<typeof LocationModal>>();
</script>

<section class="rounded-2xl border border-border bg-card">
    <div class="flex items-center justify-between border-b border-border p-3">
        <h2 class="text-sm font-semibold">Lokasi Kantor Cabang</h2>
        <Button
            size="sm"
            class="h-8 cursor-pointer bg-primary text-xs text-primary-foreground hover:bg-primary/90"
            onclick={() => locModal?.open('OFFICE', null)}
        >
            <Plus class="mr-1 size-3.5" /> Tambah Kantor
        </Button>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-left text-[13px]">
            <thead class="h-10 bg-background text-xs font-medium text-muted-foreground">
                <tr>
                    <th class="px-2.5">Kode</th>
                    <th class="px-2.5">Nama &amp; Alamat</th>
                    <th class="px-2.5">Koordinat / Radius</th>
                    <th class="px-2.5">Timezone</th>
                    <th class="px-2.5">Pola Shift Default</th>
                    <th class="px-2.5">Hari Kerja</th>
                    <th class="px-2.5">Status</th>
                    <th class="px-2.5">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                {#each offices as loc (loc.id)}
                    <tr class="hover:bg-muted/40">
                        <td class="px-2.5 py-2 font-mono font-semibold tabular-nums">{loc.code ?? '-'}</td>
                        <td class="px-2.5 py-2">
                            <p class="font-medium">{loc.name}</p>
                            <p class="text-[11px] text-muted-foreground">{loc.address}</p>
                        </td>
                        <td class="px-2.5 py-2 font-mono text-xs tabular-nums">
                            {loc.latitude}, {loc.longitude} (radius {loc.radius_m} m)
                        </td>
                        <td class="px-2.5 py-2 font-mono text-xs">{timezoneLabel(loc.timezone)}</td>
                        <td class="px-2.5 py-2 text-xs">
                            {loc.default_shift_pattern_name ?? '—'}
                        </td>
                        <td class="px-2.5 py-2 font-mono text-xs tabular-nums">{loc.work_days?.join(',')}</td>
                        <td class="px-2.5 py-2">
                            <span class={locStatusBadge(loc.status)}>{locStatusLabel(loc.status)}</span>
                        </td>
                        <td class="px-2.5 py-2">
                            <div class="flex gap-1.5">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    class="h-7 cursor-pointer px-2 text-[11px]"
                                    onclick={() => locModal?.open('OFFICE', loc)}
                                >
                                    Edit
                                </Button>
                                {#if loc.status === 'ACTIVE'}
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={busy}
                                        class="h-7 cursor-pointer border-red-300 px-2 text-[11px] text-red-700 hover:bg-red-50 dark:border-red-800/60 dark:text-red-400 dark:hover:bg-red-950/50"
                                        onclick={() =>
                                            sendJson(
                                                `/admin/locations/${loc.id}/deactivate`,
                                                'POST',
                                                {},
                                                `Kantor ${loc.name} dinonaktifkan.`,
                                            )}
                                    >
                                        Nonaktifkan
                                    </Button>
                                {:else if loc.status === 'INACTIVE'}
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={busy}
                                        class="h-7 cursor-pointer border-emerald-300 px-2 text-[11px] text-emerald-700 hover:bg-emerald-50 dark:border-emerald-800/60 dark:text-emerald-400 dark:hover:bg-emerald-950/50"
                                        onclick={() =>
                                            sendJson(
                                                `/admin/locations/${loc.id}`,
                                                'PATCH',
                                                { status: 'ACTIVE' },
                                                `Kantor ${loc.name} diaktifkan kembali.`,
                                            )}
                                    >
                                        Aktifkan
                                    </Button>
                                {/if}
                            </div>
                        </td>
                    </tr>
                {/each}
            </tbody>
        </table>
    </div>
</section>

<LocationModal bind:this={locModal} patterns={activePatterns} {busy} {sendJson} />
