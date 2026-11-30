// Cartões de um episódio a partir de season01.json. Uso: node tools/reel/cards/render_episode.js 01-lojista
const { chromium } = require('playwright'); const path = require('path'); const fs = require('fs');
const slug = process.argv[2]; const ep = JSON.parse(fs.readFileSync(path.join(__dirname, '../season01.json'), 'utf8')).episodes.find(e => e.slug === slug);
if (!ep) throw new Error('episódio não encontrado: ' + slug);
const out = path.join(__dirname, slug); fs.mkdirSync(out, { recursive: true });
(async () => { const b = await chromium.launch(); const pg = await b.newPage({ viewport: { width: 1080, height: 1920 } });
  for (const n of [1, 2, 3]) { const u = new URL('file://' + path.join(__dirname, 'cards.html')); u.search = new URLSearchParams({ c: n, p: ep.cartoes.problema, s: ep.cartoes.solucao, f: ep.cartoes.titulo_final || ep.cartoes.solucao }).toString();
    await pg.goto(u.href); await pg.evaluate(() => document.fonts.ready); await pg.waitForTimeout(500); await pg.screenshot({ path: path.join(out, `card${n}.png`) }); }
  await b.close(); })();
