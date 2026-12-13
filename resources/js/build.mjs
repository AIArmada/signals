import { copyFile } from 'node:fs/promises';

for (const file of ['transport.js', 'transport.d.ts']) {
    await copyFile(new URL(file, import.meta.url), new URL('dist/' + file, import.meta.url));
}
