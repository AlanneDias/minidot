// Legendas e contador do episódio -> overlay/g_cap<i>.png e g_cnt<n>.png. Uso: node overlay/render_graphics.js 01-lojista
const { chromium } = require('playwright'); const path = require('path'); const fs = require('fs');
const slug = process.argv[2] || '01-lojista'; const ep = JSON.parse(fs.readFileSync(path.join(__dirname, '../season01.json'), 'utf8')).episodes.find(e => e.slug === slug);
(async () => { const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1080, height: 400 } });
  const shot = async (qs, name) => { await p.goto('file://' + path.join(__dirname, 'graphics.html') + '?' + new URLSearchParams(qs)); await p.evaluate(() => document.fonts.ready); await p.waitForTimeout(250);
    await p.locator('body').screenshot({ path: path.join(__dirname, name), omitBackground: true }); };
  for (const [i, l] of ep.legendas.entries()) await shot({ t: l.texto, s: l.estilo }, `g_cap${i + 1}.png`);
  for (let n = 1; n <= ep.mensagens.length; n++) await shot({ n }, `g_cnt${n}.png`);
  await b.close(); })();
