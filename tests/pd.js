/**
 * Position descriptions: how well the duty finder reads the benchmark in
 * tests/pd-benchmark.json, and that the same text always
 * gives the same list. Run: node tests/pd.js [-v]
 *
 * Each document is laid out in several ways that people really paste (bullets,
 * wrapped bullets, numbers, no bullets at all). "tune" documents were used to
 * write the rules; "held" ones were added after the rules were fixed.
 */
const path = require('path'), root = path.join(__dirname, '../plugin/ai-workwatch/');
const PD = require(root + 'assets/aiww-pd.js'), B = require('./pd-benchmark.json'), verbose = process.argv.includes('-v');
let bad = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) { bad++; } };
const wrap = (t, n, pad) => { let out = '', line = ''; t.split(' ').forEach(w => { if ((line + ' ' + w).length > n) { out += (out ? '\n' + pad : '') + line; line = w; } else { line += (line ? ' ' : '') + w; } }); return out + (out ? '\n' + pad : '') + line; };
const LAYOUT = {
	bullets: d => d.sections.map(s => s[0] + '\n' + s[1].map(i => '• ' + i[0]).join('\n')).join('\n\n'),
	wrapped: d => d.sections.map(s => s[0].toUpperCase() + '\n' + s[1].map(i => '•\t' + wrap(i[0], 60, '') + '.').join('\n')).join('\n'),
	numbered: d => d.sections.map(s => s[0] + ':\n' + s[1].map((i, n) => (n + 1) + '. ' + i[0] + ';').join('\n')).join('\n\n'),
	plain: d => d.sections.map(s => s[0] + '\n' + s[1].map(i => i[0]).join('\n')).join('\n\n')
};
const key = t => t.toLowerCase().replace(/…$/, '').replace(/[^a-z0-9]+/g, ' ').trim();
function score(docs, layout) {
	const r = { hit: 0, miss: 0, extra: 0, gen: 0, n: 0 };
	docs.forEach(d => {
		const got = PD.parse(LAYOUT[layout](d)), want = {};
		d.sections.forEach(s => s[1].forEach(i => { want[key(i[0])] = i[1]; }));
		const have = {};
		got.tasks.forEach(t => { have[key(t.text)] = t; const k = want[key(t.text)]; if (k !== 'x' && k !== 'd' && k !== 'g') { r.extra++; if (verbose) { console.log('  extra [' + layout + '] ' + d.title + ': ' + t.text); } } });
		Object.keys(want).forEach(k => {
			if (want[k] === 'o' || want[k] === 'x') { return; }
			if (!have[k]) { r.miss++; if (verbose) { console.log('  missed [' + layout + '] ' + d.title + ': ' + k); } return; }
			r.hit++; r.n++;
			if (have[k].general === (want[k] === 'g')) { r.gen++; } else if (verbose && layout === 'bullets') { console.log('  ' + (want[k] === 'g' ? 'general, but ticked' : 'a duty, but unticked') + ': ' + k); }
		});
	});
	r.recall = r.hit / (r.hit + r.miss); r.precision = r.hit / (r.hit + r.extra); r.general = r.gen / r.n;
	return r;
}
const pc = x => (100 * x).toFixed(1) + '%';
['tune', 'held', 'final'].forEach(set => {
	const docs = B.docs.filter(d => d.set === set);
	if (!docs.length) { return; }
	Object.keys(LAYOUT).forEach(l => {
		const r = score(docs, l);
		ok(r.recall >= 0.9 && r.precision >= 0.88, `${set}, ${l}: ${docs.length} documents, found ${r.hit} of ${r.hit + r.miss} duties (${pc(r.recall)}), ${r.extra} wrongly included (precision ${pc(r.precision)}), shared obligations told apart ${pc(r.general)}`);
	});
});
ok(B.docs.every(d => Object.keys(LAYOUT).every(l => { const t = LAYOUT[l](d), a = JSON.stringify(PD.parse(t)); return [1, 2, 3, 4].every(() => JSON.stringify(PD.parse(t)) === a); })), 'the same text gives the same list every time');
// Two faults found in employers' own PDFs: a header repeated on each page, and a bullet set smaller than its text.
const at = (x, y, h, s, w) => ({ str: s, width: w || s.length * 5, transform: [h, 0, 0, h, x, y] });
const pages = [
	[at(40, 800, 11, 'Position Description'), at(40, 700, 11, 'Key responsibilities'), at(43, 672, 8, '•', 3), at(61, 672, 11, 'Process daily and recurring requests relating to student', 490), at(61, 659, 11, 'enrolment and fees.'), at(40, 20, 9, 'Page 1 of 2')],
	[at(40, 800, 11, 'Position Description'), at(43, 760, 8, '•', 3), at(61, 760, 11, 'Prepare weekly reports for the manager'), at(43, 747, 8, '•', 3), at(61, 747, 11, 'Answer phone and counter enquiries'), at(40, 20, 9, 'Page 2 of 2')]
];
const read = PD.parse(PD.unrepeat(pages).map(PD.pageText).join('\n')).tasks.map(t => t.text);
ok(JSON.stringify(read) === JSON.stringify(['Process daily and recurring requests relating to student enrolment and fees', 'Prepare weekly reports for the manager', 'Answer phone and counter enquiries']), 'a repeated page header does not end the duties, and a line under a small bullet stays with it');
module.exports = { LAYOUT, B };
process.exitCode = bad ? 1 : 0;
