const RAW_TECHNICAL_PATTERN =
    /^(No query results for model|The route .* could not be found|SQLSTATE\[|PDOException|Server Error|Call to a member function|Undefined (array key|variable|property|index)|Class ".*" not found)/i;

const MODEL_NOT_FOUND_MAP = {
    SupportRequest: 'Bu destek talebi bulunamadı veya silinmiş.',
    SupportMessage: 'Destek mesajı bulunamadı veya silinmiş.',
    MediaItem: 'İçerik bulunamadı veya silinmiş.',
    AudioTrack: 'Ses dosyası bulunamadı veya silinmiş.',
    AudioRequest: 'Ses isteği bulunamadı veya silinmiş.',
    Comment: 'Yorum bulunamadı veya silinmiş.',
    User: 'Kullanıcı bulunamadı.',
    VipPlan: 'VIP planı bulunamadı.',
    GatewayServer: 'Gateway sunucusu bulunamadı.',
};

function normalizeApiErrorMessage(rawMessage, status, data = {}) {
    if (status === 419) {
        return 'Oturum güvenlik anahtarı süresi doldu. Lütfen sayfayı yenileyin.';
    }

    const msg = typeof rawMessage === 'string' ? rawMessage.trim() : '';

    if (status === 401 && (!msg || msg === 'Unauthenticated.')) {
        return 'Oturumunuz sona erdi. Lütfen tekrar giriş yapın.';
    }

    if (status === 403 && (!msg || msg === 'This action is unauthorized.')) {
        return 'Bu işlemi yapmaya yetkiniz yok.';
    }

    if (status === 404) {
        const modelMatch = msg.match(/No query results for model \[[^\]]*\\([A-Za-z0-9_]+)\]/i);
        if (modelMatch && MODEL_NOT_FOUND_MAP[modelMatch[1]]) {
            return MODEL_NOT_FOUND_MAP[modelMatch[1]];
        }
        if (!msg || RAW_TECHNICAL_PATTERN.test(msg)) {
            return 'İstenen kayıt bulunamadı veya silinmiş olabilir.';
        }
    }

    if (status === 422 && data?.errors && typeof data.errors === 'object') {
        const firstFieldErrors = Object.values(data.errors).find(
            (list) => Array.isArray(list) && list.length > 0,
        );
        if (
            firstFieldErrors &&
            (!msg || msg === 'The given data was invalid.' || /\(and \d+ more errors?\)$/i.test(msg))
        ) {
            return String(firstFieldErrors[0]);
        }
    }

    if (status === 429 && (!msg || msg === 'Too Many Attempts.')) {
        return 'Çok fazla istek gönderdiniz. Lütfen kısa bir süre bekleyip tekrar deneyin.';
    }

    if (status >= 500 && (!msg || RAW_TECHNICAL_PATTERN.test(msg))) {
        return 'Sunucu tarafında beklenmeyen bir hata oluştu. Lütfen daha sonra tekrar deneyin.';
    }

    if (!msg || RAW_TECHNICAL_PATTERN.test(msg)) {
        return 'İşlem sırasında beklenmeyen bir hata oluştu.';
    }

    return msg;
}

const getCsrfToken = () => {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
};

const syncCsrfToken = (token) => {
    if (!token || typeof document === 'undefined') return;
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) {
        meta.setAttribute('content', token);
    }
};

export async function apiRequest(url, options = {}) {
    const isFormData = options.body instanceof FormData;
    const timeoutMs = options.timeoutMs !== undefined ? options.timeoutMs : (isFormData ? 0 : 45000);
    const headers = {
        Accept: 'application/json',
        'X-CSRF-TOKEN': getCsrfToken(),
        ...(options.body && !isFormData ? { 'Content-Type': 'application/json' } : {}),
        ...(options.headers || {}),
    };

    const controller = timeoutMs > 0 && !options.signal ? new AbortController() : null;
    const timeoutId = controller
        ? setTimeout(() => controller.abort(), timeoutMs)
        : null;

    let res;
    try {
        res = await fetch(`/api${url}`, {
            credentials: 'same-origin',
            cache: 'no-store',
            ...options,
            signal: options.signal || controller?.signal,
            headers,
        });
    } catch (err) {
        if (err?.name === 'AbortError') {
            throw new Error('İstek zaman aşımına uğradı. Değişiklikler arka planda işlenmiş olabilir, sayfayı yenileyip kontrol edin.');
        }
        throw new Error('Sunucuya bağlanılamadı. İnternet bağlantınızı kontrol edin.');
    } finally {
        if (timeoutId) clearTimeout(timeoutId);
    }

    const data = await res.json().catch(() => ({}));
    if (data?.csrf_token) {
        syncCsrfToken(data.csrf_token);
    }

    if (!res.ok) {
        const message = normalizeApiErrorMessage(data.message, res.status, data);
        const error = new Error(message);
        error.status = res.status;
        error.data = data;
        throw error;
    }

    return data;
}

const formatSpeed = (bps) => {
    if (!Number.isFinite(bps) || bps <= 0) return '0 KB/s';
    if (bps >= 1024 * 1024) return `${(bps / (1024 * 1024)).toFixed(2)} MB/s`;
    return `${Math.round(bps / 1024)} KB/s`;
};

