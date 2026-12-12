<script module lang="ts">
    export type GantiHariRow = {
        id: number;
        nik: string;
        name: string;
        source_date: string;
        target_date: string;
        reason: string;
        status: 'PENDING' | 'APPROVED' | 'REJECTED' | 'CANCELLED';
        reject_reason: string | null;
        reviewer_name: string | null;
    };
</script>

<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken } from '@/lib/gpsClient';

    let { requests }: { requests: GantiHariRow[] } = $props();

    let busy = $state(false);
    let error = $state<string | null>(null);
    let rejectId = $state<number | null>(null);
    let rejectReason = $state('');

    const pending = $derived(requests.filter((r) => r.status === 'PENDING'));
    const recent = $derived(requests.filter((r) => r.status !== 'PENDING').slice(0, 5));

    const statusLabel: Record<GantiHariRow['status'], string> = {
        PENDING: 'Menunggu',
        APPROVED: 'Disetujui',
        REJECTED: 'Ditolak',
        CANCELLED: 'Dibatalkan',
    };

    async function decide(id: number, action: 'approve' | 'reject', payload?: Record<string, unknown>): Promise<void> {
        busy = true;
        error = null;
        try {
            const res = await fetch(`/admin/ganti-hari-requests/${id}/${action}`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify(payload ?? {}),
            });
            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                error = (data.errors ? Object.values(data.errors).flat()[0] : undefined) ?? data.message ?? 'Keputusan gagal diproses.';
                return;
            }
            rejectId = null;
            rejectReason = '';
            router.reload({ only: ['gantiHariRequests'] });
        } catch {
            error = 'Koneksi gagal. Coba lagi.';
        } finally {
            busy = false;
        }
    }
</script>

    <section class="space-y-3 rounded-2xl border border-border bg-card p-4" aria-labelledby="ganti-hari-hr-title">
        <h2 id="ganti-hari-hr-title" class="text-base font-medium text-foreground">
            Pengajuan ganti hari ({pending.length} menunggu)
        </h2>

        {#if pending.length === 0}
            <p class="text-xs text-muted-foreground">Tidak ada pengajuan ganti hari yang menunggu persetujuan.</p>
        {/if}

        {#if error}
            <div role="alert" class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">{error}</div>
        {/if}

        {#each pending as item (item.id)}
            <div class="space-y-2 rounded-xl border border-border p-3 text-xs">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-semibold">{item.name}</span>
                    <span class="text-muted-foreground">{item.nik}</span>
                    <span class="tabular-nums">Masuk libur {item.source_date} → libur pengganti {item.target_date}</span>
                    <span class="ml-auto flex gap-2">
                        <Button size="sm" class="h-7 text-xs" disabled={busy} onclick={() => decide(item.id, 'approve')}>Setujui</Button>
                        <Button size="sm" variant="outline" class="h-7 text-xs" disabled={busy} onclick={() => { rejectId = rejectId === item.id ? null : item.id; rejectReason = ''; }}>
                            Tolak
                        </Button>
                    </span>
                </div>
                <p class="text-muted-foreground">Alasan: {item.reason}</p>
                {#if rejectId === item.id}
                    <form class="flex gap-2" onsubmit={(e) => { e.preventDefault(); void decide(item.id, 'reject', { reject_reason: rejectReason }); }}>
                        <Input type="text" bind:value={rejectReason} required minlength={3} maxlength={500} placeholder="Alasan penolakan" class="h-8 text-xs" />
                        <Button type="submit" size="sm" class="h-8 text-xs" disabled={busy}>Kirim penolakan</Button>
                    </form>
                {/if}
            </div>
        {/each}

        {#if recent.length > 0}
            <ul class="divide-y divide-border text-xs text-muted-foreground">
                {#each recent as item (item.id)}
                    <li class="py-1.5">
                        {item.name} · {item.source_date} → {item.target_date} · {statusLabel[item.status]}{item.reviewer_name ? ` oleh ${item.reviewer_name}` : ''}
                    </li>
                {/each}
            </ul>
        {/if}
    </section>
