<script lang="ts">
    import MoreVertical from '@lucide/svelte/icons/more-vertical';
    import Pencil from '@lucide/svelte/icons/pencil';
    import Plus from '@lucide/svelte/icons/plus';
    import Power from '@lucide/svelte/icons/power';
    import ShieldCheck from '@lucide/svelte/icons/shield-check';
    import Trash2 from '@lucide/svelte/icons/trash-2';
    import Upload from '@lucide/svelte/icons/upload';
    import { Button } from '@/components/ui/button';
    import FileDropzone from '@/components/ui/FileDropzone.svelte';
    import { Input } from '@/components/ui/input';
    import { timezoneLabel } from '@/lib/timezone';
    import LocationModal from './LocationModal.svelte';
    import {
        locStatusBadge,
        locStatusLabel,
        type LocationItem,
        type SendJsonFn,
    } from './shared';

    let {
        outlets,
        busy,
        sendJson,
        search = $bindable(''),
    }: {
        outlets: LocationItem[];
        busy: boolean;
        sendJson: SendJsonFn;
        search?: string;
    } = $props();

    let outletStatusFilter = $state('');
    let locModal = $state<ReturnType<typeof LocationModal>>();

    const filteredOutlets = $derived(
        outlets.filter((o) => {
            if (outletStatusFilter && o.status !== outletStatusFilter)
                return false;
            if (search.trim()) {
                const q = search.trim().toLowerCase();
                if (
                    !(o.code ?? '').toLowerCase().includes(q) &&
                    !o.name.toLowerCase().includes(q) &&
                    !o.address.toLowerCase().includes(q)
                ) {
                    return false;
                }
            }
            return true;
        }),
    );

    // Pengajuan Toko Baru Verification Modal & Row Action Menu
    let modalError = $state<string | null>(null);
    let newOutletTarget = $state<LocationItem | null>(null);
    let newOutletCode = $state('');
    let newOutletRadius = $state(100);
    let newOutletTimezone = $state('Asia/Jakarta');
    let newOutletRejectReason = $state('');
    let deleteOutletTarget = $state<LocationItem | null>(null);

    let openMenuId = $state<number | null>(null);
    let menuCoords = $state<{ top?: number; bottom?: number; right: number }>({
        top: 0,
        right: 0,
    });

    function toggleRowMenu(locId: number, event: MouseEvent): void {
        event.stopPropagation();
        if (openMenuId === locId) {
            openMenuId = null;
            return;
        }
        const btn = event.currentTarget as HTMLElement;
        const rect = btn.getBoundingClientRect();
        const estimatedMenuHeight = 180;
        const spaceBelow = window.innerHeight - rect.bottom;
        const spaceAbove = rect.top;
        const right = Math.max(8, window.innerWidth - rect.right);

        if (spaceBelow < estimatedMenuHeight && spaceAbove > spaceBelow) {
            menuCoords = {
                bottom: Math.max(8, window.innerHeight - rect.top + 4),
                right,
            };
        } else {
            menuCoords = {
                top: rect.bottom + 4,
                right,
            };
        }
        openMenuId = locId;
    }

    function handleWindowKeydown(event: KeyboardEvent): void {
        if (event.key === 'Escape' && openMenuId !== null) {
            openMenuId = null;
        }
    }

    function handleWindowClick(): void {
        if (openMenuId !== null) {
            openMenuId = null;
        }
    }

    $effect(() => {
        if (openMenuId === null) return;
        const onScrollOrResize = () => {
            openMenuId = null;
        };
        window.addEventListener('scroll', onScrollOrResize, true);
        window.addEventListener('resize', onScrollOrResize);
        return () => {
            window.removeEventListener('scroll', onScrollOrResize, true);
            window.removeEventListener('resize', onScrollOrResize);
        };
    });

    function openVerifyModal(loc: LocationItem) {
        newOutletTarget = loc;
        newOutletCode =
            loc.code && !loc.code.toUpperCase().startsWith('NOO-')
                ? loc.code
                : '';
        newOutletRadius = loc.radius_m;
        newOutletTimezone = loc.timezone;
        newOutletRejectReason = '';
        modalError = null;
    }

    async function submitVerifyNewOutlet(status: 'ACTIVE' | 'INACTIVE') {
        if (!newOutletTarget) return;
        modalError = null;
        const ok = await sendJson(
            `/admin/locations/${newOutletTarget.id}/verify-noo`,
            'POST',
            {
                status,
                code: newOutletCode.trim() || null,
                radius_m: Number(newOutletRadius),
                timezone: newOutletTimezone,
                reject_reason:
                    status === 'INACTIVE' ? newOutletRejectReason.trim() : null,
            },
            status === 'ACTIVE'
                ? `Toko baru ${newOutletTarget.name} disetujui dan aktif.`
                : `Pengajuan toko baru ${newOutletTarget.name} ditolak.`,
            (msg) => {
                modalError = msg;
            },
        );
        if (ok) newOutletTarget = null;
    }

    // Outlet CSV Import Modal
    let csvOutletOpen = $state(false);
    let csvOutletText = $state(
        'OUT-101,Toko Maju Jaya,Jl. Basuki Rahmat 12 Surabaya,-7.2655,112.7422,100,Asia/Jakarta',
    );
    const csvOutletRows = $derived(
        csvOutletText
            .split(/\r?\n/)
            .map((l) => l.trim())
            .filter(Boolean)
            .filter((line, idx) => {
                if (idx !== 0) return true;
                const cols = line
                    .split(/[,;]/)
                    .map((s) => s.trim().replace(/^["']|["']$/g, '').toLowerCase());
                const c0 = cols[0] ?? '';
                const c1 = cols[1] ?? '';
                return !(
                    ['code', 'kode', 'kode_toko'].includes(c0) ||
                    ['name', 'nama', 'nama_toko'].includes(c1)
                );
            })
            .map((line) => {
                const [
                    code = '',
                    name = '',
                    address = '',
                    lat = '0',
                    lng = '0',
                    radius = '100',
                    tz = 'Asia/Jakarta',
                ] = line.split(/[,;]/).map((s) => s.trim());
                const unsafe = [code, name, address].some((v) =>
                    /^[=+\-@]/.test(v),
                );
                return {
                    code,
                    name,
                    address,
                    latitude: Number(lat),
                    longitude: Number(lng),
                    radius_m: Number(radius) || 100,
                    timezone: tz || 'Asia/Jakarta',
                    unsafe,
                };
            }),
    );
</script>

<svelte:window onkeydown={handleWindowKeydown} onclick={handleWindowClick} />

<section class="rounded-2xl border border-border bg-card">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border p-3">
        <div class="flex flex-wrap items-center gap-2">
            <Input
                bind:value={search}
                placeholder="Cari kode/nama toko..."
                class="h-8 w-48 border-input text-xs"
            />
            <select
                bind:value={outletStatusFilter}
                class="h-8 rounded-md border border-input bg-background px-2 text-xs text-foreground"
            >
                <option value="">Semua Status</option>
                <option value="PENDING_VERIFICATION">Menunggu Verifikasi (Toko Baru)</option>
                <option value="ACTIVE">Aktif</option>
                <option value="INACTIVE">Nonaktif</option>
            </select>
        </div>
        <div class="flex flex-wrap gap-2">
            <Button
                size="sm"
                variant="outline"
                class="h-8 cursor-pointer text-xs"
                onclick={() => {
                    modalError = null;
                    csvOutletOpen = true;
                }}
            >
                <Upload class="mr-1 size-3.5" /> Impor CSV Toko
            </Button>
            <Button
                size="sm"
                class="h-8 cursor-pointer bg-primary text-xs text-primary-foreground hover:bg-[#4E2E17]"
                onclick={() => locModal?.open('OUTLET', null)}
            >
                <Plus class="mr-1 size-3.5" /> Tambah Toko
            </Button>
        </div>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-left text-[13px]">
            <thead class="h-10 bg-background text-xs font-medium text-muted-foreground">
                <tr>
                    <th class="px-2.5">Kode</th>
                    <th class="px-2.5">Nama &amp; Alamat Toko</th>
                    <th class="px-2.5">Koordinat / Radius</th>
                    <th class="px-2.5">Timezone</th>
                    <th class="px-2.5">Status</th>
                    <th class="px-2.5 text-right">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                {#if filteredOutlets.length === 0}
                    <tr>
                        <td colspan="6" class="p-4 text-center text-xs text-muted-foreground">
                            Belum ada data toko yang cocok.
                        </td>
                    </tr>
                {:else}
                    {#each filteredOutlets as loc (loc.id)}
                        <tr class="hover:bg-muted/40">
                            <td class="px-2.5 py-2 font-mono text-xs font-semibold tabular-nums">
                                {loc.code ?? 'Toko Baru'}
                            </td>
                            <td class="px-2.5 py-2">
                                <p class="font-medium">{loc.name}</p>
                                <p class="text-[11px] text-muted-foreground">{loc.address}</p>
                                {#if loc.reject_reason}
                                    <p class="text-[11px] text-red-700 dark:text-red-400">Alasan tolak: {loc.reject_reason}</p>
                                {/if}
                            </td>
                            <td class="px-2.5 py-2 font-mono text-xs tabular-nums">
                                {loc.latitude}, {loc.longitude} (radius {loc.radius_m} m)
                            </td>
                            <td class="px-2.5 py-2 font-mono text-xs">{timezoneLabel(loc.timezone)}</td>
                            <td class="px-2.5 py-2">
                                <span class={locStatusBadge(loc.status)}>{locStatusLabel(loc.status)}</span>
                            </td>
                            <td class="px-2.5 py-2 text-right">
                                <button
                                    type="button"
                                    aria-label="Menu tindakan toko"
                                    aria-haspopup="menu"
                                    aria-expanded={openMenuId === loc.id}
                                    onclick={(e) => toggleRowMenu(loc.id, e)}
                                    class="inline-flex size-8 cursor-pointer items-center justify-center rounded-lg border border-border bg-background text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                >
                                    <MoreVertical class="size-4" />
                                </button>
                                {#if openMenuId === loc.id}
                                    <div
                                        role="menu"
                                        tabindex="-1"
                                        style="{menuCoords.top !== undefined ? `top: ${menuCoords.top}px;` : `bottom: ${menuCoords.bottom}px;`} right: {menuCoords.right}px;"
                                        onclick={(e) => e.stopPropagation()}
                                        onkeydown={(e) => e.stopPropagation()}
                                        class="fixed z-50 max-h-[calc(100vh-16px)] w-48 overflow-y-auto rounded-xl border border-border bg-popover p-1 text-left text-xs text-popover-foreground shadow-lg"
                                    >
                                        {#if loc.status === 'PENDING_VERIFICATION'}
                                            <button
                                                type="button"
                                                role="menuitem"
                                                onclick={() => {
                                                    openMenuId = null;
                                                    openVerifyModal(loc);
                                                }}
                                                class="flex w-full cursor-pointer items-center gap-2 rounded-lg px-2.5 py-1.5 font-medium text-primary hover:bg-primary/10"
                                            >
                                                <ShieldCheck class="size-3.5" />
                                                <span>Verifikasi Toko Baru</span>
                                            </button>
                                        {/if}
                                        <button
                                            type="button"
                                            role="menuitem"
                                            onclick={() => {
                                                openMenuId = null;
                                                locModal?.open('OUTLET', loc);
                                            }}
                                            class="flex w-full cursor-pointer items-center gap-2 rounded-lg px-2.5 py-1.5 hover:bg-muted"
                                        >
                                            <Pencil class="size-3.5 text-muted-foreground" />
                                            <span>Edit</span>
                                        </button>
                                        {#if loc.status !== 'INACTIVE'}
                                            <button
                                                type="button"
                                                role="menuitem"
                                                disabled={busy}
                                                onclick={() => {
                                                    openMenuId = null;
                                                    void sendJson(
                                                        `/admin/locations/${loc.id}/deactivate`,
                                                        'POST',
                                                        {},
                                                        `Toko ${loc.name} dinonaktifkan.`,
                                                    );
                                                }}
                                                class="flex w-full cursor-pointer items-center gap-2 rounded-lg px-2.5 py-1.5 text-amber-700 hover:bg-amber-50 dark:text-amber-400 dark:hover:bg-amber-950/50"
                                            >
                                                <Power class="size-3.5" />
                                                <span>Nonaktifkan</span>
                                            </button>
                                        {:else}
                                            <button
                                                type="button"
                                                role="menuitem"
                                                disabled={busy}
                                                onclick={() => {
                                                    openMenuId = null;
                                                    void sendJson(
                                                        `/admin/locations/${loc.id}`,
                                                        'PATCH',
                                                        { status: 'ACTIVE' },
                                                        `Toko ${loc.name} diaktifkan kembali.`,
                                                    );
                                                }}
                                                class="flex w-full cursor-pointer items-center gap-2 rounded-lg px-2.5 py-1.5 text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/50"
                                            >
                                                <Power class="size-3.5" />
                                                <span>Aktifkan</span>
                                            </button>
                                        {/if}
                                        <div class="my-1 border-t border-border/70"></div>
                                        <button
                                            type="button"
                                            role="menuitem"
                                            disabled={busy}
                                            onclick={() => {
                                                openMenuId = null;
                                                modalError = null;
                                                deleteOutletTarget = loc;
                                            }}
                                            class="flex w-full cursor-pointer items-center gap-2 rounded-lg px-2.5 py-1.5 text-destructive hover:bg-destructive/10"
                                        >
                                            <Trash2 class="size-3.5" />
                                            <span>Hapus</span>
                                        </button>
                                    </div>
                                {/if}
                            </td>
                        </tr>
                    {/each}
                {/if}
            </tbody>
        </table>
    </div>
</section>

<LocationModal bind:this={locModal} {busy} {sendJson} />

{#if newOutletTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-md rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Verifikasi Pengajuan Toko Baru: {newOutletTarget.name}</h3>
            <p class="mt-1 text-xs text-muted-foreground">{newOutletTarget.address} ({newOutletTarget.latitude}, {newOutletTarget.longitude})</p>
            <div class="mt-3 space-y-2 text-xs">
                <div class="grid grid-cols-2 gap-2">
                    <label class="block">
                        <span class="mb-1 block font-medium">Kode Toko</span>
                        <Input
                            bind:value={newOutletCode}
                            placeholder="Otomatis OUT-XXXXX"
                            class="h-8 text-xs uppercase"
                        />
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Radius (m)</span>
                        <Input bind:value={newOutletRadius} type="number" class="h-8 text-xs font-mono" />
                    </label>
                </div>
                <label class="block">
                    <span class="mb-1 block font-medium">Zona Waktu</span>
                    <select bind:value={newOutletTimezone} class="h-8 w-full rounded-md border border-input bg-background px-2 text-xs text-foreground">
                        <option value="Asia/Jakarta">WIB</option>
                        <option value="Asia/Makassar">WITA</option>
                    </select>
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Alasan Penolakan (wajib jika ditolak)</span>
                    <Input bind:value={newOutletRejectReason} placeholder="Contoh: Duplikat toko eksisting" class="h-8 text-xs" />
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
                        newOutletTarget = null;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button size="sm" disabled={busy} class="bg-red-700 text-white hover:bg-red-800" onclick={() => submitVerifyNewOutlet('INACTIVE')}>
                    Tolak Pengajuan
                </Button>
                <Button size="sm" disabled={busy} class="bg-green-700 text-white hover:bg-green-800" onclick={() => submitVerifyNewOutlet('ACTIVE')}>
                    Setujui &amp; Aktifkan
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if deleteOutletTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Hapus Data Toko?</h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Toko <span class="font-semibold text-foreground">{deleteOutletTarget.name}</span> akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.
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
                        deleteOutletTarget = null;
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
                        if (!deleteOutletTarget) return;
                        modalError = null;
                        const ok = await sendJson(
                            `/admin/locations/${deleteOutletTarget.id}`,
                            'DELETE',
                            {},
                            `Toko ${deleteOutletTarget.name} berhasil dihapus.`,
                            (msg) => {
                                modalError = msg;
                            },
                        );
                        if (ok) deleteOutletTarget = null;
                    }}
                >
                    Hapus
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if csvOutletOpen}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Impor CSV Daftar Toko</h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Format: `code,name,address,latitude,longitude,radius_m,timezone` per baris. Jika ada satu baris salah, impor batal semua.
            </p>
            <div class="mt-3 space-y-2 text-xs">
                <FileDropzone
                    compact
                    accept=".csv,text/csv"
                    allowedExtensions={['.csv']}
                    hint="Maksimal 2 MB"
                    placeholder="Pilih file CSV atau tarik ke sini"
                    onFilesChange={(next) => {
                        const file = next[0];
                        if (file) {
                            void file.text().then((t) => {
                                csvOutletText = t;
                            });
                        }
                    }}
                />
                <textarea bind:value={csvOutletText} rows="4" class="w-full rounded-md border border-input bg-background p-2 font-mono text-xs text-foreground"></textarea>
                <div class="max-h-44 overflow-y-auto rounded border border-border">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-muted">
                            <tr><th class="px-2 py-1">Kode</th><th class="px-2 py-1">Nama</th><th class="px-2 py-1">Lat/Lng</th><th class="px-2 py-1">Validasi</th></tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            {#each csvOutletRows as row, idx (idx)}
                                <tr>
                                    <td class="px-2 py-1 font-mono tabular-nums">{row.code}</td>
                                    <td class="px-2 py-1">{row.name}</td>
                                    <td class="px-2 py-1 font-mono tabular-nums">{row.latitude}, {row.longitude}</td>
                                    <td class="px-2 py-1">
                                        {#if row.unsafe}
                                            <span class="text-red-700 dark:text-red-400">Formula berbahaya!</span>
                                        {:else}
                                            <span class="text-emerald-700 dark:text-emerald-400">Siap</span>
                                        {/if}
                                    </td>
                                </tr>
                            {/each}
                        </tbody>
                    </table>
                </div>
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
                        csvOutletOpen = false;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy || csvOutletRows.length === 0 || csvOutletRows.some((r) => r.unsafe)}
                    class="bg-primary text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={async () => {
                        modalError = null;
                        const ok = await sendJson(
                            '/admin/locations/outlets/import',
                            'POST',
                            { rows: csvOutletRows },
                            'Daftar toko CSV berhasil diimpor.',
                            (msg) => {
                                modalError = msg;
                            },
                        );
                        if (ok) csvOutletOpen = false;
                    }}
                >
                    Proses Impor
                </Button>
            </div>
        </div>
    </div>
{/if}
