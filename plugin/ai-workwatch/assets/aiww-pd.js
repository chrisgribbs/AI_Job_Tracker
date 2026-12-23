/*
 * Reads a position description in the browser and finds its duties.
 *
 * Nothing here sends anything anywhere. A Word file is unzipped and read here; a
 * PDF is read with Mozilla's PDF.js (assets/pdfjs), loaded only when needed.
 * parse() uses fixed rules, not AI, so the same text always gives the same list,
 * and every duty is wording found in the document. Lines it leaves out are
 * returned too, so a person can add back anything it missed.
 * tests/pd.js measures it against data/pd-benchmark.json.
 */
(function () {
	'use strict';
	var MAX_FILE = 10 * 1024 * 1024, MAX_XML = 20 * 1024 * 1024, MAX_TEXT = 60000, MAX_TASK = 200, MAX_TASKS = 60;

	var BULLET = /^\s*(?:[•●▪◦‣·∙■□➢➤►✓✔\uF0B7\uF0A7\uF0D8*–—-]|o(?=\s)|\(?(?:\d{1,2}|[a-z]|[ivx]{1,4})[.)](?=\s))\s*/;
	var DUTY = /\b(dut(y|ies)|responsib\w*|accountabilit(y|ies)|responsible for|you('|’)?ll (be )?do(ing)?|you will (be )?do(ing)?|you will (take ownership|lead|manage)|key (tasks|result areas?|functions|activities|deliverables)|main tasks|tasks|in this role|the position (parameters|involves)|day[- ]to[- ]day|what the (role|job) involves|the role involves|service delivery)\b/i;
	var OTHER = /\b(qualifications?|criteria|requirements?|requires?|essential|desirable|skills?|experience|knowledge|attributes|abilit(y|ies)|about (us|you|the (company|organi[sz]ation|team|employer))|who we are|who you are|benefits|perks|(ideal|successful|right|suitable) (candidate|applicant)s?|applicants|offer|you('|’)?ll (bring|need|have|get)|you (will )?(bring|need|have)|we('|’)?re looking for|looking for|bring|values|vision|mission|apply|application|competenc(y|ies)|capabilit(y|ies)|reporting|reports to|(?:key|working|internal|external|reporting) relationships|^relationships$|stakeholders|challenges|corporate|obligations|acknowledge?ments?|salary|remuneration|conditions|employment|purpose|objectives?|primary relationships|decision[- ]making|flexible working|why (join|work)|the position has|organi[sz]ational accountabilities|indicators|checks?|child safe|person specification|selection|dimensions|delegations?|authorit(y|ies)|overview|background|summary|company|scope|location|classification|award|disclaimer|agreement|signature|equal opportunity|diversity)\b/i;
	/* Obligations that nearly every job shares. They say little about what a role spends its time on, so they start unticked. */
	var GENERAL = [
		/\b(comply|compliance|adhere|adherence|act|work|conduct|abide|align\w*|familiar\w*)\b.{0,60}\b(code of conduct|values|policies|procedures)\b/i,
		/\b(meet|meets|follow|apply|ensure)\b.{0,60}\b(organisational|legislative|legislation|accreditation)\b.{0,40}\b(requirements|legislation|practice models|procedures)\b|\bincident management process|\b(practice framework|vision and mission|employer of choice)\b|\b(comply|compliance) with .{0,50}\b(requirements|regulations|standards|legislation|guidelines)\b|\b(according to|in line with) .{0,40}\b(regulations|guidelines|values|policies|procedures)\b|\bprofessional boundaries\b|\bongoing .{0,20}training\b|\bsuitab\w* to work\b/i,
		/\bcode of conduct\b|\bconflicts? of interest\b|\bequal (employment )?opportunit/i,
		/\b(other|additional|reasonabl[ey])\b.{0,40}\b(duties|tasks)\b|\bduties as (directed|required|requested)\b/i,
		/\b(own|others|safety culture|safe work(place|ing)|hazards|near misses)\b.{0,50}\b(health|safety|incidents|hazards|environment|wellbeing)\b|\bhealth (and|&) safety\b|\b(whs|ohs|oh&s|wh&s)\b|\bsafety (culture|standards|procedures|policies)\b/i,
		/\b(mandatory|compulsory|required) training\b|\b(performance (review|appraisal|development)|professional development|supervision sessions|industry currency|professional (conduct|proficiency)|supervision and performance)\b/i,
		/\b(safety|protection|wellbeing|safe).{0,40}\bchildren\b|\bchildren\b.{0,40}\b(safety|safe|protection|suitab\w*)\b|\bchild safe/i,
		/\b(positive|respectful|collaborative|inclusive|supportive)\b.{0,50}\b(workplace|work environment|team environment|(team |workplace )?culture)\b|\bculture of continuous improvement\b|\bcollaborative culture\b/i,
		/\b(appropriate|responsible|efficient) use of resources\b|\bwork(ing)? (collaborativ|co-?operativ)ely\b|\bcooperate with colleagues\b|\bcollaborate (with colleagues|across)\b|\bacross teams\b|\bteam meetings\b|\bteam discussions\b|\bgroup cohesion\b/i,
		/\bkeep(ing)? (your )?(knowledge|skills)\b|\b(maintain|keep)\w* .{0,30}\b(skills current|proficiency)\b/i
	];
	var VERBS = ' abide accept accompany achieve act adapt address administer adjust adopt advise allocate analyse analyze answer apply arrange assemble assess assist attend audit book build calculate care carry change chase check clean coach code collaborate collate combine collect communicate compile complete comply conduct consult contribute control cook cooperate coordinate co-ordinate counsel create cut deal declare delegate deliver demonstrate design detect determine develop diagnose direct dismantle do dispatch display document draft drive edit empower enable enhance embrace encourage engage enter escalate ensure enter establish evaluate examine facilitate file find finish fit forecast follow foster gather generate give greet guide handle help hire host identify implement improve inform input inspect inspire install interpret interview investigate issue join keep lead liaise lift load log look maintain make manage market match meet mentor monitor motivate move negotiate notify open operate obtain offer order organise organize oversee package pack participate perform pick plan post prepare present prioritise process procure produce promote provide publish purchase reach receive recall recommend reconcile record recruit reduce reflect refer register repair replace report represent respect research resolve respond restock return review roster run schedule scan schedule screen seek secure sell send serve service set share sort source stock store suggest supervise support take teach tend test track train transport troubleshoot undertake unpack update uphold use verify visit wash welcome work write ';

	function verb(word) {
		var w = String(word || '').toLowerCase().replace(/[^a-z-]/g, ''), has = function (x) { return VERBS.indexOf(' ' + x + ' ') >= 0; };
		return !!w && (has(w) || has(w.replace(/s$/, '')) || has(w.replace(/es$/, '')) || has(w.replace(/ies$/, 'y')) || has(w.replace(/ing$/, '')) || has(w.replace(/ing$/, 'e')) || has(w.replace(/(.)\1ing$/, '$1')));
	}
	/* Headings that sometimes hold the duties and sometimes only an introduction. */
	var MAYBE = /\b(purpose|about the (role|job|position)|the (role|position|job)|(role|position|job) (summary|overview|description|statement)|position parameters)\b|^description$/i;
	/* The first word, past a subject ("The role manages", "You will manage") or an adverb ("Actively promote"). */
	function startsWithVerb(t) {
		var w = t.replace(/^(?:(?:the|this) (?:[\w-]+ ){0,3}?(?:role|position|job|officer|worker|manager|coordinator|assistant)|it|you(?:'|’)ll|you|they)(?: (?:will|is to|also|may|must|need to|be required to))* /i, '').split(/\s+/); return verb(w[0]) || (/ly$/i.test(w[0]) && verb(w[1]));
	}
	function words(t) { return t.split(/\s+/).filter(Boolean); }
	function key(t) { return t.toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim(); }
	function tidy(t) {
		t = t.replace(/[\w.+-]+@[\w-]+\.[\w.-]+/g, '').replace(/(?:\+?61|\(?0\d\)?)[\d\s()-]{7,}\d/g, '').replace(/\s+/g, ' ').replace(/[\s;,.:]+(and|or)?$/i, '').trim();
		if (t.length > MAX_TASK) { t = t.slice(0, MAX_TASK - 1).replace(/\s+\S*$/, '') + '…'; }
		return t.charAt(0).toUpperCase() + t.slice(1);
	}
	function general(t) { return GENERAL.some(function (r) { return r.test(t); }); }

	/* Lines, with a bulleted or sentence line that was wrapped put back together. */
	function lines(text) {
		var out = [], bulleted = false;
		String(text || '').slice(0, MAX_TEXT).replace(/\r\n?/g, '\n').replace(/[\u00a0\t]+/g, ' ').replace(/[\u200b\ufeff]/g, '').split('\n').forEach(function (raw) {
			var s = raw.trim(), m = BULLET.exec(s), prev = out[out.length - 1], body = m ? s.slice(m[0].length).trim() : s, mark = /^#h\s/.test(s);
			if (!s) { bulleted = false; if (prev) { prev.end = true; } return; }
			if (/^(page )?\d+( of \d+)?$/i.test(s)) { return; }
			if (mark) { out.push({ text: s.slice(3).trim(), bullet: false, head: true, end: true }); bulleted = false; return; }
			if (m && !body) { out.push({ text: '', bullet: true, end: false }); bulleted = true; return; } // The bullet and its text can sit on separate lines.
			if (!m && prev && !prev.end && !prev.head && (prev.text === '' || /^[a-z(&]/.test(s) || /[,&–-]$|\b(and|or|the|of|to|in|with|for|a|by)$/.test(prev.text) || (prev.bullet && prev.text.length > 45 && !/[.;:]$/.test(prev.text) && /[.;]$/.test(s))) && (prev.bullet || prev.text.length > 45)) { prev.text = (prev.text + ' ' + s).trim(); return; }
			out.push({ text: body, bullet: !!m, num: !!m && /^\s*\(?[\divx]+[.)]/i.test(m[0]), end: false });
			bulleted = !!m || bulleted;
		});
		return out.filter(function (l) { return l.text; });
	}

	function parse(text) {
		var ls = lines(text), bullets = ls.filter(function (l) { return l.bullet && words(l.text).length > 5; }).length, state = '', any = false, seen = {}, tasks = [], left = [], more = 0;
		/* What a line is as a heading: 'duty', 'other', 'sub' (a heading of no known kind) or '' (not a heading). */
		function heading(l) {
			var t = l.text.replace(/[:\s]+$/, ''), n = words(t).length, first = words(t)[0], colon = /:$/.test(l.text), d, o;
			if (n > 9 || /[.;,]$/.test(l.text)) { return ''; }
			d = DUTY.exec(t); o = OTHER.exec(t);
			if (l.bullet && !((d || o) && (l.num || colon) && n <= 6 && !startsWithVerb(t))) { return ''; }
			if (!l.head && !colon && !titled(t, n) && startsWithVerb(t) && !/^(reports?|market\w*|work|service) /i.test(t + ' ') && !(t === t.toUpperCase() && /[A-Z]{4}/.test(t))) { return ''; }
			if (d && !(o && o.index <= d.index)) { return 'duty'; }
			if (MAYBE.test(t)) { return 'maybe'; }
			if (o) { return 'other'; }
			if (l.head || colon || (!l.bullet && titled(t, n))) { return 'sub'; }
			if (!l.bullet && (bullets ? n <= 5 : n <= 3) && first && /^[A-Z0-9]/.test(first)) { return 'sub'; }
			return '';
		}
		/* Two to five words, each with a capital, unbulleted while the list around it has bullets: "Building Relationships". */
		function titled(t, n) { return (bullets > 3 ? n > 1 : n > 2) && n <= 6 && words(t).every(function (w) { return /^[A-Z&]/.test(w) || /^(and|of|the|to|for|with|in)$/.test(w); }); }
		function push(t, isDuty) {
			var c = tidy(t), k = key(c);
			if (words(c).length < 2 || seen[k]) { return; }
			seen[k] = 1;
			if (!isDuty) { if (left.length < 80) { left.push(c); } return; }
			if (tasks.length >= MAX_TASKS) { more++; return; }
			tasks.push({ text: c, general: general(c) });
		}
		function sentences(t) { return t.split(/(?:[.!?]\s+(?=[A-Z])|;\s+)/); }
		ls.forEach(function (l) { if (heading(l) === 'duty') { any = true; } });
		/* A "purpose" or "about the role" section counts as duties when three or more of its lines start with something to do. */
		ls.forEach(function (l, i) {
			l.kind = heading(l);
			if (l.kind !== 'maybe') { return; }
			for (var j = i + 1, n = 0; j < ls.length && !heading(ls[j]); j++) { if (startsWithVerb(ls[j].text) && words(ls[j].text).length > 3) { n++; } }
			l.kind = n >= 3 ? 'list' : 'other';
		});
		ls.forEach(function (l) {
			var h = l.kind, t = l.text, prose = !l.bullet && words(t).length > 30, m;
			if (h === 'duty') { state = 'duty'; return; }
			if (h === 'list') { state = 'list'; return; }
			if (h === 'other') { state = 'other'; return; }
			if (h === 'sub') { if (state !== 'duty') { state = ''; } return; }
			if (state === 'duty') {
				if (prose || (!l.bullet && /[.!?]\s+[A-Z]/.test(t))) { sentences(t).forEach(function (s) { push(s, startsWithVerb(s.trim())); }); return; }
				if (!l.bullet && bullets > 3 && !startsWithVerb(t)) { push(t, false); return; } // An introduction above the list.
				push(t, true); return;
			}
			if (state === 'list') { push(t, startsWithVerb(t)); return; }
			if (!any && state !== 'other') {
				m = l.bullet || !prose ? [t] : sentences(t);
				m.forEach(function (s) { push(s, startsWithVerb(s.trim()) && words(s).length > 2); }); return;
			}
			push(t, false);
		});
		return { tasks: tasks, left: left, more: more, how: tasks.length ? (any || ls.some(function (l) { return l.kind === 'list'; }) ? 'section' : 'verbs') : 'none', cut: String(text || '').length > MAX_TEXT };
	}

	/* ------------------------------ Files ------------------------------ */
	function fail(msg) { var e = new Error(msg); e.say = msg; return e; }

	function unzip(buf, name) {
		var v = new DataView(buf), i = buf.byteLength - 22, stop = Math.max(0, i - 65557), n, p, dec = new TextDecoder();
		while (i >= stop && v.getUint32(i, true) !== 0x06054b50) { i--; }
		if (i < stop || i < 0) { throw fail('That Word file could not be read. Try saving it again as .docx, or paste the text.'); }
		n = v.getUint16(i + 10, true); p = v.getUint32(i + 16, true);
		while (n-- > 0 && p + 46 <= buf.byteLength && v.getUint32(p, true) === 0x02014b50) {
			var nl = v.getUint16(p + 28, true), size = v.getUint32(p + 20, true), how = v.getUint16(p + 10, true), at = v.getUint32(p + 42, true);
			if (dec.decode(new Uint8Array(buf, p + 46, nl)) === name) {
				var from = at + 30 + v.getUint16(at + 26, true) + v.getUint16(at + 28, true), bytes = new Uint8Array(buf, from, size);
				return how === 0 ? Promise.resolve(dec.decode(bytes)) : inflate(bytes);
			}
			p += 46 + nl + v.getUint16(p + 30, true) + v.getUint16(p + 32, true);
		}
		throw fail('That file is not a Word document this page can read. Try saving it as .docx, or paste the text.');
	}
	function inflate(bytes) {
		if (typeof DecompressionStream === 'undefined') { throw fail('This browser is too old to open Word files here. Please paste the text.'); }
		var rd = new Blob([bytes]).stream().pipeThrough(new DecompressionStream('deflate-raw')).getReader(), dec = new TextDecoder(), out = '', total = 0;
		return (function next() {
			return rd.read().then(function (r) {
				if (r.done) { return out + dec.decode(); }
				total += r.value.length;
				if (total > MAX_XML) { rd.cancel(); throw fail('That document is too long to read here. Please paste the duties section.'); }
				out += dec.decode(r.value, { stream: true });
				return next();
			});
		}());
	}
	function docx(buf) {
		return Promise.resolve().then(function () { return unzip(buf, 'word/document.xml'); }).then(function (xml) {
			var W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main', doc = new DOMParser().parseFromString(xml, 'application/xml');
			return Array.prototype.map.call(doc.getElementsByTagNameNS(W, 'p'), function (p) {
				var t = '', style = p.getElementsByTagNameNS(W, 'pStyle')[0], name = style ? style.getAttributeNS(W, 'val') || '' : '', list = p.getElementsByTagNameNS(W, 'numPr').length > 0 || /list|bullet/i.test(name);
				Array.prototype.forEach.call(p.getElementsByTagNameNS(W, '*'), function (n) { if (n.localName === 't') { t += n.textContent; } else if (n.localName === 'tab' && n.parentNode.localName === 'r') { t += ' '; } else if (n.localName === 'br') { t += '\n'; } });
				t = t.trim();
				return !t ? '' : (/^(heading|title)/i.test(name) ? '#h ' : (list && !BULLET.test(t) ? '• ' : '')) + t + '\n';
			}).join('\n');
		});
	}

	/*
	 * One page of PDF text pieces as lines. A bullet that wraps is put back together by
	 * where its lines start. In a two-column table the left cell becomes the heading of
	 * what is beside it.
	 */
	function pageText(items) {
		var rows = [], segs = [], gaps = [], split = 0;
		items.forEach(function (it) {
			if (!it.str || !it.str.trim()) { return; }
			var x = it.transform[4], y = it.transform[5], h = Math.abs(it.transform[3]) || it.height || 10, row = null;
			for (var i = rows.length - 1; i >= 0 && i > rows.length - 40; i--) { if (Math.abs(rows[i].y - y) < h * 0.45) { row = rows[i]; break; } }
			if (!row) { row = { y: y, h: h, bits: [] }; rows.push(row); }
			row.bits.push({ x: x, end: x + it.width, s: it.str, h: h });
			row.h = Math.max(row.h, h); // A bullet can be set smaller than its text.
		});
		rows.sort(function (a, b) { return b.y - a.y; });
		rows.forEach(function (r) {
			r.bits.sort(function (a, b) { return a.x - b.x; });
			var cur = null;
			r.bits.forEach(function (b) {
				var gap = cur ? b.x - cur.end : 0;
				if (cur && (gap < r.h * 3 || BULLET.test(cur.s + ' ') && cur.s.trim().length < 3)) { if (cur.tx === null && BULLET.test(cur.s + ' ') && cur.s.trim().length < 4) { cur.tx = b.x; } cur.s += (gap > r.h * 0.15 && !/\s$/.test(cur.s) ? ' ' : '') + b.s; cur.end = b.end; cur.h = Math.max(cur.h, b.h); return; }
				cur = { x: b.x, end: b.end, s: b.s, y: r.y, h: b.h, tx: null }; segs.push(cur);
				if (gap) { gaps.push(b.x); }
			});
		});
		gaps.sort(function (a, b) { return a - b; });
		for (var i = 0; i < gaps.length; i++) { if (gaps.filter(function (g) { return g >= gaps[i] && g < gaps[i] + 8; }).length >= 4) { split = gaps[i] - 4; break; } }
		function join(list) {
			var out = '', prev = null, tx = null, edge = Math.max.apply(null, [0].concat(list.map(function (s) { return s.end; })));
			/* The line above was full: the first word of this one would not have fitted on it. */
			function full(a, s) { return a.end + (words(s.s)[0] || '').length * (s.end - s.x) / Math.max(1, s.s.length) + a.h * 0.2 > edge; }
			list.forEach(function (s) {
				var gap = prev ? prev.y - s.y : 0, on = prev && s.tx === null && !BULLET.test(s.s) && gap > 0 && gap < s.h * 1.9 && Math.abs(prev.h - s.h) < 1
					&& (tx !== null ? Math.abs(s.x - tx) < 3 : full(prev, s) && (/^[a-z(&]/.test(s.s) || !startsWithVerb(s.s)));
				out += !prev ? s.s : (on ? ' ' : (gap > s.h * 2.1 || Math.abs(prev.h - s.h) > 1 ? '\n\n' : '\n')) + s.s;
				if (!on) { tx = s.tx; }
				prev = s;
			});
			return out;
		}
		if (!split) { return join(segs); }
		var left = segs.filter(function (s) { return s.x < split; }), right = segs.filter(function (s) { return s.x >= split; }), cells = [], out = [];
		left.forEach(function (s) {
			var c = cells[cells.length - 1];
			if (c && c.last.y - s.y < s.h * 1.9) { c.text += ' ' + s.s; c.last = s; } else { cells.push({ text: s.s, y: s.y, h: s.h, last: s }); }
		});
		// What sits above the first left cell belongs to a row that began on the page before.
		out.push(join(right.filter(function (s) { return !cells.length || s.y > cells[0].y + cells[0].h; })));
		cells.forEach(function (c, i) {
			var below = cells[i + 1];
			out.push((words(c.text).length <= 9 && !BULLET.test(c.text) ? '#h ' : '') + c.text, join(right.filter(function (s) { return s.y <= c.y + c.h && (!below || s.y > below.y + below.h); })));
		});
		return out.filter(Boolean).join('\n\n');
	}
	/* Takes out what is printed at the same spot on two or more pages: headers and footers. Left in, a repeated "Position Description" would end the duties at every page break. */
	function unrepeat(pages) {
		var seen = {}, rowsOf = pages.map(function (items) {
			var rows = {};
			items.forEach(function (it) { if (it.str && it.str.trim()) { var y = Math.round(it.transform[5]); (rows[y] = rows[y] || []).push(it); } });
			return Object.keys(rows).map(function (y) {
				var t = rows[y].map(function (it) { return it.str; }).join('').replace(/[\d\s]+/g, '').toLowerCase();
				return { items: rows[y], y: +y, t: /[a-z]{4}/.test(t) && !DUTY.test(rows[y].map(function (it) { return it.str; }).join('')) ? t : '' };
			});
		});
		rowsOf.forEach(function (rows, n) { rows.forEach(function (r) { if (r.t) { (seen[r.t] = seen[r.t] || []).push([n, r.y]); } }); });
		return rowsOf.map(function (rows, n) {
			return [].concat.apply([], rows.filter(function (r) {
				return !r.t || !seen[r.t].some(function (o) { return o[0] !== n && Math.abs(o[1] - r.y) < 3; });
			}).map(function (r) { return r.items; }));
		});
	}
	function pdf(buf, base) {
		return import(base + 'pdf.min.js').then(function (lib) {
			lib.GlobalWorkerOptions.workerSrc = base + 'pdf.worker.min.js';
			var task = lib.getDocument({ data: new Uint8Array(buf), isEvalSupported: false, enableXfa: false, stopAtErrors: false });
			return task.promise.then(function (doc) {
				var out = [], n = Math.min(doc.numPages, 20);
				return (function page(i) {
					if (i > n) { return unrepeat(out).map(pageText).join('\n'); }
					return doc.getPage(i).then(function (p) { return p.getTextContent(); }).then(function (c) { out.push(c.items); return page(i + 1); });
				}(1));
			}).then(function (t) { task.destroy(); return t; }, function (e) { task.destroy(); throw e; });
		}).catch(function (e) {
			if (e && e.name === 'PasswordException') { throw fail('That PDF is locked with a password. Please paste the text.'); }
			throw e && e.say ? e : fail('That PDF could not be read here. Please paste the text.');
		});
	}
	/* The text of a .docx, .pdf or .txt file. Rejects with an error whose .say can be shown. */
	function read(file, base) {
		var name = String(file.name || '').toLowerCase();
		if (file.size > MAX_FILE) { return Promise.reject(fail('That file is over 10 MB. Please paste the text.')); }
		if (!/\.(docx|pdf|txt)$/.test(name)) { return Promise.reject(fail(/\.doc$/.test(name) ? 'That is an older Word file. Save it as .docx or PDF, or paste the text.' : 'Please choose a Word (.docx), PDF or text file.')); }
		return file.arrayBuffer().then(function (buf) {
			return /\.docx$/.test(name) ? docx(buf) : (/\.pdf$/.test(name) ? pdf(buf, base) : new TextDecoder().decode(buf));
		}).then(function (t) {
			if (t.replace(/\s/g, '').length < 40) { throw fail(/\.pdf$/.test(name) ? 'I found no text in that PDF. It may be a scan, so please paste the text.' : 'I found no text in that file.'); }
			return t;
		});
	}

	var api = { parse: parse, read: read, pageText: pageText, unrepeat: unrepeat, general: general };
	if (typeof module !== 'undefined' && module.exports) { module.exports = api; return; }
	window.aiwwPD = api;
}());
