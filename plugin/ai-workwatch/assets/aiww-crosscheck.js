/* AI WorkWatch: live multi-AI cross-check of report commentary.
 * Runs the four passes one request at a time so the reader can watch each:
 * which model is working, what it is checking, what it found and changed,
 * and what the code check verified after it. No figures are computed here. */
(function () {
	'use strict';

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (text !== undefined && text !== null) { e.textContent = text; }
		return e;
	}
	function money(v) { return 'US$' + (v < 0.01 && v > 0 ? v.toFixed(4) : v.toFixed(2)); }
	function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }
	function clock() {
		var d = new Date();
		return [d.getHours(), d.getMinutes(), d.getSeconds()].map(function (x) { return (x < 10 ? '0' : '') + x; }).join(':');
	}

	/* Word-level difference between two texts, as [type, text] runs: '=' same, '-' removed, '+' added. */
	function wordDiff(a, b) {
		var x = String(a || '').split(/(\s+)/), y = String(b || '').split(/(\s+)/);
		var n = x.length, m = y.length, i, j, L = [];
		for (i = 0; i <= n; i++) { L.push(new Array(m + 1).fill(0)); }
		for (i = n - 1; i >= 0; i--) { for (j = m - 1; j >= 0; j--) { L[i][j] = x[i] === y[j] ? L[i + 1][j + 1] + 1 : Math.max(L[i + 1][j], L[i][j + 1]); } }
		var out = [];
		function push(t, w) { if (out.length && out[out.length - 1][0] === t) { out[out.length - 1][1] += w; } else { out.push([t, w]); } }
		i = 0; j = 0;
		while (i < n && j < m) {
			if (x[i] === y[j]) { push('=', x[i]); i++; j++; } else if (L[i + 1][j] >= L[i][j + 1]) { push('-', x[i]); i++; } else { push('+', y[j]); j++; }
		}
		while (i < n) { push('-', x[i++]); }
		while (j < m) { push('+', y[j++]); }
		// Read as phrases, not alternating words: a change interrupted only by spaces or short words is one change.
		var merged = [], k = 0;
		while (k < out.length) {
			if (out[k][0] === '=') { merged.push(out[k]); k++; continue; }
			var del = '', ins = '';
			while (k < out.length) {
				var r = out[k];
				if (r[0] === '-') { del += r[1]; } else if (r[0] === '+') { ins += r[1]; } else if (k + 1 < out.length && r[1].replace(/\s+/g, ' ').split(' ').filter(Boolean).length <= 2 && r[1].length <= 14) { del += r[1]; ins += r[1]; } else { break; }
				k++;
			}
			if (del) { merged.push(['-', del]); }
			if (ins) { merged.push(['+', ins]); }
		}
		return merged;
	}
	function diffNode(a, b) {
		var p = el('p', 'aiww-cc-diff');
		wordDiff(a, b).forEach(function (r) {
			p.appendChild(r[0] === '=' ? document.createTextNode(r[1]) : el(r[0] === '-' ? 'del' : 'ins', null, r[1]));
		});
		return p;
	}

	var VERDICT = {
		supported: 'Supported', wrong_number: 'Wrong number', unsupported: 'Not supported',
		overreach: 'Overreach', underreach: 'Underreach', unstated_assumption: 'Unstated assumption',
		missing_caveat: 'Missing caveat'
	};
	var ASSUMPTION = { supported: 'Supported by the figures', not_supported: 'Not supported', untestable: 'Cannot be tested' };
	var ACTION = { fixed: 'Fixed', removed: 'Removed', kept: 'Kept', added: 'Added' };
	var STORE = 'aiwwCcSignup';
	var KIND = { finding: 'Finding', implication: 'What it may mean', caveat: 'Caveat' };

	function CrossCheck(root) {
		this.root = root;
		this.facts = JSON.parse(root.getAttribute('data-facts') || '[]');
		this.sig = root.getAttribute('data-sig');
		this.meta = JSON.parse(root.getAttribute('data-meta') || '{}');
		this.api = root.getAttribute('data-api');
		this.nonce = root.getAttribute('data-nonce');
		this.byId = {};
		var self = this;
		this.facts.forEach(function (f) { self.byId[f.id] = f; });
		this.live = root.querySelector('.aiww-cc-live');
		this.btn = root.querySelector('.aiww-cc-go');
		this.order = Object.keys(this.meta.stages || {});
		this.run = null;
		this.gen = 0;
		this.aborter = null;
		this.form = root.querySelector('.aiww-cc-signup');
		this.goWrap = root.querySelector('.aiww-cc-gowrap');
		this.admin = root.getAttribute('data-admin') === '1';
		this.token = '';
		// A finished example (Examples tab): show the whole result at once. Nothing is sent.
		this.example = root.hasAttribute('data-example') ? JSON.parse(root.getAttribute('data-example')) : null;
		if (this.example) { this.replay(); return; }
		try { this.token = window.localStorage.getItem(STORE) || ''; } catch (e) { /* storage blocked */ }
		if (this.btn) {
			this.btn.addEventListener('click', function () { self.start(); });
		}
		if (this.form) {
			this.form.addEventListener('submit', function (e) { e.preventDefault(); self.signup(); });
			if (this.token) { this.showGo(); }
		}
	}

	CrossCheck.prototype.showGo = function (name) {
		if (this.form) { this.form.hidden = true; }
		if (this.goWrap) { this.goWrap.hidden = false; }
		var hello = this.root.querySelector('.aiww-cc-hello');
		if (hello && name) { hello.textContent = 'Thanks, ' + name + '.'; }
	};

	CrossCheck.prototype.signup = function () {
		var self = this, f = this.form, msg = f.querySelector('.aiww-cc-formmsg');
		var data = {};
		['first_name', 'last_name', 'email', 'organisation'].forEach(function (k) { data[k] = f.elements[k].value.trim(); });
		data.contact_ok = f.elements.contact_ok.checked ? 1 : 0;
		var missing = ['first_name', 'last_name', 'email', 'organisation'].filter(function (k) { return !data[k]; });
		if (missing.length) { msg.textContent = 'Please fill in every field.'; f.elements[missing[0]].focus(); return; }
		if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.email)) { msg.textContent = 'Please enter a valid email address.'; f.elements.email.focus(); return; }
		var b = f.querySelector('button');
		b.disabled = true;
		msg.textContent = 'Saving…';
		this.post('signup', data)
			.then(function (r) {
				self.token = r.token;
				try { window.localStorage.setItem(STORE, r.token); } catch (e) { /* storage blocked */ }
				msg.textContent = '';
				if (!r.runs_left) {
					b.disabled = false;
					msg.textContent = 'You have already used your free cross-check with this email address.';
					return;
				}
				self.showGo(r.first_name);
				self.start();
			})
			.catch(function (e) { b.disabled = false; msg.textContent = e.message; });
	};

	CrossCheck.prototype.post = function (path, body, signal) {
		var headers = { 'Content-Type': 'application/json' };
		if (this.nonce) { headers['X-WP-Nonce'] = this.nonce; }
		var opts = { method: 'POST', credentials: 'same-origin', headers: headers, body: JSON.stringify(body) };
		if (signal) { opts.signal = signal; }
		return fetch(this.api + path, opts)
			.then(function (r) {
				return r.json().catch(function () { return {}; }).then(function (j) {
					if (!r.ok) { var err = new Error(j.message || ('The server answered ' + r.status)); err.code = j.code; throw err; }
					return j;
				});
			});
	};

	/* ---------- Layout built on start ---------- */

	CrossCheck.prototype.build = function () {
		var self = this, dims = this.meta.dims;
		this.live.innerHTML = '';
		// Cancel while running; Start again once stopped. Always at the top, next to the passes.
		this.ctrl = el('div', 'aiww-cc-ctrl');
		this.ctrlMsg = el('span', 'aiww-cc-ctrlmsg', 'The cross-check is running.');
		this.cancelBtn = el('button', 'aiww-btn aiww-cc-cancel', 'Cancel');
		this.cancelBtn.type = 'button';
		this.cancelBtn.addEventListener('click', function () { self.cancel(); });
		this.againBtn = el('button', 'aiww-btn aiww-cc-again', 'Start again');
		this.againBtn.type = 'button';
		this.againBtn.hidden = true;
		this.againBtn.addEventListener('click', function () { self.start(); });
		this.ctrl.appendChild(this.ctrlMsg);
		this.ctrl.appendChild(this.cancelBtn);
		this.ctrl.appendChild(this.againBtn);
		this.live.appendChild(this.ctrl);
		// Progress bar across the four passes.
		this.bar = el('div', 'aiww-cc-bar');
		this.barFill = el('span');
		this.bar.appendChild(this.barFill);
		this.live.appendChild(this.bar);

		// The commentary as it stands: the first draft appears as soon as it is written, then each pass revises it here.
		this.doc = el('div', 'aiww-cc-doc');
		this.doc.appendChild(el('h4', null, 'The commentary, as it stands'));
		this.doc.appendChild(el('p', 'aiww-note', 'Claude\'s first draft appears here as soon as it is written. Each later pass revises it in place, and every change is marked.'));
		this.docBody = el('div');
		this.docBody.appendChild(el('p', 'aiww-cc-wait', 'Waiting for the first draft…'));
		this.doc.appendChild(this.docBody);
		this.live.appendChild(this.doc);

		// Check matrix: six checks by four passes, AI and code results in each cell.
		var wrap = el('div', 'aiww-cc-matrix-wrap');
		var t = el('table', 'aiww-cc-matrix');
		var cap = el('caption', null, 'What has been checked, and where');
		t.appendChild(cap);
		var hr = el('tr');
		hr.appendChild(el('th', null, 'Check'));
		this.order.forEach(function (k) {
			var s = self.meta.stages[k];
			var th = el('th');
			th.appendChild(el('span', 'aiww-cc-dot aiww-cc-v-' + s.vendor.toLowerCase(), String(s.n)));
			th.appendChild(document.createTextNode(' ' + s.vendor));
			hr.appendChild(th);
		});
		var thead = el('thead');
		thead.appendChild(hr);
		t.appendChild(thead);
		var tb = el('tbody');
		this.cells = {};
		Object.keys(dims).forEach(function (d) {
			var tr = el('tr');
			var th = el('th', null, dims[d].label);
			th.title = dims[d].text;
			tr.appendChild(th);
			self.cells[d] = {};
			self.order.forEach(function (k) {
				var td = el('td', 'aiww-cc-cell');
				td.setAttribute('data-state', 'waiting');
				td.textContent = '·';
				self.cells[d][k] = td;
				tr.appendChild(td);
			});
			tb.appendChild(tr);
		});
		t.appendChild(tb);
		wrap.appendChild(t);
		// The tap hint is for the screen only; the colour key also prints.
		var key = el('p', 'aiww-note');
		key.appendChild(el('span', 'aiww-noprint', 'Tap or hover over any cell to see exactly what was found and what happened to it. '));
		key.appendChild(document.createTextNode('Green: nothing found. Amber: something was found and sent on to be fixed (or code fixed a citation itself). Red: a claim still failed the code check at the end and was blocked.'));
		wrap.appendChild(key);
		this.cellInfo = el('div', 'aiww-cc-cellinfo');
		this.cellInfo.setAttribute('aria-live', 'polite');
		this.cellInfo.hidden = true;
		wrap.appendChild(this.cellInfo);
		this.live.appendChild(wrap);

		// Now-working card and activity log side by side.
		var row = el('div', 'aiww-cc-row');
		this.now = el('div', 'aiww-cc-now');
		row.appendChild(this.now);
		var logWrap = el('div', 'aiww-cc-logwrap');
		logWrap.appendChild(el('h4', null, 'Activity'));
		this.log = el('ol', 'aiww-cc-log');
		logWrap.appendChild(this.log);
		row.appendChild(logWrap);
		this.live.appendChild(row);

		this.details = el('div', 'aiww-cc-details');
		this.live.appendChild(this.details);
		// Every check made, by AI or code, in one list.
		this.full = el('details', 'aiww-cc-fulllog');
		this.full.appendChild(el('summary', null, 'Every check made, in one list'));
		this.fullTable = el('table', 'aiww-table');
		var fh = el('tr');
		['Pass', 'Checked by', 'Claim', 'Check', 'What was found', 'What happened'].forEach(function (h) { fh.appendChild(el('th', null, h)); });
		this.fullTable.appendChild(fh);
		this.full.appendChild(this.fullTable);
		this.live.appendChild(this.full);
		this.result = el('div', 'aiww-cc-result');
		this.live.appendChild(this.result);
	};

	CrossCheck.prototype.note = function (text, tone) {
		var li = el('li', tone ? 'aiww-cc-' + tone : null);
		if (!this.example) { li.appendChild(el('time', null, clock())); }
		li.appendChild(document.createTextNode(' ' + text));
		this.log.appendChild(li);
		this.log.scrollTop = this.log.scrollHeight;
	};

	CrossCheck.prototype.stageLi = function (k) {
		return this.root.querySelector('.aiww-cc-stage[data-stage="' + k + '"]');
	};

	CrossCheck.prototype.setStage = function (k, status, text) {
		var li = this.stageLi(k);
		if (!li) { return; }
		li.setAttribute('data-status', status);
		li.querySelector('.aiww-cc-state').textContent = text;
	};

	/* ---------- A finished example ---------- */

	CrossCheck.prototype.replay = function () {
		var self = this, ex = this.example;
		this.run = { final: ex.final, stages: {} };
		this.order.forEach(function (k) { self.run.stages[k] = { status: 'waiting' }; });
		this.build();
		this.ctrl.hidden = true;
		this.order.forEach(function (k) {
			self.run.stages[k] = ex.stages[k];
			self.done(k, ex.stages[k]);
		});
		this.finish();
	};

	/* ---------- Running ---------- */

	CrossCheck.prototype.start = function () {
		var self = this, gen = ++this.gen;
		if (this.aborter) { this.aborter.abort(); }
		this.aborter = window.AbortController ? new window.AbortController() : null;
		clearInterval(this.tick);
		this.run = null;
		this.order.forEach(function (k) { self.setStage(k, 'waiting', 'Waiting'); });
		if (this.btn) { this.btn.disabled = true; this.btn.textContent = 'Cross-check running…'; }
		this.build();
		this.note('Sending ' + plural(this.facts.length, 'report figure', 'report figures') + ' (summary figures, occupation names and research summaries only).');
		this.post('start', { facts: JSON.stringify(this.facts), sig: this.sig, token: this.token }, this.signal())
			.then(function (run) {
				if (gen !== self.gen) { return; }
				self.run = run;
				self.note('Cross-check started. Four passes, one after another.');
				self.step();
			})
			.catch(function (e) {
				if (e.code === 'aiww_cc_signup' && self.form) {
					try { window.localStorage.removeItem(STORE); } catch (x) { /* storage blocked */ }
					self.token = '';
					self.form.hidden = false;
					self.form.querySelector('button').disabled = false;
					if (self.goWrap) { self.goWrap.hidden = true; }
				}
				if (gen !== self.gen || e.name === 'AbortError') { return; }
				self.fail(null, e.message, e.code === 'aiww_cc_signup');
			});
	};

	CrossCheck.prototype.signal = function () { return this.aborter ? this.aborter.signal : undefined; };

	/* Stop the run here and on the server. An unfinished run does not use up the person's free run. */
	CrossCheck.prototype.cancel = function () {
		var self = this, k = this.run && this.run.next;
		this.gen++;
		if (this.aborter) { this.aborter.abort(); }
		clearInterval(this.tick);
		if (this.run && this.run.id) { this.post('cancel', { run: this.run.id }).catch(function () { /* best effort */ }); }
		this.order.forEach(function (kk) {
			var st = self.run && self.run.stages[kk];
			if (!st || st.status !== 'done') { self.setStage(kk, 'waiting', kk === k ? 'Cancelled' : 'Not run'); }
		});
		if (this.now) {
			this.now.innerHTML = '';
			this.now.appendChild(el('strong', null, 'You cancelled the cross-check.'));
			this.now.appendChild(el('p', null, 'Nothing unchecked is shown as final, and a cancelled run does not use up your free cross-check.'));
		}
		this.note('Cancelled.', 'bad');
		this.stopped('Cancelled. Start again whenever you are ready: it will not use up your free cross-check.', true);
	};

	/* Swap Cancel for Start again, with a short message, and bring it into view. */
	CrossCheck.prototype.stopped = function (msg, canRestart) {
		if (this.btn) { this.btn.disabled = false; this.btn.textContent = 'Run the cross-check again'; }
		if (!this.ctrl) { return; }
		this.ctrl.setAttribute('data-state', 'stopped');
		this.ctrlMsg.textContent = msg;
		this.cancelBtn.hidden = true;
		this.againBtn.hidden = !canRestart;
		if (this.ctrl.scrollIntoView) { this.ctrl.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
	};

	CrossCheck.prototype.working = function (k) {
		var self = this, s = this.meta.stages[k], dims = this.meta.dims;
		var claims = this.latestClaims(k);
		this.setStage(k, 'working', 'Working…');
		this.now.innerHTML = '';
		var head = el('div', 'aiww-cc-nowhead');
		head.appendChild(el('span', 'aiww-cc-node aiww-cc-v-' + s.vendor.toLowerCase() + ' aiww-cc-pulse', String(s.n)));
		var who = el('div');
		who.appendChild(el('strong', null, s.vendor + ' is working: ' + s.title));
		who.appendChild(el('div', 'aiww-cc-model', s.model));
		head.appendChild(who);
		this.timer = el('span', 'aiww-cc-timer', '0s');
		head.appendChild(this.timer);
		this.now.appendChild(head);
		this.now.appendChild(el('p', null, s.does));
		var what = el('p', 'aiww-cc-checking');
		what.textContent = k === 'draft'
			? 'Writing claims from ' + plural(this.facts.length, 'report figure', 'report figures') + ', citing the figure behind each one.'
			: 'Checking ' + plural(claims.length, 'claim', 'claims') + ' against ' + plural(this.facts.length, 'report figure', 'report figures') + ' for:';
		this.now.appendChild(what);
		var ul = el('ul', 'aiww-cc-checklist');
		s.checks.forEach(function (d) {
			var li = el('li', 'aiww-cc-pulse-soft', dims[d].label);
			li.title = dims[d].text;
			ul.appendChild(li);
			self.cells[d][k].setAttribute('data-state', 'working');
			self.cells[d][k].textContent = 'checking';
		});
		this.now.appendChild(ul);
		if (claims.length) {
			var sub = el('details', 'aiww-cc-input');
			sub.appendChild(el('summary', null, 'The claims it is checking'));
			sub.appendChild(this.claimList(claims, null, null));
			this.now.appendChild(sub);
		}
		var t0 = Date.now();
		clearInterval(this.tick);
		this.tick = setInterval(function () {
			var n = Math.round((Date.now() - t0) / 1000);
			self.timer.textContent = n + 's';
			self.stageLi(k).querySelector('.aiww-cc-state').textContent = 'Working… ' + n + 's';
		}, 1000);
		this.note(s.vendor + ' (' + s.model + ') started pass ' + s.n + ': ' + s.title.toLowerCase() + '.');
	};

	CrossCheck.prototype.step = function () {
		var self = this, k = this.run.next, gen = this.gen;
		this.progress();
		if (!k) { return this.finish(); }
		this.working(k);
		this.post('step', { run: this.run.id }, this.signal())
			.then(function (run) {
				if (gen !== self.gen) { return; }
				clearInterval(self.tick);
				self.run = run;
				var st = run.stages[k];
				if (st.status === 'failed') { return self.fail(k, st.error); }
				self.done(k, st);
				self.step();
			})
			.catch(function (e) {
				if (gen !== self.gen || e.name === 'AbortError') { return; }
				clearInterval(self.tick);
				self.fail(k, e.message);
			});
	};

	CrossCheck.prototype.progress = function () {
		var self = this, done = this.order.filter(function (k) { return self.run && self.run.stages[k].status === 'done'; }).length;
		this.barFill.style.width = (100 * done / this.order.length) + '%';
		this.bar.setAttribute('aria-label', done + ' of ' + this.order.length + ' passes done');
	};

	CrossCheck.prototype.latestClaims = function (upto) {
		var out = [];
		for (var i = 0; i < this.order.length; i++) {
			var k = this.order[i];
			if (k === upto) { break; }
			var s = this.run && this.run.stages[k];
			if (s && s.output && s.output.claims) { out = s.output.claims; }
		}
		return out;
	};

	/* ---------- A pass has finished ---------- */

	CrossCheck.prototype.done = function (k, st) {
		var self = this, s = this.meta.stages[k], out = st.output, v = st.verify;
		var aiByDim = {};
		Object.keys(this.meta.dims).forEach(function (d) { aiByDim[d] = 0; });
		(out.checks || []).forEach(function (c) {
			(c.issues || []).forEach(function (i) { aiByDim[i.dimension] = (aiByDim[i.dimension] || 0) + 1; });
		});
		var reviewed = !!out.checks;
		var last = k === this.order[this.order.length - 1];
		var fixed = v.claims.reduce(function (n, c) { return n + ((c.repairs || []).length ? 1 : 0); }, 0);
		Object.keys(this.meta.dims).forEach(function (d) {
			var cell = self.cells[d][k], ai = aiByDim[d], code = v.dims[d] || 0;
			var applies = s.checks.indexOf(d) >= 0;
			var rep = d === 'numbers' ? fixed : 0;
			cell.innerHTML = '';
			if (!applies && !code) {
				cell.setAttribute('data-state', 'na');
				cell.textContent = '—';
				cell.title = self.meta.dims[d].label + ': not part of the drafting pass; the checkers do this.';
				return;
			}
			cell.setAttribute('data-state', code && last ? 'bad' : (ai || code || rep ? 'warn' : 'ok'));
			if (reviewed) { cell.appendChild(el('span', null, 'AI ' + (ai ? ai + ' found' : '✓'))); }
			cell.appendChild(el('span', null, 'Code ' + (code ? (last ? code + ' blocked' : code + ' flagged') : (rep ? rep + ' fixed' : '✓'))));
			cell.setAttribute('role', 'button');
			cell.tabIndex = 0;
			cell.title = self.cellSummary(d, k);
			var open = function () { self.showCell(d, k); };
			cell.onclick = open;
			cell.onkeydown = function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(); } };
		});
		this.renderDoc(k);
		this.logChecks(k);

		var issues = (out.checks || []).reduce(function (n, c) { return n + (c.issues || []).length; }, 0);
		var summary = plural(out.claims.length, 'claim', 'claims');
		if (reviewed) { summary += ', ' + plural(issues, 'issue', 'issues') + ' raised'; }
		if (k === 'final') { summary += ', ' + plural((out.resolutions || []).length, 'issue', 'issues') + ' resolved'; }
		this.setStage(k, 'done', this.example ? 'Example · ' + summary : 'Done in ' + st.seconds + 's · ' + summary + (st.cost ? ' · ' + money(st.cost) : ''));

		this.note(st.vendor + ' finished pass ' + s.n + (this.example ? '' : ' in ' + st.seconds + 's') + ': ' + summary + '.', 'ok');
		if (reviewed) {
			(out.checks || []).forEach(function (c) {
				(c.issues || []).forEach(function (i) {
					self.note(st.vendor + ' · ' + c.claim_id + ' · ' + (self.meta.dims[i.dimension] ? self.meta.dims[i.dimension].label : i.dimension) + ': ' + i.note, 'warn');
				});
			});
			(out.assumptions || []).forEach(function (a) {
				self.note(st.vendor + ' tested an assumption in ' + a.claim_id + ': "' + a.assumption + '" → ' + (ASSUMPTION[a.status] || a.status) + '.', a.status === 'supported' ? null : 'warn');
			});
		}
		this.note('Code check after pass ' + s.n + ': ' + plural(v.numbers, 'number', 'numbers') + ' traced to the report, ' + v.passed + ' of ' + (v.passed + v.failed) + ' claims passed' + (v.caveat ? ', job-loss caveat present.' : ', no job-loss caveat yet.'), (v.failed || !v.caveat) ? (last ? 'bad' : 'warn') : 'ok');
		v.claims.forEach(function (c) {
			c.issues.forEach(function (i) { self.note('Code · ' + c.id + ': ' + i.note + (last ? ' Blocked.' : ' Sent to the next pass to fix.'), last ? 'bad' : 'warn'); });
			(c.repairs || []).forEach(function (r) { self.note('Code · ' + c.id + ': ' + r); });
		});
		this.details.appendChild(this.stageDetail(k, st));
		this.progress();
	};

	/* ---------- What happened, cell by cell ---------- */

	CrossCheck.prototype.idx = function (k) { return this.order.indexOf(k); };
	CrossCheck.prototype.out = function (k) { var s = this.run && this.run.stages[k]; return s && s.status === 'done' ? s.output : null; };
	CrossCheck.prototype.claimIn = function (k, id) {
		var o = this.out(k);
		return o ? (o.claims || []).filter(function (c) { return c.id === id; })[0] || null : null;
	};
	CrossCheck.prototype.vendorOf = function (k) { return this.meta.stages[k].vendor + ' (pass ' + this.meta.stages[k].n + ')'; };

	/* What became of a claim that the code check flagged after pass k. */
	CrossCheck.prototype.codeOutcome = function (k, id) {
		var i = this.idx(k);
		if (i === this.order.length - 1) { return 'Blocked: left out of the final commentary.'; }
		for (var j = i + 1; j < this.order.length; j++) {
			var kk = this.order[j], st = this.run.stages[kk];
			if (st.status !== 'done') { return 'Sent to ' + this.vendorOf(kk) + ' to fix.'; }
			var c = this.claimIn(kk, id);
			if (!c) { return 'Removed by ' + this.vendorOf(kk) + '.'; }
			var v = (st.verify.claims || []).filter(function (x) { return x.id === id; })[0];
			if (v && v.ok) { return 'Fixed by ' + this.vendorOf(kk) + '; passed the code check after it.'; }
		}
		return 'Still failing at the end: blocked from the final commentary.';
	};

	/* What a reviewer did with a claim it raised an issue about: compare the claim it was given with its revision. */
	CrossCheck.prototype.aiOutcome = function (k, id) {
		var before = (this.latestClaims(k) || []).filter(function (c) { return c.id === id; })[0];
		var after = this.claimIn(k, id);
		if (!after) { return 'Removed by ' + this.vendorOf(k) + '.'; }
		if (before && before.text !== after.text) { return 'Rewritten by ' + this.vendorOf(k) + ' in the same pass.'; }
		return 'Kept as it was; passed on for the next pass to weigh.';
	};

	CrossCheck.prototype.cellItems = function (d, k) {
		var self = this, st = this.run.stages[k], out = st.output, items = [];
		(out.checks || []).forEach(function (c) {
			(c.issues || []).forEach(function (i) {
				if (i.dimension === d) { items.push({ by: st.vendor, claim: c.claim_id, found: i.note, then: self.aiOutcome(k, c.claim_id), reviewed: true }); }
			});
		});
		(st.verify.claims || []).forEach(function (c) {
			c.issues.forEach(function (i) {
				if (i.dimension === d) { items.push({ by: 'Code', claim: c.id, found: i.note, then: self.codeOutcome(k, c.id) }); }
			});
			if (d === 'numbers') {
				(c.repairs || []).forEach(function (r) { items.push({ by: 'Code', claim: c.id, found: r, then: 'Fixed by code: the figure exists, so only the citation was wrong.' }); });
			}
		});
		if (d === 'caveats' && !st.verify.caveat) {
			items.push({ by: 'Code', claim: '—', found: 'No claim says that exposure is potential, not a prediction of job losses.', then: this.idx(k) === this.order.length - 1 ? 'Shown with the fixed caveat on the page instead.' : 'Sent to the next pass to add.' });
		}
		return items;
	};

	CrossCheck.prototype.cellSummary = function (d, k) {
		var items = this.cellItems(d, k), dim = this.meta.dims[d], s = this.meta.stages[k];
		var head = dim.label + ', pass ' + s.n + ' (' + s.vendor + '): ';
		if (!items.length) { return head + 'checked, nothing found. ' + dim.text; }
		return head + items.map(function (x) { return x.by + ' on ' + x.claim + ': ' + x.found + ' → ' + x.then; }).join(' | ');
	};

	CrossCheck.prototype.showCell = function (d, k) {
		var self = this, items = this.cellItems(d, k), dim = this.meta.dims[d], s = this.meta.stages[k], box = this.cellInfo;
		Object.keys(this.cells).forEach(function (dd) { self.order.forEach(function (kk) { self.cells[dd][kk].classList.remove('is-open'); }); });
		this.cells[d][k].classList.add('is-open');
		box.innerHTML = '';
		box.hidden = false;
		var head = el('div', 'aiww-cc-cellhead');
		head.appendChild(el('strong', null, dim.label + ' · pass ' + s.n + ', ' + s.vendor));
		var x = el('button', 'aiww-linkbtn', 'Close');
		x.type = 'button';
		x.onclick = function () { box.hidden = true; self.cells[d][k].classList.remove('is-open'); };
		head.appendChild(x);
		box.appendChild(head);
		box.appendChild(el('p', 'aiww-note', 'What this check looks for: ' + dim.text));
		if (!items.length) {
			box.appendChild(el('p', null, this.out(k).checks ? s.vendor + ' and the code check found nothing here.' : 'The code check found nothing here in ' + s.vendor + '\'s draft.'));
			return;
		}
		var ol = el('ol', 'aiww-cc-cellitems');
		items.forEach(function (it) {
			var li = el('li');
			var top = el('div', 'aiww-cc-claimtop');
			top.appendChild(el('span', 'aiww-tag', it.by));
			top.appendChild(el('span', 'aiww-cc-id', it.claim));
			li.appendChild(top);
			var given = (self.latestClaims(k) || []).filter(function (z) { return z.id === it.claim; })[0];
			var now = self.claimIn(k, it.claim);
			var c = it.reviewed ? given || now : now || given;
			if (c) { li.appendChild(el('p', 'aiww-cc-quote', (it.reviewed ? 'Claim as ' + s.vendor + ' received it: ' : '') + c.text)); }
			if (it.reviewed && given && now && given.text !== now.text) {
				var nr = el('div', 'aiww-cc-nowreads');
				nr.appendChild(el('strong', null, 'Now reads (changes marked): '));
				nr.appendChild(diffNode(given.text, now.text));
				li.appendChild(nr);
			}
			var f = el('p'); f.appendChild(el('strong', null, 'Found: ')); f.appendChild(document.createTextNode(it.found)); li.appendChild(f);
			var t = el('p'); t.appendChild(el('strong', null, 'What happened: ')); t.appendChild(document.createTextNode(it.then)); li.appendChild(t);
			ol.appendChild(li);
		});
		box.appendChild(ol);
	};

	/* Add this pass's checks to the full list, and refresh the outcomes of earlier ones. */
	CrossCheck.prototype.logChecks = function (upto) {
		var self = this, t = this.fullTable;
		while (t.rows.length > 1) { t.deleteRow(1); }
		this.order.forEach(function (k) {
			if (!self.out(k)) { return; }
			Object.keys(self.meta.dims).forEach(function (d) {
				self.cellItems(d, k).forEach(function (it) {
					var tr = el('tr');
					[String(self.meta.stages[k].n), it.by === 'Code' ? 'Code' : it.by, it.claim, self.meta.dims[d].label, it.found, it.then].forEach(function (v) { tr.appendChild(el('td', null, v)); });
					t.appendChild(tr);
				});
			});
		});
		this.full.querySelector('summary').textContent = 'Every check made, in one list (' + plural(t.rows.length - 1, 'finding', 'findings') + ' so far)';
	};

	/* The commentary as it stands after pass k, with what this pass changed. */
	CrossCheck.prototype.renderDoc = function (k) {
		var self = this, s = this.meta.stages[k], now = this.out(k).claims, prev = this.idx(k) ? this.latestClaims(k) : null;
		var v = this.run.stages[k].verify, last = this.idx(k) === this.order.length - 1;
		var byV = {};
		(v.claims || []).forEach(function (c) { byV[c.id] = c; });
		this.docBody.innerHTML = '';
		var ver = el('p', 'aiww-cc-version');
		ver.appendChild(el('span', 'aiww-cc-dot aiww-cc-v-' + s.vendor.toLowerCase(), String(s.n)));
		ver.appendChild(document.createTextNode(' ' + (prev ? 'After pass ' + s.n + ': ' + s.vendor + ', ' + s.title.toLowerCase() : 'First draft by ' + s.vendor)));
		this.docBody.appendChild(ver);
		var counts = { New: 0, Rewritten: 0, Unchanged: 0 }, gone = [];
		var ol = el('ol', 'aiww-cc-claims');
		var before = {};
		(prev || []).forEach(function (c) { before[c.id] = c; });
		now.forEach(function (c) {
			var b = before[c.id], change = !prev ? '' : (!b ? 'New' : (b.text !== c.text ? 'Rewritten' : 'Unchanged'));
			if (change) { counts[change]++; }
			var li = el('li', 'aiww-cc-claim aiww-cc-k-' + c.kind + (change ? ' is-' + change.toLowerCase() : ''));
			var top = el('div', 'aiww-cc-claimtop');
			top.appendChild(el('span', 'aiww-cc-id', c.id));
			top.appendChild(el('span', 'aiww-tag', KIND[c.kind] || c.kind));
			if (change) { top.appendChild(el('span', 'aiww-cc-change aiww-cc-change-' + change.toLowerCase(), change === 'New' ? 'Added by ' + s.vendor : (change === 'Rewritten' ? 'Rewritten by ' + s.vendor : 'Unchanged'))); }
			var vr = byV[c.id];
			if (vr) {
				top.appendChild(el('span', 'aiww-cc-code ' + (vr.ok ? 'is-ok' : (last ? 'is-bad' : 'is-warn')), vr.ok ? 'Code check passed' : (last ? 'Blocked by code' : 'Flagged by code: sent on to fix')));
			}
			li.appendChild(top);
			li.appendChild(change === 'Rewritten' ? diffNode(b.text, c.text) : el('p', null, c.text));
			li.appendChild(self.chips(c.sources));
			ol.appendChild(li);
		});
		(prev || []).forEach(function (c) {
			if (!now.some(function (x) { return x.id === c.id; })) {
				gone.push(c);
				var li = el('li', 'aiww-cc-claim is-removed');
				var top = el('div', 'aiww-cc-claimtop');
				top.appendChild(el('span', 'aiww-cc-id', c.id));
				top.appendChild(el('span', 'aiww-cc-change aiww-cc-change-removed', 'Removed by ' + s.vendor));
				li.appendChild(top);
				li.appendChild(el('p', null, c.text));
				ol.appendChild(li);
			}
		});
		if (prev) {
			this.docBody.appendChild(el('p', 'aiww-cc-changes', s.vendor + ' changed ' + plural(counts.Rewritten, 'claim', 'claims') + ', added ' + counts.New + ', removed ' + gone.length + ' and left ' + counts.Unchanged + ' unchanged. Deleted words are struck through; new words are highlighted.'));
		}
		this.docBody.appendChild(ol);
	};

	/* Before and after: the first draft against the final commentary, claim by claim. */
	CrossCheck.prototype.beforeAfter = function () {
		var self = this, first = this.out(this.order[0]).claims, fin = this.out(this.order[this.order.length - 1]).claims;
		var f = this.run.final, blocked = {};
		(f.blocked || []).forEach(function (c) { blocked[c.id] = true; });
		var d = el('details', 'aiww-cc-ba');
		d.open = true;
		d.appendChild(el('summary', null, 'Before and after: the first draft against the final commentary'));
		var t = el('table', 'aiww-table aiww-cc-batable');
		var hr = el('tr');
		['Claim', 'First draft (' + this.meta.stages[this.order[0]].vendor + ')', 'Final, with the changes marked', 'Result'].forEach(function (h) { hr.appendChild(el('th', null, h)); });
		t.appendChild(hr);
		var ids = [];
		first.concat(fin).forEach(function (c) { if (ids.indexOf(c.id) < 0) { ids.push(c.id); } });
		ids.forEach(function (id) {
			var a = first.filter(function (c) { return c.id === id; })[0], b = fin.filter(function (c) { return c.id === id; })[0];
			var tr = el('tr');
			tr.appendChild(el('td', 'aiww-cc-id', id));
			tr.appendChild(el('td', null, a ? a.text : '(not in the draft)'));
			var td = el('td');
			if (b && a) { td.appendChild(diffNode(a.text, b.text)); } else { td.textContent = b ? b.text : '(removed)'; }
			tr.appendChild(td);
			tr.appendChild(el('td', null, !b ? 'Removed' : (blocked[id] ? 'Blocked by code' : (!a ? 'Added' : (a.text === b.text ? 'Kept as drafted' : 'Revised')))));
			t.appendChild(tr);
		});
		d.appendChild(t);
		return d;
	};

	/* ---------- Rendering claims and passes ---------- */

	CrossCheck.prototype.chips = function (ids) {
		var self = this, span = el('span', 'aiww-cc-chips');
		(ids || []).forEach(function (id) {
			var f = self.byId[id];
			var c = el('span', 'aiww-cc-chip' + (f ? '' : ' aiww-cc-chip-bad'), id);
			c.title = f ? f.label + ': ' + f.value : 'Not a report figure';
			span.appendChild(c);
		});
		return span;
	};

	CrossCheck.prototype.claimList = function (claims, checks, verify, prev) {
		var self = this, ol = el('ol', 'aiww-cc-claims');
		var byCheck = {}, byVerify = {}, before = {};
		(checks || []).forEach(function (c) { byCheck[c.claim_id] = c; });
		((verify && verify.claims) || []).forEach(function (c) { byVerify[c.id] = c; });
		(prev || []).forEach(function (c) { before[c.id] = c; });
		claims.forEach(function (c) {
			var li = el('li', 'aiww-cc-claim aiww-cc-k-' + c.kind);
			var top = el('div', 'aiww-cc-claimtop');
			top.appendChild(el('span', 'aiww-cc-id', c.id));
			top.appendChild(el('span', 'aiww-tag', KIND[c.kind] || c.kind));
			if (prev) {
				var b = before[c.id];
				var change = !b ? 'New' : (b.text !== c.text ? 'Rewritten' : 'Unchanged');
				top.appendChild(el('span', 'aiww-cc-change aiww-cc-change-' + change.toLowerCase(), change));
			}
			var vr = byVerify[c.id];
			if (vr) { top.appendChild(el('span', 'aiww-cc-code ' + (vr.ok ? 'is-ok' : 'is-bad'), vr.ok ? 'Code check passed' : 'Flagged by code')); }
			li.appendChild(top);
			li.appendChild(el('p', null, c.text));
			li.appendChild(self.chips(c.sources));
			if (vr && !vr.ok) {
				var ul = el('ul', 'aiww-cc-issues is-bad');
				vr.issues.forEach(function (i) { ul.appendChild(el('li', null, 'Code: ' + i.note)); });
				li.appendChild(ul);
			}
			ol.appendChild(li);
		});
		// Show what each reviewer said, against the claim it reviewed (ids from the claims it was given).
		return ol;
	};

	CrossCheck.prototype.reviewList = function (checks, given) {
		var self = this, ol = el('ol', 'aiww-cc-claims');
		var byId = {};
		(given || []).forEach(function (c) { byId[c.id] = c; });
		checks.forEach(function (c) {
			var li = el('li', 'aiww-cc-claim');
			var top = el('div', 'aiww-cc-claimtop');
			top.appendChild(el('span', 'aiww-cc-id', c.claim_id));
			top.appendChild(el('span', 'aiww-cc-verdict aiww-cc-verdict-' + (c.verdict === 'supported' ? 'ok' : 'warn'), VERDICT[c.verdict] || c.verdict));
			li.appendChild(top);
			if (byId[c.claim_id]) { li.appendChild(el('p', 'aiww-cc-quote', byId[c.claim_id].text)); }
			if (c.issues && c.issues.length) {
				var ul = el('ul', 'aiww-cc-issues');
				c.issues.forEach(function (i) {
					var x = el('li');
					x.appendChild(el('strong', null, (self.meta.dims[i.dimension] ? self.meta.dims[i.dimension].label : i.dimension) + ': '));
					x.appendChild(document.createTextNode(i.note));
					ul.appendChild(x);
				});
				li.appendChild(ul);
			}
			ol.appendChild(li);
		});
		return ol;
	};

	CrossCheck.prototype.stageDetail = function (k, st) {
		var s = this.meta.stages[k], out = st.output;
		var d = el('details', 'aiww-cc-pass');
		var sum = el('summary');
		sum.appendChild(el('span', 'aiww-cc-dot aiww-cc-v-' + st.vendor.toLowerCase(), String(s.n)));
		sum.appendChild(document.createTextNode(' Pass ' + s.n + ': ' + st.vendor + ', ' + s.title.toLowerCase()));
		d.appendChild(sum);
		d.appendChild(el('p', 'aiww-cc-model', this.example ? 'Illustrative wording. In a real run ' + st.vendor + ' does this pass.' : 'Answered by ' + st.model + ' in ' + st.seconds + 's' + (st.cost ? ', ' + money(st.cost) : '')));
		var prev = this.latestClaims(k);
		if (out.checks) {
			d.appendChild(el('h5', null, 'What ' + st.vendor + ' found, claim by claim'));
			d.appendChild(this.reviewList(out.checks, prev));
		}
		if (out.assumptions && out.assumptions.length) {
			d.appendChild(el('h5', null, 'Assumptions tested'));
			var t = el('table', 'aiww-table aiww-cc-assume');
			var hr = el('tr');
			['Claim', 'Assumption', 'Result', 'How it was tested'].forEach(function (h) { hr.appendChild(el('th', null, h)); });
			t.appendChild(hr);
			out.assumptions.forEach(function (a) {
				var tr = el('tr');
				tr.appendChild(el('td', null, a.claim_id));
				tr.appendChild(el('td', null, a.assumption));
				tr.appendChild(el('td', 'aiww-cc-as-' + a.status, ASSUMPTION[a.status] || a.status));
				tr.appendChild(el('td', null, a.test));
				t.appendChild(tr);
			});
			d.appendChild(t);
		}
		if (out.missing && out.missing.length) {
			d.appendChild(el('h5', null, 'Left out (underreach)'));
			var ul = el('ul');
			var self = this;
			out.missing.forEach(function (m) {
				var li = el('li');
				li.appendChild(self.chips([m.fact_id]));
				li.appendChild(document.createTextNode(' ' + m.why));
				ul.appendChild(li);
			});
			d.appendChild(ul);
		}
		if (out.recommendations && out.recommendations.length) {
			d.appendChild(el('h5', null, 'Recommendations passed to the next pass'));
			var ol = el('ol');
			out.recommendations.forEach(function (r) { ol.appendChild(el('li', null, r)); });
			d.appendChild(ol);
		}
		if (out.resolutions && out.resolutions.length) {
			d.appendChild(el('h5', null, 'How each issue was resolved'));
			var rt = el('table', 'aiww-table');
			var rh = el('tr');
			['Claim', 'Issue', 'Action', 'Why'].forEach(function (h) { rh.appendChild(el('th', null, h)); });
			rt.appendChild(rh);
			out.resolutions.forEach(function (r) {
				var tr = el('tr');
				tr.appendChild(el('td', null, r.claim_id));
				tr.appendChild(el('td', null, r.issue));
				tr.appendChild(el('td', 'aiww-cc-act-' + r.action, ACTION[r.action] || r.action));
				tr.appendChild(el('td', null, r.reason));
				rt.appendChild(tr);
			});
			d.appendChild(rt);
		}
		d.appendChild(el('h5', null, k === 'draft' ? 'Claims drafted, with the code check' : 'Claims after this pass, with the code check'));
		d.appendChild(this.claimList(out.claims, null, st.verify, k === 'draft' ? null : prev));
		return d;
	};

	/* ---------- Finish ---------- */

	CrossCheck.prototype.finish = function () {
		var self = this, f = this.run.final;
		this.now.innerHTML = '';
		this.now.appendChild(el('strong', null, 'All four passes are done.'));
		var h4 = this.doc.querySelector('h4');
		if (h4) { h4.textContent = 'Tracked changes: what the final pass changed'; }
		var dn = this.doc.querySelector('.aiww-note');
		if (dn) { dn.textContent = 'The clean final commentary is at the top of this section. This is the record of the last revision, with every change marked; the table below compares the first draft with the final.'; }
		if (this.btn) { this.btn.textContent = 'Cross-check complete'; }
		if (this.ctrl) { this.ctrl.hidden = true; }
		if (!f) { return; }
		this.note('Final commentary: ' + plural(f.claims.length, 'claim', 'claims') + ' published, ' + plural(f.blocked.length, 'claim', 'claims') + ' blocked by the code check.', f.blocked.length ? 'bad' : 'ok');
		var r = this.result;
		r.innerHTML = '';
		var head = el('div', 'aiww-cc-resulthead');
		head.appendChild(el('h4', null, 'Commentary (final, cross-checked)'));
		var badge = el('span', 'aiww-cc-badge');
		badge.textContent = (this.example ? 'Illustrative example · ' : 'AI-drafted, AI-checked twice, AI-finalised · ') + plural(f.issues, 'issue', 'issues') + ' raised · ' + plural(f.checked, 'number', 'numbers') + ' traced by code' + (this.example ? '' : ' · not reviewed by a person');
		head.appendChild(badge);
		r.appendChild(head);
		var trail = el('p', 'aiww-cc-trail');
		this.order.forEach(function (k, i) {
			var st = self.run.stages[k];
			if (i) { trail.appendChild(el('span', 'aiww-cc-arrow', '→')); }
			var x = el('span', 'aiww-cc-trailstep');
			x.appendChild(el('span', 'aiww-cc-dot aiww-cc-v-' + st.vendor.toLowerCase(), String(i + 1)));
			x.appendChild(document.createTextNode(' ' + st.vendor + ' · ' + self.meta.stages[k].title));
			trail.appendChild(x);
		});
		r.appendChild(trail);
		r.appendChild(this.cleanList(f.claims));
		if (f.summary) {
			var p = el('p', 'aiww-cc-summary');
			p.appendChild(el('strong', null, 'How far to rely on this: '));
			p.appendChild(document.createTextNode(f.summary));
			r.appendChild(p);
		}
		if (f.blocked.length) {
			var b = el('details', 'aiww-cc-blocked');
			b.appendChild(el('summary', null, plural(f.blocked.length, 'claim', 'claims') + ' blocked by the code check (not part of the commentary)'));
			var ol = el('ol', 'aiww-cc-claims');
			f.blocked.forEach(function (c) {
				var li = el('li', 'aiww-cc-claim');
				li.appendChild(el('p', null, c.text));
				var ul = el('ul', 'aiww-cc-issues is-bad');
				c.issues.forEach(function (i) { ul.appendChild(el('li', null, i.note)); });
				li.appendChild(ul);
				ol.appendChild(li);
			});
			b.appendChild(ol);
			r.appendChild(b);
		}
		// The record of how it was checked stays below the clean result.
		this.details.parentNode.insertBefore(this.beforeAfter(), this.details);
		this.details.parentNode.insertBefore(this.appendix(f.claims), this.details);
		if (this.meta.note) { r.appendChild(el('p', 'aiww-cc-consensus', this.meta.note)); }
		if (this.meta.caveat) {
			var cv = el('p', 'aiww-cc-caveat');
			var cut = this.meta.caveat.indexOf('. ') + 1;
			cv.appendChild(el('strong', null, this.meta.caveat.slice(0, cut)));
			cv.appendChild(document.createTextNode(this.meta.caveat.slice(cut)));
			r.appendChild(cv);
		}
		var foot = el('p', 'aiww-note', this.example ? '' : 'Total model cost ' + money(f.cost) + '. ');
		foot.insertBefore(el('span', 'aiww-noprint', 'Hover over a figure id to see the report figure behind it. '), foot.firstChild);
		if (this.meta.report && !this.example) {
			var rep = el('a', null, 'Report a problem with this commentary');
			rep.href = this.meta.report;
			foot.appendChild(rep);
		}
		r.appendChild(foot);
		var dl = el('button', 'aiww-linkbtn', 'Download the full audit trail (JSON)');
		dl.type = 'button';
		dl.addEventListener('click', function () {
			var blob = new Blob([JSON.stringify({ illustrative_example: self.example ? true : undefined, facts: self.facts, run: self.run, downloaded: new Date().toISOString() }, null, 2)], { type: 'application/json' });
			var a = document.createElement('a');
			a.href = URL.createObjectURL(blob);
			a.download = 'workforce-crosscheck-audit.json';
			document.body.appendChild(a);
			a.click();
			a.remove();
		});
		r.appendChild(dl);
		// The clean result goes to the top of the panel; everything that follows is the record of how it was checked.
		var headEl = this.root.querySelector('.aiww-panel-head');
		headEl.parentNode.insertBefore(r, (this.root.querySelector('.aiww-ex-label') || headEl).nextSibling);
		// The intro, caveat and note above the passes are now in the result: hide the copies.
		Array.prototype.forEach.call(this.root.children, function (n) {
			if (n !== r && n !== headEl && n.tagName === 'P' && !n.classList.contains('aiww-cc-gowrap') && !n.classList.contains('aiww-note')) { n.hidden = true; }
		});
		var rec = el('h4', 'aiww-cc-recordhead', 'How this commentary was checked: the full record');
		r.parentNode.insertBefore(rec, r.nextSibling);
		if (!this.example) { r.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
	};

	/* The final commentary as plain text: no change marks, no check labels; figure ids kept small for tracing. */
	CrossCheck.prototype.cleanList = function (claims) {
		var self = this, groups = [['finding', 'What the figures show'], ['implication', 'What it may mean'], ['caveat', 'Keep in mind']];
		var wrap = el('div', 'aiww-cc-clean');
		groups.forEach(function (g) {
			var cs = claims.filter(function (c) { return (c.kind || 'finding') === g[0]; });
			if (!cs.length) { return; }
			wrap.appendChild(el('h5', null, g[1]));
			var ul = el('ul');
			cs.forEach(function (c) {
				var li = el('li', null, c.text + ' ');
				li.appendChild(self.chips(c.sources));
				ul.appendChild(li);
			});
			wrap.appendChild(ul);
		});
		return wrap;
	};

	/* Every figure the final claims cite, with its id, so each claim can be traced in print too. */
	CrossCheck.prototype.appendix = function (claims) {
		var self = this, ids = [];
		claims.forEach(function (c) { (c.sources || []).forEach(function (id) { if (self.byId[id] && ids.indexOf(id) < 0) { ids.push(id); } }); });
		ids.sort(function (a, b) { return +a.slice(1) - +b.slice(1); });
		var d = el('details', 'aiww-cc-appendix');
		d.appendChild(el('summary', null, 'Evidence: the ' + plural(ids.length, 'report figure', 'report figures') + ' these claims cite'));
		var t = el('table', 'aiww-table');
		var hr = el('tr');
		['Id', 'Figure', 'Value (computed in code)'].forEach(function (h) { hr.appendChild(el('th', null, h)); });
		t.appendChild(hr);
		ids.forEach(function (id) {
			var tr = el('tr');
			tr.appendChild(el('td', 'aiww-cc-id', id));
			tr.appendChild(el('td', null, self.byId[id].label));
			tr.appendChild(el('td', null, self.byId[id].value));
			t.appendChild(tr);
		});
		d.appendChild(t);
		return d;
	};

	CrossCheck.prototype.fail = function (k, msg, signup) {
		if (k) { this.setStage(k, 'failed', 'Failed: ' + msg); }
		if (this.log) { this.note((k ? 'Pass stopped: ' : '') + msg, 'bad'); }
		if (this.now) {
			this.now.innerHTML = '';
			this.now.appendChild(el('strong', null, 'The cross-check stopped.'));
			this.now.appendChild(el('p', null, msg + ' Nothing unchecked is shown as final.'));
		}
		var more = /free cross-check/.test(msg) ? '' : ' Start again to rerun all four passes; a run that does not finish does not use up your free cross-check.';
		this.stopped(signup ? msg : 'The cross-check stopped: ' + msg + more, !signup);
	};

	function boot() {
		Array.prototype.forEach.call(document.querySelectorAll('.aiww-cc[data-facts]'), function (n) {
			if (!n.aiwwCc) { n.aiwwCc = new CrossCheck(n); }
		});
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
	window.AIWWCrossCheck = CrossCheck;
}());
