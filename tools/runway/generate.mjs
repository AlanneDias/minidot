#!/usr/bin/env node
// Gera a série de vídeos definida em series.json via API do Runway.
// Uso: RUNWAY_API_KEY=... node tools/runway/generate.mjs [slug ...] [--dry]
// Fluxo por episódio: texto -> imagem (gen4_image) -> vídeo (gen4_turbo). Saída: assets/videos/<slug>.mp4
import { readFile, writeFile, mkdir, access } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const API = 'https://api.dev.runwayml.com/v1';
const here = dirname(fileURLToPath(import.meta.url));
const outDir = join(here, '../../assets/videos');
const args = process.argv.slice(2);
const dry = args.includes('--dry');
const only = args.filter(a => !a.startsWith('--'));
const key = process.env.RUNWAY_API_KEY;
if (!key && !dry) { console.error('Defina RUNWAY_API_KEY.'); process.exit(1); }

const headers = { Authorization: `Bearer ${key}`, 'X-Runway-Version': '2024-11-06', 'Content-Type': 'application/json' };

async function call(path, init) {
  const r = await fetch(API + path, { ...init, headers });
  if (!r.ok) throw new Error(`${path} -> ${r.status} ${await r.text()}`);
  return r.json();
}
async function run(path, body) {
  const { id } = await call(path, { method: 'POST', body: JSON.stringify(body) });
  for (;;) {
    await new Promise(r => setTimeout(r, 5000));
    const t = await call(`/tasks/${id}`, { method: 'GET' });
    if (t.status === 'SUCCEEDED') return t.output[0];
    if (t.status === 'FAILED' || t.status === 'CANCELLED') throw new Error(`${id}: ${t.status} ${t.failure ?? ''}`);
  }
}
const exists = p => access(p).then(() => true, () => false);

const series = JSON.parse(await readFile(join(here, 'series.json'), 'utf8'));
await mkdir(outDir, { recursive: true });

for (const ep of series.episodes) {
  if (only.length && !only.includes(ep.slug)) continue;
  const file = join(outDir, `${ep.slug}.mp4`);
  if (await exists(file)) { console.log(`= ${ep.slug} já existe, pulando`); continue; }
  const promptText = `${ep.prompt}. ${series.style}`;
  if (dry) { console.log(`[dry] ${ep.slug}: ${promptText}`); continue; }
  console.log(`> ${ep.slug}: imagem...`);
  const image = await run('/text_to_image', { model: 'gen4_image', promptText, ratio: series.ratio });
  console.log(`> ${ep.slug}: vídeo...`);
  const video = await run('/image_to_video', { model: 'gen4_turbo', promptImage: image, promptText: ep.prompt, ratio: series.ratio, duration: series.duration });
  await writeFile(file, Buffer.from(await (await fetch(video)).arrayBuffer()));
  console.log(`✓ ${ep.slug} -> ${file}`);
}
