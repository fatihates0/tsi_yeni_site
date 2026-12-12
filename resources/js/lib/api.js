const getCsrfToken = () => {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
};

export async function apiRequest(url, options = {}) {
    const isFormData = options.body instanceof FormData;
    const headers = {
        Accept: 'application/json',
        'X-CSRF-TOKEN': getCsrfToken(),
        ...(options.body && !isFormData ? { 'Content-Type': 'application/json' } : {}),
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

export function apiUpload(url, formData, onProgress) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open('POST', `/api${url}`);
        xhr.withCredentials = true;
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-CSRF-TOKEN', getCsrfToken());

        if (typeof onProgress === 'function') {
            xhr.upload.onprogress = (e) => {
                if (e.lengthComputable && e.total > 0) {
                    onProgress(Math.round((e.loaded / e.total) * 100));
                }
            };
        }

        xhr.onload = () => {
            let data = {};
            try {
                data = JSON.parse(xhr.responseText || '{}');
            } catch {
                // keep empty object
            }

            if (xhr.status >= 200 && xhr.status < 300) {
                resolve(data);
            } else {
                reject(new Error(data.message || `Yükleme başarısız (HTTP ${xhr.status}).`));
            }
        };

        xhr.onerror = () => reject(new Error('Ağ hatası nedeniyle yükleme tamamlanamadı.'));
        xhr.send(formData);
    });
}

export function apiPutToUrl(url, file, onProgress) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open('PUT', url);

        if (typeof onProgress === 'function') {
            xhr.upload.onprogress = (e) => {
                if (e.lengthComputable && e.total > 0) {
                    onProgress(Math.round((e.loaded / e.total) * 100));
                }
            };
        }

        xhr.onload = () => {
            if (xhr.status >= 200 && xhr.status < 300) {
                resolve();
            } else {
                reject(new Error(`S3/RustFS doğrudan yükleme hatası (HTTP ${xhr.status}).`));
            }
        };

        xhr.onerror = () => reject(new Error('S3/RustFS doğrudan yükleme başarısız (CORS ayarını kontrol edin).'));
        xhr.send(file);
    });
}

export const api = {
    get: (url) => apiRequest(url),
    post: (url, body) => apiRequest(url, { method: 'POST', body: JSON.stringify(body ?? {}) }),
    upload: (url, formData, onProgress) => apiUpload(url, formData, onProgress),
    putToUrl: (url, file, onProgress) => apiPutToUrl(url, file, onProgress),
    put: (url, body) => apiRequest(url, { method: 'PUT', body: JSON.stringify(body ?? {}) }),
    delete: (url) => apiRequest(url, { method: 'DELETE' }),
};
