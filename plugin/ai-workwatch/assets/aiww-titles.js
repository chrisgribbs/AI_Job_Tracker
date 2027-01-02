/*
 * Matches a job title to an occupation in the browser, by the same rules as
 * includes/class-aiww-titles.php (read that file for what they are and why).
 * Change both together: tests/titles.php checks they agree.
 */
(function () {
	'use strict';
	var QUALIFIERS = ['senior', 'snr', 'sr', 'junior', 'jnr', 'jr', 'graduate', 'grad', 'trainee', 'cadet', 'lead', 'leading', 'associate', 'principal', 'deputy', 'casual', 'part', 'time', 'full', 'temporary', 'temp', 'contract', 'contractor', 'fixed', 'term', 'acting', 'interim', 'level', 'i', 'ii', 'iii', 'iv', 'v', '1', '2', '3', '4', '5', 'a', 'b', 'c', 'apac', 'anz', 'australia', 'national', 'state', 'regional', 'remote', 'hybrid', 'ft', 'pt', 'fte'];
	var SMALL = ['and', 'or', 'of', 'the', 'in', 'to', 'for', 'at', 'with', 'nec', 'other'];
	var MIN_TITLES = 5, MIN_LONG = 2, MIN_SHARE = 0.9, CHOICES = 5, COMMON = 40;
	var LEVELS = ['team', 'leader', 'head', 'manager', 'supervisor', 'officer', 'assistant', 'coordinator', 'administrator', 'advisor', 'adviser', 'specialist', 'support', 'consultant', 'director', 'clerk', 'worker'];
	var NOTE = /\([^)]*\)/g;

	function own(o, k) { return Object.prototype.hasOwnProperty.call(o, k) ? o[k] : undefined; }
	function uniq(a) { return a.filter(function (x, i) { return a.indexOf(x) === i; }); }
	function norm(s) { return String(s || '').toLowerCase().replace(/[&+]/g, ' and ').replace(/\//g, ' ').replace(NOTE, ' ').replace(/[^a-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim(); }
	function core(n) { var w = n.split(' ').filter(function (x) { return QUALIFIERS.indexOf(x) < 0; }); return w.length ? w.join(' ') : n; }
	function stem(w) {
		if (w.length > 4 && w.slice(-3) === 'ies') { return w.slice(0, -3) + 'y'; }
		return w.length > 3 && w.slice(-1) === 's' && w.slice(-2) !== 'ss' ? w.slice(0, -1) : w;
	}
	function stems(a) { return a.map(stem).join(' '); }
	function tokens(n) { return uniq(n.split(' ').filter(function (w) { return w && SMALL.indexOf(w) < 0; }).map(stem)); }
	function key(n) { return tokens(n).sort().join(' '); }

	/* titles: title => code, list of codes or ''. occ: code => name. */
	function Titles(titles, occ) {
		var known = {}, order = {}, ends = {}, words = {}, lines = [];
		function line(n, codes) {
			var w = tokens(n);
			w.forEach(function (x) { (own(words, x) || (words[x] = [])).push(lines.length); });
			lines.push([w, codes]);
		}
		Object.keys(titles).forEach(function (t) {
			var list = [].concat(titles[t]).filter(function (c) { return own(occ, c) !== undefined; }), k = key(t);
			if (!list.length && titles[t] !== '') { return; }
			known[t] = list;
			order[k] = uniq((own(order, k) || []).concat(list));
			t.split(' ').forEach(function (x, i, w) {
				var end = stems(w.slice(i)), e = own(ends, end) || (ends[end] = { all: 0, by: {} });
				e.all++;
				if (list.length === 1) { e.by[list[0]] = (e.by[list[0]] || 0) + 1; }
			});
			line(t, list);
		});
		Object.keys(occ).forEach(function (c) { line(norm(occ[c]), [c]); });

		function weight(w) { return Math.log(lines.length / Math.max(1, (own(words, w) || []).length)); }
		function near(title, skip, limit) {
			var mine = tokens(core(norm(title))), sum = 0, sets = [{}, {}, {}], rows, out = {};
			mine.forEach(function (w) {
				var at = own(words, w) || [], lvl = LEVELS.indexOf(w) > -1, to = at.length <= COMMON ? sets[lvl ? 1 : 0] : (lvl ? null : sets[2]);
				sum += weight(w);
				if (to) { at.forEach(function (i) { to[i] = 1; }); }
			});
			// Telling words decide first, then a common kind of work such as "sales", then level words.
			rows = [sets[0], sets[2], sets[1]].filter(function (x) { return Object.keys(x).length; })[0] || {};
			Object.keys(rows).forEach(function (i) {
				var hit = 0, its = 0;
				lines[i][0].forEach(function (w) { var v = weight(w); its += v; if (mine.indexOf(w) > -1) { hit += v; } });
				lines[i][1].forEach(function (c) { if (c !== skip) { (out[c] || (out[c] = [])).push(hit / (sum + its - hit)); } });
			});
			return Object.keys(out).map(function (c) {
				var s = out[c].sort(function (a, b) { return b - a; });
				return [c, Math.round(1e6 * (s[0] + 0.2 * (s[1] || 0) + 0.1 * (s[2] || 0))) / 1e6];
			}).filter(function (x) { return x[1] >= 0.2; }).sort(function (a, b) { return b[1] - a[1] || (a[0] < b[0] ? -1 : 1); }).slice(0, limit || CHOICES).map(function (x) { return x[0]; });
		}
		function find(s) {
			var n = norm(s), c = core(n), try1 = [norm(String(s).replace(/[()]/g, ' ')), n, c, stems(c.split(' '))], i, k;
			for (i = 0; i < 4; i++) { if (own(known, try1[i])) { return [known[try1[i]], 'exact']; } }
			for (i = 0; i < 2; i++) { k = key([n, c][i]); if (k && own(order, k)) { return [order[k], 'likely']; } }
			return null;
		}
		function result(code, how, conf, alts) { return { code: code, how: how, confidence: conf, alternatives: alts.slice(0, CHOICES) }; }

		/* What someone typed in a search box: occupations whose name or known titles contain it, best first. */
		this.search = function (q, limit) {
			var n = norm(q), got = {}, parts = n.split(' ');
			if (n.length < 2) { return []; }
			if (/^\d{4}$/.test(n) && own(occ, n) !== undefined) { return [n]; }
			function put(c, sc) { if (own(occ, c) !== undefined && !(got[c] >= sc)) { got[c] = sc; } }
			Object.keys(titles).forEach(function (t) {
				var sc = t === n ? 100 : (t.indexOf(n) === 0 ? 60 : (t.indexOf(n) > -1 ? 40 : 0));
				if (sc) { [].concat(titles[t]).forEach(function (c) { put(c, sc); }); }
			});
			Object.keys(occ).forEach(function (c) {
				var nm = norm(occ[c]), hit = parts.filter(function (w) { return w.length > 2 && nm.indexOf(w.replace(/s$/, '')) > -1; }).length;
				put(c, nm.indexOf(n) > -1 ? 70 : (hit ? 20 + 10 * hit / parts.length : 0));
			});
			var list = Object.keys(got).filter(function (c) { return got[c] > 0; }).sort(function (a, b) { return got[b] - got[a] || occ[a].localeCompare(occ[b]); });
			return (list.length ? list : near(q)).slice(0, limit || 8);
		};
		this.match = function (title) {
			var raw = String(title || '').trim(), bare = raw.replace(NOTE, ' ');
			if (!norm(raw)) { return result('', '', 'none', []); }
			var hit = find(raw), a, b, m;
			if (!hit) {
				var two = bare.split(/\s*(?:\/|&|\+|\band\b)\s*/i);
				if (two.length === 2) {
					a = find(two[0]); b = find(two[1]);
					if (a && b && a[0].length && b[0].length) { hit = [uniq(a[0].concat(b[0])), 'likely']; }
				}
			}
			if (!hit) {
				m = /\s+[-\u2013\u2014|]+\s+|\s*[,;:|\u2013\u2014]\s*|\s+(?:to|for|at)\s+/i.exec(bare);
				if (m && norm(bare.slice(0, m.index))) {
					a = bare.slice(0, m.index); b = bare.slice(m.index + m[0].length);
					hit = find(b + ' ' + a) || find(a);
					if (hit) { hit = [hit[0], 'likely']; }
				}
			}
			if (hit) {
				if (hit[0].length === 1) { return result(hit[0][0], 'title', hit[1], near(raw, hit[0][0], 3)); }
				return hit[0].length ? result('', 'several', 'none', hit[0]) : result('', 'unscored', 'none', near(raw));
			}
			var w = core(norm(raw)).split(' ');
			for (var i = 1; i < w.length; i++) {
				var rest = w.slice(i), end = stems(rest), mine = own(known, rest.join(' ')) || own(known, end) || [];
				if (mine.length > 1) { return result('', 'several', 'none', uniq(near(raw).slice(0, 1).filter(function (c) { return mine.indexOf(c) > -1; }).concat(mine))); }
				var e = own(ends, end);
				if (!e) { continue; }
				var top = Object.keys(e.by).sort(function (x, y) { return e.by[y] - e.by[x]; })[0];
				if (top && e.all >= (mine.length && rest.length > 1 ? MIN_LONG : MIN_TITLES) && e.by[top] / e.all >= MIN_SHARE) { return result(top, 'kind', 'possible', near(raw, top, 3)); }
				break;
			}
			return result('', '', 'none', near(raw));
		};
	}

	if (typeof module !== 'undefined' && module.exports) { module.exports = Titles; } else { window.AIWWTitles = Titles; }
}());
