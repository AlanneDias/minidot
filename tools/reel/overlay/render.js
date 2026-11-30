// Gera overlay/msg1..6.png (mensagens em português, transparentes). Uso: node overlay/render.js
const { chromium } = require('playwright'); const path = require('path');
const slug = process.argv[2] || '01-lojista'; // Uso: node overlay/render.js <slug>
const msgs = JSON.parse(require('fs').readFileSync(path.join(__dirname, '../season01.json'), 'utf8')).episodes.find(e => e.slug === slug).mensagens;
(async () => { const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 900, height: 140 } });
  for (const [i, m] of msgs.entries()) { await p.goto(`file://${path.join(__dirname,'bubbles.html')}?m=${encodeURIComponent(m)}`); await p.evaluate(()=>document.fonts.ready); await p.waitForTimeout(300);
    await p.screenshot({ path: path.join(__dirname, `msg${i+1}.png`), omitBackground: true, clip:{x:0,y:0,width:900,height:132} }); }
  await b.close(); })();
