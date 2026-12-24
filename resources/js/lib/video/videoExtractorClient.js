/**
 * Promise-based client wrapper around the videoDemuxer Web Worker.
 * Keeps UI responsive while streaming multi-GB MKV/MP4 files in the background.
 */
export class VideoExtractorClient {
    constructor() {
        this.worker = null;
        this.jobCounter = 0;
        this.pending = new Map();
    }

    ensureWorker() {
        if (!this.worker) {
            this.worker = new Worker(
                new URL('../../workers/videoDemuxer.worker.js', import.meta.url),
                { type: 'module' }
            );
            this.worker.onmessage = (event) => {
                const msg = event.data || {};
                const job = this.pending.get(msg.jobId);
                if (!job) return;

                if (msg.type === 'progress') {
                    job.onProgress?.(msg);
                } else if (msg.type === 'analyzed') {
                    this.pending.delete(msg.jobId);
                    job.resolve(msg.analysis);
                } else if (msg.type === 'extracted') {
                    this.pending.delete(msg.jobId);
                    job.resolve(msg.result);
                } else if (msg.type === 'error') {
                    this.pending.delete(msg.jobId);
                    const err = new Error(msg.message || 'Bilinmeyen video işleme hatası.');
                    if (msg.aborted) err.name = 'AbortError';
                    job.reject(err);
                }
            };
            this.worker.onerror = (err) => {
                for (const [, job] of this.pending) {
                    job.reject(new Error(err?.message || 'Video işleyici (Worker) başlatılamadı.'));
                }
                this.pending.clear();
                this.terminate();
            };
        }
        return this.worker;
    }

    analyze(file, onProgress) {
        const jobId = ++this.jobCounter;
        const worker = this.ensureWorker();
        return new Promise((resolve, reject) => {
            this.pending.set(jobId, { resolve, reject, onProgress });
            worker.postMessage({ type: 'analyze', jobId, payload: { file } });
        });
    }

    extract(audioTrackNumbers, subtitleTrackNumbers, onProgress) {
        const jobId = ++this.jobCounter;
        const worker = this.ensureWorker();
        return new Promise((resolve, reject) => {
            this.pending.set(jobId, { resolve, reject, onProgress });
            worker.postMessage({
                type: 'extract',
                jobId,
                payload: { audioTrackNumbers, subtitleTrackNumbers },
            });
        });
    }

    cancel() {
        if (this.worker) {
            this.worker.postMessage({ type: 'cancel' });
        }
    }

    terminate() {
        if (this.worker) {
            this.worker.terminate();
            this.worker = null;
        }
        for (const [, job] of this.pending) {
            const err = new Error('İşlem iptal edildi.');
            err.name = 'AbortError';
            job.reject(err);
        }
        this.pending.clear();
    }
}
