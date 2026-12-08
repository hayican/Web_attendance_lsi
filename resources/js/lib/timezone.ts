export function timezoneLabel(tz?: string | null, fallback = 'WIB'): string {
    if (tz === 'Asia/Jakarta') {
        return 'WIB';
    }

    if (tz === 'Asia/Makassar') {
        return 'WITA';
    }

    if (tz === 'Asia/Jayapura') {
        return 'WIT';
    }

    return tz && tz.trim() !== '' ? tz : fallback;
}
