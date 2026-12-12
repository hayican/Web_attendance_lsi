<script module lang="ts">
    export type WatchVisit = {
        id: number;
        nik: string;
        name: string;
        date: string;
        place: string;
        is_free: boolean;
        default_place_name: string | null;
        flags: string[];
        notes: string | null;
        lat: number | null;
        lng: number | null;
        photo_url: string | null;
    };
</script>

<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken } from '@/lib/gpsClient';

    let { visits }: { visits: WatchVisit[] } = $props();

    const FLAG_LABELS: Record<string, string> = {
        FREE_PLACE: 'Kunjungan bebas',
        SHARED_DEVICE: 'Perangkat dipakai bersama',
        IMPOSSIBLE_TRAVEL: 'Perpindahan terlalu cepat',
        REPEATED_COORDS: 'Titik GPS berulang',
        CONSTANT_ACCURACY: 'Akurasi GPS selalu sama',
        EXACT_CENTER_COORDS: 'Titik GPS persis di pusat',
        STALE_TIMESTAMP: 'Data GPS kedaluwarsa',
        UNVERIFIED_OUTLET: 'Toko belum diverifikasi',
    };

    let busy = $state(false);
    let error = $state<string | null>(null);
    let mode = $state<{ id: number; kind: 'retract' | 'promote' } | null>(null);
    let reason = $state('');
    let promoteName = $state('');
    let promoteAddress = $state('');
    let promoteRadius = $state(100);

    function open(visit: WatchVisit, kind: 'retract' | 'promote'): void {
        mode = { id: visit.id, kind };
        error = null;
        reason = '';
        promoteName = visit.default_place_name ?? '';
        promoteAddress = '';
        promoteRadius = 100;
    }

    async function send(url: string, payload: Record<string, unknown>): Promise<void> {
        busy = true;
        error = null;
        try {
            const res = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify(payload),
            });
            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                error = (data.errors ? Object.values(data.errors).flat()[0] : undefined) ?? data.message ?? 'Aksi gagal diproses.';
                return;
            }
            mode = null;
            router.reload();
        } catch {
            error = 'Koneksi bermasalah. Coba lagi.';
        } finally {
            busy = false;
        }
    }

    function retract(visit: WatchVisit): void {
        if (reason.trim().length < 3) {
            error = 'Alasan minimal 3 karakter.';
            return;
        }
        void send(`/admin/visits/${visit.id}/review`, { decision: 'REJECTED', reject_reason: reason.trim() });
    }

    function promote(visit: WatchVisit): void {
        if (promoteName.trim().length < 3 || promoteAddress.trim().length < 3) {
            error = 'Nama dan alamat minimal 3 karakter.';
            return;
        }
        void send(`/admin/visits/${visit.id}/promote-place`, {
            name: promoteName.trim(),
            address: promoteAddress.trim(),
            radius_m: promoteRadius,
        });
    }
</script>

<section class="rounded-2xl border border-border bg-card p-4">
    <h2 class="text-sm font-semibold text-foreground">Kunjungan perlu dicek ({visits.length})</h2>
    <p class="mt-0.5 text-xs text-muted-foreground">
        Sudah disetujui otomatis dan terhitung di rekap. 14 hari terakhir: kunjungan bebas dan yang punya tanda mencurigakan. Tarik kembali hanya jika tidak sesuai.
    </p>

    {#if visits.length === 0}
        <p class="mt-3 text-xs text-muted-foreground">Tidak ada kunjungan yang perlu dicek.</p>
    {:else}
        <ul class="mt-3 divide-y divide-border">
            {#each visits as visit (visit.id)}
                <li class="py-3 text-xs">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <p class="font-medium text-foreground">
                                <span class="font-mono text-muted-foreground">{visit.nik}</span>
                                {visit.name} · {visit.date}
                            </p>
                            <p class="mt-0.5 text-foreground">{visit.place}</p>
                            {#if visit.notes}
                                <p class="mt-0.5 text-muted-foreground">Tujuan: {visit.notes}</p>
                            {/if}
                            <div class="mt-1 flex flex-wrap gap-1">
                                {#each visit.flags as flag (flag)}
                                    <span class="rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[11px] text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300">
                                        {FLAG_LABELS[flag] ?? flag.replaceAll('_', ' ')}
                                    </span>
                                {/each}
                            </div>
                            <div class="mt-1 flex gap-3">
                                {#if visit.photo_url}
                                    <a href={visit.photo_url} target="_blank" rel="noopener noreferrer" class="text-primary hover:underline dark:text-[#e8b882]">Foto</a>
                                {/if}
                                {#if visit.lat !== null && visit.lng !== null}
                                    <a
                                        href={`https://www.google.com/maps?q=${visit.lat},${visit.lng}`}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="text-primary hover:underline dark:text-[#e8b882]"
                                    >Peta</a>
                                {/if}
                            </div>
                        </div>
                        <div class="flex gap-1.5">
                            {#if visit.is_free}
                                <Button type="button" size="sm" variant="outline" class="h-7 cursor-pointer px-2.5 text-xs" onclick={() => open(visit, 'promote')}>
                                    Jadikan tempat terdaftar
                                </Button>
                            {/if}
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                class="h-7 cursor-pointer border-red-300 px-2.5 text-xs text-red-700 hover:bg-red-50 dark:border-red-800/60 dark:text-red-300 dark:hover:bg-red-950/50"
                                onclick={() => open(visit, 'retract')}
                            >
                                Tarik kembali
                            </Button>
                        </div>
                    </div>

                    {#if mode?.id === visit.id}
                        <div class="mt-2 grid gap-2 rounded-lg border border-border bg-muted/40 p-3">
                            {#if mode.kind === 'retract'}
                                <label class="grid gap-1 font-medium text-foreground">
                                    Alasan penarikan (wajib)
                                    <Input bind:value={reason} maxlength={500} class="h-8 bg-background text-xs" />
                                </label>
                            {:else}
                                <label class="grid gap-1 font-medium text-foreground">
                                    Nama tempat
                                    <Input bind:value={promoteName} maxlength={150} class="h-8 bg-background text-xs" />
                                </label>
                                <label class="grid gap-1 font-medium text-foreground">
                                    Alamat
                                    <Input bind:value={promoteAddress} maxlength={500} class="h-8 bg-background text-xs" />
                                </label>
                                <label class="grid gap-1 font-medium text-foreground">
                                    Radius (m)
                                    <Input type="number" bind:value={promoteRadius} min={30} max={500} class="h-8 w-28 bg-background text-xs" />
                                </label>
                            {/if}
                            {#if error}
                                <p role="alert" class="text-red-700 dark:text-red-300">{error}</p>
                            {/if}
                            <div class="flex justify-end gap-2">
                                <Button type="button" size="sm" variant="outline" class="h-7 cursor-pointer px-2.5 text-xs" onclick={() => (mode = null)}>Batal</Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    disabled={busy}
                                    class="h-7 cursor-pointer px-2.5 text-xs"
                                    onclick={() => (mode?.kind === 'retract' ? retract(visit) : promote(visit))}
                                >
                                    {mode.kind === 'retract' ? 'Tarik kembali' : 'Simpan tempat'}
                                </Button>
                            </div>
                        </div>
                    {/if}
                </li>
            {/each}
        </ul>
    {/if}
</section>
