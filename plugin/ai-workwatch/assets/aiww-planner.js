/*
 * WorkWatch workforce planner. Runs entirely in the browser; the workforce
 * and assumptions are kept in localStorage on this device only.
 *
 * Capacity model (same as AIWW_Planner::capacity in PHP):
 *   D = F × (1 + g); r = e × a × s; C = D × r; P = D − C
 * summed row by row. Missing inputs leave a row unmodelled, never zero.
 */
(function () {
	'use strict';

	/* ------------------------------ Engine ------------------------------ */
	var engine = {
		calc: function (F, g, e, a, s) {
			var v = [F, g, e, a, s], i;
			for (i = 0; i < v.length; i++) {
				if (v[i] === null || v[i] === undefined || v[i] === '') { return null; }
				if (typeof v[i] !== 'number' || !isFinite(v[i])) { return { error: 'not a number' }; }
			}
			if (F < 0) { return { error: 'FTE cannot be negative' }; }
			if (g < -1) { return { error: 'Growth cannot be below -100%' }; }
			if (e < 0 || e > 1 || a < 0 || a > 1 || s < 0 || s > 1) { return { error: 'Percentages must be between 0 and 100' }; }
			var D = F * (1 + g), r = e * a * s, C = D * r;
			return { demand: D, rate: r, released: C, post: D - C, change: D - C - F };
		},
		cumulative: function (annual, years) {
			return Math.pow(1 + annual, years) - 1;
		},
		totals: function (rows) {
			var t = { baseline: 0, modelled_fte: 0, demand: 0, released: 0, post: 0, unmodelled_fte: 0, errors: 0 };
			rows.forEach(function (r) {
				t.baseline += r.fte || 0;
				var c = engine.calc(r.fte, r.growth, r.eligible, r.adoption, r.saving);
				if (!c || c.error) { t.unmodelled_fte += r.fte || 0; if (c && c.error) { t.errors++; } return; }
				t.modelled_fte += r.fte; t.demand += c.demand; t.released += c.released; t.post += c.post;
			});
			return t;
		}
	};
	/*
	 * Organisation readiness. Seven items scored 0 to 4; the index is the
	 * mean as a percentage. Only a complete assessment sets a level. The
	 * level gives a default range for how much of the modelled released
	 * capacity is realised within the horizon. These ranges are planning
	 * judgements informed by the evidence that AI gains depend on
	 * complementary investment, training and management practice; they are
	 * not measured values, they are shown, and the user can change them.
	 */
	engine.READINESS_ITEMS = 7;
	engine.LEVELS = [
		{ id: 'early', label: 'Early', min: 0, low: 20, high: 45 },
		{ id: 'developing', label: 'Developing', min: 25, low: 35, high: 65 },
		{ id: 'established', label: 'Established', min: 50, low: 55, high: 85 },
		{ id: 'advanced', label: 'Advanced', min: 75, low: 75, high: 100 }
	];
	engine.readiness = function (answers) {
		var v = [], k;
		for (k in answers) { if (Object.prototype.hasOwnProperty.call(answers, k) && typeof answers[k] === 'number' && answers[k] >= 0 && answers[k] <= 4) { v.push(answers[k]); } }
		if (!v.length) { return { answered: 0, index: null, level: null }; }
		var idx = 100 * v.reduce(function (a, b) { return a + b; }, 0) / (4 * v.length), lv = null;
		if (v.length >= engine.READINESS_ITEMS) { engine.LEVELS.forEach(function (l) { if (idx >= l.min) { lv = l; } }); }
		return { answered: v.length, index: idx, level: lv };
	};
	/* Released capacity scaled by a realisation range (percent). Linear, so the same as scaling adoption. */
	engine.adjust = function (released, lowPct, highPct) {
		if (typeof released !== 'number' || !isFinite(released) || !(lowPct >= 0) || !(highPct <= 100) || lowPct > highPct) { return null; }
		return { low: released * lowPct / 100, high: released * highPct / 100 };
	};
	if (typeof module !== 'undefined' && module.exports) { module.exports = engine; return; }

	var root = document.getElementById('aiww-planner');
	if (!root) { return; }
	var boot = JSON.parse(document.getElementById(root.getAttribute('data-boot')).textContent);
	var OCC = {};
	boot.occ.forEach(function (o) { OCC[o.c] = o; });
	var KEY = 'aiww-planner-v1';
	var FIELDS = ['growth', 'eligible', 'adoption', 'saving'];
	var LABEL = {
		growth: 'Expected workload growth',
		eligible: 'Share of work time eligible for AI assistance',
		adoption: 'AI adoption across eligible work',
		saving: 'Net time saving on adopted work'
	};
	var HELP = {
		growth: 'Change in total workload over the planning horizon, before any AI effect. Cumulative unless you switch to annual.',
		eligible: 'The share of this role\'s actual working time that AI could realistically assist. Not taken from exposure scores: set it from your own task review, or build it from tasks.',
		adoption: 'How much of the eligible work you expect to be done with AI by the end of the horizon.',
		saving: 'Time saved on that adopted work after checking, rework and oversight.'
	};
	var PRESETS = {
		conservative: { label: 'Conservative', adoption: 25, saving: 40 },
		moderate: { label: 'Moderate', adoption: 50, saving: 60 },
		accelerated: { label: 'Accelerated', adoption: 80, saving: 70 }
	};
	var taskCache = {};
	var ui = { scope: 'org', open: null, search: '', searchFor: null, msg: '' };

	function blank() {
		return { model: boot.model, org: '', baseline_date: new Date().toISOString().slice(0, 10), horizon: 3, growth_mode: 'cumulative', defaults: { growth: null, eligible: null, adoption: null, saving: null }, depts: {}, roles: [], sample: false, seq: 1, ready: { answers: {}, low: null, high: null } };
	}
	var S = load();

	function load() {
		try { var s = JSON.parse(localStorage.getItem(KEY)); if (s && s.roles) { s.ready = s.ready || { answers: {}, low: null, high: null }; return s; } } catch (e) {}
		return blank();
	}
	function save() { try { localStorage.setItem(KEY, JSON.stringify(S)); } catch (e) {} }

	/* ------------------------------ Helpers ------------------------------ */
	function esc(s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function num(v, d) { if (v === null || v === undefined || !isFinite(v)) { return '–'; } return Number(v).toLocaleString('en-AU', { minimumFractionDigits: d === undefined ? 1 : d, maximumFractionDigits: d === undefined ? 1 : d }); }
	function signed(v, d) { var p = Math.pow(10, d === undefined ? 1 : d); if (Math.round(Math.abs(v) * p) === 0) { return num(0, d); } return (v > 0 ? '+' : '') + num(v, d); }
	/* Full-time hours: 38 a week under the National Employment Standards. Small teams read capacity better in hours. */
	var WEEK_HOURS = 38;
	function hours(fte) { return num(fte * WEEK_HOURS, 0); }
	function fteText(v) { return num(v, Math.abs(v) < 1 ? 2 : 1); }
	function pct(v) { return v === null || v === undefined ? 'not set' : num(v, v % 1 ? 1 : 0) + '%'; }
	function money(v) { return 'A$' + Math.round(v).toLocaleString('en-AU'); }
	function isNum(v) { return typeof v === 'number' && isFinite(v); }
	function parseNum(s) { if (s === '' || s === null || s === undefined) { return null; } var n = Number(String(s).replace(/,/g, '')); return isFinite(n) ? n : NaN; }
	function norm(s) { return String(s || '').toLowerCase().replace(/&/g, ' and ').replace(/\([^)]*\)/g, ' ').replace(/[^a-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim(); }
	function rowById(id) { for (var i = 0; i < S.roles.length; i++) { if (S.roles[i].id === id) { return S.roles[i]; } } return null; }
	function depts() { var d = {}; S.roles.forEach(function (r) { d[r.dept || 'Unassigned'] = 1; }); return Object.keys(d).sort(); }

	/* Task-derived eligible share (proportion), or null when no task times are entered. */
	function taskEligible(r) {
		if (!r.tasks || !r.tasks.items) { return null; }
		var tot = 0, el = 0, any = false;
		Object.keys(r.tasks.items).forEach(function (k) {
			var t = r.tasks.items[k];
			if (!t.on || !isNum(t.share)) { return; }
			any = true; tot += t.share; if (t.elig) { el += t.share; }
		});
		if (!any) { return null; }
		return { eligible: el, covered: tot, over: tot > 100.0001 };
	}

	/* Effective value of a field for a row, in percent, with where it came from. */
	function eff(r, f) {
		if (f === 'eligible') {
			var te = taskEligible(r);
			if (te && !te.over) { return { v: te.eligible, src: 'tasks' }; }
		}
		if (r.ov && isNum(r.ov[f])) { return { v: r.ov[f], src: 'role' }; }
		var d = S.depts[r.dept || 'Unassigned'];
		if (d && isNum(d[f])) { return { v: d[f], src: 'department' }; }
		if (isNum(S.defaults[f])) { return { v: S.defaults[f], src: 'organisation' }; }
		return { v: null, src: 'not set' };
	}
	function growthProp(gPct) {
		if (!isNum(gPct)) { return null; }
		return S.growth_mode === 'annual' ? engine.cumulative(gPct / 100, S.horizon) : gPct / 100;
	}
	function rowInputs(r, preset) {
		var g = eff(r, 'growth').v, e = eff(r, 'eligible').v, a = eff(r, 'adoption').v, s = eff(r, 'saving').v;
		if (preset) { a = PRESETS[preset].adoption; s = PRESETS[preset].saving; }
		return {
			fte: isNum(r.fte) ? r.fte : null,
			growth: growthProp(g),
			eligible: isNum(e) ? e / 100 : null,
			adoption: isNum(a) ? a / 100 : null,
			saving: isNum(s) ? s / 100 : null
		};
	}
	function compute(preset) {
		var rows = S.roles.map(function (r) {
			var i = rowInputs(r, preset);
			var c = r.fte === null || r.fte === undefined ? null : engine.calc(i.fte, i.growth, i.eligible, i.adoption, i.saving);
			var why = [];
			if (!isNum(r.fte)) { why.push('FTE not entered'); }
			FIELDS.forEach(function (f) { if (!isNum(eff(r, f).v)) { why.push(LABEL[f].toLowerCase() + ' not set'); } });
			var te = taskEligible(r);
			if (te && te.over) { why.push('task time shares add to more than 100%'); }
			return { r: r, i: i, c: c && !c.error ? c : null, err: c && c.error ? c.error : '', why: why };
		});
		var t = engine.totals(rows.map(function (x) { return x.i; }));
		var cost = 0, costFte = 0;
		rows.forEach(function (x) { if (x.c && isNum(x.r.cost)) { cost += x.c.released * x.r.cost; costFte += x.r.fte; } });
		t.cost = cost; t.costFte = costFte;
		return { rows: rows, t: t };
	}

	/* Occupation search: official names and known titles; the user always confirms. */
	function search(q) {
		var n = norm(q), out = {}, list = [];
		if (n.length < 2) { return []; }
		if (/^\d{4}$/.test(n) && OCC[n]) { return [OCC[n]]; }
		var words = n.split(' ');
		Object.keys(boot.titles).forEach(function (t) {
			var c = boot.titles[t];
			if (!OCC[c]) { return; }
			var sc = t === n ? 100 : (t.indexOf(n) === 0 ? 60 : (t.indexOf(n) > -1 ? 40 : 0));
			if (sc && (!out[c] || out[c] < sc)) { out[c] = sc; }
		});
		boot.occ.forEach(function (o) {
			var nm = norm(o.n), hit = 0;
			words.forEach(function (w) { if (w.length > 2 && nm.indexOf(w.replace(/s$/, '')) > -1) { hit++; } });
			var sc = nm.indexOf(n) > -1 ? 70 : (hit ? 20 + 10 * hit / words.length : 0);
			if (sc && (!out[o.c] || out[o.c] < sc)) { out[o.c] = sc; }
		});
		Object.keys(out).forEach(function (c) { list.push([out[c], OCC[c]]); });
		list.sort(function (a, b) { return b[0] - a[0] || a[1].n.localeCompare(b[1].n); });
		return list.slice(0, 8).map(function (x) { return x[1]; });
	}
	function exact(title) { var c = boot.titles[norm(title)]; return c && OCC[c] ? c : null; }

	/* ------------------------------ Rendering ------------------------------ */
	/* Re-rendering replaces the markup, so remember which control had focus and return to it. */
	function focusKey() {
		var a = document.activeElement;
		if (!a || !root.contains(a)) { return null; }
		var sel = ['data-f', 'data-t', 'data-n', 'data-s', 'data-k', 'data-rr', 'data-a'].filter(function (k) { return a.hasAttribute(k); }).map(function (k) { return '[' + k + '="' + a.getAttribute(k) + '"]'; }).join('');
		if (!sel) { return null; }
		var c = a.closest('[data-task]') || a.closest('[data-row]');
		return c ? '[' + (c.hasAttribute('data-task') ? 'data-task' : 'data-row') + '="' + c.getAttribute(c.hasAttribute('data-task') ? 'data-task' : 'data-row') + '"] ' + sel : sel;
	}
	function render() {
		var fk = focusKey();
		var h = '';
		h += '<div class="aiww-plan-steps">';
		h += section('1', 'Build your workforce', workforce());
		h += section('2', 'Review composition and evidence', review());
		h += section('3', 'Assess organisational AI readiness', readinessPanel());
		h += section('4', 'Set planning assumptions', assumptions());
		h += section('5', 'Results', '<div id="aiww-plan-res">' + results() + '</div>');
		h += section('6', 'Report and export', reportControls());
		h += '</div><div class="aiww-plan-report" id="aiww-plan-report" hidden></div>';
		root.innerHTML = h;
		if (fk) { var el = root.querySelector(fk); if (el) { el.focus({ preventScroll: true }); } }
		save();
	}
	function section(n, title, body) {
		return '<section class="aiww-panel aiww-plan-sec"><div class="aiww-panel-head"><h3><span class="aiww-plan-n">' + n + '</span>' + esc(title) + '</h3></div>' + body + '</section>';
	}

	function workforce() {
		var h = '';
		if (S.sample) { h += '<p class="aiww-stale"><strong>Fictional sample.</strong> The organisation, roles, FTE, costs, assumptions and readiness answers are fictional and illustrative. They are not research estimates or Australian averages.</p>'; }
		if (ui.msg) { h += '<p class="aiww-plan-msg" role="status">' + esc(ui.msg) + '</p>'; }
		h += '<div class="aiww-plan-bar">'
			+ '<label>Organisation name (optional) <input type="text" data-k="org" value="' + esc(S.org) + '" maxlength="120"></label>'
			+ '<label>Baseline date <input type="date" data-k="baseline_date" value="' + esc(S.baseline_date) + '"></label></div>';
		h += '<div class="aiww-plan-actions">'
			+ '<span class="aiww-plan-samp"><select data-a="sample-kind" aria-label="Sample organisation">' + Object.keys(SAMPLES).map(function (k) { return '<option value="' + k + '"' + (ui.sampleKind === k ? ' selected' : '') + '>' + esc(SAMPLES[k].label) + '</option>'; }).join('') + '</select><button type="button" class="aiww-btn" data-a="sample">Load sample</button></span>'
			+ (localStorage.getItem('aiww-planner-import') ? '<button type="button" class="aiww-btn" data-a="import-analysis">Bring in my workforce analysis</button>' : '')
			+ '<label class="aiww-btn aiww-plan-file">Import CSV<input type="file" accept=".csv,text/csv,text/plain" data-a="csv" hidden></label>'
			+ '<a class="aiww-btn" download="workforce-template.csv" href="data:text/csv;charset=utf-8,' + encodeURIComponent('role,department,fte,headcount,anzsco_code,annual_cost_per_fte\nCustomer service officer,Service centre,12.5,14,5411,\nAccountant,Finance,3,3,,\n') + '">CSV template</a>'
			+ (S.roles.length ? '<button type="button" class="aiww-btn aiww-btn-quiet" data-a="clear">Clear</button>' : '')
			+ '</div>';
		h += '<form class="aiww-plan-add" data-a="add"><label>Role title <input type="text" name="title" required maxlength="150" placeholder="e.g. Case manager"></label>'
			+ '<label>Department <input type="text" name="dept" maxlength="80" placeholder="Unassigned" list="aiww-plan-depts"></label>'
			+ '<label>FTE <input type="number" name="fte" min="0" step="any" required></label>'
			+ '<label>Headcount <input type="number" name="hc" min="0" step="1"></label>'
			+ '<button type="submit" class="aiww-btn">Add role</button></form>'
			+ '<datalist id="aiww-plan-depts">' + depts().map(function (d) { return '<option value="' + esc(d) + '">'; }).join('') + '</datalist>';
		if (!S.roles.length) { return h + '<p class="aiww-empty">Add the types of roles you employ, import a CSV, or load the sample to try it. Enter roles and FTE only, never names or details of individual staff.</p>'; }
		h += '<div class="aiww-scroll"><table class="aiww-table aiww-plan-wf"><thead><tr><th>Role</th><th>Department</th><th>Occupation (ANZSCO)</th><th class="num">FTE</th><th class="num">Headcount</th><th class="num">Cost per FTE (A$/yr)</th><th></th></tr></thead><tbody>';
		S.roles.forEach(function (r) {
			var o = r.code ? OCC[r.code] : null;
			var st = r.status === 'confirmed' ? '<span class="aiww-emp-conf is-exact">Confirmed</span>' : (r.status === 'suggested' ? '<span class="aiww-emp-conf is-possible">Suggested, please confirm</span>' : '<span class="aiww-emp-conf">Unmapped</span>');
			h += '<tr data-row="' + esc(r.id) + '"><td><input type="text" data-f="title" value="' + esc(r.title) + '" aria-label="Role title"></td>'
				+ '<td><input type="text" data-f="dept" value="' + esc(r.dept) + '" list="aiww-plan-depts" aria-label="Department"></td>'
				+ '<td>' + (o ? '<strong>' + esc(o.n) + '</strong> <small>' + esc(o.c) + '</small><br>' : '') + st
				+ ' <button type="button" class="aiww-linkbtn" data-a="map">' + (o ? 'Change' : 'Find occupation') + '</button>'
				+ (r.status === 'suggested' ? ' <button type="button" class="aiww-linkbtn" data-a="confirm">Confirm</button>' : '')
				+ (o ? ' <button type="button" class="aiww-linkbtn" data-a="tasks">' + (r.tasks ? 'Edit tasks' : 'Build from tasks') + '</button>' : '')
				+ (r.fteCheck ? '<br><small class="aiww-plan-warn">Imported from a headcount column: check this is FTE.</small>' : '') + '</td>'
				+ '<td class="num"><input type="number" data-f="fte" min="0" step="any" value="' + (isNum(r.fte) ? r.fte : '') + '" aria-label="FTE"></td>'
				+ '<td class="num"><input type="number" data-f="hc" min="0" step="1" value="' + (isNum(r.hc) ? r.hc : '') + '" aria-label="Headcount"></td>'
				+ '<td class="num"><input type="number" data-f="cost" min="0" step="any" value="' + (isNum(r.cost) ? r.cost : '') + '" aria-label="Annual cost per FTE"></td>'
				+ '<td><button type="button" class="aiww-linkbtn" data-a="remove" aria-label="Remove ' + esc(r.title) + '">Remove</button></td></tr>';
			if (ui.searchFor === r.id) { h += '<tr class="aiww-plan-sub"><td colspan="7">' + mapper(r) + '</td></tr>'; }
			if (ui.open === r.id) { h += '<tr class="aiww-plan-sub"><td colspan="7">' + taskPanel(r) + '</td></tr>'; }
		});
		h += '</tbody></table></div>';
		if (S.roles.some(function (r) { return r.status === 'suggested'; })) { h += '<p><button type="button" class="aiww-btn" data-a="confirm-all">Confirm all suggested occupations</button></p>'; }
		return h;
	}

	function mapper(r) {
		var q = ui.search !== '' ? ui.search : r.title;
		var res = search(q);
		var h = '<div class="aiww-plan-map"><label>Search occupations by title or code <input type="search" data-a="search" value="' + esc(q) + '"></label><ul>';
		res.forEach(function (o) {
			h += '<li><button type="button" class="aiww-linkbtn" data-a="pick" data-code="' + o.c + '"><strong>' + esc(o.n) + '</strong> ' + o.c + '</button> <small>' + esc(o.g) + '</small></li>';
		});
		if (!res.length) { h += '<li class="aiww-note">No occupation found. Try another word, or keep it unmapped.</li>'; }
		return h + '</ul><button type="button" class="aiww-linkbtn" data-a="unmap">Keep unmapped</button> · <button type="button" class="aiww-linkbtn" data-a="close-map">Close</button></div>';
	}

	function taskPanel(r) {
		var codes = [r.code].concat((r.tasks && r.tasks.extra) || []);
		var h = '<div class="aiww-plan-tasks"><p><strong>Build this role from tasks.</strong> Tick the official ANZSCO tasks this role does, give each a share of working time, and mark the ones AI could realistically assist. The eligible share then comes from your task breakdown; time not covered by ticked tasks is treated as not eligible and shown as unclassified. JSA\'s task scores are shown as context: they rate potential, not time saved.</p>';
		var missing = codes.filter(function (c) { return !taskCache[c]; });
		if (missing.length) { missing.forEach(fetchTasks); return h + '<p class="aiww-note">Loading tasks…</p></div>'; }
		var items = (r.tasks && r.tasks.items) || {};
		var sel = [];
		codes.forEach(function (c) {
			if (taskCache[c] === 'error') { h += '<p class="aiww-stale">Tasks for ' + esc(c) + ' could not be loaded.</p>'; return; }
			h += '<h4>' + esc(OCC[c].n) + ' <small>' + c + '</small>' + (c !== r.code ? ' <button type="button" class="aiww-linkbtn" data-a="drop-occ" data-code="' + c + '">Remove these tasks</button>' : '') + '</h4>';
			h += '<div class="aiww-scroll"><table class="aiww-table aiww-plan-tt"><thead><tr><th>Does it</th><th>Task (ANZSCO v1.3)</th><th class="num">Time share %</th><th>AI-eligible</th><th class="num">JSA automation</th><th class="num">JSA augmentation</th></tr></thead><tbody>';
			taskCache[c].forEach(function (t) {
				var k = c + ':' + t.i, it = items[k] || {};
				if (it.on) { sel.push(t); }
				h += '<tr data-task="' + k + '"><td><input type="checkbox" data-t="on"' + (it.on ? ' checked' : '') + ' aria-label="Role does this task"></td>'
					+ '<td>' + esc(t.task) + '<details><summary>JSA\'s reasons</summary><p><strong>Automation:</strong> ' + esc(t.why_auto) + '</p><p><strong>Augmentation:</strong> ' + esc(t.why_aug) + '</p><p class="aiww-note">AI-generated by JSA (GPT-4), published in its bespoke tables.</p></details></td>'
					+ '<td class="num"><input type="number" data-t="share" min="0" max="100" step="any" value="' + (isNum(it.share) ? it.share : '') + '" aria-label="Share of working time"></td>'
					+ '<td><input type="checkbox" data-t="elig"' + (it.elig ? ' checked' : '') + ' aria-label="AI could assist this task"></td>'
					+ '<td class="num">' + num(t.auto, 2) + '</td><td class="num">' + num(t.aug, 2) + '</td></tr>';
			});
			h += '</tbody></table></div>';
		});
		var te = taskEligible(r);
		var ma = sel.length ? sel.reduce(function (s, t) { return s + t.auto; }, 0) / sel.length : null;
		var mg = sel.length ? sel.reduce(function (s, t) { return s + t.aug; }, 0) / sel.length : null;
		h += '<div class="aiww-plan-tsum"><p><strong>' + sel.length + '</strong> tasks ticked.';
		if (te) {
			h += ' Time entered: <strong>' + num(te.covered, 0) + '%</strong>' + (te.covered < 100 ? ' (' + num(100 - te.covered, 0) + '% unclassified, treated as not eligible)' : '') + '. AI-eligible share: <strong>' + num(te.eligible, 1) + '%</strong>.';
			if (te.over) { h += ' <span class="aiww-plan-warn">Shares add to more than 100%; fix them to use this breakdown.</span>'; }
		} else { h += ' Enter time shares to derive the eligible share from tasks.'; }
		h += '</p>';
		if (ma !== null) { h += '<p>Exposure of the ticked tasks, averaged the way JSA averages an occupation: automation <strong>' + num(ma, 2) + '</strong>, augmentation <strong>' + num(mg, 2) + '</strong> (occupation: ' + num(OCC[r.code].a, 2) + ' and ' + num(OCC[r.code].u, 2) + '). Context only; it does not change the capacity figures.</p>'; }
		h += '<label>Add tasks from another occupation <input type="search" data-a="task-search" placeholder="e.g. bookkeeper" value=""></label><ul class="aiww-plan-tadd"></ul>';
		h += '<p><button type="button" class="aiww-linkbtn" data-a="clear-tasks">Remove task breakdown</button> · <button type="button" class="aiww-linkbtn" data-a="close-tasks">Done</button></p></div>';
		return h;
	}

	function fetchTasks(c) {
		if (taskCache[c] === 'loading') { return; }
		taskCache[c] = 'loading';
		fetch(boot.tasksUrl + c, { credentials: 'omit' }).then(function (r) { return r.ok ? r.json() : Promise.reject(); })
			.then(function (d) { taskCache[c] = d.tasks; render(); })
			.catch(function () { taskCache[c] = 'error'; render(); });
	}

	function review() {
		if (!S.roles.length) { return '<p class="aiww-empty">Nothing to review yet.</p>'; }
		var tot = 0, hc = 0, hcRows = 0, mapped = 0, occs = {}, unm = [], sug = 0, asm = 0, tasks = 0;
		var c = compute();
		S.roles.forEach(function (r, i) {
			var f = isNum(r.fte) ? r.fte : 0;
			tot += f;
			if (isNum(r.hc)) { hc += r.hc; hcRows++; }
			if (r.code && r.status === 'confirmed') { mapped += f; occs[r.code] = 1; } else { unm.push(r); }
			if (r.status === 'suggested') { sug++; }
			if (c.rows[i].c) { asm += f; }
			if (taskEligible(r)) { tasks += f; }
		});
		var p = function (x) { return tot ? num(100 * x / tot, 0) + '%' : '–'; };
		var h = '<div class="aiww-emp-tiles">'
			+ tile(num(tot, 1), 'Total FTE' + (hcRows ? ' (headcount ' + num(hc, 0) + ')' : ''))
			+ tile(Object.keys(occs).length, 'Distinct occupations, ' + depts().length + ' departments')
			+ tile(p(mapped), 'FTE with a confirmed occupation (and so JSA exposure data)')
			+ tile(p(asm), 'FTE with all planning assumptions set')
			+ tile(p(tasks), 'FTE with a task-based eligible share')
			+ '</div>';
		if (unm.length) {
			h += '<p><strong>Needs attention:</strong> ' + unm.map(function (r) { return esc(r.title) + ' (' + (r.status === 'suggested' ? 'suggested, not confirmed' : 'unmapped') + ')'; }).join(', ') + '. These rows stay in your totals; occupation data is shown as unknown for them, never as low exposure.</p>';
		}
		h += '<div class="aiww-scroll"><table class="aiww-table"><thead><tr><th>Occupation</th><th class="num">FTE</th><th class="num">JSA automation</th><th class="num">JSA augmentation</th><th>Pattern</th><th class="num">Skill change</th><th class="num">Entry-level ads</th><th class="num">Job ads' + (boot.adsPeriod ? ' ' + esc(boot.adsPeriod[0]) + ' to ' + esc(boot.adsPeriod[1]) : '') + '</th><th>Research</th></tr></thead><tbody>';
		var by = {};
		S.roles.forEach(function (r) { if (r.code && r.status === 'confirmed') { by[r.code] = (by[r.code] || 0) + (isNum(r.fte) ? r.fte : 0); } });
		Object.keys(by).sort(function (a, b) { return by[b] - by[a]; }).forEach(function (code) {
			var o = OCC[code];
			h += '<tr><td>' + esc(o.n) + ' <small>' + code + '</small></td><td class="num">' + num(by[code], 1) + '</td><td class="num">' + num(o.a, 2) + '</td><td class="num">' + num(o.u, 2) + '</td><td>' + esc({ redesign: 'Redesign', augment: 'Augment', human: 'Human-centred' }[o.p]) + '</td>'
				+ '<td class="num">' + (o.k === null ? 'Unknown' : num(o.k, 1)) + '</td><td class="num">' + (o.e === null ? 'Unknown' : num(o.e, 0) + '%') + '</td><td class="num">' + (o.j === null ? 'Not loaded' : signed(100 * o.j, 0) + '%') + '</td>'
				+ '<td><a href="' + esc(boot.checkUrl + (boot.checkUrl.indexOf('?') > -1 ? '&' : '?') + 'aiww_roles=' + encodeURIComponent(o.n) + '&aiww_code=' + code) + '#aiww-emp-results" target="_blank" rel="noopener">' + (o.r ? o.r + ' role studies' : 'Economy-wide') + '</a></td></tr>';
		});
		h += '</tbody></table></div><p class="aiww-note">Exposure scores are JSA\'s measures of potential task change, shown for context. They are never used as your eligible share, adoption or time saving. Sources: ' + boot.vintages.map(esc).join('; ') + '.</p>';
		return h;
	}
	function tile(v, l) { return '<div><span class="aiww-num">' + v + '</span><span class="aiww-lbl">' + esc(l) + '</span></div>'; }

	function scopeObj() {
		if (ui.scope === 'org') { return S.defaults; }
		if (ui.scope.indexOf('d:') === 0) { var d = ui.scope.slice(2); S.depts[d] = S.depts[d] || {}; return S.depts[d]; }
		var r = rowById(ui.scope.slice(2)); if (!r) { ui.scope = 'org'; return S.defaults; } r.ov = r.ov || {}; return r.ov;
	}
	function overrides() {
		var n = 0;
		Object.keys(S.depts).forEach(function (d) { FIELDS.forEach(function (f) { if (isNum(S.depts[d][f])) { n++; } }); });
		S.roles.forEach(function (r) { FIELDS.forEach(function (f) { if (r.ov && isNum(r.ov[f])) { n++; } }); });
		return n;
	}

	function assumptions() {
		if (!S.roles.length) { return '<p class="aiww-empty">Build your workforce first.</p>'; }
		var o = scopeObj();
		var h = '<div class="aiww-plan-bar"><label>Apply to <select data-a="scope"><option value="org"' + (ui.scope === 'org' ? ' selected' : '') + '>Whole organisation (defaults)</option>';
		depts().forEach(function (d) { h += '<option value="d:' + esc(d) + '"' + (ui.scope === 'd:' + d ? ' selected' : '') + '>Department: ' + esc(d) + '</option>'; });
		S.roles.forEach(function (r) { h += '<option value="r:' + esc(r.id) + '"' + (ui.scope === 'r:' + r.id ? ' selected' : '') + '>Role: ' + esc(r.title) + (r.dept ? ' (' + esc(r.dept) + ')' : '') + '</option>'; });
		h += '</select></label>'
			+ '<label>Planning horizon <select data-k="horizon">' + [1, 2, 3, 4, 5].map(function (y) { return '<option' + (S.horizon === y ? ' selected' : '') + ' value="' + y + '">' + y + ' year' + (y > 1 ? 's' : '') + '</option>'; }).join('') + '</select></label>'
			+ '<label>Growth entered as <select data-k="growth_mode"><option value="cumulative"' + (S.growth_mode === 'cumulative' ? ' selected' : '') + '>Total over the horizon</option><option value="annual"' + (S.growth_mode === 'annual' ? ' selected' : '') + '>Per year (compounded)</option></select></label></div>';
		h += '<p class="aiww-note">A role\'s own setting wins over its department\'s, which wins over the organisation default. ' + overrides() + ' department or role overrides are set. Values stay "not set" until you choose them; nothing is filled in from exposure scores.</p>';
		h += '<div class="aiww-plan-presets"><span>Example adoption and saving for this scope:</span>';
		Object.keys(PRESETS).forEach(function (k) { h += ' <button type="button" class="aiww-btn aiww-btn-quiet" data-a="preset" data-p="' + k + '">' + PRESETS[k].label + ' (' + PRESETS[k].adoption + '% / ' + PRESETS[k].saving + '%)</button>'; });
		h += '<p class="aiww-note">Uncalibrated examples for sensitivity testing, not measured Australian values.</p></div>';
		FIELDS.forEach(function (f) {
			var here = o[f], isG = f === 'growth';
			var min = isG ? -50 : 0, max = isG ? 100 : 100;
			var inherited = '';
			if (ui.scope.indexOf('r:') === 0) { var e = eff(rowById(ui.scope.slice(2)), f); inherited = e.src === 'role' ? '' : 'Using ' + pct(e.v) + ' from ' + e.src; }
			else if (ui.scope.indexOf('d:') === 0 && !isNum(here)) { inherited = isNum(S.defaults[f]) ? 'Using organisation default ' + pct(S.defaults[f]) : ''; }
			var taskNote = f === 'eligible' && ui.scope.indexOf('r:') === 0 && taskEligible(rowById(ui.scope.slice(2))) ? ' <span class="aiww-tag">Set by this role\'s task breakdown</span>' : '';
			h += '<div class="aiww-plan-slider"><label for="aiww-pl-' + f + '">' + esc(LABEL[f]) + (isG && S.growth_mode === 'annual' ? ' (per year)' : '') + taskNote + '</label>'
				+ '<input type="range" id="aiww-pl-' + f + '" data-s="' + f + '" min="' + min + '" max="' + max + '" step="1" value="' + (isNum(here) ? Math.max(min, Math.min(max, here)) : (isG ? 0 : 0)) + '"' + (isNum(here) ? '' : ' class="is-unset"') + ' aria-describedby="aiww-pl-' + f + '-h">'
				+ '<span class="aiww-plan-val"><input type="number" data-n="' + f + '" step="any" min="' + (isG ? -100 : 0) + '" max="' + (isG ? 1000 : 100) + '" value="' + (isNum(here) ? here : '') + '" aria-label="' + esc(LABEL[f]) + ' in percent">%</span>'
				+ '<span class="aiww-plan-state">' + (isNum(here) ? 'Set here' : 'Not set here') + (inherited ? ' · ' + esc(inherited) : '') + (isNum(here) && ui.scope !== 'org' ? ' · <button type="button" class="aiww-linkbtn" data-a="reset" data-f="' + f + '">Reset</button>' : (isNum(here) ? ' · <button type="button" class="aiww-linkbtn" data-a="reset" data-f="' + f + '">Clear</button>' : '')) + '</span>'
				+ '<small id="aiww-pl-' + f + '-h">' + esc(HELP[f]) + '</small></div>';
		});
		if (ui.scope !== 'org') { h += '<p><button type="button" class="aiww-linkbtn" data-a="reset-scope">Reset every override in this scope</button></p>'; }
		return h;
	}

	function results() {
		if (!S.roles.length) { return '<p class="aiww-empty">Results appear once you add roles.</p>'; }
		var m = compute(), t = m.t;
		var partial = t.unmodelled_fte > 0;
		var h = '<p class="aiww-plan-notice-inline"><strong>Indicative only.</strong> Modelled capacity under your assumptions, not jobs lost or a staffing level to adopt.</p>';
		h += '<div class="aiww-emp-tiles">'
			+ tile(num(t.baseline, 1), 'Baseline FTE (all rows)')
			+ tile(num(t.demand, 1), (partial ? 'Modelled rows: ' : '') + 'demand without AI, ' + S.horizon + ' yr')
			+ tile(fteText(t.released), 'Capacity potentially released (FTE), about ' + hours(t.released) + ' hours a week')
			+ tile(num(t.post, 1), 'Capacity needed with AI (FTE)')
			+ tile(signed(t.post - t.modelled_fte, 1), 'Change against modelled baseline')
			+ '</div>';
		if (partial) { h += '<p class="aiww-stale"><strong>Partial result.</strong> ' + num(t.modelled_fte, 1) + ' of ' + num(t.baseline, 1) + ' FTE (' + num(100 * t.modelled_fte / (t.baseline || 1), 0) + '%) is modelled. The other ' + num(t.unmodelled_fte, 1) + ' FTE is unmodelled, not zero: see the reasons below.</p>'; }
		if (m.rows.some(function (x) { return x.c && x.c.rate >= 0.9; })) { h += '<p class="aiww-stale">At least one row releases 90% or more of its demand. This is an extreme hypothetical, not a recommendation; check those assumptions.</p>'; }
		if (t.cost && t.costFte) { h += '<p>Gross annual employment-cost equivalent of released capacity: <strong>' + money(t.cost) + '</strong>, for rows with a cost entered (' + num(100 * t.costFte / (t.modelled_fte || 1), 0) + '% of modelled FTE). This is not a cash saving or return on investment.</p>'; }
		h += readyBlock(t, false);
		var maxD = 0;
		m.rows.forEach(function (x) { if (x.c) { maxD = Math.max(maxD, x.c.demand, x.r.fte); } });
		h += '<div class="aiww-scroll"><table class="aiww-table aiww-plan-out"><thead><tr><th>Role</th><th>Department</th><th class="num">Now</th><th class="num">Without AI</th><th class="num">Released</th><th class="num">With AI</th><th class="num">Change</th><th>Now · without AI · with AI</th><th>Assumptions (g / e / a / s)</th></tr></thead><tbody>';
		m.rows.forEach(function (x) {
			var r = x.r;
			if (!x.c) {
				h += '<tr class="is-unmodelled"><td>' + esc(r.title) + '</td><td>' + esc(r.dept || 'Unassigned') + '</td><td class="num">' + num(r.fte, 1) + '</td><td colspan="6">Unmodelled: ' + esc(x.err || x.why.join(', ')) + '</td></tr>';
				return;
			}
			var w = function (v) { return maxD ? Math.max(1, 100 * v / maxD) : 0; };
			h += '<tr><td>' + esc(r.title) + '</td><td>' + esc(r.dept || 'Unassigned') + '</td><td class="num">' + num(r.fte, 1) + '</td><td class="num">' + num(x.c.demand, 1) + '</td><td class="num">' + num(x.c.released, 2) + '</td><td class="num">' + num(x.c.post, 1) + '</td><td class="num">' + signed(x.c.change, 1) + '</td>'
				+ '<td class="aiww-plan-bars"><i class="b0" style="width:' + w(r.fte) + '%"></i><i class="b1" style="width:' + w(x.c.demand) + '%"></i><i class="b2" style="width:' + w(x.c.post) + '%"></i></td>'
				+ '<td><small>' + FIELDS.map(function (f) { var e = eff(r, f); return pct(e.v) + ' <em>' + e.src + '</em>'; }).join(' / ') + '</small></td></tr>';
		});
		h += '</tbody></table></div><p class="aiww-note">Bars: now, without AI and with AI, on the same scale. g growth, e eligible share, a adoption, s net saving; each shows where it was set.</p>';
		// Departments.
		var dd = {};
		m.rows.forEach(function (x) {
			var k = x.r.dept || 'Unassigned';
			dd[k] = dd[k] || { fte: 0, mf: 0, d: 0, c: 0, p: 0 };
			dd[k].fte += x.r.fte || 0;
			if (x.c) { dd[k].mf += x.r.fte; dd[k].d += x.c.demand; dd[k].c += x.c.released; dd[k].p += x.c.post; }
		});
		h += '<h4>By department</h4><div class="aiww-scroll"><table class="aiww-table"><thead><tr><th>Department</th><th class="num">FTE now</th><th class="num">Modelled FTE</th><th class="num">Without AI</th><th class="num">Released</th><th class="num">With AI</th></tr></thead><tbody>';
		Object.keys(dd).sort().forEach(function (k) { var d = dd[k]; h += '<tr><td>' + esc(k) + '</td><td class="num">' + num(d.fte, 1) + '</td><td class="num">' + num(d.mf, 1) + '</td><td class="num">' + num(d.d, 1) + '</td><td class="num">' + num(d.c, 2) + '</td><td class="num">' + num(d.p, 1) + '</td></tr>'; });
		h += '</tbody></table></div>';
		// Scenario comparison.
		h += '<h4>Compare scenarios</h4><div class="aiww-scroll"><table class="aiww-table"><thead><tr><th>Scenario</th><th class="num">Adoption / saving</th><th class="num">Modelled FTE</th><th class="num">Without AI</th><th class="num">Released</th><th class="num">With AI</th></tr></thead><tbody>';
		h += scenRow('Your assumptions', 'as set', t);
		Object.keys(PRESETS).forEach(function (k) { h += scenRow(PRESETS[k].label + ' (example)', PRESETS[k].adoption + '% / ' + PRESETS[k].saving + '%', compute(k).t); });
		h += '</tbody></table></div><p class="aiww-note">The examples keep your growth and each role\'s eligible share, and replace adoption and saving everywhere. They are uncalibrated, for sensitivity only, not confidence intervals.</p>';
		return h;
	}
	function scenRow(name, as, t) { return '<tr><td>' + esc(name) + '</td><td class="num">' + esc(as) + '</td><td class="num">' + num(t.modelled_fte, 1) + '</td><td class="num">' + num(t.demand, 1) + '</td><td class="num">' + num(t.released, 2) + '</td><td class="num">' + num(t.post, 1) + '</td></tr>'; }

	/* Readiness items. Sources: Australian Government Guidance for AI Adoption (AI6, 2025);
	 * ABS business AI use 2024-25; evidence that employer training and support drive
	 * worker adoption (Humlum and Vestergaard) and that gains follow complementary
	 * investment (McElheran, Yang, Kroff and Brynjolfsson 2025). */
	var READY = [
		{ id: 'policy', q: 'AI policy and accountability', basis: 'AI6 practice 1: decide who is accountable', o: ['No AI policy and no one responsible', 'Informal guidance only', 'Policy drafted or being written', 'Approved policy with a named senior owner', 'Approved policy, named owner for each AI use, reviewed regularly'], next: 'Adopt a short AI policy approved by the board or leadership, name a senior owner, and say which tools staff may use and for what.' },
		{ id: 'use', q: 'How AI is used at work now', basis: 'Current adoption; individual unsanctioned use is common and is not organisational adoption', o: ['Not used, as far as we know', 'Individuals use their own tools, unsanctioned or unknown to management', 'Approved tools trialled in a pilot', 'Approved tools in regular use in some teams', 'Built into workflows across teams, with results measured'], next: 'Find out what staff already use, offer an approved tool in place of personal accounts, and run a measured pilot on one repetitive process.' },
		{ id: 'literacy', q: 'Staff AI literacy', basis: 'Training and employer support are strongly linked to worker AI use', o: ['Little awareness of what AI can and cannot do', 'Some self-taught staff', 'Basic training for some staff', 'Basic training for most staff, advanced for key roles', 'Ongoing, role-specific training, including checking AI output'], next: 'Give all staff basic training on safe use and checking output, and deeper training for the roles you plan to change.' },
		{ id: 'commit', q: 'Leadership commitment and willingness to invest', basis: 'Gains depend on complementary investment in process, systems and people', o: ['Not a priority', 'Interest but no plan or budget', 'A plan exists but no dedicated budget or time', 'Budget and staff time set aside for named projects', 'Multi-year strategy with funding and benefits tracking'], next: 'Set aside staff time and a budget for one or two named projects, with a sponsor and a way to measure the result.' },
		{ id: 'data', q: 'Data, systems and integration', basis: 'Automating repetitive tasks needs digitised processes and usable data', o: ['Mostly paper or disconnected spreadsheets', 'Core systems, but little documented process or clean data', 'Key processes documented, data usable with effort', 'Systems can connect to AI tools, data governed', 'Integrated systems, clean governed data, automation already in use'], next: 'Document the repetitive processes you want to change and tidy the data they use before choosing a tool.' },
		{ id: 'risk', q: 'Risk, testing and human oversight', basis: 'AI6 practices 3, 5 and 6: manage risk, test and monitor, keep human control', o: ['Not considered', 'Considered case by case', 'Basic rules (for example no client data in public tools)', 'Risk screening, testing before use and human review of output', 'AI register, monitoring after launch, clear override and stop processes'], next: 'Set basic rules for privacy and client data, keep a register of AI uses, and require human review of AI output that affects people.' },
		{ id: 'people', q: 'Staff engagement and change capacity', basis: 'AI6 practice 2 and Fair Work consultation duties', o: ['Staff not involved; change is hard here', 'Informal conversations only', 'Staff consulted on some changes', 'Staff and representatives consulted early, with a change process', 'Staff help redesign work; consultation and support are routine'], next: 'Involve staff early in redesigning tasks, follow your consultation obligations, and get Fair Work advice before changing roles.' }
	];
	function readyRange() {
		var R = engine.readiness(S.ready.answers), lv = R.level;
		var low = isNum(S.ready.low) ? S.ready.low : (lv ? lv.low : null), high = isNum(S.ready.high) ? S.ready.high : (lv ? lv.high : null);
		var custom = isNum(S.ready.low) || isNum(S.ready.high);
		return { R: R, low: low, high: high, custom: custom, ok: isNum(low) && isNum(high) && low <= high };
	}
	function readinessPanel() {
		var rr = readyRange(), R = rr.R;
		var h = '<p>How ready is the organisation to make AI effective? Many staff already use AI on their own, often without guidance, but few organisations have a plan for it. In 2024–25 the ABS found about 12% of Australian businesses used AI, about 11% of small businesses and 35% of large ones. Answer for the organisation as it is today. The result does not change your assumptions. It sets a range for how much of the modelled capacity is likely to be realised within the horizon, shown beside the results.</p>';
		h += '<div class="aiww-plan-ready">';
		READY.forEach(function (it) {
			var a = S.ready.answers[it.id];
			h += '<fieldset><legend>' + esc(it.q) + '</legend><small>' + esc(it.basis) + '</small>';
			it.o.forEach(function (o, i) { h += '<label><input type="radio" name="aiww-rd-' + it.id + '" data-rd="' + it.id + '" value="' + i + '"' + (a === i ? ' checked' : '') + '> <span class="aiww-plan-lv">' + i + '</span> ' + esc(o) + '</label>'; });
			h += '</fieldset>';
		});
		h += '</div>';
		if (!R.answered) { return h + '<p class="aiww-note">Not assessed yet. Results are shown without a readiness range.</p>'; }
		h += '<div class="aiww-emp-tiles">' + tile(num(R.index, 0), 'Readiness index out of 100 (' + R.answered + ' of ' + READY.length + ' answered)') + tile(R.level ? esc(R.level.label) : 'Incomplete', 'Readiness level') + tile(rr.ok ? num(rr.low, 0) + '–' + num(rr.high, 0) + '%' : '–', 'Share of modelled capacity likely realised within the horizon' + (rr.custom ? ' (your range)' : '')) + '</div>';
		if (!R.level) { h += '<p class="aiww-note">Answer all seven items to set a level and range.</p>'; }
		h += '<details class="aiww-plan-rdhow"><summary>How the range is set, and changing it</summary><p>Levels by index: Early below 25, Developing 25 to 49, Established 50 to 74, Advanced 75 and above. Default ranges: ' + engine.LEVELS.map(function (l) { return l.label + ' ' + l.low + '–' + l.high + '%'; }).join(', ') + '. These are planning judgements, not measured values. They reflect evidence that AI gains depend on training, management practice and investment in systems, and that firms often see a dip before gains. Because released capacity is proportional to adoption, applying the range is the same as scaling your adoption assumption by it.</p>'
			+ '<div class="aiww-plan-bar"><label>Low % <input type="number" min="0" max="100" step="1" data-rr="low" value="' + (isNum(S.ready.low) ? S.ready.low : '') + '" placeholder="' + (R.level ? R.level.low : '') + '"></label><label>High % <input type="number" min="0" max="100" step="1" data-rr="high" value="' + (isNum(S.ready.high) ? S.ready.high : '') + '" placeholder="' + (R.level ? R.level.high : '') + '"></label>' + (rr.custom ? '<button type="button" class="aiww-linkbtn" data-a="rr-reset">Use the default for the level</button>' : '') + '</div></details>';
		var gaps = READY.filter(function (it) { return isNum(S.ready.answers[it.id]) && S.ready.answers[it.id] <= 2; }).sort(function (a, b) { return S.ready.answers[a.id] - S.ready.answers[b.id]; });
		if (gaps.length) { h += '<h4>Priorities to raise readiness</h4><ol class="aiww-emp-pri">' + gaps.map(function (it) { return '<li><strong>' + esc(it.q) + '</strong> (' + S.ready.answers[it.id] + ' of 4). ' + esc(it.next) + '</li>'; }).join('') + '</ol>'; }
		h += '<p class="aiww-note">The Australian Government\'s <a href="https://www.industry.gov.au/publications/guidance-for-ai-adoption" target="_blank" rel="noopener">Guidance for AI Adoption</a> sets out six essential practices (AI6) for organisations starting out.</p>';
		return h;
	}
	function readyBlock(t, forReport) {
		var rr = readyRange();
		if (!rr.ok || !t.released) { return forReport ? '<p>Organisational readiness was ' + (rr.R.answered ? 'only partly assessed' : 'not assessed') + ', so no readiness range is applied.</p>' : ''; }
		var a = engine.adjust(t.released, rr.low, rr.high), c = t.cost ? engine.adjust(t.cost, rr.low, rr.high) : null;
		return '<p class="aiww-plan-ready-res"><strong>Readiness-adjusted:</strong> at ' + (rr.R.level ? esc(rr.R.level.label).toLowerCase() + ' readiness' : 'your range') + ', about <strong>' + fteText(a.low) + ' to ' + fteText(a.high) + ' FTE (' + hours(a.low) + ' to ' + hours(a.high) + ' hours a week)</strong> of the ' + fteText(t.released) + ' FTE modelled is likely to be realised within ' + S.horizon + ' years (' + num(rr.low, 0) + '–' + num(rr.high, 0) + '%' + (rr.custom ? ', your range' : ', default for the level') + ')' + (c ? ', an employment-cost equivalent of ' + money(c.low) + ' to ' + money(c.high) + ' a year' : '') + '. The rest depends on raising readiness first.</p>';
	}

	function reportControls() {
		if (!S.roles.length) { return '<p class="aiww-empty">Add roles to create a report.</p>'; }
		return '<label class="aiww-plan-ack"><input type="checkbox" data-a="ack"' + (ui.ack ? ' checked' : '') + '> I understand the results are indicative scenarios under my assumptions, not predictions of job losses, staffing recommendations or guaranteed savings, and that staff changes need Fair Work advice and consultation.</label>'
			+ '<div class="aiww-plan-actions"><button type="button" class="aiww-btn" data-a="report"' + (ui.ack ? '' : ' disabled') + '>Create report (print or save as PDF)</button>'
			+ '<button type="button" class="aiww-btn aiww-btn-quiet" data-a="export-json">Export inputs (JSON)</button>'
			+ '<button type="button" class="aiww-btn aiww-btn-quiet" data-a="export-csv">Export results (CSV)</button>'
			+ '<label class="aiww-btn aiww-btn-quiet aiww-plan-file">Open saved inputs<input type="file" accept=".json,application/json" data-a="import-json" hidden></label></div>'
			+ '<p class="aiww-note">The JSON export holds your exact inputs, the model version and the data vintages, so the same report can be reproduced later.</p>';
	}

	/* ------------------------------ Report ------------------------------ */
	function report() {
		var m = compute(), t = m.t, today = new Date().toLocaleDateString('en-AU', { day: 'numeric', month: 'long', year: 'numeric' });
		var h = '<header><p class="aiww-lbl">' + esc(boot.brand) + ' · Workforce scenario report</p><h2>' + esc(S.org || 'Workforce scenario') + '</h2><p>Prepared ' + esc(today) + ' · Baseline date ' + esc(S.baseline_date) + ' · Horizon ' + S.horizon + ' years · Model ' + esc(boot.model) + '</p></header>';
		h += '<p class="aiww-plan-notice-inline"><strong>Experimental workforce scenario tool: indicative results only.</strong> It models potential workforce capacity under the assumptions below. It is not a prediction of job losses, a recommendation to reduce staff, or a guarantee of productivity or financial savings.</p>';
		h += '<h3>1. Summary</h3><ul>'
			+ '<li>Baseline: ' + num(t.baseline, 1) + ' FTE in ' + S.roles.length + ' roles across ' + depts().length + ' departments.</li>'
			+ '<li>Modelled: ' + num(t.modelled_fte, 1) + ' FTE (' + num(100 * t.modelled_fte / (t.baseline || 1), 0) + '%).' + (t.unmodelled_fte ? ' ' + num(t.unmodelled_fte, 1) + ' FTE is unmodelled and is not counted as zero.' : '') + '</li>'
			+ '<li>For the modelled rows, demand without AI at the horizon is ' + num(t.demand, 1) + ' FTE; under the stated assumptions ' + fteText(t.released) + ' FTE (about ' + hours(t.released) + ' hours a week) of that capacity is potentially released, leaving ' + num(t.post, 1) + ' FTE (' + signed(t.post - t.modelled_fte, 1) + ' against today).</li>'
			+ (t.cost ? '<li>Gross employment-cost equivalent of released capacity: ' + money(t.cost) + ' a year, for ' + num(100 * t.costFte / (t.modelled_fte || 1), 0) + '% of modelled FTE. Not a cash saving.</li>' : '')
			+ '</ul>';
		var th = function (cols) { return '<table class="aiww-table"><thead><tr>' + cols.map(function (c, k) { return '<th' + (k >= cols.numFrom ? ' class="num"' : '') + '>' + esc(c) + '</th>'; }).join('') + '</tr></thead><tbody>'; };
		var cols = ['Scenario', 'Adoption / saving', 'Modelled FTE', 'Without AI', 'Released', 'With AI']; cols.numFrom = 1;
		h += readyBlock(t, true);
		var R = engine.readiness(S.ready.answers);
		if (R.answered) {
			h += '<h3>Organisational AI readiness</h3><table class="aiww-table"><thead><tr><th>Item</th><th class="num">Score (0–4)</th><th>Current state</th></tr></thead><tbody>' + READY.map(function (it) { var a = S.ready.answers[it.id]; return '<tr><td>' + esc(it.q) + '</td><td class="num">' + (isNum(a) ? a : '–') + '</td><td>' + (isNum(a) ? esc(it.o[a]) : 'Not answered') + '</td></tr>'; }).join('') + '</tbody></table>';
			h += '<p>Readiness index ' + num(R.index, 0) + ' of 100' + (R.level ? ', level ' + esc(R.level.label) : ' (incomplete)') + '. Realisation ranges are planning judgements informed by evidence that AI gains depend on training, management practice and investment in systems; they are not measured values.</p>';
			var gaps = READY.filter(function (it) { return isNum(S.ready.answers[it.id]) && S.ready.answers[it.id] <= 2; });
			if (gaps.length) { h += '<p><strong>Priorities:</strong></p><ul>' + gaps.map(function (it) { return '<li>' + esc(it.q) + ': ' + esc(it.next) + '</li>'; }).join('') + '</ul>'; }
		}
		h += '<h3>2. Scenarios</h3>' + th(cols) + scenRow('Your assumptions', 'as set', t);
		Object.keys(PRESETS).forEach(function (k) { h += scenRow(PRESETS[k].label + ' (example)', PRESETS[k].adoption + '% / ' + PRESETS[k].saving + '%', compute(k).t); });
		h += '</tbody></table><p>Examples keep your growth and eligible shares and replace adoption and saving. They are uncalibrated sensitivity tests, not confidence intervals.</p>';
		cols = ['Role', 'Department', 'Occupation (ANZSCO)', 'Now', 'Without AI', 'Released', 'With AI', 'Change']; cols.numFrom = 3;
		h += '<h3>3. Results by role</h3>' + th(cols);
		m.rows.forEach(function (x) {
			var r = x.r, o = r.code && r.status === 'confirmed' ? OCC[r.code] : null;
			h += '<tr><td>' + esc(r.title) + '</td><td>' + esc(r.dept || 'Unassigned') + '</td><td>' + (o ? esc(o.n) + ' ' + o.c : (r.code ? 'Suggested, not confirmed' : 'Unmapped')) + '</td><td class="num">' + num(r.fte, 1) + '</td>'
				+ (x.c ? '<td class="num">' + num(x.c.demand, 1) + '</td><td class="num">' + num(x.c.released, 2) + '</td><td class="num">' + num(x.c.post, 1) + '</td><td class="num">' + signed(x.c.change, 1) + '</td>' : '<td colspan="4">Unmodelled: ' + esc(x.err || x.why.join(', ')) + '</td>') + '</tr>';
		});
		h += '</tbody></table>';
		var dd = {};
		m.rows.forEach(function (x) { var k = x.r.dept || 'Unassigned'; dd[k] = dd[k] || { fte: 0, mf: 0, d: 0, c: 0, p: 0 }; dd[k].fte += x.r.fte || 0; if (x.c) { dd[k].mf += x.r.fte; dd[k].d += x.c.demand; dd[k].c += x.c.released; dd[k].p += x.c.post; } });
		cols = ['Department', 'FTE now', 'Modelled FTE', 'Without AI', 'Released', 'With AI']; cols.numFrom = 1;
		h += '<h3>4. Results by department</h3>' + th(cols);
		Object.keys(dd).sort().forEach(function (k) { var d = dd[k]; h += '<tr><td>' + esc(k) + '</td><td class="num">' + num(d.fte, 1) + '</td><td class="num">' + num(d.mf, 1) + '</td><td class="num">' + num(d.d, 1) + '</td><td class="num">' + num(d.c, 2) + '</td><td class="num">' + num(d.p, 1) + '</td></tr>'; });
		h += '</tbody></table>';
		h += '<h3>5. Assumptions register</h3><table class="aiww-table"><thead><tr><th>Scope</th><th>Growth</th><th>Eligible share</th><th>Adoption</th><th>Net saving</th><th>Provenance</th></tr></thead><tbody>';
		var prov = S.sample ? 'Illustrative sample values' : 'User assumption';
		h += '<tr><td>Organisation default</td>' + FIELDS.map(function (f) { return '<td>' + pct(S.defaults[f]) + '</td>'; }).join('') + '<td>' + prov + '</td></tr>';
		Object.keys(S.depts).forEach(function (d) { if (FIELDS.some(function (f) { return isNum(S.depts[d][f]); })) { h += '<tr><td>Department: ' + esc(d) + '</td>' + FIELDS.map(function (f) { return '<td>' + (isNum(S.depts[d][f]) ? pct(S.depts[d][f]) : '–') + '</td>'; }).join('') + '<td>' + prov + '</td></tr>'; } });
		S.roles.forEach(function (r) {
			var te = taskEligible(r);
			if (FIELDS.some(function (f) { return r.ov && isNum(r.ov[f]); }) || te) {
				h += '<tr><td>Role: ' + esc(r.title) + '</td>' + FIELDS.map(function (f) { return '<td>' + (f === 'eligible' && te && !te.over ? num(te.eligible, 1) + '% (tasks, ' + num(te.covered, 0) + '% of time classified)' : (r.ov && isNum(r.ov[f]) ? pct(r.ov[f]) : '–')) + '</td>'; }).join('') + '<td>' + (te ? 'Task breakdown by user' : prov) + '</td></tr>';
			}
		});
		h += '</tbody></table><p>Growth is ' + (S.growth_mode === 'annual' ? 'entered per year and compounded over the horizon: (1 + g)^years − 1' : 'cumulative over the horizon') + '. Exposure scores were not used to set any assumption.</p>';
		h += '<h3>6. Occupation context</h3>';
		var by = {};
		S.roles.forEach(function (r) { if (r.code && r.status === 'confirmed') { by[r.code] = (by[r.code] || 0) + (isNum(r.fte) ? r.fte : 0); } });
		cols = ['Occupation', 'FTE', 'JSA automation', 'JSA augmentation', 'Pattern', 'Skill change', 'Entry-level ads']; cols.numFrom = 1;
		h += th(cols);
		Object.keys(by).sort(function (a, b) { return by[b] - by[a]; }).forEach(function (code) {
			var o = OCC[code];
			h += '<tr><td>' + esc(o.n) + ' ' + code + '</td><td class="num">' + num(by[code], 1) + '</td><td class="num">' + num(o.a, 2) + '</td><td class="num">' + num(o.u, 2) + '</td><td class="num">' + esc({ redesign: 'Redesign', augment: 'Augment', human: 'Human-centred' }[o.p]) + '</td><td class="num">' + (o.k === null ? 'Unknown' : num(o.k, 1)) + '</td><td class="num">' + (o.e === null ? 'Unknown' : num(o.e, 0) + '%') + '</td></tr>';
		});
		h += '</tbody></table><p>Patterns: Redesign where automation exposure is 0.5 or more; Augment where augmentation is 0.5 or more and automation is below it; Human-centred where both are below 0.5. Research for each occupation is listed in the quick role check on ' + esc(boot.site || 'this site') + '.</p>';
		h += '<p>Occupational AI exposure (JSA) describes potential task exposure with current technology, not actual automation, adoption or redundancy. Online job ads (JSA Internet Vacancy Index) measure advertised demand across the whole economy, not hires or job losses.</p>';
		h += '<h3>7. Method</h3><p>For each modelled row: demand without AI D = FTE × (1 + growth); share released r = eligible share × adoption × net saving; released capacity C = D × r; capacity needed with AI P = D − C. Totals are sums of rows, not an averaged rate applied to the workforce. Where a role has a task breakdown, the eligible share is the time share of ticked tasks marked AI-eligible; unclassified time is treated as not eligible.</p>';
		h += '<h3>8. Sources and data vintages</h3><ul>' + boot.vintages.map(function (v) { return '<li>' + esc(v) + '</li>'; }).join('') + '<li>Model version ' + esc(boot.model) + '</li></ul>';
		h += '<h3>9. Limitations</h3><p>WorkWatch combines published Australian labour-market research with organisation-supplied information and explicitly stated scenario assumptions. Published statistics describe their original populations and time periods; they do not establish the future workforce requirements of the reporting organisation. The model uses simplified capacity relationships and may omit relevant factors, including fixed staffing, regulated activities, service quality, labour demand changes, implementation costs, task redistribution, workforce availability and new work created by AI. Where evidence is incomplete or mapping is uncertain, coverage limitations are reported. Potential FTE capacity is a theoretical unit of workload, not a number of employees who can or should be dismissed. Financial capacity equivalents do not represent confirmed cash savings. Results are experimental and indicative, not validated individual employment advice or guaranteed forecasts. Independent review, consultation with affected stakeholders and organisation-specific verification are necessary before consequential workforce decisions.</p>';
		h += '<p><strong>Fair Work obligations apply.</strong> Any change to staff roles, duties, hours or headcount is subject to the Fair Work Act 2009, modern awards and enterprise agreements, including the duty to consult employees about major workplace change, and to work health and safety law. This report is not legal or employment advice; obtain your own Fair Work or employment-law advice.</p>';
		h += '<p class="aiww-note">Generated in the browser by the ' + esc(boot.brand) + ' workforce planner on ' + esc(boot.site || '') + '. The figures are computed from the inputs listed above; no AI model was used to produce them.</p>';
		var el = document.getElementById('aiww-plan-report');
		el.className = 'aiww-plan-report aiww-app';
		el.setAttribute('data-theme', 'light');
		document.body.appendChild(el);
		el.innerHTML = h;
		el.hidden = false;
		document.body.classList.add('aiww-printing-plan');
		var done = function () { document.body.classList.remove('aiww-printing-plan'); el.hidden = true; el.remove(); window.removeEventListener('afterprint', done); };
		window.addEventListener('afterprint', done);
		window.print();
	}

	/* ------------------------------ Import / export ------------------------------ */
	function csvRows(text) {
		var out = [], row = [], f = '', q = false, i, c;
		text = text.replace(/^\ufeff/, '');
		for (i = 0; i < text.length; i++) {
			c = text[i];
			if (q) { if (c === '"') { if (text[i + 1] === '"') { f += '"'; i++; } else { q = false; } } else { f += c; } continue; }
			if (c === '"') { q = true; } else if (c === ',' || c === '\t' || c === ';') { row.push(f); f = ''; } else if (c === '\n' || c === '\r') { if (c === '\r' && text[i + 1] === '\n') { i++; } row.push(f); out.push(row); row = []; f = ''; } else { f += c; }
		}
		if (f !== '' || row.length) { row.push(f); out.push(row); }
		return out.filter(function (r) { return r.some(function (x) { return String(x).trim() !== ''; }); });
	}
	function importCsv(text) {
		var rows = csvRows(text);
		if (!rows.length) { ui.msg = 'No rows found.'; return; }
		var head = rows[0].map(function (h) { return norm(h); }), col = {};
		var keys = { title: /^(role|title|job title|position|role title)$/, dept: /^(department|dept|team|unit|business unit|division)$/, fte: /^(fte|full time equivalent)$/, hc: /^(headcount|head count|staff|employees|people)$/, code: /^(anzsco|anzsco code|code|occupation code)$/, cost: /^(annual cost per fte|cost per fte|annual cost|cost)$/ };
		head.forEach(function (h, i) { Object.keys(keys).forEach(function (k) { if (col[k] === undefined && keys[k].test(h)) { col[k] = i; } }); });
		if (col.title === undefined) { ui.msg = 'The CSV needs a "role" column. Download the template for the layout.'; return; }
		var added = 0, ignored = head.filter(function (h, i) { return Object.keys(col).every(function (k) { return col[k] !== i; }); });
		rows.slice(1, 2001).forEach(function (r) {
			var title = String(r[col.title] || '').trim().slice(0, 150);
			if (!title) { return; }
			var code = col.code !== undefined ? String(r[col.code] || '').replace(/\D/g, '').slice(0, 4) : '';
			var fte = col.fte !== undefined ? parseNum(r[col.fte]) : null;
			var hc = col.hc !== undefined ? parseNum(r[col.hc]) : null;
			var cost = col.cost !== undefined ? parseNum(r[col.cost]) : null;
			var st = 'unmapped';
			if (code && OCC[code]) { st = 'confirmed'; } else { code = exact(title); st = code ? 'suggested' : 'unmapped'; }
			S.roles.push({ id: 'r' + (S.seq++), title: title, dept: col.dept !== undefined ? String(r[col.dept] || '').trim().slice(0, 80) : '', code: code || null, status: st, fte: isNum(fte) && fte >= 0 ? fte : null, hc: isNum(hc) && hc >= 0 ? hc : null, cost: isNum(cost) && cost >= 0 ? cost : null, ov: {} });
			added++;
		});
		S.sample = false;
		ui.msg = 'Imported ' + added + ' roles.' + (ignored.length ? ' Columns ignored: ' + ignored.join(', ') + '.' : '') + ' Confirm suggested occupations and enter any missing FTE.';
	}
	function download(name, type, text) {
		var a = document.createElement('a');
		a.href = URL.createObjectURL(new Blob([text], { type: type }));
		a.download = name; document.body.appendChild(a); a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
	}
	function exportJson() {
		var m = compute();
		download('workforce-scenario.json', 'application/json', JSON.stringify({ model_version: boot.model, exported: new Date().toISOString(), data_vintages: boot.vintages, inputs: S, readiness: (function () { var rr = readyRange(); return { index: rr.R.index, level: rr.R.level ? rr.R.level.label : null, realisation_pct: rr.ok ? [rr.low, rr.high] : null, adjusted_released_fte: rr.ok && m.t.released ? engine.adjust(m.t.released, rr.low, rr.high) : null }; }()), results: { totals: m.t, rows: m.rows.map(function (x) { return { role: x.r.title, department: x.r.dept, fte: x.r.fte, inputs: x.i, result: x.c, unmodelled: x.c ? null : (x.err || x.why.join('; ')) }; }) } }, null, 2));
	}
	function exportCsv() {
		var m = compute(), cell = function (v) { v = v === null || v === undefined ? '' : String(v); if (/^[=+\-@\t\r]/.test(v) && !isFinite(Number(v))) { v = "'" + v; } return /[",\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; };
		var lines = [['Role', 'Department', 'ANZSCO', 'Occupation', 'Mapping', 'FTE now', 'Growth %', 'Eligible %', 'Adoption %', 'Net saving %', 'Demand without AI', 'Released FTE', 'Need with AI', 'Change', 'Note'].join(',')];
		m.rows.forEach(function (x) {
			var r = x.r, o = r.code ? OCC[r.code] : null;
			lines.push([r.title, r.dept, r.code || '', o ? o.n : '', r.status, r.fte].concat(FIELDS.map(function (f) { return eff(r, f).v; })).concat(x.c ? [x.c.demand, x.c.released, x.c.post, x.c.change, ''] : ['', '', '', '', 'Unmodelled: ' + (x.err || x.why.join('; '))]).map(cell).join(','));
		});
		var rr = readyRange();
		if (rr.ok && m.t.released) { var ad = engine.adjust(m.t.released, rr.low, rr.high); lines.push(''); lines.push(['Readiness-adjusted released FTE (low)', ad.low].map(cell).join(',')); lines.push(['Readiness-adjusted released FTE (high)', ad.high].map(cell).join(',')); lines.push(['Readiness index', rr.R.index, rr.R.level ? rr.R.level.label : 'incomplete', 'realisation ' + rr.low + '-' + rr.high + '%'].map(cell).join(',')); }
		download('workforce-scenario.csv', 'text/csv', '\ufeff' + lines.join('\n'));
	}
	/* Fictional sample organisations. Every role, figure, cost and readiness answer is illustrative. */
	var SAMPLES = {
		ngo: {
			label: 'Small community NGO (7 staff)', org: 'Sample: small community NGO (fictional)',
			defaults: { growth: 5, eligible: 25, adoption: 40, saving: 50 }, depts: { Programs: { eligible: 15 } },
			ready: { policy: 0, use: 1, literacy: 1, commit: 1, data: 1, risk: 1, people: 1 },
			roles: [['Executive officer', 'Management', '1342', 1, 1, 115000], ['Community support worker', 'Programs', '4117', 2.4, 3, 82000], ['Youth worker', 'Programs', '2726', 0.8, 1, 82000], ['Fundraising and communications officer', 'Fundraising', '2253', 0.6, 1, 88000], ['Administration and finance officer', 'Office', '5311', 0.8, 1, 76000]]
		},
		mower: {
			label: 'Mower sales and service business', org: 'Sample: mower sales and service shop (fictional)',
			defaults: { growth: 5, eligible: 20, adoption: 40, saving: 50 }, depts: { Workshop: { eligible: 10 }, Office: { eligible: 45 } },
			ready: { policy: 0, use: 1, literacy: 1, commit: 2, data: 1, risk: 0, people: 2 },
			roles: [['Owner-manager', 'Management', '1421', 1, 1, 120000], ['Sales assistant', 'Sales', '6211', 1.6, 2, 68000], ['Small engine mechanic', 'Workshop', '3212', 3, 3, 85000], ['Parts interpreter', 'Sales', '6213', 1, 1, 72000], ['Bookkeeper', 'Office', '5512', 0.4, 1, 78000], ['Delivery driver', 'Workshop', '7321', 0.6, 1, 65000]]
		},
		fashion: {
			label: 'Clothing shop', org: 'Sample: independent clothing shop (fictional)',
			defaults: { growth: 0, eligible: 20, adoption: 50, saving: 50 }, depts: { Online: { eligible: 50 } },
			ready: { policy: 1, use: 2, literacy: 1, commit: 2, data: 2, risk: 1, people: 2 },
			roles: [['Store manager', 'Store', '1421', 1, 1, 90000], ['Retail sales assistant', 'Store', '6211', 3.5, 6, 62000], ['Visual merchandiser', 'Store', '6395', 0.5, 1, 66000], ['Online store and social media coordinator', 'Online', '2251', 0.8, 1, 78000], ['Storeperson', 'Store', '7411', 0.5, 1, 62000], ['Bookkeeper', 'Office', '5512', 0.3, 1, 78000]]
		},
		community: {
			label: 'Community services organisation (90 FTE)', org: 'Sample: community services organisation (fictional)',
			defaults: { growth: 10, eligible: 30, adoption: 50, saving: 60 }, depts: { 'Client services': { eligible: 20 } },
			ready: { policy: 1, use: 1, literacy: 1, commit: 2, data: 2, risk: 2, people: 2 },
			roles: [['Case manager', 'Client services', '2725', 18], ['Disability support worker', 'Client services', '4231', 42], ['Counsellor', 'Client services', '2721', 6], ['Intake officer', 'Client services', '5411', 5], ['Accounts officer', 'Finance', '5511', 3], ['Accountant', 'Finance', '2211', 2], ['Payroll officer', 'Finance', '5513', 1.6], ['HR advisor', 'People and culture', '2231', 2], ['Administration officer', 'Operations', '5311', 6.5], ['Communications officer', 'Operations', '2253', 1.5], ['Rostering coordinator', 'Operations', '5111', 2]]
		}
	};
	function sample(kind) {
		var d = SAMPLES[kind] || SAMPLES.ngo;
		S = blank();
		S.org = d.org;
		S.sample = true;
		S.defaults = Object.assign({}, d.defaults);
		S.depts = JSON.parse(JSON.stringify(d.depts));
		d.roles.forEach(function (x) {
			S.roles.push({ id: 'r' + (S.seq++), title: x[0], dept: x[1], code: x[2], status: 'confirmed', fte: x[3], hc: isNum(x[4]) ? x[4] : null, cost: isNum(x[5]) ? x[5] : null, ov: {} });
		});
		S.ready.answers = Object.assign({}, d.ready);
		ui.msg = d.label + ' sample loaded. Everything in it is fictional and illustrative, including costs and readiness answers.';
	}

	/* ------------------------------ Events ------------------------------ */
	root.addEventListener('click', function (ev) {
		var b = ev.target.closest('[data-a]'); if (!b || b.tagName === 'INPUT' || b.tagName === 'FORM' || b.tagName === 'SELECT') { return; }
		var a = b.getAttribute('data-a'), tr = b.closest('[data-row]'), r = tr ? rowById(tr.getAttribute('data-row')) : null;
		var openRow = ui.open ? rowById(ui.open) : null;
		ui.msg = '';
		switch (a) {
			case 'sample': if (S.roles.length && !window.confirm('Replace your current workforce with the sample?')) { return; } sample(ui.sampleKind || 'ngo'); break;
			case 'clear': if (!window.confirm('Remove your workforce and assumptions from this browser?')) { return; } S = blank(); localStorage.removeItem('aiww-planner-import'); ui.scope = 'org'; break;
			case 'import-analysis':
				try { JSON.parse(localStorage.getItem('aiww-planner-import')).forEach(function (x) { S.roles.push({ id: 'r' + (S.seq++), title: x.role, dept: x.team || '', code: x.code && OCC[x.code] ? x.code : null, status: x.code && OCC[x.code] ? 'suggested' : 'unmapped', fte: isNum(x.count) ? x.count : null, fteCheck: true, hc: null, cost: null, ov: {} }); }); S.sample = false; ui.msg = 'Workforce analysis brought in. Confirm the occupations and check the FTE figures.'; } catch (e) { ui.msg = 'Could not read the workforce analysis.'; }
				localStorage.removeItem('aiww-planner-import'); break;
			case 'remove': S.roles = S.roles.filter(function (x) { return x !== r; }); if (ui.scope === 'r:' + r.id) { ui.scope = 'org'; } break;
			case 'map': ui.searchFor = r.id; ui.search = ''; ui.open = null; break;
			case 'close-map': ui.searchFor = null; break;
			case 'pick': r = rowById(ui.searchFor); r.code = b.getAttribute('data-code'); r.status = 'confirmed'; r.tasks = null; ui.searchFor = null; break;
			case 'unmap': r = rowById(ui.searchFor); r.code = null; r.status = 'unmapped'; r.tasks = null; ui.searchFor = null; break;
			case 'confirm': r.status = 'confirmed'; break;
			case 'confirm-all': S.roles.forEach(function (x) { if (x.status === 'suggested') { x.status = 'confirmed'; } }); break;
			case 'tasks': ui.open = r.id; ui.searchFor = null; r.tasks = r.tasks || { items: {}, extra: [] }; break;
			case 'close-tasks': ui.open = null; break;
			case 'clear-tasks': if (openRow) { openRow.tasks = null; } ui.open = null; break;
			case 'add-occ': if (openRow) { var c = b.getAttribute('data-code'); if (c !== openRow.code && openRow.tasks.extra.indexOf(c) < 0 && openRow.tasks.extra.length < 3) { openRow.tasks.extra.push(c); } } break;
			case 'drop-occ': if (openRow) { var d = b.getAttribute('data-code'); openRow.tasks.extra = openRow.tasks.extra.filter(function (x) { return x !== d; }); Object.keys(openRow.tasks.items).forEach(function (k) { if (k.indexOf(d + ':') === 0) { delete openRow.tasks.items[k]; } }); } break;
			case 'preset': var o = scopeObj(), p = PRESETS[b.getAttribute('data-p')]; o.adoption = p.adoption; o.saving = p.saving; break;
			case 'reset': delete scopeObj()[b.getAttribute('data-f')]; if (ui.scope === 'org') { S.defaults[b.getAttribute('data-f')] = null; } break;
			case 'reset-scope': var so = scopeObj(); FIELDS.forEach(function (f) { delete so[f]; }); break;
			case 'rr-reset': S.ready.low = null; S.ready.high = null; break;
			case 'report': report(); return;
			case 'export-json': exportJson(); return;
			case 'export-csv': exportCsv(); return;
			default: return;
		}
		render();
	});
	root.addEventListener('submit', function (ev) {
		ev.preventDefault();
		var f = ev.target, title = f.title.value.trim(), fte = parseNum(f.fte.value), hc = parseNum(f.hc.value);
		if (!title || !isNum(fte) || fte < 0) { return; }
		var code = exact(title);
		var row = { id: 'r' + (S.seq++), title: title.slice(0, 150), dept: f.dept.value.trim().slice(0, 80), code: code, status: code ? 'suggested' : 'unmapped', fte: fte, hc: isNum(hc) && hc >= 0 ? hc : null, cost: null, ov: {} };
		S.roles.push(row);
		ui.searchFor = row.id; ui.search = ''; ui.msg = code ? 'Check the suggested occupation, or pick another.' : 'Pick the occupation that fits, or keep it unmapped.';
		render();
		var s = root.querySelector('[data-a="search"]'); if (s) { s.focus(); }
	});
	root.addEventListener('input', function (ev) {
		var t = ev.target;
		if (t.hasAttribute('data-s') || t.hasAttribute('data-n')) {
			var f = t.getAttribute('data-s') || t.getAttribute('data-n'), v = parseNum(t.value);
			if (v === null) { return; }
			if (!isNum(v)) { return; }
			if (f !== 'growth') { v = Math.max(0, Math.min(100, v)); } else { v = Math.max(-100, v); }
			scopeObj()[f] = v;
			if (ui.scope === 'org') { S.defaults[f] = v; }
			var pair = root.querySelector(t.hasAttribute('data-s') ? '[data-n="' + f + '"]' : '[data-s="' + f + '"]');
			if (pair) { pair.value = v; pair.classList.remove('is-unset'); }
			t.classList.remove('is-unset');
			document.getElementById('aiww-plan-res').innerHTML = results();
			save();
		} else if (t.getAttribute('data-a') === 'search') {
			ui.search = t.value;
			var ul = t.closest('.aiww-plan-map').querySelector('ul');
			ul.innerHTML = search(t.value).map(function (o) { return '<li><button type="button" class="aiww-linkbtn" data-a="pick" data-code="' + o.c + '"><strong>' + esc(o.n) + '</strong> ' + o.c + '</button> <small>' + esc(o.g) + '</small></li>'; }).join('') || '<li class="aiww-note">No occupation found.</li>';
		} else if (t.getAttribute('data-a') === 'task-search') {
			var list = t.parentNode.nextElementSibling;
			list.innerHTML = search(t.value).slice(0, 5).map(function (o) { return '<li><button type="button" class="aiww-linkbtn" data-a="add-occ" data-code="' + o.c + '">Add tasks of ' + esc(o.n) + ' (' + o.c + ')</button></li>'; }).join('');
		}
	});
	root.addEventListener('change', function (ev) {
		var t = ev.target, tr = t.closest('[data-row]'), k = t.getAttribute('data-k');
		if (t.getAttribute('data-a') === 'csv' && t.files[0]) {
			if (t.files[0].size > 524288) { ui.msg = 'That file is larger than 512 KB.'; render(); return; }
			t.files[0].text().then(function (x) { importCsv(x); render(); });
			return;
		}
		if (t.getAttribute('data-a') === 'import-json' && t.files[0]) {
			t.files[0].text().then(function (x) {
				try { var d = JSON.parse(x), inp = d.inputs || d; if (!inp.roles || !Array.isArray(inp.roles)) { throw new Error(); } S = Object.assign(blank(), inp); S.roles = S.roles.filter(function (r) { return r && typeof r.title === 'string'; }).map(function (r) { if (r.code && !OCC[r.code]) { r.code = null; r.status = 'unmapped'; } r.ov = r.ov || {}; return r; }); ui.msg = 'Saved inputs opened' + (d.model_version && d.model_version !== boot.model ? ' (made with model ' + d.model_version + ', now ' + boot.model + ')' : '') + '.'; } catch (e) { ui.msg = 'That file is not a planner export.'; }
				render();
			});
			return;
		}
		if (t.hasAttribute('data-rd')) { S.ready.answers[t.getAttribute('data-rd')] = Number(t.value); render(); return; }
		if (t.hasAttribute('data-rr')) { var rv = parseNum(t.value); S.ready[t.getAttribute('data-rr')] = isNum(rv) ? Math.max(0, Math.min(100, rv)) : null; render(); return; }
		if (t.getAttribute('data-a') === 'sample-kind') { ui.sampleKind = t.value; return; }
		if (t.getAttribute('data-a') === 'ack') { ui.ack = t.checked; render(); return; }
		if (t.getAttribute('data-a') === 'scope') { ui.scope = t.value; render(); return; }
		if (k) { S[k] = k === 'horizon' ? Number(t.value) : t.value.slice(0, 120); render(); return; }
		if (tr && t.hasAttribute('data-f')) {
			var r = rowById(tr.getAttribute('data-row')), f = t.getAttribute('data-f');
			if (f === 'title' || f === 'dept') { r[f] = t.value.trim().slice(0, f === 'title' ? 150 : 80); } else { var v = parseNum(t.value); r[f] = isNum(v) && v >= 0 ? v : null; if (f === 'fte') { r.fteCheck = false; } }
			render(); return;
		}
		var task = t.closest('[data-task]');
		if (task && ui.open) {
			var row = rowById(ui.open), key = task.getAttribute('data-task'), it = row.tasks.items[key] = row.tasks.items[key] || {};
			var w = t.getAttribute('data-t');
			if (w === 'share') { var sv = parseNum(t.value); it.share = isNum(sv) ? Math.max(0, Math.min(100, sv)) : null; if (isNum(it.share)) { it.on = true; } } else { it[w] = t.checked; }
			render();
		}
	});

	render();
}());
