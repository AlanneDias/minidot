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
const test = args.includes('--test'); // 1 take de 5 s por episódio (checa rosto gastando pouco crédito)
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

await mkdir(outDir, { recursive: true });
if (args.includes('--season')) { await season(); process.exit(0); }
const series = JSON.parse(await readFile(join(here, 'series.json'), 'utf8'));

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

// ---- Temporada 01 (tools/reel/season01.json) ----
// Uso: RUNWAY_API_KEY=... node tools/runway/generate.mjs --season [--test] [--dry] [slug ...]
// Referências do rosto: coloque fotos em tools/reel/refs/ (jpg/png). Nunca commitar (ver .gitignore).
// Saída: assets/videos/season01/<slug>-take<N>.mp4 (mudo; texto/mensagens/logo entram só na edição).
async function season() {
  const { readdir } = await import('node:fs/promises');
  const sdir = join(here, '../reel');
  const data = JSON.parse(await readFile(join(sdir, 'season01.json'), 'utf8'));
  const refsDir = join(sdir, 'refs');
  const refs = [];
  for (const f of (await readdir(refsDir).catch(() => [])).filter(f => /\.(jpe?g|png)$/i.test(f)).slice(0, 3)) {
    const mime = /png$/i.test(f) ? 'png' : 'jpeg';
    refs.push({ uri: `data:image/${mime};base64,${(await readFile(join(refsDir, f))).toString('base64')}`, tag: 'face' });
  }
  if (!refs.length) console.warn('! sem referências em tools/reel/refs/: o rosto NÃO será fiel.');
  const rules = 'Photorealistic vertical 9:16 mockumentary, handheld documentary camera, natural light. @face is the main person: keep face, long straight black hair, skin tone, proportions and ALL her tattoos (floral tattoos covering her right arm and forearm and hand) exactly as in the references; do not beautify or remove any trait. No text, logos, watermarks, captions or screens with readable text. Silent.';
  const out = join(outDir, 'season01'); await mkdir(out, { recursive: true });
  for (const ep of data.episodes) {
    if (only.length && !only.includes(ep.slug)) continue;
    const takes = [
      `${ep.cena}. @face concentrates on her work, a phone on the table lights up with a message, she tries to ignore it, jaw tense, side glance at the phone.`,
      `Another message arrives. @face stops working, rolls her eyes exaggeratedly with raised eyebrows, picks up the phone, types irritated, awkward pause, puts it down and resumes working.`,
      `Phone buzzes again. @face slowly turns her head and stares straight into the camera, deadpan, frustrated but funny, exhausted disbelief, held awkward silence, subtle sudden comedic push-in zoom on her face.`,
    ].slice(0, test ? 1 : 3);
    for (const [i, t] of takes.entries()) {
      const file = join(out, `${ep.slug}-take${i + 1}.mp4`);
      if (await exists(file)) { console.log(`= ${file} já existe`); continue; }
      const promptText = `${t} Outfit: ${ep.figurino}. ${rules}`;
      if (dry) { console.log(`[dry] ${ep.slug} take${i + 1}: ${promptText}`); continue; }
      console.log(`> ${ep.slug} take${i + 1}: imagem...`);
      const image = await run('/text_to_image', { model: 'gen4_image', promptText, ratio: '720:1280', ...(refs.length && { referenceImages: refs }) });
      console.log(`> ${ep.slug} take${i + 1}: vídeo...`);
      const video = await run('/image_to_video', { model: 'gen4_turbo', promptImage: image, promptText: t.replaceAll('@face', 'the woman'), ratio: '720:1280', duration: 5 });
      await writeFile(file, Buffer.from(await (await fetch(video)).arrayBuffer()));
      console.log(`✓ ${file}`);
    }
  }
}
