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
		this.form = root.querySelector('.aiww-cc-signup');
		this.goWrap = root.querySelector('.aiww-cc-gowrap');
		this.admin = root.getAttribute('data-admin') === '1';
		this.token = '';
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

	CrossCheck.prototype.post = function (path, body) {
		var headers = { 'Content-Type': 'application/json' };
		if (this.nonce) { headers['X-WP-Nonce'] = this.nonce; }
		return fetch(this.api + path, { method: 'POST', credentials: 'same-origin', headers: headers, body: JSON.stringify(body) })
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
		// Progress bar across the four passes.
		this.bar = el('div', 'aiww-cc-bar');
		this.barFill = el('span');
		this.bar.appendChild(this.barFill);
		this.live.appendChild(this.bar);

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
		wrap.appendChild(el('p', 'aiww-note', 'Each cell shows what the AI pass raised and what the code check found after it. Green: nothing found. Amber: the AI raised issues to fix. Red: the code check failed a claim.'));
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
		this.result = el('div', 'aiww-cc-result');
		this.live.appendChild(this.result);
	};

	CrossCheck.prototype.note = function (text, tone) {
		var li = el('li', tone ? 'aiww-cc-' + tone : null);
		li.appendChild(el('time', null, clock()));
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

	/* ---------- Running ---------- */

	CrossCheck.prototype.start = function () {
		var self = this;
		this.btn.disabled = true;
		this.btn.textContent = 'Cross-check running…';
		this.build();
		this.note('Sending ' + plural(this.facts.length, 'report figure', 'report figures') + ' (summary figures, occupation names and research summaries only).');
		this.post('start', { facts: JSON.stringify(this.facts), sig: this.sig, token: this.token })
			.then(function (run) {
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
				self.fail(null, e.message);
			});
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
		var self = this, k = this.run.next;
		this.progress();
		if (!k) { return this.finish(); }
		this.working(k);
		this.post('step', { run: this.run.id })
			.then(function (run) {
				clearInterval(self.tick);
				self.run = run;
				var st = run.stages[k];
				if (st.status === 'failed') { return self.fail(k, st.error); }
				self.done(k, st);
				self.step();
			})
			.catch(function (e) { clearInterval(self.tick); self.fail(k, e.message); });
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
		Object.keys(this.meta.dims).forEach(function (d) {
			var cell = self.cells[d][k], ai = aiByDim[d], code = v.dims[d] || 0;
			var applies = s.checks.indexOf(d) >= 0;
			cell.innerHTML = '';
			if (!applies && !code) {
				cell.setAttribute('data-state', 'na');
				cell.textContent = '—';
				return;
			}
			cell.setAttribute('data-state', code ? 'bad' : (ai ? 'warn' : 'ok'));
			if (reviewed) { cell.appendChild(el('span', null, 'AI ' + (ai ? ai + ' found' : '✓'))); }
			cell.appendChild(el('span', null, 'Code ' + (code ? code + ' failed' : '✓')));
		});

		var issues = (out.checks || []).reduce(function (n, c) { return n + (c.issues || []).length; }, 0);
		var summary = plural(out.claims.length, 'claim', 'claims');
		if (reviewed) { summary += ', ' + plural(issues, 'issue', 'issues') + ' raised'; }
		if (k === 'final') { summary += ', ' + plural((out.resolutions || []).length, 'issue', 'issues') + ' resolved'; }
		this.setStage(k, 'done', 'Done in ' + st.seconds + 's · ' + summary + (st.cost ? ' · ' + money(st.cost) : ''));

		this.note(st.vendor + ' finished pass ' + s.n + ' in ' + st.seconds + 's: ' + summary + '.', 'ok');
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
		this.note('Code check after pass ' + s.n + ': ' + plural(v.numbers, 'number', 'numbers') + ' traced to the report, ' + v.passed + ' of ' + (v.passed + v.failed) + ' claims passed' + (v.caveat ? ', job-loss caveat present.' : ', no job-loss caveat yet.'), v.failed || !v.caveat ? 'bad' : 'ok');
		v.claims.forEach(function (c) {
			c.issues.forEach(function (i) { self.note('Code · ' + c.id + ': ' + i.note, 'bad'); });
		});
		this.details.appendChild(this.stageDetail(k, st));
		this.progress();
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
			if (vr) { top.appendChild(el('span', 'aiww-cc-code ' + (vr.ok ? 'is-ok' : 'is-bad'), vr.ok ? 'Code check passed' : 'Code check failed')); }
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
		d.appendChild(el('p', 'aiww-cc-model', 'Answered by ' + st.model + ' in ' + st.seconds + 's' + (st.cost ? ', ' + money(st.cost) : '')));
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
		this.btn.textContent = 'Cross-check complete';
		if (!f) { return; }
		this.note('Final commentary: ' + plural(f.claims.length, 'claim', 'claims') + ' published, ' + plural(f.blocked.length, 'claim', 'claims') + ' blocked by the code check.', f.blocked.length ? 'bad' : 'ok');
		var r = this.result;
		r.innerHTML = '';
		var head = el('div', 'aiww-cc-resulthead');
		head.appendChild(el('h4', null, 'Cross-checked commentary'));
		var badge = el('span', 'aiww-cc-badge');
		badge.textContent = 'AI-drafted, AI-checked twice, AI-finalised · ' + plural(f.issues, 'issue', 'issues') + ' raised · ' + plural(f.checked, 'number', 'numbers') + ' traced by code · not reviewed by a person';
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
		if (this.meta.note) { r.appendChild(el('p', 'aiww-cc-consensus', this.meta.note)); }
		r.appendChild(this.claimList(f.claims, null, null));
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
		r.appendChild(this.appendix(f.claims));
		if (this.meta.caveat) {
			var cv = el('p', 'aiww-cc-caveat');
			var cut = this.meta.caveat.indexOf('. ') + 1;
			cv.appendChild(el('strong', null, this.meta.caveat.slice(0, cut)));
			cv.appendChild(document.createTextNode(this.meta.caveat.slice(cut)));
			r.appendChild(cv);
		}
		var foot = el('p', 'aiww-note', 'Hover over a figure id to see the report figure behind it. Total model cost ' + money(f.cost) + '. ');
		if (this.meta.report) {
			var rep = el('a', null, 'Report a problem with this commentary');
			rep.href = this.meta.report;
			foot.appendChild(rep);
		}
		r.appendChild(foot);
		var dl = el('button', 'aiww-linkbtn', 'Download the full audit trail (JSON)');
		dl.type = 'button';
		dl.addEventListener('click', function () {
			var blob = new Blob([JSON.stringify({ facts: self.facts, run: self.run, downloaded: new Date().toISOString() }, null, 2)], { type: 'application/json' });
			var a = document.createElement('a');
			a.href = URL.createObjectURL(blob);
			a.download = 'workforce-crosscheck-audit.json';
			document.body.appendChild(a);
			a.click();
			a.remove();
		});
		r.appendChild(dl);
		r.scrollIntoView({ behavior: 'smooth', block: 'start' });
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

	CrossCheck.prototype.fail = function (k, msg) {
		if (k) { this.setStage(k, 'failed', 'Failed: ' + msg); }
		if (this.log) { this.note((k ? 'Pass stopped: ' : '') + msg, 'bad'); }
		if (this.now) {
			this.now.innerHTML = '';
			this.now.appendChild(el('strong', null, 'The cross-check stopped.'));
			this.now.appendChild(el('p', null, msg + ' Nothing unchecked is shown as final.'));
		}
		if (this.btn) { this.btn.disabled = false; this.btn.textContent = 'Try the cross-check again'; }
	};

	function boot() {
		Array.prototype.forEach.call(document.querySelectorAll('.aiww-cc[data-facts]'), function (n) {
			if (!n.aiwwCc) { n.aiwwCc = new CrossCheck(n); }
		});
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
	window.AIWWCrossCheck = CrossCheck;
}());
