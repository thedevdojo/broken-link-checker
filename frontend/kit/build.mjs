// Builds a plugin's editor code into the one file DevDojo loads, `frontend/dist/plugin.js`:
// an ES module whose default export is the plugin's definition, with its stylesheet inside it.
//
//   node kit/build.mjs            from the plugin's frontend folder (kit/ is a copy of this package)
//
// React and the kit are the editor's own at run time (the shims); everything else the plugin
// imports, such as lucide-react, is bundled. Styles: Tailwind v4 over src/, against the
// editor's theme as a reference (theme.css), so the plugin carries only its own utilities.
import { build } from 'esbuild';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const kit = dirname(fileURLToPath(import.meta.url));
const root = process.cwd();
const scratch = mkdtempSync(join(tmpdir(), 'devdojo-plugin-'));

try {
  // Beside package.json, so Tailwind finds its own files in the plugin's node_modules.
  const input = join(root, '.plugin-input.css');
  writeFileSync(
    input,
    [
      '@layer theme, base, components, utilities;',
      '@import "tailwindcss/theme.css" layer(theme);',
      '@import "tailwindcss/utilities.css" layer(utilities);',
      `@import "${join(kit, 'theme.css')}";`,
      `@source "${join(root, 'src')}";`,
    ].join('\n'),
  );
  execFileSync(join(root, 'node_modules/.bin/tailwindcss'), ['-i', input, '-o', join(scratch, 'out.css'), '--minify'], { cwd: root, stdio: 'inherit' });
  rmSync(input);
  const css = readFileSync(join(scratch, 'out.css'), 'utf8');

  await build({
    entryPoints: [join(root, 'src/index.tsx')],
    outfile: join(root, 'dist/plugin.js'),
    bundle: true,
    format: 'esm',
    platform: 'browser',
    target: 'es2022',
    minify: true,
    jsx: 'automatic',
    legalComments: 'none',
    alias: {
      react: join(kit, 'shims/react.js'),
      'react/jsx-runtime': join(kit, 'shims/jsx-runtime.js'),
      'react/jsx-dev-runtime': join(kit, 'shims/jsx-runtime.js'),
      '@devdojo/plugin-kit': join(kit, 'src/index.ts'),
    },
    define: { __PLUGIN_CSS__: JSON.stringify(css), 'process.env.NODE_ENV': '"production"' },
    logLevel: 'info',
  });
  console.log(`built ${resolve(root, 'dist/plugin.js')}`);
} finally {
  rmSync(scratch, { recursive: true, force: true });
}
