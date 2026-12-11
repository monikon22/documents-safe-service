import $ from 'jquery';

/**
 * JSON request with the CSRF token. Resolves on 2xx (including 204).
 */
export function apiRequest(options) {
    const token = document.querySelector('meta[name="csrf-token"]')?.content ?? '';

    return $.ajax({
        dataType: 'json',
        ...options,
        headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN': token,
            ...(options.headers ?? {}),
        },
    });
}

/**
 * Turns a failed jqXHR into a list of user-facing messages. The HTTP status is
 * checked before the body is touched because the server (413) or a proxy may
 * answer with an empty or non-JSON body.
 */
export function errorMessages(jqXHR, textStatus) {
    const status = jqXHR.status;
    const body = jqXHR.responseJSON;
    const message = typeof body?.message === 'string' && body.message !== '' ? body.message : null;

    if (status === 0) {
        return [textStatus === 'timeout'
            ? 'The request timed out. Please try again.'
            : 'Network error. Check your connection and try again.'];
    }
    if (status === 413) {
        return ['The file is too large.'];
    }
    if (status === 419) {
        return ['Your session has expired. Reload the page and try again.'];
    }
    if (status === 422 && body?.errors && typeof body.errors === 'object') {
        const list = Object.values(body.errors).flat().filter((item) => typeof item === 'string');
        if (list.length > 0) {
            return list;
        }
    }
    if (status === 429) {
        return [`${message ?? 'Too many requests.'} Please wait a moment and try again.`];
    }
    if (status >= 500) {
        return ['The server could not process the request. Please try again later.'];
    }
    if (status >= 200 && status < 300) {
        return ['Unexpected response from the server.'];
    }

    return [message ?? `Unexpected error (HTTP ${status}).`];
}

export function formatBytes(bytes) {
    if (bytes < 1024) {
        return `${bytes} B`;
    }
    const units = ['KB', 'MB', 'GB'];
    let value = bytes;
    let unit = -1;
    do {
        value /= 1024;
        unit += 1;
    } while (value >= 1024 && unit < units.length - 1);

    return `${value.toFixed(value >= 10 ? 0 : 1)} ${units[unit]}`;
}

const dateTimeFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'medium' });

/** Local time of an ISO 8601 timestamp. */
export function formatDateTime(iso) {
    return dateTimeFormat.format(new Date(iso));
}

/** 93784 -> "1d 2h 3m 4s"; leading zero units are dropped. */
export function formatRemaining(totalSeconds) {
    const days = Math.floor(totalSeconds / 86400);
    const hours = Math.floor((totalSeconds % 86400) / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = totalSeconds % 60;
    const parts = [];

    if (days > 0) {
        parts.push(`${days}d`);
    }
    if (days > 0 || hours > 0) {
        parts.push(`${hours}h`);
    }
    if (days > 0 || hours > 0 || minutes > 0) {
        parts.push(`${minutes}m`);
    }
    parts.push(`${seconds}s`);

    return parts.join(' ');
}
