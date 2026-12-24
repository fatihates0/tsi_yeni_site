/**
 * Recursively collects files from drag-and-drop DataTransfer (including nested folders
 * like "Season 1", "Season 2", "Season 3") and extracts episode codes from filenames or paths.
 */

export const VIDEO_EXTRACT_EXTENSIONS = ['mkv', 'mp4', 'm4v', 'mov'];

export function isExtractableVideoFile(file) {
    const ext = String(file?.name || '').split('.').pop()?.toLowerCase() || '';
    return VIDEO_EXTRACT_EXTENSIONS.includes(ext);
}

function readAllEntries(dirReader) {
    return new Promise((resolve, reject) => {
        const all = [];
        const step = () => {
            dirReader.readEntries((entries) => {
                if (!entries || entries.length === 0) {
                    resolve(all);
                } else {
                    all.push(...entries);
                    step();
                }
            }, reject);
        };
        step();
    });
}

async function traverseEntry(entry, prefix = '') {
    if (!entry) return [];
    if (entry.isFile) {
        return new Promise((resolve) => {
            entry.file(
                (file) => {
                    const relPath = prefix ? `${prefix}/${file.name}` : file.name;
                    resolve([{ file, relativePath: relPath }]);
                },
                () => resolve([])
            );
        });
    }
    if (entry.isDirectory) {
        const reader = entry.createReader();
        const children = await readAllEntries(reader);
        const nextPrefix = prefix ? `${prefix}/${entry.name}` : entry.name;
        const nested = [];
        for (const child of children) {
            const items = await traverseEntry(child, nextPrefix);
            nested.push(...items);
        }
        return nested;
    }
    return [];
}

/**
 * Collect all files from a drop event's DataTransfer, recursively traversing directories.
 * @param {DataTransfer} dataTransfer
 * @returns {Promise<Array<{file: File, relativePath: string}>>}
 */
export async function collectFilesFromDataTransfer(dataTransfer) {
    const items = Array.from(dataTransfer?.items || []);
    const entries = items
        .map((item) => (typeof item.webkitGetAsEntry === 'function' ? item.webkitGetAsEntry() : null))
        .filter(Boolean);

    if (entries.length > 0) {
        const collected = [];
        for (const entry of entries) {
            const res = await traverseEntry(entry, '');
            collected.push(...res);
        }
        return sortCollectedFiles(collected);
    }

    const files = Array.from(dataTransfer?.files || []);
    return sortCollectedFiles(
        files.map((file) => ({
            file,
            relativePath: file.webkitRelativePath || file.name,
        }))
    );
}

export function sortCollectedFiles(list) {
    return [...list].sort((a, b) =>
        (a.relativePath || a.file.name).localeCompare(b.relativePath || b.file.name, undefined, {
            numeric: true,
            sensitivity: 'base',
        })
    );
}

/**
 * Parse season & episode from filename or relative folder path (e.g. "Season 2/05.mkv" -> S02E05).
 */
export function parseEpisodeFromPath(fileName, relativePath = '') {
    const target = `${relativePath} ${fileName}`;
    const seMatch = target.match(/S(\d{1,2})\s*E(\d{1,2})/i);
    if (seMatch) {
        return {
            seasonNumber: String(parseInt(seMatch[1], 10)),
            episodeNumber: String(parseInt(seMatch[2], 10)),
        };
    }

    const xMatch = target.match(/\b(\d{1,2})x(\d{1,2})\b/i);
    if (xMatch) {
        return {
            seasonNumber: String(parseInt(xMatch[1], 10)),
            episodeNumber: String(parseInt(xMatch[2], 10)),
        };
    }

    const seasonMatch = relativePath.match(/(?:season|sezon|s)[._\-\s]*(\d{1,2})\b/i);
    const epMatch = fileName.match(/(?:episode|b[öo]l[üu]m|ep|e)[._\-\s]*(\d{1,3})\b/i)
        || fileName.match(/(?:^|[\s._-])(\d{1,2})(?=[\s._-]|\.mkv|\.mp4|\.m4v|\.mov)/i);

    if (seasonMatch && epMatch) {
        return {
            seasonNumber: String(parseInt(seasonMatch[1], 10)),
            episodeNumber: String(parseInt(epMatch[1], 10)),
        };
    }

    return { seasonNumber: '', episodeNumber: '' };
}
