<script lang="ts">
    import Plus from '@lucide/svelte/icons/plus';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { activeBadge, type DivisionItem, type SendJsonFn } from './shared';

    let {
        divisions,
        busy,
        sendJson,
    }: {
        divisions: DivisionItem[];
        busy: boolean;
        sendJson: SendJsonFn;
    } = $props();

    let modalOpen = $state(false);
    let modalError = $state<string | null>(null);
    let actionError = $state<string | null>(null);
    let editingDivision = $state<DivisionItem | null>(null);
    let divName = $state('');

    function openModal(division: DivisionItem | null) {
        editingDivision = division;
        divName = division?.name ?? '';
        modalError = null;
        actionError = null;
        modalOpen = true;
    }

    async function submitDivision() {
        modalError = null;
        const trimmed = divName.trim();
        if (!trimmed) {
            modalError = 'Nama divisi wajib diisi.';
            return;
        }

        const payload = { name: trimmed };
        const onErr = (msg: string) => {
            modalError = msg;
        };

        const ok = editingDivision
            ? await sendJson(
                  `/admin/divisions/${editingDivision.id}`,
                  'PATCH',
                  payload,
                  'Nama divisi berhasil diperbarui.',
                  onErr,
              )
            : await sendJson(
                  '/admin/divisions',
                  'POST',
                  payload,
                  'Divisi baru berhasil ditambahkan.',
                  onErr,
              );

        if (ok) {
            modalOpen = false;
        }
    }

    async function deactivate(division: DivisionItem) {
        actionError = null;
        await sendJson(
            `/admin/divisions/${division.id}/deactivate`,
            'POST',
            {},
            `Divisi ${division.name} dinonaktifkan.`,
            (msg) => {
                actionError = msg;
            },
        );
    }

    async function activate(division: DivisionItem) {
        actionError = null;
        await sendJson(
            `/admin/divisions/${division.id}`,
            'PATCH',
            { is_active: true },
            `Divisi ${division.name} diaktifkan kembali.`,
            (msg) => {
                actionError = msg;
            },
        );
    }
</script>

<section class="rounded-2xl border border-border bg-card">
    <div class="flex items-center justify-between border-b border-border p-3">
        <h2 class="text-sm font-semibold">Divisi Karyawan</h2>
        <Button
            size="sm"
            class="h-8 cursor-pointer bg-primary text-xs text-primary-foreground hover:bg-primary/90"
            onclick={() => openModal(null)}
        >
            <Plus class="mr-1 size-3.5" /> Tambah Divisi
        </Button>
    </div>

    {#if actionError}
        <div
            role="alert"
            class="mx-3 mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
        >
            {actionError}
        </div>
    {/if}

    <div class="overflow-x-auto">
        <table class="w-full text-left text-[13px]">
            <thead class="h-10 bg-background text-xs font-medium text-muted-foreground">
                <tr>
                    <th class="px-3">Nama Divisi</th>
                    <th class="px-3">Status</th>
                    <th class="px-3 text-right">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                {#if divisions.length === 0}
                    <tr>
                        <td colspan="3" class="px-3 py-6 text-center text-xs text-muted-foreground">
                            Belum ada data divisi.
                        </td>
                    </tr>
                {:else}
                    {#each divisions as division (division.id)}
                        {@const isActive = division.is_active !== false}
                        <tr class="hover:bg-muted/40">
                            <td class="px-3 py-2 font-medium text-foreground">
                                {division.name}
                            </td>
                            <td class="px-3 py-2">
                                <span class={activeBadge(isActive)}>
                                    {isActive ? 'Aktif' : 'Nonaktif'}
                                </span>
                            </td>
                            <td class="px-3 py-2 text-right">
                                <div class="inline-flex gap-1.5">
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        class="h-7 cursor-pointer px-2 text-[11px]"
                                        onclick={() => openModal(division)}
                                    >
                                        Rename
                                    </Button>
                                    {#if isActive}
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            disabled={busy}
                                            class="h-7 cursor-pointer border-red-300 px-2 text-[11px] text-red-700 hover:bg-red-50 dark:border-red-800/60 dark:text-red-400 dark:hover:bg-red-950/50"
                                            onclick={() => deactivate(division)}
                                        >
                                            Nonaktifkan
                                        </Button>
                                    {:else}
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            disabled={busy}
                                            class="h-7 cursor-pointer border-emerald-300 px-2 text-[11px] text-emerald-700 hover:bg-emerald-50 dark:border-emerald-800/60 dark:text-emerald-400 dark:hover:bg-emerald-950/50"
                                            onclick={() => activate(division)}
                                        >
                                            Aktifkan
                                        </Button>
                                    {/if}
                                </div>
                            </td>
                        </tr>
                    {/each}
                {/if}
            </tbody>
        </table>
    </div>
</section>

{#if modalOpen}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">
                {editingDivision ? 'Ubah Nama Divisi' : 'Tambah Divisi Baru'}
            </h3>
            <div class="mt-3 space-y-2.5 text-xs">
                <label class="block">
                    <span class="mb-1 block font-medium">Nama Divisi</span>
                    <Input
                        bind:value={divName}
                        maxlength={100}
                        placeholder="Contoh: Operasional, Sales, Finance"
                        class="h-8 text-xs"
                    />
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
                        modalOpen = false;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="bg-primary text-primary-foreground hover:bg-primary/90"
                    onclick={submitDivision}
                >
                    Simpan
                </Button>
            </div>
        </div>
    </div>
{/if}