const formatEta = (seconds) => {
    if (!Number.isFinite(seconds) || seconds <= 0) return '';
    const s = Math.round(seconds);
    if (s >= 3600) {
        const h = Math.floor(s / 3600);
        const m = Math.floor((s % 3600) / 60);
        return `${h} sa ${m} dk`;
    }
    if (s >= 60) {
        const m = Math.floor(s / 60);
        const rem = s % 60;
        return `${m} dk ${rem} sn`;
    }
    return `${s} sn`;
};

const attachProgressTracker = (xhr, onProgress, fallbackTotal = 0) => {
    if (typeof onProgress !== 'function') return;

    let lastTime = performance.now();
    let lastLoaded = 0;
    let smoothedBps = 0;

    xhr.upload.onprogress = (e) => {
        const total = e.lengthComputable && e.total > 0 ? e.total : fallbackTotal;
        const loaded = e.loaded || 0;
        const now = performance.now();
        const elapsedSec = (now - lastTime) / 1000;

        if (elapsedSec >= 0.25) {
            const instBps = (loaded - lastLoaded) / elapsedSec;
            smoothedBps = smoothedBps > 0 ? smoothedBps * 0.65 + instBps * 0.35 : instBps;
            lastTime = now;
            lastLoaded = loaded;
        } else if (smoothedBps === 0 && elapsedSec > 0 && loaded > 0) {
            smoothedBps = loaded / elapsedSec;
        }

        const rawPct = total > 0 ? Math.min(100, (loaded / total) * 100) : 0;
        const remaining = total > loaded && smoothedBps > 0 ? (total - loaded) / smoothedBps : 0;

        onProgress({
            percent: rawPct,
            percentLabel: rawPct > 0 && rawPct < 1 ? rawPct.toFixed(2) : rawPct.toFixed(1),
            loaded,
            total,
            speedBps: smoothedBps,
            speedText: formatSpeed(smoothedBps),
            etaText: formatEta(remaining),
        });
    };
};

export function apiUpload(url, formData, onProgress, fallbackTotal = 0, signal = null) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open('POST', `/api${url}`);
        xhr.withCredentials = true;
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-CSRF-TOKEN', getCsrfToken());

        attachProgressTracker(xhr, onProgress, fallbackTotal);

        const onAbort = () => xhr.abort();
        if (signal) {
            if (signal.aborted) {
                const err = new Error('Yükleme iptal edildi.');
                err.name = 'AbortError';
                reject(err);
                return;
            }
            signal.addEventListener('abort', onAbort, { once: true });
        }

        const cleanup = () => signal?.removeEventListener('abort', onAbort);

        xhr.onload = () => {
            cleanup();
            let data = {};
            try {
                data = JSON.parse(xhr.responseText || '{}');
            } catch {
                // keep empty object
            }

            if (xhr.status >= 200 && xhr.status < 300) {
                resolve(data);
            } else {
                const message = normalizeApiErrorMessage(
                    data.message || `Yükleme başarısız (HTTP ${xhr.status}).`,
                    xhr.status,
                    data,
                );
                const error = new Error(message);
                error.status = xhr.status;
                error.data = data;
                reject(error);
            }
        };

        xhr.onabort = () => {
            cleanup();
            const err = new Error('Yükleme iptal edildi.');
            err.name = 'AbortError';
            reject(err);
        };
        xhr.onerror = () => {
            cleanup();
            reject(new Error('Ağ hatası nedeniyle yükleme tamamlanamadı.'));
        };
        xhr.send(formData);
    });
}

export function apiPutToUrl(url, file, onProgress, signal = null) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open('PUT', url);

        attachProgressTracker(xhr, onProgress, file?.size || 0);

        const onAbort = () => xhr.abort();
        if (signal) {
            if (signal.aborted) {
                const err = new Error('Yükleme iptal edildi.');
                err.name = 'AbortError';
                reject(err);
                return;
            }
            signal.addEventListener('abort', onAbort, { once: true });
        }

        const cleanup = () => signal?.removeEventListener('abort', onAbort);

        xhr.onload = () => {
            cleanup();
            if (xhr.status >= 200 && xhr.status < 300) {
                resolve();
            } else {
                reject(new Error(`S3/RustFS doğrudan yükleme hatası (HTTP ${xhr.status}).`));
            }
        };

        xhr.onabort = () => {
            cleanup();
            const err = new Error('Yükleme iptal edildi.');
            err.name = 'AbortError';
            reject(err);
        };
        xhr.onerror = () => {
            cleanup();
            reject(new Error('S3/RustFS doğrudan yükleme başarısız (CORS ayarını kontrol edin).'));
        };
        xhr.send(file);
    });
}

export const api = {
    get: (url) => apiRequest(url),
    post: (url, body) => apiRequest(url, { method: 'POST', body: JSON.stringify(body ?? {}) }),
    upload: (url, formData, onProgress, fallbackTotal, signal) => apiUpload(url, formData, onProgress, fallbackTotal, signal),
    putToUrl: (url, file, onProgress, signal) => apiPutToUrl(url, file, onProgress, signal),
    put: (url, body) => apiRequest(url, { method: 'PUT', body: JSON.stringify(body ?? {}) }),
    delete: (url) => apiRequest(url, { method: 'DELETE' }),
};
