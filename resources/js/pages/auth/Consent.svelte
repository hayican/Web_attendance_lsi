<script module lang="ts">
    export const layout = {
        title: 'Persetujuan data pribadi',
        description:
            'Tinjau data yang dipakai untuk pencatatan kehadiran Anda di PT. LSI.',
    };
</script>

<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import Camera from '@lucide/svelte/icons/camera';
    import FileText from '@lucide/svelte/icons/file-text';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import AppHead from '@/components/AppHead.svelte';
    import { Button } from '@/components/ui/button';
    import { Spinner } from '@/components/ui/spinner';

    let processingAction = $state<'accept' | 'decline' | null>(null);
    const processing = $derived(processingAction !== null);

    const consentItems = [
        {
            icon: MapPin,
            title: 'Lokasi GPS',
            detail: 'Dipakai saat absen kantor atau kunjungan toko.',
        },
        {
            icon: Camera,
            title: 'Foto kamera langsung',
            detail: 'Diambil langsung sebagai bukti kehadiran.',
        },
        {
            icon: FileText,
            title: 'Surat dokter (SKD)',
            detail: 'Hanya saat Anda mengajukan izin sakit.',
        },
    ];

    function acceptConsent() {
        processingAction = 'accept';
        router.post(
            '/consent/accept',
            {},
            {
                onFinish: () => {
                    processingAction = null;
                },
            },
        );
    }

    function declineConsent() {
        processingAction = 'decline';
        router.post(
            '/consent/decline',
            {},
            {
                onFinish: () => {
                    processingAction = null;
                },
            },
        );
    }
</script>

<AppHead title="Persetujuan UU PDP" />

<div class="flex flex-col gap-6">
    <ul
        class="divide-y divide-border rounded-2xl border border-border bg-card"
    >
        {#each consentItems as item (item.title)}
            <li class="flex items-start gap-3 p-4">
                <span
                    class="flex size-9 shrink-0 items-center justify-center rounded-[10px] bg-muted text-muted-foreground"
                >
                    <item.icon class="size-[18px]" strokeWidth={1.5} />
                </span>
                <div class="min-w-0">
                    <p class="text-sm leading-5 font-medium text-foreground">
                        {item.title}
                    </p>
                    <p class="mt-0.5 text-xs leading-5 text-muted-foreground">
                        {item.detail}
                    </p>
                </div>
            </li>
        {/each}
    </ul>

    <p class="text-xs leading-5 text-muted-foreground">
        Data dikelola sesuai UU PDP dan hanya digunakan untuk keperluan absensi
        serta administrasi HR PT. LSI.
    </p>

    <div class="flex flex-col gap-3">
        <Button
            type="button"
            class="h-14 w-full rounded-[10px] bg-primary text-base font-medium text-primary-foreground transition-colors hover:bg-primary/90"
            disabled={processing}
            onclick={acceptConsent}
        >
            {#if processingAction === 'accept'}<Spinner />{/if}
            Setuju &amp; Lanjutkan
        </Button>

        <Button
            type="button"
            variant="outline"
            class="h-12 w-full rounded-[10px] border-border bg-transparent text-sm font-medium text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
            disabled={processing}
            onclick={declineConsent}
        >
            {#if processingAction === 'decline'}<Spinner />{/if}
            Tolak &amp; Keluar
        </Button>
    </div>
</div>
