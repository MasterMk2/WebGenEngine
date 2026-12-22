// Local server for the editor prototype: serves packages/ so the editor can import ../source.
// node packages/editor/serve.mjs [port]   ->  http://127.0.0.1:8765/editor/
import { createServer } from 'node:http';
import { readFile, readdir } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { join, normalize, extname, sep } from 'node:path';

const root = fileURLToPath(new URL('..', import.meta.url));
const port = Number(process.argv[2] ?? process.env.PORT ?? 8765);
const types = {
  '.html': 'text/html; charset=utf-8',
  '.mjs': 'text/javascript; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.txt': 'text/plain; charset=utf-8',
  '.svg': 'image/svg+xml',
};

/**
 * A language's tables of words as one (words/<language>.json, admin-english.md §2.7), as StaticFiles.php
 * makes it: each group's keys, the groups in the order of their names, then packages/source's (§36); a
 * group that is no object passed over.
 */
async function wordsOf(language) {
  const all = Object.create(null);
  for (const dir of [join(root, 'editor', 'words', language), join(root, 'source', 'words', language)]) {
    for (const name of (await readdir(dir)).filter((f) => f.endsWith('.json')).sort()) {
      try {
        const table = JSON.parse(await readFile(join(dir, name), 'utf8'));
        if (table !== null && typeof table === 'object' && !Array.isArray(table)) Object.assign(all, table);
      } catch {
        // As the editor passes over a group it cannot read.
      }
    }
  }
  return JSON.stringify(all);
}

createServer(async (req, res) => {
  const url = new URL(req.url, 'http://localhost');
  if (url.pathname === '/') {
    res.writeHead(302, { location: '/editor/' }).end();
    return;
  }
  const words = /^\/editor\/words\/(ja|en)\.json$/.exec(url.pathname);
  if (words) {
    res.writeHead(200, { 'content-type': types['.json'], 'cache-control': 'no-store' }).end(await wordsOf(words[1]));
    return;
  }
  let path = normalize(join(root, decodeURIComponent(url.pathname)));
  if (!path.startsWith(root) || path.includes(`${sep}.`)) {
    res.writeHead(403).end();
    return;
  }
  if (url.pathname.endsWith('/')) path = join(path, 'index.html');
  try {
    const body = await readFile(path);
    res.writeHead(200, { 'content-type': types[extname(path)] ?? 'application/octet-stream', 'cache-control': 'no-store' }).end(body);
  } catch {
    res.writeHead(404).end();
  }
}).listen(port, '127.0.0.1', () => console.log(`editor: http://127.0.0.1:${port}/editor/`));
