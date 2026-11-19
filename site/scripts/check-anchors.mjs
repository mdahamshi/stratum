import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const siteDir = resolve(__dirname, '..');

function shouldSkip(rel) {
  if (rel.split('/').includes('node_modules')) return true;
  if (rel.includes('.vitepress/dist')) return true;
  if (rel.includes('.vitepress/cache')) return true;
  return false;
}

function walk(dir, out = []) {
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    const full = join(dir, entry.name);
    const rel = relative(siteDir, full);
    if (entry.isDirectory()) {
      if (shouldSkip(rel + '/')) continue;
      walk(full, out);
    } else if (entry.isFile() && entry.name.endsWith('.md')) {
      out.push(full);
    }
  }
  return out;
}

const rControl = /[\u0000-\u001f]/g;
const rSpecial = /[\s~`!@#$%^&*()\-_+=[\]{}|\\;:\"'“”‘’<>,.?/]+/g;
const rCombining = /[\u0300-\u036F]/g;
const slugify = (str) => str
  .normalize('NFKD')
  .replace(rCombining, '')
  .replace(rControl, '')
  .replace(rSpecial, '-')
  .replace(/-{2,}/g, '-')
  .replace(/^-+|-+$/g, '')
  .replace(/^(\d)/, '_$1')
  .toLowerCase();

function collectHeadings(filePath) {
  const content = readFileSync(filePath, 'utf8');
  const lines = content.split(/\r?\n/);
  const headings = [];
  let inCode = false;
  for (const line of lines) {
    if (/^`{3,}/.test(line)) {
      inCode = !inCode;
      continue;
    }
    if (inCode) continue;
    const m = line.match(/^#{1,6} /);
    if (m) {
      const text = line.replace(/^#{1,6} /, '');
      headings.push(slugify(text));
    }
  }
  return headings;
}

const files = walk(siteDir);
let totalLinks = 0;
const broken = [];

for (const file of files) {
  const content = readFileSync(file, 'utf8');
  const lines = content.split(/\r?\n/);
  let inCode = false;
  lines.forEach((line, idx) => {
    if (/^`{3,}/.test(line)) {
      inCode = !inCode;
      return;
    }
    if (inCode) return;
    const re = /\]\(([^)\s]*)#([^)\s]+)\)/g;
    let m;
    while ((m = re.exec(line)) !== null) {
      const target = m[1];
      const fragment = m[2];
      if (target.startsWith('http://') || target.startsWith('https://')) continue;
      totalLinks++;
      const relTarget = target.startsWith('/') ? target.slice(1) : target;
      const base = target.startsWith('/') ? siteDir : dirname(file);
      const fullBase = join(base, relTarget);
      const cands = [];
      if (fullBase.endsWith('.md')) cands.push(fullBase);
      cands.push(fullBase + '.md');
      cands.push(join(fullBase, 'index.md'));
      let resolved = null;
      if (target === '') {
        resolved = file;
      } else {
        for (const c of cands) {
          try {
            if (statSync(c).isFile()) { resolved = c; break; }
          } catch {}
        }
      }
      if (!resolved) {
        broken.push(`${relative(siteDir, file)}:${idx + 1}: no page for ${target}`);
        continue;
      }
      const headings = collectHeadings(resolved);
      if (!headings.includes(fragment)) {
        broken.push(`${relative(siteDir, file)}:${idx + 1}: unresolved anchor #${fragment} in ${target}`);
      }
    }
  });
}

if (broken.length > 0) {
  for (const b of broken) process.stderr.write(b + '\n');
  process.exit(1);
} else {
  process.stdout.write(`Validated ${totalLinks} fragment links\n`);
  process.exit(0);
}
