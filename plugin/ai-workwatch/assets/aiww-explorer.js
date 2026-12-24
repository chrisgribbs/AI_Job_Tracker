/* AI WorkWatch explorer: ranks documented events and exposure data, with search and drill-down.
 * All figures come from the JSON the server embeds; nothing is estimated here. */
(function () {
	'use strict';
	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text !== undefined && text !== null) { n.textContent = text; }
		return n;
	}
	function fmt(n) { return Number(n).toLocaleString('en-AU'); }
	function fmtDate(d) {
		if (!d) { return ''; }
		var t = new Date(d + 'T00:00:00');
		return isNaN(t) ? d : t.toLocaleDateString('en-AU', { day: 'numeric', month: 'short', year: 'numeric' });
	}
	var LEVELS = { 'very high': 4, high: 3, medium: 2, moderate: 2, low: 1, 'very low': 0.5 };
	function score(v) {
		if (v === null || v === undefined || v === '') { return null; }
		var n = parseFloat(String(v).replace('%', ''));
		if (!isNaN(n)) { return n; }
		var k = String(v).toLowerCase().trim();
		for (var l in LEVELS) { if (k.indexOf(l) === 0) { return LEVELS[l]; } }
		return null;
	}

	function init(root) {
		var data = JSON.parse(root.querySelector('.aiww-x-data').textContent || '{}');
		var events = data.events || [];
		var exposure = data.exposure || [];
		var state = { mode: 'industry', q: '', asc: false, sel: null };
		var chart = root.querySelector('.aiww-x-chart');
		var detail = root.querySelector('.aiww-x-detail');
		var desc = root.querySelector('.aiww-x-desc');
		var legend = root.querySelector('.aiww-x-legend');
		var sortBtn = root.querySelector('.aiww-x-sort');

		function eventMatches(e, q) {
			if (!q) { return true; }
			return [e.org, e.title, e.industry, e.cat, e.scope, e.attr].concat(e.occs || []).join(' ').toLowerCase().indexOf(q) >= 0;
		}

		function groupsFor(mode) {
			var map = {};
			events.forEach(function (e) {
				if (!e.cut) { return; }
				var keys = mode === 'industry' ? [e.industry || 'Industry not stated'] : mode === 'org' ? [e.org] : (e.occs && e.occs.length ? e.occs : []);
				keys.forEach(function (k) {
					var g = map[k] || (map[k] = { name: k, occurred: 0, planned: 0, other: 0, nCounted: 0, nOther: 0, events: [] });
					g.events.push(e);
					if (e.counted) {
						g.nCounted++;
						if (mode !== 'occ') { g[e.status === 'occurred' ? 'occurred' : 'planned'] += e.jobs; }
					} else {
						g.nOther++;
						if (mode !== 'occ' && e.jobs) { g.other += e.jobs; }
					}
				});
			});
			return Object.keys(map).map(function (k) {
				var g = map[k];
				g.value = mode === 'occ' ? g.nCounted : g.occurred + g.planned;
				g.grey = mode === 'occ' ? g.nOther : g.other;
				return g;
			});
		}

		function setLegend(items) {
			legend.innerHTML = '';
			items.forEach(function (it) {
				var s = el('span', 'aiww-x-key');
				s.appendChild(el('i', 'aiww-x-sw ' + it[0]));
				s.appendChild(document.createTextNode(it[1]));
				legend.appendChild(s);
			});
		}

		function eventItem(e) {
			var li = el('li', 'aiww-x-ev' + (e.counted ? ' is-counted' : (e.cut ? ' is-other' : '')));
			var meta = el('div', 'aiww-meta');
			meta.textContent = [fmtDate(e.date), e.industry, e.scope].filter(Boolean).join(' · ');
			li.appendChild(meta);
			li.appendChild(el('div', 'aiww-ev-org', e.org));
			li.appendChild(el('div', 'aiww-ev-title aiww-x-ev-t', e.title));
			var num = e.label || (e.jobs === null ? 'Number not reported' : (e.approx ? '~' : '') + fmt(e.jobs) + (e.jobs_max && e.jobs_max !== e.jobs ? '–' + fmt(e.jobs_max) : '') + ' Australian jobs');
			var chips = el('div', 'aiww-ev-chips');
			chips.appendChild(el('span', 'aiww-ev-num' + (e.jobs === null ? ' is-unknown' : ''), num));
			chips.appendChild(el('span', '', e.status === 'occurred' ? 'Occurred' : 'Planned'));
			chips.appendChild(el('span', '', e.attr));
			if (e.counted) { chips.appendChild(el('span', 'aiww-flag is-counted' + (e.status === 'planned' ? ' is-plan' : ''), e.status === 'planned' ? 'Counted as announced' : 'Counted as already cut')); } else if (e.cut) { chips.appendChild(el('span', 'aiww-flag', 'Not counted')); }
			li.appendChild(chips);
			li.appendChild(el('div', 'aiww-facts aiww-x-flag', e.counted ? (e.status === 'planned' ? 'Counted in the announced total' : 'Counted in the already cut total') : (e.cut ? 'Why not counted: ' + e.why : e.cat)));
			if (e.occs && e.occs.length) { li.appendChild(el('div', 'aiww-facts', 'Roles named: ' + e.occs.join(', '))); }
			if (e.url) {
				var a = el('a', 'aiww-src', e.src || 'Source');
				a.href = e.url; a.target = '_blank'; a.rel = 'nofollow noopener';
				li.appendChild(a);
			}
			return li;
		}

		function showEvents(title, list) {
			detail.innerHTML = '';
			var head = el('div', 'aiww-panel-head');
			head.appendChild(el('h3', '', title));
			if (state.sel) {
				var clr = el('button', 'aiww-x-clear', 'Clear selection');
				clr.type = 'button';
				clr.addEventListener('click', function () { state.sel = null; render(); });
				head.appendChild(clr);
			}
			detail.appendChild(head);
			if (!list.length) { detail.appendChild(el('p', 'aiww-empty', 'No events match.')); return; }
			var ul = el('ul', 'aiww-x-evs');
			list.forEach(function (e) { ul.appendChild(eventItem(e)); });
			detail.appendChild(ul);
		}

		function bar(label, sub, segs, max, selected, onClick) {
			var b = el('button', 'aiww-x-row' + (selected ? ' is-sel' : ''));
			b.type = 'button';
			b.setAttribute('role', 'listitem');
			b.setAttribute('aria-pressed', selected ? 'true' : 'false');
			var name = el('span', 'aiww-x-name', label);
			var track = el('span', 'aiww-x-track');
			segs.forEach(function (s) {
				if (!s[1]) { return; }
				var i = el('i', 'aiww-x-seg ' + s[0]);
				i.style.width = Math.max(0.6, 100 * s[1] / max) + '%';
				track.appendChild(i);
			});
			var val = el('span', 'aiww-x-val', sub);
			b.appendChild(name); b.appendChild(track); b.appendChild(val);
			b.addEventListener('click', onClick);
			return b;
		}

		function renderGroups() {
			var mode = state.mode, q = state.q;
			var groups = groupsFor(mode).filter(function (g) {
				return !q || g.name.toLowerCase().indexOf(q) >= 0 || g.events.some(function (e) { return eventMatches(e, q); });
			});
			groups.sort(function (a, b) {
				var d = (b.value - a.value) || (b.grey - a.grey) || (b.events.length - a.events.length) || a.name.localeCompare(b.name);
				return state.asc ? -d : d;
			});
			var max = Math.max.apply(null, [1].concat(groups.map(function (g) { return g.value + g.grey; })));
			if (mode === 'occ') {
				desc.textContent = 'Occupations named in documented cut announcements, ranked by the number of counted events. Job numbers are reported per announcement, not per occupation, so they are not split here.';
				setLegend([['is-occ', 'Counted events'], ['is-other', 'Other events (not counted)']]);
			} else {
				desc.textContent = 'Australian jobs in counted AI-linked cuts, by ' + (mode === 'org' ? 'employer' : 'industry') + ', ' + (state.asc ? 'least' : 'most') + ' first. Grey shows numbers linked to AI by others, which are not counted.';
				setLegend([['is-occ', 'Cuts that have happened'], ['is-plan', 'Announced, not yet carried out'], ['is-other', 'Not counted (linked by others)']]);
			}
			chart.innerHTML = '';
			if (!groups.length) { chart.appendChild(el('p', 'aiww-empty', events.length ? 'Nothing matches your search.' : 'No verified events are recorded yet.')); }
			groups.forEach(function (g) {
				var segs = mode === 'occ' ? [['is-occ', g.value], ['is-other', g.grey]] : [['is-occ', g.occurred], ['is-plan', g.planned], ['is-other', g.grey]];
				var sub = mode === 'occ'
					? g.nCounted + ' counted' + (g.nOther ? ' · ' + g.nOther + ' other' : '')
					: (g.value ? fmt(g.value) + ' jobs' : 'none counted') + (g.grey ? ' · ' + fmt(g.grey) + ' not counted' : '');
				chart.appendChild(bar(g.name, sub, segs, max, state.sel === g.name, function () {
					state.sel = state.sel === g.name ? null : g.name; render();
				}));
			});
			var sel = groups.filter(function (g) { return g.name === state.sel; })[0];
			if (sel) {
				showEvents(sel.name + ': ' + sel.events.length + (sel.events.length === 1 ? ' event' : ' events'), sel.events.filter(function (e) { return eventMatches(e, q) || sel.name.toLowerCase().indexOf(q) >= 0; }));
			} else {
				var list = events.filter(function (e) { return eventMatches(e, q); });
				showEvents((q ? 'Events matching "' + state.q + '"' : 'All verified events') + ' (' + list.length + ')', list);
			}
		}

		function renderExposure() {
			var q = state.q;
			legend.innerHTML = '';
			if (!exposure.length) {
				desc.textContent = '';
				chart.innerHTML = '';
				chart.appendChild(el('p', 'aiww-empty', 'Occupation exposure scores from Jobs and Skills Australia\'s Generative AI study have not been imported yet. This ranking will appear here once they are. No scores are estimated in the meantime.'));
				detail.innerHTML = '';
				return;
			}
			var src = data.exposure_source || {};
			desc.textContent = 'Occupations ranked by automation exposure, ' + (state.asc ? 'lowest' : 'highest') + ' first' + ' (Jobs and Skills Australia' + (src.updated ? ', ' + src.updated : '') + ')' + '. Exposure rates how strongly AI could affect an occupation\'s tasks; it is not a share of hours or the chance of losing a job.';
			setLegend([['is-expo', 'Automation exposure'], ['is-aug', 'Augmentation exposure']]);
			var rows = exposure.filter(function (o) {
				return !q || [o.name, o.code, o.group, o.alias].join(' ').toLowerCase().indexOf(q) >= 0;
			}).map(function (o) { return { o: o, a: score(o.auto), g: score(o.aug) }; });
			rows.sort(function (x, y) {
				var d = ((y.a === null ? -1 : y.a) - (x.a === null ? -1 : x.a)) || x.o.name.localeCompare(y.o.name);
				return state.asc ? -d : d;
			});
			var max = Math.max.apply(null, [1].concat(rows.map(function (r) { return Math.max(r.a || 0, r.g || 0); })));
			chart.innerHTML = '';
			if (!rows.length) { chart.appendChild(el('p', 'aiww-empty', 'Nothing matches your search.')); }
			rows.forEach(function (r) {
				var b = bar(r.o.name, 'Automation ' + (r.a === null ? 'n/a' : r.o.auto) + (r.g === null ? '' : ' · Aug ' + r.g.toFixed(2)), [['is-expo', r.a || 0]], max, state.sel === r.o.name, function () {
					state.sel = state.sel === r.o.name ? null : r.o.name; render();
				});
				if (r.g !== null) {
					var aug = el('i', 'aiww-x-aug');
					aug.style.width = Math.max(0.6, 100 * r.g / max) + '%';
					b.querySelector('.aiww-x-track').appendChild(aug);
				}
				chart.appendChild(b);
			});
			var sel = rows.filter(function (r) { return r.o.name === state.sel; })[0];
			detail.innerHTML = '';
			if (sel) {
				var o = sel.o, n = o.name.toLowerCase();
				var box = el('div', 'aiww-x-occ');
				box.appendChild(el('h3', '', o.name));
				box.appendChild(el('p', 'aiww-facts', [o.code, o.group].filter(Boolean).join(' · ')));
				box.appendChild(el('p', '', 'Automation exposure: ' + (o.auto || 'n/a') + '. Augmentation exposure: ' + (o.aug || 'n/a') + '.' + (o.emp === null || o.emp === undefined ? '' : ' Employed: ' + fmt(o.emp) + (o.empp ? ' (' + o.empp + ')' : '') + '.')));
				if (o.notes) { box.appendChild(el('p', 'aiww-facts', o.notes + '.')); }
				if (src.url) { var sa = el('a', 'aiww-src', 'Source: Jobs and Skills Australia'); sa.href = src.url; sa.target = '_blank'; sa.rel = 'noopener'; box.appendChild(sa); }
				if (o.alias) { box.appendChild(el('p', 'aiww-facts', 'Also known as: ' + o.alias)); }
				detail.appendChild(box);
				var rel = events.filter(function (e) {
					return (e.occs || []).some(function (x) { x = x.toLowerCase(); return x.indexOf(n) >= 0 || n.indexOf(x) >= 0; });
				});
				if (rel.length) { showEventsAppend('Documented events naming this occupation', rel); }
			}
		}

		function showEventsAppend(title, list) {
			detail.appendChild(el('h3', '', title));
			var ul = el('ul', 'aiww-x-evs');
			list.forEach(function (e) { ul.appendChild(eventItem(e)); });
			detail.appendChild(ul);
		}

		function render() {
			(sortBtn.querySelector('span') || sortBtn).textContent = state.asc ? 'Least first' : 'Most first';
			sortBtn.classList.toggle('is-asc', state.asc);
			sortBtn.setAttribute('aria-pressed', state.asc ? 'true' : 'false');
			if (state.mode === 'exposure') { renderExposure(); } else { renderGroups(); }
		}

		root.querySelectorAll('.aiww-seg button').forEach(function (b) {
			b.addEventListener('click', function () {
				state.mode = b.getAttribute('data-mode');
				state.sel = null;
				root.querySelectorAll('.aiww-seg button').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
				render();
			});
		});
		root.querySelector('.aiww-x-q').addEventListener('input', function (ev) {
			state.q = ev.target.value.trim().toLowerCase();
			render();
		});
		sortBtn.addEventListener('click', function () { state.asc = !state.asc; render(); });
		render();
	}

	function boot() { document.querySelectorAll('[data-aiww-explorer]').forEach(init); }
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
}());
