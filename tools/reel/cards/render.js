// Renderiza cards/cards.html -> card1-3.png (1080x1920). Uso: node tools/reel/cards/render.js
const { chromium } = require('playwright'); const path = require('path');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1080, height: 1920 } });
  for (const n of [1, 2, 3]) {
    await p.goto(`file://${path.join(__dirname, 'cards.html')}?c=${n}`); await p.evaluate(() => document.fonts.ready); await p.waitForTimeout(500);
    await p.screenshot({ path: path.join(__dirname, `card${n}.png`) });
  }
  await b.close();
})();
