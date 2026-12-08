import { build } from 'esbuild';
import { readFile, writeFile, unlink } from 'node:fs/promises';
import { resolve } from 'node:path';
import { execFileSync } from 'node:child_process';

const root = resolve(import.meta.dirname, '..');
const vendor = resolve(root, 'vendor');
await build({
    entryPoints: [resolve(root, 'resources/js/erd.js')],
    bundle: true, minify: true, format: 'iife',
    outfile: resolve(root, 'dist/erd.js'),
    loader: { '.css': 'empty' },
    plugins: [{ name: 'composer-vendor', setup(builder) {
        builder.onResolve({ filter: /vendor\/getartisanflow\/wireflow\// }, args => ({
            path: resolve(vendor, args.path.slice(args.path.indexOf('getartisanflow/'))),
        }));
    } }],
});
const temporaryCss = resolve(root, 'resources/css/.erd-build.css');
try {
    const css = (await readFile(resolve(root, 'resources/css/app.css'), 'utf8'))
        .replaceAll('../../../../vendor/', vendor + '/');
    await writeFile(temporaryCss, css);
    execFileSync(resolve(root, 'node_modules/.bin/tailwindcss'), [
        '-i', temporaryCss, '-o', resolve(root, 'dist/erd.css'), '--minify',
    ], { cwd: root, stdio: 'inherit' });
} finally {
    await unlink(temporaryCss).catch(() => {});
}
