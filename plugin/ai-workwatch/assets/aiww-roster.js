/*
 * Reads a staff or role list (CSV) in the browser, including the lists payroll
 * systems export with one row per person.
 *
 * Nothing here sends anything anywhere. Only the columns the tools need are kept:
 * job title, team, headcount, FTE or weekly hours, occupation codes and yearly
 * cost. Names, tax file numbers, bank details and everything else are dropped as
 * the file is read. On the Quick workforce analysis page, which does send its
 * list to the site, the file is cut down to roles, headcount and team here first.
 * tests/roster.js checks it.
 */
(function () {
	'use strict';
	var WEEK = 38, MAX_WEEK = 60, MAX_ROWS = 20000;

	/* Best column first: payroll files often hold both "Title" (Mr, Ms) and "JobTitle". */
	var COLS = {
		title: ['job title', 'position title', 'role title', 'job role', 'role', 'position', 'job', 'occupation', 'title', 'classification', 'employment classification'],
		dept: ['department', 'dept', 'team', 'business unit', 'division', 'unit', 'primary group', 'group', 'primary location', 'location', 'main location', 'site'],
		fte: ['fte', 'full time equivalent'],
		hours: ['hours per week', 'weekly hours', 'standard weekly hours', 'standard hours per week', 'ordinary hours per week', 'actual weekly hours'],
		hc: ['headcount', 'head count', 'count', 'number', 'staff', 'employees', 'people'],
		code: ['anzsco', 'anzsco code', 'code', 'occupation code'],
		osca: ['osca', 'osca code'],
		cost: ['annual cost per fte', 'cost per fte', 'annual cost', 'cost'],
		end: ['termination date', 'end date', 'date terminated', 'finish date']
	};
	/* Headings that mean each row is a person. */
	var PERSON = /^(name|full name|display name|employee|employee name|first ?name|given names?|last ?name|surname|family name|co last name|preferred name|email|email address|account email|date of birth|employee (id|code|number)|payroll id|card id|start date|hired date|tax file number|tfn)$/;
	var HONORIFIC = /^(mr|mrs|ms|miss|mx|dr|prof|professor|rev|sir|dame)$/i;

	function norm(s) {
		return String(s || '').replace(/([a-z])([A-Z])/g, '$1 $2').toLowerCase().replace(/&/g, ' and ').replace(/\([^)]*\)/g, ' ').replace(/[^a-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim();
	}
	function number(v) {
		var s = String(v === undefined || v === null ? '' : v).replace(/[$,\s]/g, '');
		return s !== '' && isFinite(Number(s)) ? Number(s) : null;
	}
	function table(text) {
		var out = [], row = [], f = '', q = false, i, c, top;
		text = String(text).replace(/^\ufeff/, '');
		top = text.split(/\r\n|\r|\n/).slice(0, 15).join('\n');
		var n = function (x) { return top.split(x).length; }, sep = n('\t') > 1 && n('\t') >= n(',') ? '\t' : (n(';') > n(',') ? ';' : ',');
		for (i = 0; i < text.length; i++) {
			c = text[i];
			if (q) { if (c === '"') { if (text[i + 1] === '"') { f += '"'; i++; } else { q = false; } } else { f += c; } continue; }
			if (c === '"') { q = true; } else if (c === sep) { row.push(f); f = ''; } else if (c === '\n' || c === '\r') { if (c === '\r' && text[i + 1] === '\n') { i++; } row.push(f); out.push(row); row = []; f = ''; } else { f += c; }
		}
		if (f !== '' || row.length) { row.push(f); out.push(row); }
		return out.filter(function (r) { return r.some(function (x) { return String(x).trim() !== ''; }); });
	}
	/* Days since 1970 for 2026-03-31, 31/03/2026 or 31 Mar 2026. Null for anything else. */
	function day(v) {
		var s = String(v || '').trim(), m, mon = 'janfebmaraprmayjunjulaugsepoctnovdec', d, t;
		if ((m = /^(\d{4})-(\d{1,2})-(\d{1,2})/.exec(s))) { d = [m[1], m[2], m[3]]; }
		else if ((m = /^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})/.exec(s))) { d = [m[3], m[2], m[1]]; }
		else if ((m = /^(\d{1,2})[ -]([a-z]{3})[a-z]*[ -](\d{4})/i.exec(s)) && mon.indexOf(m[2].toLowerCase()) % 3 === 0) { d = [m[3], mon.indexOf(m[2].toLowerCase()) / 3 + 1, m[1]]; }
		if (!d || +d[1] < 1 || +d[1] > 12) { return null; }
		t = Date.UTC(+d[0], +d[1] - 1, +d[2]);
		return Math.floor(t / 864e5);
	}
	function columns(row) {
		var head = row.map(norm), col = {};
		Object.keys(COLS).forEach(function (k) {
			COLS[k].some(function (name) { var i = head.indexOf(name); if (i > -1) { col[k] = i; return true; } return false; });
		});
		return { head: head, col: col };
	}

	/*
	 * { rows, people, left, blank, noHours, ignored, assumed, error }
	 * people: each line was one person, so lines with the same role and team were added up.
	 * assumed: no hours or FTE in the file, so each person was counted as one full-time job.
	 */
	function read(text, today) {
		var all = table(text), at = -1, c = null, i, x;
		var out = { rows: [], people: false, left: 0, blank: 0, noHours: 0, ignored: [], assumed: false, error: '' };
		if (!all.length) { out.error = 'empty'; return out; }
		// Reports often start with the organisation's name and a date, so look for the heading row.
		for (i = 0; i < Math.min(all.length, 15) && at < 0; i++) {
			x = columns(all[i]);
			if (x.col.title !== undefined && (i === 0 || all[i].filter(function (v) { return String(v).trim(); }).length > 1)) { at = i; c = x; }
		}
		if (at < 0) { out.error = 'title'; out.person = all.slice(0, 15).some(function (r) { return r.map(norm).filter(function (h) { return PERSON.test(h); }).length > 1; }); return out; }
		// In Deputy's file "Role" is the access level, not the job.
		if ((c.head.indexOf('deputy id') > -1 || c.head.indexOf('stress profile') > -1) && c.head.indexOf('job title') < 0) { out.error = 'deputy'; return out; }
		var body = all.slice(at + 1, at + 1 + MAX_ROWS), col = c.col, get = function (r, k) { return col[k] === undefined ? '' : String(r[col[k]] === undefined ? '' : r[col[k]]).trim(); };
		var titles = body.map(function (r) { return get(r, 'title'); }).filter(Boolean);
		if (c.head[col.title] === 'title' && titles.length && titles.filter(function (t) { return HONORIFIC.test(t.replace('.', '')); }).length > titles.length / 2) { out.error = 'title'; out.person = true; return out; }
		// "Staff" or "Employees" can be a column of names, so it counts only if it holds numbers.
		if (col.hc !== undefined && !body.some(function (r) { return number(get(r, 'hc')) !== null; })) { delete col.hc; }
		out.ignored = c.head.filter(function (h, n) { return h && Object.keys(col).every(function (k) { return col[k] !== n; }); });

		var seen = {}, repeats = body.some(function (r) { var k = (get(r, 'title') + '|' + get(r, 'dept')).toLowerCase(); if (!get(r, 'title')) { return false; } if (seen[k]) { return true; } seen[k] = 1; return false; });
		var small = body.every(function (r) { var f = number(get(r, 'fte')); return f === null || f <= 1; });
		out.people = col.hc === undefined && small && (col.hours !== undefined || c.head.some(function (h) { return PERSON.test(h); }) || repeats);

		var rows = [], by = {}, now = today === undefined ? Math.floor(Date.now() / 864e5) : day(today);
		body.forEach(function (r) {
			var title = get(r, 'title').slice(0, 150), end = day(get(r, 'end')), code = get(r, 'code').replace(/\D/g, '').slice(0, 4), osca = get(r, 'osca').replace(/\D/g, ''), dept = get(r, 'dept').slice(0, 80);
			if (/^(grand )?total\b/i.test(title)) { return; }
			if (end !== null && end < now) { out.left++; return; }
			if (!title) { if (r.filter(function (v) { return String(v).trim(); }).length > 1) { out.blank++; } return; }
			if (!out.people) {
				var f1 = number(get(r, 'fte')), h1 = number(get(r, 'hc')), c1 = number(get(r, 'cost'));
				rows.push({ title: title, dept: dept, code: code, osca: osca, fte: f1 !== null && f1 >= 0 ? f1 : null, hc: h1 !== null && h1 >= 0 ? h1 : null, cost: c1 !== null && c1 >= 0 ? c1 : null });
				return;
			}
			var k = [title, dept, code, osca].join('|').toLowerCase(), g = by[k], f = number(get(r, 'fte')), h = number(get(r, 'hours'));
			if (!g) { g = by[k] = { title: title, dept: dept, code: code, osca: osca, fte: 0, hc: 0, cost: null, unknown: 0 }; rows.push(g); }
			g.hc++;
			if (f === null && h !== null && h > 0 && h <= MAX_WEEK) { f = Math.min(1, h / WEEK); }
			if (f !== null && f > 0) { g.fte += f; } else { g.unknown++; }
		});
		if (out.people) {
			out.assumed = col.fte === undefined && col.hours === undefined;
			rows.forEach(function (g) {
				out.noHours += g.unknown;
				// Part of a total would look like a whole one, so a role with missing hours is left for the person to fill in.
				g.fte = out.assumed ? g.hc : (g.unknown ? null : Math.round(g.fte * 100) / 100);
				g.check = out.assumed; delete g.unknown;
			});
			if (out.assumed) { out.noHours = 0; }
		}
		if (!out.people && col.hc !== undefined && col.fte === undefined) {
			// A headcount and no FTE: count each person as full time, marked to check, not as nobody.
			rows.forEach(function (g) { if (g.hc !== null) { g.fte = g.hc; g.check = true; out.assumed = true; } });
		}
		out.rows = rows;
		if (!rows.length) { out.error = 'norows'; }
		return out;
	}

	function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }
	/* Why a list could not be used, in plain words. '' if it could. */
	function problem(x) {
		return { empty: 'That file is empty.', norows: 'That file has headings but no current staff or roles under them.',
			title: x.person ? 'That file has no job titles I can use. Add a column headed "Job title" in a spreadsheet, fill it in, and try again.' : 'The file needs a "Job title" or "Role" column. Download the example CSV for the layout.',
			deputy: 'This looks like a Deputy file. Its Role column is each person\'s access level, not their job. Add a column headed "Job title", fill it in, and try again.' }[x.error] || '';
	}
	/* What was done with a list, in plain words. */
	function told(x) {
		var n = x.rows.reduce(function (a, r) { return a + (r.hc || 0); }, 0);
		return (x.people ? 'Added up ' + plural(n, 'person', 'people') + ' into ' + plural(x.rows.length, 'role', 'roles') + '.' : 'Imported ' + plural(x.rows.length, 'role', 'roles') + '.')
			+ (x.left ? ' Left out ' + plural(x.left, 'person', 'people') + ' who ' + (x.left === 1 ? 'has' : 'have') + ' finished.' : '')
			+ (x.blank ? ' Left out ' + plural(x.blank, 'line', 'lines') + ' with no job title.' : '')
			+ (x.ignored.length ? ' Columns not used or kept: ' + x.ignored.slice(0, 8).join(', ') + (x.ignored.length > 8 ? ' and ' + (x.ignored.length - 8) + ' more' : '') + '.' : '');
	}

	/* Quick workforce analysis: cut the file down before it is sent. */
	function cell(v) { v = String(v).replace(/[\r\n]+/g, ' '); return /[",]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; }
	function slim(x) {
		return ['role,headcount,team,anzsco,osca'].concat(x.rows.map(function (r) { var n = r.hc !== null ? r.hc : (r.fte !== null ? r.fte : 1); return [r.title, n, r.dept, r.code, r.osca].map(cell).join(','); })).join('\n');
	}
	function wire(file, box, say) {
		file.addEventListener('change', function () {
			var f = file.files && file.files[0];
			say.textContent = '';
			if (!f) { return; }
			// Never leave the original in the form: this page sends its list to the site.
			var stop = function (t) { file.value = ''; say.textContent = t; };
			if (f.size > 10 * 1024 * 1024) { stop('That file is larger than 10 MB. Remove the columns you don\'t need.'); return; }
			if (/\.xlsx?$/i.test(f.name)) { stop('That is an Excel file. Open it, choose Save as, and pick CSV.'); return; }
			var done = f.text().then(function (t) {
				var x = read(t);
				if (x.error) { stop(problem(x)); return; }
				box.value = slim(x);
				stop(told(x) + ' Only the roles, headcount and team shown in the box will be sent when you choose Analyse workforce.');
			}, function () { stop('That file could not be read.'); });
			file.value = '';
			return done;
		});
	}

	var api = { read: read, told: told, problem: problem, slim: slim };
	if (typeof module !== 'undefined' && module.exports) { module.exports = api; return; }
	window.aiwwRoster = api;
	var file = document.getElementById('aiww-roster-file'), box = document.getElementById('aiww-roster'), say = document.getElementById('aiww-roster-said');
	if (file && box && say) { wire(file, box, say); }
	// A link to the payroll guides opens the panel they are folded into.
	document.addEventListener('click', function (ev) {
		var a = ev.target.closest && ev.target.closest('a[href="#aiww-payroll"]'), d = document.getElementById('aiww-payroll');
		if (a && d) { d.open = true; }
	});
	if (location.hash === '#aiww-payroll' && document.getElementById('aiww-payroll')) { document.getElementById('aiww-payroll').open = true; }
}());
