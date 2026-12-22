/*
 * Link preview images (1200 x 630) for WorkWatch Pro's examples: one for each
 * organisation in AIWW_Examples::orgs(), and examples.png for the list and for
 * any example without its own. Run after adding an example, then commit:
 *   node tools/share-images.js        (needs PHP and Playwright)
 */
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const plugin = path.join(__dirname, '../plugin/ai-workwatch');
const orgs = JSON.parse(execFileSync('php', ['-r',
	'define("ABSPATH","/"); function __($s){return $s;} require $argv[1]; echo json_encode(AIWW_Examples::orgs());',
	path.join(plugin, 'includes/class-aiww-examples.php')], { encoding: 'utf8' }));
const font = fs.readFileSync(path.join(plugin, 'assets/manrope-latin.woff2')).toString('base64');
const esc = (s) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

const html = (name, note) => `<!doctype html><style>
@font-face{font-family:M;src:url(data:font/woff2;base64,${font}) format("woff2");font-weight:200 800}
*{box-sizing:border-box;margin:0}
body{width:1200px;height:630px;background:#1f3a5f;color:#fff;font-family:M,sans-serif;padding:72px 80px;display:flex;flex-direction:column}
.b{font-size:30px;font-weight:700}
.k{margin-top:auto;font-size:32px;font-weight:600;color:#c9d8ea}
h1{font-size:76px;line-height:1.12;font-weight:750;letter-spacing:-.02em;margin:14px 0 22px;text-wrap:balance}
.n{font-size:32px;line-height:1.4;color:#dfe8f3}
.f{margin-top:44px;font-size:28px;font-weight:700;color:#1f3a5f;background:#fff;border-radius:8px;padding:12px 22px;align-self:flex-start}
</style><p class="b">WorkWatch Pro</p><p class="k">AI workforce plan</p><h1>${esc(name)}</h1><p class="n">${esc(note)}</p><p class="f">Fictional example</p>`;

(async () => {
	const out = path.join(plugin, 'assets/share');
	fs.mkdirSync(out, { recursive: true });
	const browser = await chromium.launch();
	const page = await browser.newPage({ viewport: { width: 1200, height: 630 } });
	const all = [['examples', 'Worked examples for Australian employers', 'Finished plans for made-up organisations, free to read.']]
		.concat(Object.entries(orgs).map(([k, o]) => [k, o[0], o[1]]));
	for (const [key, name, note] of all) {
		await page.setContent(html(name, note));
		await page.evaluate(() => document.fonts.ready);
		if (await page.evaluate(() => document.documentElement.scrollHeight > 630)) { throw new Error(key + ': the text does not fit'); }
		await page.screenshot({ path: path.join(out, key + '.png') });
		console.log(key + '.png');
	}
	await browser.close();
})();
