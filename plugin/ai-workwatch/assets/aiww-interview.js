/*
 * WorkWatch workforce planner: the guided interview.
 *
 * One plain question at a time over the planner's own state and model
 * (aiww-planner.js). Two ways through it:
 *   quick:  tick the level that fits, check the team, see the results;
 *   full:   every question, each with a starting estimate that can be kept.
 * Ticking a level loads uncalibrated starting estimates (data/planner-interview.json).
 * They only ever fill blanks or replace other estimates, never an answer the
 * person gave, and they stay labelled as estimates until answered.
 *
 * Beside each question sits a helper: a built-in explanation, and a chat about
 * the question where the site has one (AIWW_Planner_Chat). Only what the person
 * types there leaves the browser, with the question and three list answers
 * (type of work, size, AI level).
 */
(function () {
	'use strict';

	/* ------------------------------ Pure parts ------------------------------ */
	function isNum(v) { return typeof v === 'number' && isFinite(v); }
	var core = {
		level: function (iv, id) { var l = iv.levels[id]; return l && l.like ? iv.levels[l.like] : l; },
		/* Loads a level's starting estimates into blanks and earlier estimates. */
		applyLevel: function (S, iv, id, depts, qids, critical, caps) {
			var L = core.level(iv, id), est = S.iv.est;
			if (!L) { return; }
			S.iv.level = id;
			Object.keys(L.defaults).forEach(function (f) { if (!isNum(S.defaults[f]) || est[f]) { S.defaults[f] = L.defaults[f]; est[f] = 1; } });
			['start', 'years'].forEach(function (k) { if (!isNum(S.ramp[k]) || est[k]) { S.ramp[k] = L.ramp[k]; est[k] = 1; } });
			qids.forEach(function (q) {
				var a = S.ready.answers[q];
				if (a === undefined || a === '' || S.ready.evidence[q] === 'assumed') { S.ready.answers[q] = critical.indexOf(q) > -1 ? L.critical : L.rating; S.ready.evidence[q] = 'assumed'; }
			});
			depts.forEach(function (d) {
				var row = S.cap.depts[d];
				if (!row || row.ev === 'assumed' || !Object.keys(row.v).length) { row = S.cap.depts[d] = { v: {}, ev: 'assumed' }; caps.forEach(function (c) { row.v[c] = L.cap; }); }
			});
		},
		/*
		 * Starts the workforce from an example organisation: replaces the roles, keeps
		 * team answers only where a team of that name is still there, and fills in type
		 * of work and size unless the person chose them.
		 */
		useTeam: function (S, iv, id) {
			var T = iv.teams[id], auto = S.iv.auto || {}, fte = 0, depts = {};
			if (!T) { return; }
			S.roles = T.roles.map(function (x) { fte += x[3]; depts[x[1]] = 1; return { id: 'r' + (S.seq++), title: x[0], dept: x[1], code: x[2], status: 'suggested', fte: x[3], hc: null, cost: null, newWork: null, ov: {} }; });
			[S.depts, S.cap.depts].forEach(function (m) { Object.keys(m).forEach(function (d) { if (!depts[d]) { delete m[d]; } }); });
			[['sector', T.sector], ['size', fte < 5 ? 'micro' : (fte < 20 ? 'small' : (fte < 200 ? 'medium' : 'large'))]].forEach(function (p) {
				if (!S.profile[p[0]] || S.profile[p[0]] === auto[p[0]]) { S.profile[p[0]] = auto[p[0]] = p[1]; }
			});
			S.iv.auto = auto; S.iv.team = id; S.iv.example = true;
		},
		/* The steps in order. Follow-up questions appear only where an answer calls for them. */
		flow: function (S, depts, qids) {
			if (S.iv.path !== 'full') { return ['level', 'team', 'people', 'check', 'results']; }
			var some = function (f) { return S.defaults[f] !== 0 || Object.keys(S.depts).some(function (d) { return S.depts[d][f] > 0; }) || S.roles.some(function (r) { return r.tasks || (r.ov && r.ov[f] > 0); }); };
			var out = ['org', 'team', 'sector', 'size', 'people', 'level', 'horizon', 'growth', 'autoShare', 'augShare'];
			if (some('autoShare')) { out.push('autoAdopt', 'autoSaving'); }
			if (some('augShare')) { out.push('augAdopt', 'augGain'); }
			out.push('start', 'years', 'systems');
			S.systems.forEach(function (s) { out.push('system:' + s.id); });
			depts.forEach(function (d) { out.push('cap:' + d); });
			out = out.concat(qids, ['money']);
			if (S.iv.money === 'yes') { out.push('costs', 'alloc', 'gains', 'spend'); }
			return out.concat(['results']);
		}
	};
	if (typeof module !== 'undefined' && module.exports) { module.exports = core; return; }

	window.aiwwInterview = function (P) {
		var IV = P.iv, root = P.root, esc = P.esc, num = P.num, ui = P.ui;
		var QIDS = P.QUESTIONS.map(function (q) { return q[0]; });
		var CAPIDS = P.CAPS.map(function (c) { return c[0]; });
		var CAPTEXT = { digital: 'Using your everyday systems', ai: 'Knowing what AI can and can\'t do', practical: 'Using AI for their own tasks', data: 'Checking figures and information', critical: 'Spotting when AI is wrong', redesign: 'Finding better ways to do the work', change: 'Room to take on something new', oversight: 'Knowing who decides, and when to stop' };
		var CAPOPT = [[0, 'Not yet'], [1, 'Beginning'], [2, 'Partly'], [3, 'Good'], [4, 'Strong'], ['u', 'Not sure']];
		var logs = {}, draft = '', busy = false, moved = false, helpOpen = window.matchMedia ? window.matchMedia('(min-width:901px)').matches : true;
		function S() { return P.state(); }

		/* ------------------------------ Steps ------------------------------ */
		function at() { return S().iv.at || 'home'; }
		function qid(step) { return step === 'home' ? 'level' : step.split(':')[0]; }
		function arg(step) { var i = step.indexOf(':'); return i < 0 ? '' : step.slice(i + 1); }
		function flow() { return core.flow(S(), P.depts(), QIDS); }
		function Q(step) { return IV.questions[qid(step)] || null; }
		function system(id) { return S().systems.filter(function (s) { return s.id === id; })[0] || null; }
		function valid(step) {
			var k = qid(step);
			return step === 'home' || step === 'results' || (!!IV.questions[k] && (k !== 'system' || !!system(arg(step))) && (k !== 'cap' || P.depts().indexOf(arg(step)) > -1));
		}
		function fill(level) { core.applyLevel(S(), IV, level, S().roles.length ? P.depts() : [], QIDS, P.engine.CRITICAL, CAPIDS); }
		function go(step) {
			S().iv.at = step; draft = ''; moved = true; ui.searchFor = null; ui.msg = ''; ui.undo = null;
			if (step === 'results' && S().iv.level) { fill(S().iv.level); }
			P.render();
		}
		function next() {
			var f = flow(), i = f.indexOf(at());
			go(i < 0 ? 'results' : f[Math.min(i + 1, f.length - 1)]);
		}
		function back() {
			var f = flow(), i = f.indexOf(at());
			go(i < 0 ? 'results' : (i ? f[i - 1] : 'home'));
		}
		function name(step) {
			var k = qid(step);
			return k === 'system' ? ((system(arg(step)) || {}).name || 'this system') : (k === 'cap' ? arg(step) : '');
		}
		function ask(step) { return Q(step).ask.replace('{name}', name(step)); }

		/* Current value of a choice question, and whether it is still a starting estimate. */
		function value(step) {
			var s = S(), q = Q(step), k = qid(step), v;
			switch (q.type) {
				case 'level': return s.iv.level;
				case 'sector': return s.profile.sector;
				case 'team': return s.iv.team;
				case 'pct': v = s.defaults[q.field]; return isNum(v) ? String(v) : '';
				case 'rating': v = s.ready.answers[k]; return v === undefined ? '' : String(v);
			}
			if (k === 'size') { return s.profile.size; }
			if (k === 'horizon') { return String(s.horizon); }
			if (k === 'start' || k === 'years') { return isNum(s.ramp[k]) ? String(s.ramp[k]) : ''; }
			return k === 'money' ? s.iv.money : '';
		}
		function isEst(step) {
			var s = S(), q = Q(step), k = qid(step);
			if (q.type === 'pct') { return !!s.iv.est[q.field]; }
			if (q.type === 'rating') { return s.ready.evidence[k] === 'assumed'; }
			if (q.type === 'cap') { return (s.cap.depts[arg(step)] || {}).ev === 'assumed'; }
			return !!s.iv.est[k];
		}
		function set(step, v) {
			var s = S(), q = Q(step), k = qid(step);
			if (q.type === 'level') {
				fill(v);
				if (step === 'home') { s.iv.path = 'quick'; go('team'); return; }
				if (s.iv.path !== 'full') { next(); return; }
			} else if (q.type === 'team') { pickTeam(v); return; }
			else if (q.type === 'sector') { s.profile.sector = v; }
			else if (q.type === 'pct') { s.defaults[q.field] = Number(v); P.own(q.field); }
			else if (q.type === 'rating') { s.ready.answers[k] = v === 'u' ? 'u' : Number(v); if (s.ready.evidence[k] === 'assumed') { delete s.ready.evidence[k]; } }
			else if (k === 'size') { s.profile.size = v; }
			else if (k === 'horizon') { s.horizon = Number(v); }
			else if (k === 'start' || k === 'years') { s.ramp[k] = Number(v); P.own(k); }
			else if (k === 'money') { s.iv.money = v; }
			P.render();
		}

		/* ------------------------------ What it says back ------------------------------ */
		function people(n) { return n === 1 ? '1 full-time job' : num(n, n % 1 ? 1 : 0) + ' full-time jobs'; }
		function freed() {
			var t = P.compute().t;
			return t.modelled_fte > 0 && t.net > 0 ? ' With your answers so far, that comes to about <strong>' + P.hours(t.net) + ' hours a week</strong> across your team once it\'s fully in place.' : '';
		}
		function reply(step) {
			var s = S(), q = Q(step), k = qid(step), v = value(step), n = Number(v), est = isEst(step);
			if (v === '') { return ''; }
			if (q.type === 'level') { return esc(IV.levels[v].say); }
			if (q.type === 'team') { return ''; }
			if ((s.iv.auto || {})[k] === v) { return 'I took this from the kind of organisation you picked. Change it if it\'s not right.'; }
			if (est) { return 'I\'ve pencilled this in because you ticked "' + esc(IV.levels[s.iv.level] ? IV.levels[s.iv.level].label : '') + '". Keep it, or choose what fits better.'; }
			if (q.type === 'rating') {
				var info = P.QUESTIONS.filter(function (x) { return x[0] === k; })[0], crit = P.engine.CRITICAL.indexOf(k) > -1, using = s.iv.level === 'trying' || s.iv.level === 'underway';
				if (v === 'u') { return 'That\'s fine. I\'ll mark it as something to find out, not as a zero.' + (crit ? ' It\'s one of five checks that should be settled before anyone relies on AI.' : ''); }
				if (n <= 1) { return (crit && using ? 'You said people already use AI, so I\'d sort this one out early. ' : (crit ? 'This is one of five checks to settle before anyone relies on AI. ' : 'Thanks, that\'s useful to know. ')) + 'What good looks like: ' + esc(info[2].charAt(0).toLowerCase() + info[2].slice(1)) + '.'; }
				if (n === 2) { return 'So part of it is there. To finish it off, aim for: ' + esc(info[2].charAt(0).toLowerCase() + info[2].slice(1)) + '.'; }
				return 'Good. How do you know? It helps to say how solid that answer is.';
			}
			var share = (s.defaults.autoShare || 0) + (s.defaults.augShare || 0);
			switch (k) {
				case 'growth': return n > 0 ? 'So there\'ll be more to do either way. Some of the time AI frees up may go straight into keeping up.' : (n < 0 ? 'So there\'d be less to do even without AI. I\'ll keep the two apart in your results.' : 'Steady, then. That keeps the results easy to read.');
				case 'autoShare': case 'augShare':
					if (share > 100) { return '<strong>Together with your other answer that is ' + num(share, 0) + '% of the week.</strong> The same hours can\'t count twice, so please lower one of them.'; }
					return 'That\'s about ' + num(P.weekHours * n / 100, 0) + ' hours of each full-time week.' + (k === 'augShare' && share > 60 ? ' With the routine work, AI would touch ' + num(share, 0) + '% of the week. Does that sound right?' : '');
				case 'autoSaving': return (n >= 70 ? 'That\'s ambitious. I\'d time a few real tasks before relying on it.' : 'Thanks.') + freed();
				case 'autoAdopt': case 'augAdopt': return (n >= 80 ? 'That needs training, and time to get used to it.' : 'Thanks.') + freed();
				case 'augGain': return (n === 0 ? 'Good distinction. Better work still counts, but I won\'t turn it into time saved.' : 'Thanks.') + freed();
				case 'start': return n > s.horizon ? '<strong>That\'s after the end of your ' + s.horizon + '-year plan</strong>, so the results will show no time freed. You can choose earlier, or look further ahead.' : (n === 1 && P.readiness().reviewRequired.length ? 'That\'s soon. We\'ll check whether privacy and safety are ready for it.' : 'Thanks, that gives you time to prepare.');
				case 'years': return isNum(s.ramp.start) && s.ramp.start + n - 1 > s.horizon ? 'So you\'d still be building up when your ' + s.horizon + '-year plan ends. I\'ll show how far you\'d have got by then.' : 'Good. I\'ll build it up evenly over that time.';
				case 'horizon': return n === 1 ? 'A short view. Good for planning a trial.' : (n >= 4 ? 'That\'s a long way out for AI, so treat the later years as rough.' : '');
				case 'money': return v === 'yes' ? 'Good. Rough figures are fine.' : 'No problem. Your report will leave the dollar figures out.';
			}
			return '';
		}

		/* ------------------------------ Pieces ------------------------------ */
		function option(step, v, label, desc) {
			var on = String(value(step)) === String(v), est = on && isEst(step);
			return '<button type="button" class="aiww-iv-opt' + (on ? ' is-on' : '') + (est ? ' is-est' : '') + '" data-iv="pick" data-v="' + esc(v) + '" aria-pressed="' + on + '"><span class="aiww-iv-tick" aria-hidden="true"></span><span><strong>' + esc(label) + '</strong>' + (desc ? '<small>' + esc(desc) + '</small>' : '') + '</span>' + (est ? '<em>Starting estimate</em>' : '') + '</button>';
		}
		function options(step, list) { return '<div class="aiww-iv-opts" role="group" aria-labelledby="aiww-iv-q">' + list.map(function (o) { return option(step, o[0], o[1], o[2]); }).join('') + '</div>'; }
		function levelList(step) { return options(step, Object.keys(IV.levels).map(function (k) { return [k, IV.levels[k].label, IV.levels[k].desc]; })); }
		function chips(attr, map, cur) {
			return '<span class="aiww-iv-chips">' + map.map(function (o) { var on = String(o[0]) === String(cur === undefined || cur === null ? '' : cur); return '<button type="button" class="aiww-iv-chip' + (on ? ' is-on' : '') + '" ' + attr + ' data-v="' + esc(o[0]) + '" aria-pressed="' + on + '">' + esc(o[1]) + '</button>'; }).join('') + '</span>';
		}
		function pairs(map) { return Object.keys(map).map(function (k) { return [k, map[k]]; }); }
		function openFile() { return '<label class="aiww-linkbtn aiww-plan-file">Open a saved plan<input type="file" accept=".json,application/json" data-a="import-json" class="aiww-iv-file"></label>'; }
		function samplePick() { return '<span class="aiww-iv-sample"><select data-a="sample-kind" aria-label="Example organisation">' + Object.keys(P.samples).map(function (k) { return '<option value="' + k + '"' + (ui.sampleKind === k ? ' selected' : '') + '>' + esc(P.samples[k].label) + '</option>'; }).join('') + '</select> <button type="button" class="aiww-linkbtn" data-iv="sample">See a finished example</button></span>'; }

		/* ------------------------------ Question bodies ------------------------------ */
		var BODY = {
			level: function (step) { return levelList(step); },
			choice: function (step, q) { return options(step, q.options); },
			rating: function (step) {
				var k = qid(step), a = S().ready.answers[k], info = P.QUESTIONS.filter(function (x) { return x[0] === k; })[0], h = options(step, IV.ratings);
				if (isNum(a) && a >= 2 && !isEst(step)) { h += '<div class="aiww-iv-follow"><p>How do you know?</p>' + chips('data-iv="evidence"', pairs(P.EVIDENCE).filter(function (e) { return e[0] !== 'assumed'; }).map(function (e) { return [e[0], { self: 'It\'s our own view', documented: 'It\'s written down', reviewed: 'Someone independent checked', observed: 'We\'ve seen it in practice' }[e[0]] || e[1]]; }), S().ready.evidence[k] || 'self') + '</div>'; }
				return h + '<p class="aiww-iv-official">In your report this is item ' + k + ': ' + esc(info[1]) + '</p>';
			},
			text: function () { return '<label class="aiww-sr" for="aiww-iv-org">Organisation name</label><input type="text" id="aiww-iv-org" class="aiww-iv-text" data-iv-text="org" value="' + esc(S().org) + '" maxlength="120" autocomplete="organization">'; },
			sector: function (step) {
				var v = S().profile.sector;
				return options(step, IV.sectors.map(function (x) { return [x, x, '']; })).replace('aiww-iv-opts', 'aiww-iv-opts is-short')
					+ '<label class="aiww-iv-own">Something else <input type="text" data-iv-text="sector" value="' + esc(IV.sectors.indexOf(v) < 0 ? v : '') + '" maxlength="80"></label>';
			},
			team: team_,
			pct: function (step, q) {
				var s = S(), v = s.defaults[q.field], listed = q.options.some(function (o) { return Number(o[0]) === v; });
				var h = options(step, q.options) + '<label class="aiww-iv-own">Or enter your own figure <span><input type="number" step="any" min="' + (q.field === 'growth' ? -100 : 0) + '" max="' + (q.field === 'growth' ? 1000 : 100) + '" data-iv-num="' + q.field + '" value="' + (isNum(v) && !listed ? v : '') + '">%</span></label>';
				if (q.field === 'growth' && s.growth_mode === 'annual') { h += '<p class="aiww-note">In the full form you chose to enter growth per year, so this is the change each year.</p>'; }
				if (s.roles.length > 1 && s.iv.path === 'full') { h += overrides(q.field); }
				return h;
			},
			check: check_, people: people_, systems: systems_, system: system_, cap: cap_, costs: costs_, fin: fin_
		};
		function overrides(f) {
			var s = S(), n = 0, row = function (key, label, v, sub) { if (isNum(v)) { n++; } return '<label class="' + (sub ? 'is-role' : '') + '"><span>' + esc(label) + '</span><span><input type="number" step="any" min="' + (f === 'growth' ? -100 : 0) + '" max="' + (f === 'growth' ? 1000 : 100) + '" data-iv-ov="' + esc(key) + '" data-iv-f="' + f + '" value="' + (isNum(v) ? v : '') + '" placeholder="same">%</span></label>'; };
			var body = P.depts().map(function (d) {
				return row('d:' + d, d === 'Unassigned' ? 'Everyone without a team' : d + ' team', (s.depts[d] || {})[f]) + s.roles.filter(function (r) { return (r.dept || 'Unassigned') === d; }).map(function (r) { return row('r:' + r.id, r.title, r.ov[f], true); }).join('');
			}).join('');
			return '<details class="aiww-iv-more" data-iv-keep="ov"' + (n || ui.ivOpen === 'ov' ? ' open' : '') + '><summary data-iv-sum="ov">Is it different for some teams or roles?</summary><p class="aiww-note">Fill in only the ones that differ. A role\'s own figure wins over its team\'s.</p><div class="aiww-iv-ovs">' + body + '</div></details>';
		}
		/* Example organisations, one kind at a time. */
		function team_(step) {
			var cur = S().iv.team, kind = ui.ivKind || (IV.teams[cur] || {}).kind || (/^(medium|large)$/.test(S().profile.size) ? 'medium' : 'small');
			return '<div class="aiww-iv-kinds">' + chips('data-iv="kind"', pairs(IV.kinds), kind) + '</div><div class="aiww-iv-teams">' + options(step, Object.keys(IV.teams).filter(function (k) { return IV.teams[k].kind === kind; }).map(function (k) {
				var T = IV.teams[k];
				return [k, T.label, T.roles.length + ' roles, about ' + people(Math.round(T.roles.reduce(function (n, r) { return n + r[3]; }, 0)))];
			})) + '</div>' + (S().roles.length ? '<p class="aiww-note">Picking one replaces the ' + S().roles.length + ' role' + (S().roles.length > 1 ? 's' : '') + ' you have now. You can undo it on the next screen.</p>' : '');
		}
		function pickTeam(k) {
			var s = S(), had = s.roles.length, snap = JSON.stringify(s), iv = s.iv, org = s.org;
			if (!IV.teams[k] || (iv.team === k && had)) { go('people'); return; }
			if (s.sample) {
				// The made-up example's other answers must not pass as this organisation's.
				P.fresh(); s = S();
				s.iv = iv; iv.est = {}; iv.money = '';
				if (!Object.keys(P.samples).some(function (x) { return P.samples[x].org === org; })) { s.org = org; }
			}
			core.useTeam(s, IV, k); ui.scope = 'org'; ui.ivKind = null;
			go('people');
			if (had) {
				ui.undo = { text: 'Swapped your ' + had + ' role' + (had > 1 ? 's' : '') + ' for this example.', at: -1, run: function () { var now = S(), was = JSON.parse(snap); Object.keys(was).forEach(function (x) { now[x] = was[x]; }); now.iv.at = 'people'; } };
				P.render();
			}
		}
		function drop(list, text) {
			var s = S(), was = s.roles.slice();
			s.roles = s.roles.filter(function (r) { return list.indexOf(r) < 0; });
			if (list.some(function (r) { return ui.scope === 'r:' + r.id; }) || (ui.scope || '').charAt(0) === 'd') { ui.scope = 'org'; }
			ui.undo = { text: text, at: was.indexOf(list[0]), run: function () {
				// Back where they were, without losing roles added or changed since.
				var now = S().roles;
				list.forEach(function (r) { now.splice(Math.min(was.indexOf(r), now.length), 0, r); });
			} };
			P.render();
			var b = root.querySelector('[data-iv="undo"]'); if (b) { b.focus({ preventScroll: true }); }
		}
		function undoBar() { return '<p class="aiww-iv-undo" role="status">' + esc(ui.undo.text) + ' <button type="button" class="aiww-linkbtn" data-iv="undo">Undo</button></p>'; }
		function people_() {
			var s = S(), tot = 0, miss = 0, h = '';
			var add = '<form class="aiww-iv-add" data-a="add"><label>Role <input type="text" name="title" data-iv-add="title" required maxlength="150" placeholder="e.g. Receptionist"></label><label>Team <input type="text" name="dept" data-iv-add="dept" maxlength="80" list="aiww-iv-depts" placeholder="Optional"></label><label>Full-time equivalent <input type="number" name="fte" data-iv-add="fte" min="0" step="any" required placeholder="e.g. 1.6"></label><button type="submit" class="aiww-btn aiww-btn-quiet">Add role</button></form><datalist id="aiww-iv-depts">' + (s.roles.length ? P.depts() : []).map(function (d) { return '<option value="' + esc(d) + '">'; }).join('') + '</datalist>';
			var more = '<p class="aiww-iv-ways"><label class="aiww-linkbtn aiww-plan-file">Upload a list (CSV)<input type="file" accept=".csv,text/csv,text/plain" data-a="csv" class="aiww-iv-file"></label>' + (localStorage.getItem('aiww-planner-import') ? '<button type="button" class="aiww-linkbtn" data-a="import-analysis">Use the roles from my workforce analysis</button>' : '') + '</p>';
			if (!s.roles.length) {
				return (ui.undo ? undoBar() : '') + '<p class="aiww-iv-lab">Add your roles one at a time</p>' + add + more + '<p class="aiww-iv-ways"><button type="button" class="aiww-linkbtn" data-iv="go" data-to="team">Start from an example organisation instead</button></p>';
			}
			if (ui.undo && ui.undo.at < 0) { h += undoBar(); }
			if (s.iv.example) { h += '<p class="aiww-iv-warn">' + (IV.teams[s.iv.team] ? '<strong>' + esc(IV.teams[s.iv.team].label) + ':</strong> these' : 'These') + ' are example roles and numbers, not yours yet. Remove what you don\'t have and change the numbers to match your team.</p>'; }
			h += '<p class="aiww-iv-ways is-first"><button type="button" class="aiww-linkbtn" data-iv="go" data-to="team">' + (s.iv.team ? 'Choose a different type of organisation' : 'Start from an example organisation instead') + '</button></p>';
			var D = P.depts();
			if (D.length > 2) { h += '<div class="aiww-iv-cut"><p>Remove a whole team</p><span class="aiww-iv-chips">' + D.map(function (d) { return '<button type="button" class="aiww-iv-chip" data-iv="dropteam" data-v="' + esc(d) + '" aria-label="Remove the ' + esc(d) + ' team">' + esc(d) + ' <span aria-hidden="true">×</span></button>'; }).join('') + '</span></div>'; }
			h += '<div class="aiww-iv-roles">';
			s.roles.forEach(function (r, i) {
				if (ui.undo && ui.undo.at === i) { h += undoBar(); }
				var o = r.code ? P.OCC[r.code] : null;
				if (isNum(r.fte)) { tot += r.fte; } else { miss++; }
				h += '<div class="aiww-iv-role" data-row="' + esc(r.id) + '"><label>Role <input type="text" data-f="title" value="' + esc(r.title) + '"></label><label>Team <input type="text" data-f="dept" value="' + esc(r.dept) + '" list="aiww-iv-depts"></label><label>Full-time equivalent <input type="number" data-f="fte" min="0" step="any" value="' + (isNum(r.fte) ? r.fte : '') + '"></label><button type="button" class="aiww-iv-chip aiww-iv-drop" data-iv="drop" data-v="' + esc(r.id) + '" aria-label="Remove ' + esc(r.title) + '">Remove</button>'
					+ '<p class="aiww-iv-match">' + (o ? (r.status === 'confirmed' ? 'Matched to ' : 'Looks like ') + '<strong>' + esc(o.n) + '</strong> ' : 'No matching occupation chosen. ') + '<button type="button" class="aiww-linkbtn" data-a="map">' + (o ? 'Not right? Change it' : 'Find one') + '</button>' + (r.fteCheck ? ' <span class="aiww-plan-warn">This came from a headcount. Is it right for full-time equivalent?</span>' : '') + '</p>'
					+ (ui.searchFor === r.id ? P.mapper(r) : '') + '</div>';
			});
			if (ui.undo && ui.undo.at >= s.roles.length) { h += undoBar(); }
			h += '</div><p class="aiww-iv-total">That adds up to <strong>' + people(Math.round(tot * 100) / 100) + '</strong>.' + (miss ? ' <span class="aiww-plan-warn">' + miss + ' role' + (miss > 1 ? 's have' : ' has') + ' no number yet and will be left out.</span>' : '') + '</p>';
			return h + '<p class="aiww-iv-lab">Anyone missing?</p>' + add + more;
		}
		function systems_() {
			var s = S(), h = '';
			Object.keys(P.SYS_CATS).forEach(function (c) {
				var mine = s.systems.filter(function (x) { return x.cat === c; }), names = P.SYS_CATS[c][1].concat(mine.map(function (x) { return x.name; }).filter(function (n) { return P.SYS_CATS[c][1].indexOf(n) < 0; }));
				if (c === 'core') { names = names.filter(function (n) { return n !== P.SYS_CATS.core[1][0]; }); }
				if (!names.length) { return; }
				h += '<div class="aiww-iv-cat"><p>' + esc(P.SYS_CATS[c][0]) + '</p><span class="aiww-iv-chips">' + names.map(function (n) { var on = mine.some(function (x) { return x.name === n; }); return '<button type="button" class="aiww-iv-chip' + (on ? ' is-on' : '') + '" data-iv="sys" data-c="' + c + '" data-v="' + esc(n) + '" aria-pressed="' + on + '">' + esc(n || 'Unnamed') + '</button>'; }).join('') + '</span></div>';
			});
			return h + '<form class="aiww-iv-add is-sys" data-iv-form="sys"><label>Something else <input type="text" name="name" data-iv-add="name" maxlength="100" placeholder="e.g. Our client database"></label><label>Used for <select name="cat" data-iv-add="cat">' + Object.keys(P.SYS_CATS).map(function (c) { return '<option value="' + c + '"' + (c === 'core' ? ' selected' : '') + '>' + esc(P.SYS_CATS[c][0]) + '</option>'; }).join('') + '</select></label><button type="submit" class="aiww-btn aiww-btn-quiet">Add</button></form>';
		}
		function system_(step) {
			var s = system(arg(step)), row = function (label, key, list) { return '<div class="aiww-iv-follow"><p>' + label + '</p>' + chips('data-iv="sysval" data-k="' + key + '"', list, s[key]) + '</div>'; };
			var txt = function (key, label, ph) { return '<label>' + label + ' <input type="text" data-iv-sys="' + key + '" value="' + esc(s[key]) + '" maxlength="200" placeholder="' + esc(ph) + '"></label>'; };
			return row('What does it hold?', 'sens', [['low', 'Nothing personal'], ['personal', 'Personal details'], ['sensitive', 'Sensitive, such as health, client or pay details'], ['', 'Not known']])
				+ row('Is AI used in it today?', 'ai', [['none', 'No'], ['unofficial', 'Some staff do, unofficially'], ['approved', 'Yes, it\'s approved'], ['', 'Not known']])
				+ row('Can it connect to other tools?', 'integ', [['tested', 'Yes, we\'ve tested it'], ['docs', 'The provider\'s documents say so'], ['none', 'No'], ['', 'Not known']])
				+ P.sysFlags(s).replace(' (G2)', '')
				+ '<div class="aiww-iv-two">' + txt('constraint', 'What\'s annoying about it?', 'e.g. We type every invoice in twice') + txt('opportunity', 'What would you love AI to help with here?', 'e.g. Reading invoices for us to check') + txt('usedBy', 'Who uses it?', 'e.g. Office team') + txt('next', 'Next step, if you have one', 'e.g. Ask the provider about our plan') + '</div>';
		}
		function cap_(step) {
			var d = arg(step), row = S().cap.depts[d] || { v: {}, ev: '' };
			return (isEst(step) ? '<p class="aiww-note">These are starting estimates from the level you ticked. Change any that don\'t fit.</p>' : '') + '<div class="aiww-iv-caps">' + P.CAPS.map(function (c) { return '<div><p>' + esc(CAPTEXT[c[0]] || c[1]) + '</p>' + chips('data-iv="cap" data-k="' + c[0] + '"', CAPOPT, row.v[c[0]]) + '</div>'; }).join('') + '</div>'
				+ '<div class="aiww-iv-follow"><p>How do you know?</p>' + chips('data-iv="cap" data-k="_ev"', [['manager', 'A manager\'s view'], ['survey', 'An anonymous staff survey'], ['observed', 'We watched people try it']], row.ev) + '</div>';
		}
		function costs_() {
			P.fillPay();
			return payList() + '<div class="aiww-iv-roi-in">' + roiInput('on') + '</div>';
		}
		/* Full-time yearly pay for each role, starting from ABS averages. */
		function payList() {
			var n = P.payEst();
			return '<div class="aiww-iv-ovs is-pay">' + S().roles.map(function (r) { var v = P.payOf(r); return '<div><label for="aiww-pay-' + esc(r.id) + '"><span>' + esc(r.title) + '<small>' + (r.costEst ? 'Australian average' : (isNum(v) ? 'Your figure' : 'No pay entered, so left out')) + '</small></span></label><span><label class="aiww-iv-casual"><input type="checkbox" data-iv-casual="' + esc(r.id) + '"' + (r.casual ? ' checked' : '') + ' aria-label="' + esc(r.title) + ' is casual"> Casual</label> A$<input type="number" id="aiww-pay-' + esc(r.id) + '" data-iv-pay="' + esc(r.id) + '" min="0" step="any" value="' + (isNum(v) ? Math.round(v) : '') + '" placeholder="a year"></span></div>'; }).join('') + '</div><p class="aiww-note">Yearly pay for full-time hours, before super. Tick Casual to add the usual ' + IV.roi.casual + '% loading. Leave the pay itself at the ordinary rate.</p>'
				+ (n ? '<p class="aiww-note">Averages are full-time ordinary pay for the wider occupation group, before super: <a href="' + esc(P.boot.pay.url) + '" target="_blank" rel="noopener">' + esc(P.boot.pay.source) + '</a>. Small organisations and community services may pay differently.</p>' : '')
				+ (n < S().roles.length ? '<p class="aiww-iv-ways"><button type="button" class="aiww-linkbtn" data-iv="avgpay">Put all pay back to the averages</button></p>' : '');
		}
		var ROITEXT = { use: ['Freed time you\'d put to good use', '', '%', 100], tool: ['AI tools, per person a month', 'A$', '', 10000], train: ['Training, hours per person', '', 'hours', 1000], setup: ['Setup and advice, once', 'A$', '', 1e8], on: ['Super and other on-costs, on top of pay', '', '%', 200] };
		function roiInput(k) {
			var x = ROITEXT[k], own = isNum(S().iv.roi[k]), src = k === 'tool' ? 'Example: ' + IV.roi.toolSource : (k === 'on' ? IV.roi.onSource : 'My example. Change it to suit you');
			return '<label><span>' + x[0] + '<small>' + esc(own ? 'Your figure' : src) + '</small></span><span>' + x[1] + '<input type="number" min="0" max="' + x[3] + '" step="any" data-iv-roi="' + k + '" value="' + P.roiVal(k) + '">' + x[2] + '</span></label>';
		}
		function about(v) { var u = v >= 10000 ? 1000 : 100; return P.money(Math.round(v / u) * u); }
		function roiCard(t, Y, yrs) {
			var s = S(), F = Y && !Y.missing.length && Y.alloc <= 100.0001 && Y.rows.every(function (r) { return r.fin && !r.fin.error; }), X = P.roi(), h = '<section class="aiww-iv-card is-wide aiww-iv-roi"><p class="aiww-iv-k">Is it worth it?</p>';
			var tile = function (v, l) { return '<div><strong>' + v + '</strong><span>' + l + '</span></div>'; };
			if (!X) { return h + '<h3>Add some pay to see the dollars</h3><p class="aiww-iv-why">I need a yearly salary for at least one role.</p>' + payList() + '</section>'; }
			h += '<h3>' + (t.value > 0 ? 'That time is worth about ' + about(t.value) + ' a year in pay' : 'There\'s no freed time to put a value on') + '</h3><p class="aiww-iv-why">That\'s once it\'s fully in place. It\'s the value of people\'s time, not cash in the bank. You save cash only if your spending really changes.</p>';
			if (F) {
				var ben = Y.rows.reduce(function (n, r) { return n + r.fin.totalBenefit; }, 0), cost = Y.rows.reduce(function (n, r) { return n + r.cost; }, 0);
				h += '<div class="aiww-iv-tiles">' + tile(P.money(ben), 'benefits you expect over ' + yrs) + tile(P.money(cost), 'costs over ' + yrs) + tile(P.money(Y.cum), Y.cum < 0 ? 'short after ' + yrs : 'ahead after ' + yrs) + (cost > 0 ? tile(num(100 * Y.cum / cost, 0).replace('-', '−') + '%', 'return on investment') : '') + '</div><p>These use the costs and savings ' + (s.sample ? 'in this example' : 'you entered') + '. <button type="button" class="aiww-linkbtn" data-iv="go" data-to="alloc">Change what the time is used for</button> or <button type="button" class="aiww-linkbtn" data-iv="go" data-to="spend">change the costs</button>.</p>';
			} else {
				h += '<div class="aiww-iv-tiles">' + tile(about(X.worth), 'of time put to good use over ' + yrs) + tile(about(X.cost), 'to buy, set up and learn over ' + yrs) + (X.per === null ? '' : tile(P.money(0).replace('0', '') + num(X.per, 2), 'of time back for every A$1 spent') + tile(num(100 * X.net / X.cost, 0).replace('-', '−') + '%', 'estimated return on investment')) + '</div>'
					+ '<p class="aiww-iv-reply">' + (X.net >= 0 && X.payback ? 'On these figures it pays for itself in time by <strong>year ' + X.payback + '</strong>.' : '<strong>On these figures it doesn\'t pay for itself within ' + yrs + '.</strong> That\'s useful to know before you spend anything. A smaller trial might suit you better.') + '</p>'
					+ '<h4>Change these to match you</h4><div class="aiww-iv-roi-in">' + ['use', 'tool', 'train', 'setup', 'on'].map(roiInput).join('') + '</div>';
			}
			h += '<details class="aiww-iv-more" data-iv-keep="pay"' + (ui.ivOpen === 'pay' ? ' open' : '') + '><summary data-iv-sum="pay">Check or change the salaries (' + s.roles.length + ' role' + (s.roles.length > 1 ? 's' : '') + ')</summary>' + payList() + '</details>';
			return h + (X.left > 0.001 ? '<p class="aiww-iv-warn">' + num(X.left, 1) + ' full-time equivalent has no pay entered and is left out of the dollars.</p>' : '') + P.caveat(true) + '</section>';
		}
		/* Eight readiness questions on one screen, for the quick plan. */
		var SHORT = [['0', 'Not yet'], ['1', 'Just beginning'], ['2', 'Partly'], ['3', 'Yes'], ['u', 'Not sure']];
		function answered(q) { var a = S().ready.answers[q]; return a !== undefined && a !== '' && S().ready.evidence[q] !== 'assumed'; }
		function check_() {
			return '<div class="aiww-iv-caps">' + IV.check.map(function (q) {
				var a = S().ready.answers[q];
				return '<div role="group" aria-label="' + esc(IV.questions[q].ask) + '"><p>' + esc(IV.questions[q].ask) + '</p>' + chips('data-iv="check" data-k="' + q + '"', SHORT.concat(answered(q) && a === 4 ? [['4', 'Yes, and we can show it']] : []), answered(q) ? a : '') + '</div>';
			}).join('') + '</div>';
		}
		function readyCard(R) {
			var n = QIDS.filter(answered).length, h = '<section class="aiww-iv-card is-wide"><p class="aiww-iv-k">Are you ready for AI?</p>', all = n === QIDS.length;
			var full = '<button type="button" class="aiww-btn' + (n ? '' : ' aiww-btn-quiet') + '" data-iv="fullready">' + (n > IV.check.length ? 'Carry on with the readiness test' : 'Take the full readiness test (25 questions)') + '</button>';
			if (!n) { return h + '<h3>You haven\'t done the readiness check yet</h3><p class="aiww-iv-why">So far I\'ve only guessed your readiness from the box you ticked. Eight quick questions will tell you more.</p><p class="aiww-iv-go"><button type="button" class="aiww-btn" data-iv="go" data-to="check">Do the quick check</button>' + full + '</p></section>'; }
			h += '<h3>' + (R.overall === null ? 'Not enough answers for a score yet' : 'Your readiness is about ' + Math.round(R.overall) + ' out of 100') + '</h3><p class="aiww-iv-why">' + (all ? 'That\'s from your answers to all 25 questions.' : 'You\'ve answered ' + n + ' of 25 questions.' + (R.evidence.assumed ? ' The other ' + R.evidence.assumed + ' are still my estimates, so treat the score as rough.' : '')) + (R.reviewRequired.length ? ' Whatever the score, ' + R.reviewRequired.length + ' safety check' + (R.reviewRequired.length > 1 ? 's' : '') + ' still need' + (R.reviewRequired.length > 1 ? '' : 's') + ' settling first.' : '') + '</p>'
				+ '<ul class="aiww-iv-bars">' + P.engine.DOMAIN_IDS.map(function (d) { var x = R.domains[d], v = x.score, mine = QIDS.filter(function (q) { return q.charAt(0) === d && answered(q); }).length; return '<li><span>' + esc(P.DOMAINS[d].name) + '</span><i aria-hidden="true"><b style="width:' + (v || 0) + '%"></b></i><strong>' + (v === null ? '–' : Math.round(v)) + ' <small>' + mine + ' of 5 answered by you</small></strong></li>'; }).join('') + '</ul>';
			return h + (all ? '' : '<p class="aiww-iv-go">' + full + (n < IV.check.length ? '<button type="button" class="aiww-btn aiww-btn-quiet" data-iv="go" data-to="check">Finish the quick check</button>' : '') + '</p>') + '</section>';
		}
		var FINTEXT = {
			cashPct: ['Spend less', 'Only where a cost really goes away, such as not renewing a contract.'], avoidPct: ['Avoid hiring someone', 'Only where you\'d otherwise have hired.'], servicePct: ['Do more or better work', 'Shown as time, not dollars.'],
			margin: ['Extra income a year, after the cost of delivering it', ''], other: ['Any other yearly benefit you can show', ''],
			oneOff: ['Setting it up, once', 'Setup, connecting systems and staff time.'], training: ['Training, once', 'Courses, practice and the time it takes.'], ongoing: ['Running it, each year', 'Subscriptions, support and someone keeping an eye on it.'], advice: ['Professional advice, once', 'Such as privacy, IT or Fair Work advice.']
		};
		function fin_(step, q) {
			var F = S().fin, h = '<div class="aiww-iv-ovs is-fin">' + q.fields.map(function (k) { var p = P.FIN.filter(function (f) { return f[0] === k; })[0][2] === '%'; return '<label><span>' + esc(FINTEXT[k][0]) + (FINTEXT[k][1] ? '<small>' + esc(FINTEXT[k][1]) + '</small>' : '') + '</span><span>' + (p ? '' : 'A$') + '<input type="number" data-fin="' + k + '" step="any"' + (k === 'margin' ? '' : ' min="0"') + (p ? ' max="100"' : '') + ' value="' + (isNum(F[k]) ? F[k] : '') + '">' + (p ? '%' : '') + '</span></label>'; }).join('') + '</div>';
			if (qid(step) === 'alloc') { var t = (F.cashPct || 0) + (F.avoidPct || 0) + (F.servicePct || 0); h += '<p class="aiww-iv-total">' + (t > 100.0001 ? '<span class="aiww-plan-warn">That adds up to ' + num(t, 0) + '%. The same hour can only be used once, so please bring it down to 100% or less.</span>' : 'That leaves <strong>' + num(100 - t, 0) + '%</strong> of the time unused.') + '</p>'; }
			return h;
		}

		/* ------------------------------ Helper ------------------------------ */
		function helper(step) {
			var h = '<details class="aiww-iv-help" data-iv-keep="help"' + (helpOpen ? ' open' : '') + '><summary data-iv-sum>' + (P.boot.chat ? 'Not sure? Ask me' : 'Not sure? Read this') + '</summary><div class="aiww-iv-log" id="aiww-iv-log" role="log" aria-label="Help with this question">' + log(step) + '</div>';
			if (P.boot.chat) {
				h += '<div class="aiww-iv-asks" id="aiww-iv-asks">' + asks(step) + '</div><form class="aiww-iv-chat" data-iv-form="chat"><label class="aiww-sr" for="aiww-iv-msg">Ask about this question</label><textarea id="aiww-iv-msg" data-iv-msg name="msg" rows="2" maxlength="600" placeholder="Tell me how it works at your place, or ask anything about this question">' + esc(draft) + '</textarea><button type="submit" class="aiww-btn"' + (busy ? ' disabled' : '') + '>Ask</button></form>'
					+ '<p class="aiww-note">An AI answers, and it can be wrong. It only helps with this planner. Your message, this question and your type of work, size and AI level are sent to it through OpenRouter. Your organisation\'s name, roles and figures are not. Please leave out people\'s names.</p>';
			}
			return h + '</details>';
		}
		function asks(step) {
			if ((logs[step] || []).length) { return ''; }
			return ['Can you explain it another way?', 'Give me an example for work like ours', 'How would I work this out?'].map(function (t) { return '<button type="button" class="aiww-iv-chip" data-iv="ask" data-v="' + esc(t) + '">' + esc(t) + '</button>'; }).join('');
		}
		function log(step) {
			var h = '<p class="aiww-iv-msg">' + esc(Q(step).help) + '</p>';
			(logs[step] || []).forEach(function (m) {
				h += '<p class="aiww-iv-msg' + (m.who === 'you' ? ' is-you' : '') + (m.err ? ' is-err' : '') + '"><span class="aiww-sr">' + (m.who === 'you' ? 'You: ' : 'Helper: ') + '</span>' + esc(m.text).replace(/\n+/g, '<br>') + '</p>';
				if (m.suggest) { h += '<p class="aiww-iv-sug"><button type="button" class="aiww-btn aiww-btn-quiet" data-iv="use" data-v="' + esc(m.suggest) + '">Choose "' + esc(answerLabel(step, m.suggest)) + '"</button></p>'; }
			});
			return h + (busy === step ? '<p class="aiww-iv-msg is-wait">Thinking…</p>' : '');
		}
		function answerLabel(step, v) {
			var q = Q(step);
			if (q.type === 'level') { return IV.levels[v] ? IV.levels[v].label : v; }
			if (q.type === 'team') { return IV.teams[v] ? IV.teams[v].label : v; }
			var o = (q.type === 'rating' ? IV.ratings : q.options || []).filter(function (x) { return String(x[0]) === String(v); })[0];
			return o ? o[1] : v;
		}
		function drawLog(step) {
			if (at() !== step) { return; }
			var el = document.getElementById('aiww-iv-log'), a = document.getElementById('aiww-iv-asks'), b = root.querySelector('.aiww-iv-chat button');
			if (el) { el.innerHTML = log(step); el.scrollTop = el.scrollHeight; }
			if (a) { a.innerHTML = asks(step); }
			if (b) { b.disabled = !!busy; }
		}
		function send(text) {
			var step = at(), s = S(), msg = String(text || '').trim().slice(0, 600);
			if (!msg || busy || !P.boot.chat) { return; }
			var L = logs[step] = logs[step] || [], before = L.filter(function (m) { return !m.err; }).slice(-6).map(function (m) { return { who: m.who, text: m.text }; });
			L.push({ who: 'you', text: msg }); busy = step; draft = '';
			var box = document.getElementById('aiww-iv-msg'); if (box) { box.value = ''; }
			drawLog(step);
			var ctl = window.AbortController ? new AbortController() : null, timer = setTimeout(function () { if (ctl) { ctl.abort(); } }, 60000);
			var done = function (m) { clearTimeout(timer); busy = false; L.push(m); drawLog(step); if (at() !== step) { var b = root.querySelector('.aiww-iv-chat button'); if (b) { b.disabled = false; } } };
			fetch(P.boot.chat, {
				method: 'POST', credentials: 'omit', signal: ctl ? ctl.signal : undefined, headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ q: qid(step), text: msg, history: before, about: { sector: IV.sectors.indexOf(s.profile.sector) > -1 ? s.profile.sector : '', size: s.profile.size, level: s.iv.level } })
			}).then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
				.then(function (r) { done(r.ok && r.d.answer ? { who: 'helper', text: r.d.answer, suggest: r.d.suggest || '' } : { who: 'helper', err: true, text: (r.d && r.d.message) || 'I could not answer just now. Please try again in a moment.' }); })
				.catch(function () { done({ who: 'helper', err: true, text: 'I could not answer just now. Please try again in a moment.' }); });
		}

		/* ------------------------------ Screens ------------------------------ */
		function startScreen() {
			var s = S(), h = '';
			if (s.roles.length || s.iv.level) {
				h += '<div class="aiww-iv-welcome"><p><strong>Welcome back.</strong> ' + (s.roles.length ? 'You have ' + s.roles.length + ' role' + (s.roles.length > 1 ? 's' : '') + ' saved in this browser.' : 'Your answers are saved in this browser.') + '</p><p><button type="button" class="aiww-btn" data-iv="go" data-to="' + (s.roles.length ? 'results' : 'team') + '">' + (s.roles.length ? 'See my results' : 'Carry on') + '</button> <button type="button" class="aiww-linkbtn" data-a="clear">Clear everything and start again</button></p></div>';
			}
			h += '<div class="aiww-iv-start"><section class="aiww-iv-card"><p class="aiww-iv-k">Quick plan: tick one box</p><h3 id="aiww-iv-q" tabindex="-1">' + esc(IV.questions.level.ask) + '</h3><p class="aiww-iv-why">I\'ll fill in a cautious or ambitious starting point to match. Then you pick an organisation like yours, check the roles, answer eight readiness questions if you like, and see the results.</p>' + levelList('home') + '</section>'
				+ '<section class="aiww-iv-card is-alt"><p class="aiww-iv-k">Detailed plan: a guided interview</p><h3>Rather go through it properly?</h3><p>I\'ll ask one plain question at a time about your people, systems, skills, readiness and costs. Skip anything you like, ask for help on any question, and stop whenever you want. Your answers save as you go.</p><p><button type="button" class="aiww-btn" data-iv="full">Start the interview</button></p>'
				+ '<ul class="aiww-iv-alts"><li>' + samplePick() + '</li><li>' + openFile() + '</li><li><button type="button" class="aiww-linkbtn" data-iv="form">Go to the full form</button></li></ul></section></div>';
			return h;
		}
		function progress(step, f) {
			var s = S(), i = f.indexOf(step), n = f.length - 1;
			if (i < 0) { return '<div class="aiww-iv-top"><p>One question from your results</p></div>'; }
			var h = '<div class="aiww-iv-top"><p>Question ' + (i + 1) + ' of ' + n + '</p><p>' + (s.roles.length && s.iv.path === 'full' ? '<button type="button" class="aiww-linkbtn" data-iv="go" data-to="results">See results so far</button> · ' : '') + '<button type="button" class="aiww-linkbtn" data-iv="go" data-to="home">Save and go to the start</button></p></div><div class="aiww-iv-bar" aria-hidden="true"><i style="width:' + Math.round(100 * (i + 1) / n) + '%"></i></div>';
			if (s.iv.path !== 'full') { return h; }
			var cur = Q(step).ch;
			return h + '<nav class="aiww-iv-chaps" aria-label="Parts of the interview"><ol>' + IV.chapters.map(function (c) {
				var first = f.filter(function (x) { return x !== 'results' && Q(x).ch === c[0]; })[0];
				return first ? '<li><button type="button" data-iv="go" data-to="' + esc(first) + '"' + (c[0] === cur ? ' aria-current="step"' : '') + '>' + esc(c[1]) + '</button></li>' : '';
			}).join('') + '</ol></nav>';
		}
		function questionScreen(step) {
			var s = S(), q = Q(step), k = qid(step), f = flow(), i = f.indexOf(step), r = BODY[q.type] ? reply(step) : '', note = s.iv.notes[step] || '';
			var why = q.why || IV.readyWhy[k.charAt(0)] || '', prev = i > 0 && s.iv.path === 'full' ? said(f[i - 1]) : '';
			var h = progress(step, f) + '<div class="aiww-iv-grid"><section class="aiww-iv-card">' + (prev ? '<p class="aiww-iv-said">' + prev + ' <button type="button" class="aiww-linkbtn" data-iv="back">Change</button></p>' : '')
				+ '<h3 id="aiww-iv-q" tabindex="-1">' + esc(ask(step)) + '</h3>' + (why ? '<p class="aiww-iv-why">' + esc(why) + '</p>' : '') + (ui.msg ? '<p class="aiww-plan-msg" role="status">' + esc(ui.msg) + '</p>' : '')
				+ BODY[q.type](step, q) + '<div aria-live="polite">' + (r ? '<p class="aiww-iv-reply">' + r + '</p>' : '') + '</div>';
			if (s.iv.path === 'full' && k !== 'org') { h += '<details class="aiww-iv-more" data-iv-keep="note"' + (note || ui.ivOpen === 'note' ? ' open' : '') + '><summary data-iv-sum="note">Add something in your own words</summary><label class="aiww-sr" for="aiww-iv-note">Your note</label><textarea id="aiww-iv-note" data-iv-note rows="2" maxlength="600" placeholder="e.g. Only the front desk does this, and it changes at end of month">' + esc(note) + '</textarea><p class="aiww-note">Notes go in your report beside this question. They don\'t change the numbers.</p></details>'; }
			var ready = s.roles.some(function (x) { return isNum(x.fte) && x.fte > 0; }), label = i < 0 ? 'Done, back to results' : 'Continue';
			if (k === 'people') { label = s.roles.length ? 'Yes, that\'s my team' : 'Continue'; } else if (k === 'team') { label = s.roles.length ? 'Keep the roles I have' : 'None of these, I\'ll list my own'; } else if (k === 'check') { label = IV.check.some(answered) ? (i < 0 ? label : 'See my results') : 'Skip, and use estimates'; } else if (i >= 0) {
				if (isEst(step)) { label = 'Keep estimate' + (q.type === 'cap' ? 's' : '') + ' and continue'; } else if (['choice', 'rating', 'pct', 'sector', 'level'].indexOf(q.type) > -1 && value(step) === '') { label = 'Skip for now'; } else if (k === 'org' && !s.org || k === 'systems' && !s.systems.length) { label = 'Skip for now'; }
			}
			h += '<div class="aiww-iv-go">' + (i < 0 ? '' : '<button type="button" class="aiww-btn aiww-btn-quiet" data-iv="back">Back</button>') + '<button type="button" class="aiww-btn" data-iv="next"' + (k === 'people' && !ready ? ' disabled' : '') + '>' + label + '</button></div>';
			return h + '</section>' + helper(step) + '</div>';
		}
		/* One line recalling the last answer, so it reads as a conversation. */
		function said(step) {
			var q = Q(step), v = value(step);
			if (qid(step) === 'org') { return S().org ? 'Thanks. We\'re planning for <strong>' + esc(S().org) + '</strong>.' : ''; }
			if (qid(step) === 'people') { return S().roles.length ? 'You have <strong>' + S().roles.length + ' role' + (S().roles.length > 1 ? 's' : '') + '</strong>.' : ''; }
			if (v === '' || ['choice', 'rating', 'pct', 'sector', 'level', 'team'].indexOf(q.type) < 0) { return ''; }
			var l = q.type === 'sector' ? v : answerLabel(step, v);
			return (isEst(step) ? 'We kept the estimate: ' : (q.type === 'team' ? 'You started from: ' : ((S().iv.auto || {})[qid(step)] === v ? 'We\'re going with: ' : 'You said: '))) + '<strong>' + esc(l === v && q.type === 'pct' ? v + '%' : l) + '</strong>.';
		}

		function resultsScreen() {
			P.fillPay();
			var s = S(), m = P.compute(), t = m.t, R = P.readiness(), Y = P.yearly(t), last = Y ? Y.rows[Y.rows.length - 1] : null, est = P.estimated(), h = '';
			if (!s.roles.length) { return '<section class="aiww-iv-card"><h3 id="aiww-iv-q" tabindex="-1">I need to know who works there first</h3><p>Add your roles and I can show you results.</p><p><button type="button" class="aiww-btn" data-iv="go" data-to="team">Add my team</button></p></section>'; }
			var yrs = s.horizon + ' year' + (s.horizon > 1 ? 's' : ''), net = last ? t.net * last.k : t.net, head, sub = '';
			if (!t.modelled_fte) { head = 'A few answers are still missing'; sub = 'Tick the level that fits you and I\'ll fill the gaps with starting estimates, or answer the questions about how work may change.'; }
			else if (last && last.k === 0) { head = 'Nothing would change within ' + yrs; sub = 'Benefits start after your plan ends. Choose an earlier start or look further ahead.'; }
			else if (net <= 0) { head = 'These answers don\'t free up any time overall'; sub = 'That\'s a real answer: the extra work takes up what AI would save.'; }
			else { head = 'AI could free up about ' + P.hours(net) + ' hours a week within ' + yrs; sub = 'That\'s across your whole team of ' + people(Math.round(t.baseline * 100) / 100) + ', if these answers hold.' + (last && last.k < 1 ? ' It would reach about ' + P.hours(t.net) + ' hours a week once it\'s fully in place.' : ''); }
			h += '<section class="aiww-iv-card aiww-iv-res">' + (s.sample ? '<p class="aiww-iv-warn">This is a made-up example organisation. <button type="button" class="aiww-linkbtn" data-a="clear">Clear it and start your own</button></p>' : '') + (ui.msg && !s.sample ? '<p class="aiww-plan-msg" role="status">' + esc(ui.msg) + '</p>' : '')
				+ '<p class="aiww-iv-k">' + esc(s.org || 'Your results') + '</p><h3 id="aiww-iv-q" tabindex="-1">' + head + '</h3><p class="aiww-iv-why">' + sub + '</p>';
			if (t.modelled_fte && net > 0) {
				var rows = m.rows.filter(function (x) { return x.c; }).map(function (x) { return [x.r.title, x.c.netReleased * (last ? last.k : 1) * P.weekHours, x.r.fte * P.weekHours]; }).sort(function (a, b) { return b[1] - a[1]; }), top = Math.max(rows[0][1], 0.001), show = rows.slice(0, 8);
				h += '<h4>Where the time comes from</h4><ul class="aiww-iv-bars">' + show.map(function (r) { return '<li><span>' + esc(r[0]) + '</span><i aria-hidden="true"><b style="width:' + Math.max(0, 100 * r[1] / top) + '%"></b></i><strong>' + num(r[1], r[1] < 10 ? 1 : 0) + ' h <small>of ' + num(r[2], 0) + ' a week</small></strong></li>'; }).join('') + '</ul>' + (rows.length > 8 ? '<p class="aiww-note">' + (rows.length - 8) + ' more roles are in the report.</p>' : '')
					+ '<p class="aiww-note">This is time, not jobs. It could mean less overtime, faster service or avoiding an extra hire. What happens with it is your choice, and changes to roles or hours need Fair Work advice and talking with your staff.</p>';
			}
			if (t.unmodelled_fte) { h += '<p class="aiww-iv-warn">' + num(t.unmodelled_fte, 1) + ' full-time equivalent is left out because some answers are missing or don\'t add up. It isn\'t counted as zero.</p>'; }
			h += '</section>';
			if (t.modelled_fte) { h += roiCard(t, Y, yrs); }
			h += readyCard(R);
			if (R.reviewRequired.length) {
				h += '<section class="aiww-iv-card"><h4>Settle these before anyone relies on AI</h4><ul class="aiww-iv-todo">' + R.reviewRequired.map(function (q) { var a = s.ready.answers[q], e = s.ready.evidence[q] === 'assumed'; return '<li><button type="button" class="aiww-linkbtn" data-iv="go" data-to="' + q + '">' + esc(IV.questions[q].ask) + '</button> <small>' + (e ? 'You haven\'t answered this yet' : (isNum(a) ? 'You said: ' + esc(answerLabel(q, a)) : 'Not known yet')) + '</small></li>'; }).join('') + '</ul></section>';
			}
			var first = P.roadmap()[0];
			h += '<section class="aiww-iv-card"><h4>What I\'d do in the ' + esc(first[0].toLowerCase()) + '</h4><ol class="aiww-iv-steps">' + first[1].split('; ').map(function (x) { return '<li>' + esc(/^Resolve critical items/.test(x) ? 'Settle the ' + R.reviewRequired.length + ' check' + (R.reviewRequired.length > 1 ? 's' : '') + ' listed here' : x) + '</li>'; }).join('') + '</ol></section>';
			var capE = P.depts().filter(function (d) { return (s.cap.depts[d] || {}).ev === 'assumed'; }).length, bits = [];
			if (s.iv.example) { bits.push('the example roles and numbers for your team'); }
			if (P.payEst()) { bits.push('pay for ' + P.payEst() + ' role' + (P.payEst() > 1 ? 's' : '')); }
			if (est.length) { bits.push('how work may change (' + est.length + ' figures)'); }
			if (R.evidence.assumed) { bits.push(R.evidence.assumed + ' of ' + QIDS.length + ' readiness answers'); }
			if (capE) { bits.push('skills for ' + capE + ' team' + (capE > 1 ? 's' : '')); }
			h += '<section class="aiww-iv-card is-wide"><h4>How solid is this?</h4>' + (bits.length ? '<p>These are still my starting estimates, not your answers: ' + esc(bits.join(', ')) + '. Apart from pay, which is an Australian average, they\'re example values and not measured averages.</p>' : (s.sample ? '<p>Every figure in this example is made up.</p>' : '<p>Every planning figure here is your own answer.</p>'));
			if (!s.sample && (s.iv.path !== 'full' || !t.modelled_fte)) { h += '<p class="aiww-iv-lab">' + (s.iv.level ? 'See how it changes with a different starting point' : 'Fill the gaps with starting estimates') + '</p>' + chips('data-iv="relevel"', Object.keys(IV.levels).filter(function (k) { return !IV.levels[k].like; }).map(function (k) { return [k, IV.levels[k].label]; }), (IV.levels[s.iv.level] || {}).like || s.iv.level); }
			h += '<p class="aiww-iv-go"><button type="button" class="aiww-btn' + (bits.length ? '' : ' aiww-btn-quiet') + '" data-iv="deeper">' + (s.iv.path === 'full' ? 'Go back through the questions' : 'Answer the questions properly') + '</button><button type="button" class="aiww-btn aiww-btn-quiet" data-iv="go" data-to="people">Change my team</button><button type="button" class="aiww-btn aiww-btn-quiet" data-iv="form" data-to="results">See every number</button></p></section>';
			h += '<section class="aiww-iv-card"><h4>Take it with you</h4>' + P.caveat(true) + '<label class="aiww-plan-ack"><input type="checkbox" data-a="ack"' + (ui.ack ? ' checked' : '') + '> I understand these are experimental, indicative scenarios based on my answers and estimates. They don\'t predict job losses, recommend staffing or guarantee savings, and staff changes need Fair Work advice and consultation.</label>'
				+ '<p class="aiww-iv-go"><button type="button" class="aiww-btn" data-a="report"' + (ui.ack ? '' : ' disabled') + '>Create my report (PDF)</button><button type="button" class="aiww-btn aiww-btn-quiet" data-a="export-json">Save a copy of my plan</button><button type="button" class="aiww-btn aiww-btn-quiet" data-a="export-csv">Download the numbers (CSV)</button></p><p><button type="button" class="aiww-linkbtn" data-iv="go" data-to="home">Back to the start</button></p></section>';
			return '<div class="aiww-iv-results">' + h + '</div>';
		}

		function render() {
			var step = at();
			waiting = false;
			if (step === 'home' && !S().roles.length && !S().iv.level) { logs = {}; }
			if (!valid(step)) { step = S().iv.at = S().roles.length ? 'results' : 'home'; }
			root.innerHTML = '<div class="aiww-iv">' + (step === 'home' ? startScreen() : (step === 'results' ? resultsScreen() : questionScreen(step))) + '</div>';
			if (moved) {
				moved = false;
				var h = document.getElementById('aiww-iv-q');
				if (h) { h.focus({ preventScroll: true }); }
				if (root.getBoundingClientRect().top < 0 || root.getBoundingClientRect().top > window.innerHeight * 0.6) { root.scrollIntoView(); }
			}
		}

		/* ------------------------------ Events ------------------------------ */
		root.addEventListener('click', function (ev) {
			var b = ev.target.closest('[data-iv]'); if (!b) { return; }
			var s = S(), step = at(), v = b.getAttribute('data-v'), sys = system(arg(step)), k = b.getAttribute('data-k');
			ui.msg = '';
			switch (b.getAttribute('data-iv')) {
				case 'pick': case 'use': set(step, v); return;
				case 'next':
					if (qid(step) === 'people') { s.roles.forEach(function (r) { if (r.status === 'suggested') { r.status = 'confirmed'; } }); s.iv.example = false; if (s.iv.level) { fill(s.iv.level); } }
					next(); return;
				case 'back': back(); return;
				case 'go': go(b.getAttribute('data-to')); return;
				case 'full': s.iv.path = 'full'; go('org'); return;
				case 'deeper': s.iv.path = 'full'; go('org'); return;
				case 'form': s.view = 'form'; P.render(); P.goStep(b.getAttribute('data-to') || 'org'); return;
				case 'guided': s.view = 'interview'; go(s.roles.length ? 'results' : 'home'); return;
				case 'sample':
					if (s.roles.length && !window.confirm('Replace your answers with the made-up example?')) { return; }
					P.sample(ui.sampleKind || 'ngo'); go('results'); return;
				case 'kind': ui.ivKind = v; P.render(); return;
				case 'drop': var gone = s.roles.filter(function (r) { return r.id === v; }); if (gone.length) { drop(gone, 'Removed ' + (gone[0].title || 'that role') + '.'); } return;
				case 'dropteam': var team = s.roles.filter(function (r) { return (r.dept || 'Unassigned') === v; }); if (team.length) { drop(team, 'Removed the ' + v + ' team (' + team.length + ' role' + (team.length > 1 ? 's' : '') + ').'); } return;
				case 'undo': if (ui.undo) { ui.undo.run(); ui.undo = null; moved = true; P.render(); } return;
				case 'check': s.ready.answers[k] = v === 'u' ? 'u' : Number(v); if (s.ready.evidence[k] === 'assumed') { delete s.ready.evidence[k]; } P.render(); return;
				case 'fullready': s.iv.path = 'full'; go(QIDS.filter(function (q) { return !answered(q); })[0] || QIDS[0]); return;
				case 'avgpay': s.roles.forEach(function (r) { r.costEst = true; }); P.fillPay(); s.roles.forEach(function (r) { if (!(P.boot.pay.pay || {})[r.code]) { r.costEst = false; } }); P.render(); return;
				case 'relevel': fill(v); P.render(); return;
				case 'evidence': s.ready.evidence[qid(step)] = v; P.render(); return;
				case 'sys':
					var c = b.getAttribute('data-c'), had = s.systems.filter(function (x) { return x.cat === c && x.name === v; })[0];
					if (had) { if ((had.sens || had.ai || had.integ || had.constraint || had.opportunity || had.usedBy || had.next) && !window.confirm('Remove ' + v + ' and what you told me about it?')) { return; } s.systems = s.systems.filter(function (x) { return x !== had; }); } else { addSys(c, v); }
					P.render(); return;
				case 'sysval': if (sys) { sys[k] = v; } P.render(); return;
				case 'cap':
					var d = arg(step), row = s.cap.depts[d] = s.cap.depts[d] || { v: {}, ev: '' };
					if (k === '_ev') { row.ev = v; } else { if (row.ev === 'assumed') { row.ev = ''; } row.v[k] = v === 'u' ? 'u' : Number(v); }
					P.render(); return;
				case 'ask': send(v); return;
			}
		});
		function addSys(cat, nm) { var s = S(); s.systems.push({ id: 's' + (s.seq++), cat: cat, name: nm, usedBy: '', sens: '', ai: '', integ: '', constraint: '', opportunity: '', next: '' }); }
		root.addEventListener('submit', function (ev) {
			var f = ev.target, kind = f.getAttribute('data-iv-form'); if (!kind) { return; }
			ev.preventDefault();
			if (kind === 'chat') { send(f.elements.msg.value); return; }
			var nm = f.elements.name.value.trim(); if (!nm) { return; }
			addSys(f.elements.cat.value, nm.slice(0, 100)); P.render();
		});
		root.addEventListener('keydown', function (ev) {
			if (ev.key !== 'Enter' || ev.isComposing) { return; }
			if (ev.target.id === 'aiww-iv-msg' && !ev.shiftKey) { ev.preventDefault(); send(ev.target.value); }
			if (ev.target.hasAttribute('data-iv-text')) { ev.preventDefault(); ev.target.blur(); next(); }
		});
		root.addEventListener('input', function (ev) {
			var t = ev.target, s = S();
			if (t.id === 'aiww-iv-msg') { draft = t.value; return; }
			if (t.hasAttribute('data-iv-note')) { if (t.value.trim()) { s.iv.notes[at()] = t.value.slice(0, 600); } else { delete s.iv.notes[at()]; } P.save(); return; }
			if (t.getAttribute('data-iv-text') === 'org') { s.org = t.value.slice(0, 120); P.save(); }
			if (t.getAttribute('data-iv-text') === 'sector') { s.profile.sector = t.value.trim().slice(0, 80); P.save(); }
		});
		root.addEventListener('change', function (ev) {
			var t = ev.target, s = S(), n;
			if (t.hasAttribute('data-f') && ui.undo && ui.undo.at < 0) { ui.undo = null; } // Undoing the swap now would lose this change.
			if (t.hasAttribute('data-iv-text')) { P.save(); P.render(); return; }
			if (t.hasAttribute('data-iv-num')) {
				n = P.parseNum(t.value); var f = t.getAttribute('data-iv-num');
				if (isNum(n)) { set(at(), Math.max(f === 'growth' ? -100 : 0, Math.min(f === 'growth' ? 1000 : 100, n))); }
				return;
			}
			if (t.hasAttribute('data-iv-pay')) { var pr = s.roles.filter(function (r) { return r.id === t.getAttribute('data-iv-pay'); })[0]; if (pr) { P.setPay(pr, P.parseNum(t.value)); } P.save(); P.render(); return; }
			if (t.hasAttribute('data-iv-casual')) { var cr = s.roles.filter(function (r) { return r.id === t.getAttribute('data-iv-casual'); })[0]; if (cr) { P.setCasual(cr, t.checked); } P.render(); return; }
			if (t.hasAttribute('data-iv-roi')) { var rk = t.getAttribute('data-iv-roi'); n = P.parseNum(t.value); P.setRoi(rk, isNum(n) ? Math.max(0, Math.min(ROITEXT[rk][3], n)) : null); P.save(); P.render(); return; }
			if (t.hasAttribute('data-iv-ov')) {
				var key = t.getAttribute('data-iv-ov'), fl = t.getAttribute('data-iv-f'), id = key.slice(2), box = key.charAt(0) === 'd' ? (s.depts[id] = s.depts[id] || {}) : (s.roles.filter(function (r) { return r.id === id; })[0] || {}).ov;
				n = P.parseNum(t.value);
				if (box) { if (isNum(n)) { box[fl] = Math.max(fl === 'growth' ? -100 : 0, Math.min(fl === 'growth' ? 1000 : 100, n)); } else { delete box[fl]; } }
				P.save(); P.render(); return;
			}
			if (t.hasAttribute('data-iv-sys')) { var y = system(arg(at())); if (y) { y[t.getAttribute('data-iv-sys')] = t.value.slice(0, 200); P.save(); } }
		});
		/*
		 * Leaving a field fires its change event before the click or focus move that left
		 * it has finished. Redrawing then would remove the button being pressed or drop
		 * the focus, so the redraw waits until that is over.
		 */
		var pressing = false, leaving = false, waiting = false;
		function release() { if (!pressing && !leaving && waiting) { waiting = false; if (S().view !== 'form') { P.render(); } } }
		root.addEventListener('mousedown', function () { pressing = true; }, true);
		document.addEventListener('mouseup', function () { setTimeout(function () { pressing = false; release(); }, 30); }, true);
		root.addEventListener('click', function () { pressing = leaving = false; }, true);
		root.addEventListener('change', function (ev) { if (/^(text|number|search)$/.test(ev.target.type)) { leaving = true; setTimeout(function () { leaving = false; release(); }, 0); } }, true);
		root.addEventListener('toggle', function (ev) {
			var t = ev.target; if (!t.getAttribute) { return; }
			var k = t.getAttribute('data-iv-keep');
			if (k === 'help') { helpOpen = t.open; } else if (k) { ui.ivOpen = t.open ? k : (ui.ivOpen === k ? '' : ui.ivOpen); }
		}, true);

		return {
			render: render,
			/* True when the redraw must wait for the press in progress; it then follows by itself. */
			hold: function () { var h = pressing || leaving; if (h) { waiting = true; } return h; },
			notes: function () { var n = S().iv.notes; return Object.keys(n).filter(function (k) { return valid(k) && Q(k) && n[k].trim(); }).map(function (k) { return [ask(k), n[k].trim()]; }); }
		};
	};
}());
