import { createRequire } from 'node:module';
const { chromium } = createRequire('/opt/node22/lib/node_modules/')('playwright');
import { mkdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
const here = dirname(fileURLToPath(import.meta.url));
mkdirSync(join(here, 'out'), { recursive: true });
const b = await chromium.launch();
const p = await b.newPage({ viewport: { width: 1080, height: 1920 } });
for (const n of [2, 3, 4]) {
  await p.goto(`file://${here}/cards.html?card=${n}`);
  await p.evaluate(() => document.fonts.ready);
  await p.screenshot({ path: join(here, `out/card${n}.png`) });
}
await b.close();
