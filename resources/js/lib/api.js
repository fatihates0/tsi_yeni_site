const getCsrfToken = () => {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
};

export async function apiRequest(url, options = {}) {
    const headers = {
        Accept: 'application/json',
        'X-CSRF-TOKEN': getCsrfToken(),
        ...(options.body ? { 'Content-Type': 'application/json' } : {}),
        ...(options.headers || {}),
    };

    const res = await fetch(`/api${url}`, {
        credentials: 'same-origin',
        ...options,
        headers,
    });

    const data = await res.json().catch(() => ({}));

    if (!res.ok) {
        const message = data.message || 'Bir hata oluştu.';
        throw new Error(message);
    }

    return data;
}

export const api = {
    get: (url) => apiRequest(url),
    post: (url, body) => apiRequest(url, { method: 'POST', body: JSON.stringify(body ?? {}) }),
    put: (url, body) => apiRequest(url, { method: 'PUT', body: JSON.stringify(body ?? {}) }),
    delete: (url) => apiRequest(url, { method: 'DELETE' }),
};
