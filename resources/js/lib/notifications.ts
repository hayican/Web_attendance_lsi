import { router } from '@inertiajs/svelte';
import { readXsrfToken } from '@/lib/gpsClient';

export type AppNotification = {
    id: string;
    title: string;
    message: string;
    read: boolean;
    url: string | null;
    created_at: string | null;
};

async function postNotificationAction(endpoint: string): Promise<boolean> {
    try {
        const res = await fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': readXsrfToken(),
            },
        });

        if (!res.ok) {
            return false;
        }

        router.reload({ only: ['notifications', 'unreadNotifications'] });
        return true;
    } catch {
        return false;
    }
}

export function markNotificationRead(id: string): Promise<boolean> {
    return postNotificationAction(
        `/notifications/${encodeURIComponent(id)}/read`,
    );
}

export function markAllNotificationsRead(): Promise<boolean> {
    return postNotificationAction('/notifications/read-all');
}

export function formatNotificationTime(iso: string | null): string {
    if (!iso) {
        return '';
    }

    const parsed = new Date(iso);
    const ms = parsed.getTime();
    if (Number.isNaN(ms)) {
        return '';
    }

    const diffSec = Math.max(0, Math.floor((Date.now() - ms) / 1000));
    if (diffSec < 60) {
        return 'Baru saja';
    }

    const diffMin = Math.floor(diffSec / 60);
    if (diffMin < 60) {
        return `${diffMin} mnt lalu`;
    }

    const diffHours = Math.floor(diffMin / 60);
    if (diffHours < 24) {
        return `${diffHours} jam lalu`;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).format(parsed);
}
