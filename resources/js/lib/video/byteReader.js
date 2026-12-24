/**
 * Streaming chunked reader over a browser File/Blob (or Uint8Array for tests).
 * Never loads the entire video file into RAM; reads only requested byte windows.
 */
export class StreamingFileReader {
    /**
     * @param {File|Blob|Uint8Array} source
     * @param {number} chunkSize
     */
    constructor(source, chunkSize = 4 * 1024 * 1024) {
        this.source = source;
        this.chunkSize = chunkSize;
        this.isTypedArray = source instanceof Uint8Array;
        this.size = this.isTypedArray ? source.byteLength : source.size;
        this.cacheOffset = -1;
        this.cacheBuffer = null;
        this.cancelled = false;
    }

    cancel() {
        this.cancelled = true;
    }

    assertNotCancelled() {
        if (this.cancelled) {
            const err = new Error('İşlem kullanıcı tarafından iptal edildi.');
            err.name = 'AbortError';
            throw err;
        }
    }

    /**
     * Read `length` bytes starting at `offset`.
     * Uses a sliding window cache to avoid repeated slice() calls on sequential reads.
     * @param {number} offset
     * @param {number} length
     * @returns {Promise<Uint8Array>}
     */
    async readBytes(offset, length) {
        this.assertNotCancelled();
        if (offset < 0 || offset >= this.size || length <= 0) {
            return new Uint8Array(0);
        }
        const safeLength = Math.min(length, this.size - offset);

        if (this.isTypedArray) {
            return this.source.subarray(offset, offset + safeLength);
        }

        // Fast path: served from current window cache
        if (
            this.cacheBuffer &&
            offset >= this.cacheOffset &&
            offset + safeLength <= this.cacheOffset + this.cacheBuffer.byteLength
        ) {
            const rel = offset - this.cacheOffset;
            return this.cacheBuffer.subarray(rel, rel + safeLength);
        }

        // If request is larger than chunkSize, read directly without polluting cache
        if (safeLength > this.chunkSize) {
            const ab = await this.source.slice(offset, offset + safeLength).arrayBuffer();
            this.assertNotCancelled();
            return new Uint8Array(ab);
        }

        // Fill window cache starting at `offset`
        const windowEnd = Math.min(this.size, offset + this.chunkSize);
        const ab = await this.source.slice(offset, windowEnd).arrayBuffer();
        this.assertNotCancelled();
        this.cacheOffset = offset;
        this.cacheBuffer = new Uint8Array(ab);
        return this.cacheBuffer.subarray(0, Math.min(safeLength, this.cacheBuffer.byteLength));
    }

    async readUint32BE(offset) {
        const b = await this.readBytes(offset, 4);
        if (b.length < 4) return 0;
        return ((b[0] << 24) | (b[1] << 16) | (b[2] << 8) | b[3]) >>> 0;
    }

    async readUint64BE(offset) {
        const b = await this.readBytes(offset, 8);
        if (b.length < 8) return 0;
        const hi = ((b[0] << 24) | (b[1] << 16) | (b[2] << 8) | b[3]) >>> 0;
        const lo = ((b[4] << 24) | (b[5] << 16) | (b[6] << 8) | b[7]) >>> 0;
        return hi * 4294967296 + lo;
    }
}
