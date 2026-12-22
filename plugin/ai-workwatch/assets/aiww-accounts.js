/*
 * WorkWatch Detailed workplace planner: saving plans to an account.
 *
 * The planner always keeps the open plan in this browser. Here a person can also
 * keep it in a WordPress user account (AIWW_Planner_Accounts), signing in with a
 * code sent to their email. Nothing goes to the account until they ask for it;
 * after that, changes to that plan are saved there as they are made.
 *
 * A plan in an account carries acct: { u: user id, id: plan id }. Beside it this
 * browser remembers, for each plan, the version it last saw (rev) and a fingerprint
 * of what was in it (sig), so it can tell which side has changed. When both have,
 * neither is overwritten: this browser's copy becomes a second plan.
 */
(function () {
	'use strict';

	var core = {
		/* What counts as the plan's content: not where the person is in it, or how it is shown. */
		content: function (S) {
			var o = Object.assign({}, S, { iv: Object.assign({}, S.iv) });
			delete o.acct; delete o.view; delete o.iv.at; delete o.iv.seen;
			return o;
		},
		sig: function (S) {
			var t = JSON.stringify(core.content(S)), a = 0xdeadbeef, b = 0x41c6ce57, i, c;
			for (i = 0; i < t.length; i++) { c = t.charCodeAt(i); a = Math.imul(a ^ c, 2654435761); b = Math.imul(b ^ c, 1597334677); }
			return (a >>> 0).toString(36) + (b >>> 0).toString(36) + t.length.toString(36);
		},
		/* What to do with the open plan on arrival, given the account's version and what this browser remembers. */
		reconcile: function (sig, seen, rev) {
			if (rev === undefined) { return 'unlink'; }
			var changed = !seen || seen.sig !== sig;
			if (seen && seen.rev === rev) { return changed ? 'push' : 'same'; }
			return changed ? 'copy' : 'pull';
		}
	};
	if (typeof module !== 'undefined' && module.exports) { module.exports = core; return; }

	var KEY = 'aiww-planner-account', KEEP = 'aiww-planner-keep', HOUR = 3600000;

	/* P: root, boot (null when accounts are off), esc, state, render, redraw, started, nameOf, putAway, show, clear, say. */
	window.aiwwAccounts = function (P) {
		var A = P.boot, esc = P.esc, S = P.state, user = A && A.user;
		var seen = {}, plans = null, waiting = {}, sending = '', after = [], timer = null, trouble = '', stopped = false, asked = 0;
		var step = '', email = '', ticket = '', code = '', msg = '', busy = false, about = {};
		try { seen = JSON.parse(localStorage.getItem(KEY)) || {}; } catch (e) { /* storage blocked */ }

		function remember(id, rev, sig) { if (rev) { seen[id] = { rev: rev, sig: sig }; } else { delete seen[id]; } try { localStorage.setItem(KEY, JSON.stringify(seen)); } catch (e) { /* storage blocked */ } }
		function mine(s) { return !!(user && s.acct && s.acct.u === user.id); }
		function linked() { return mine(S()); }
		function isOpen(id) { return linked() && S().acct.id === id; }
		function link(id) { S().acct = id ? { u: user.id, id: id } : null; }

		/* then({ d: data }) or then({ err: text, code, status }); status 0 means the site could not be reached. */
		function call(method, path, data, then) {
			var h = { 'Content-Type': 'application/json' }, oops = 'I couldn\'t reach the website just now. Please try again in a moment.';
			if (A.nonce) { h['X-WP-Nonce'] = A.nonce; }
			fetch(A.api + path, { method: method, credentials: 'same-origin', cache: 'no-store', headers: h, body: data ? JSON.stringify(data) : undefined })
				.then(function (r) { return r.json().then(function (d) { return r.ok ? { d: d } : { err: (d && d.message) || oops, code: d && d.code, status: r.status }; }, function () { return { err: oops, code: '', status: r.status }; }); })
				.catch(function () { return { err: oops, code: '', status: 0 }; })
				.then(then);
		}
		function body(s) { return { name: P.nameOf(s), state: JSON.stringify(Object.assign({}, s, { acct: null })) }; }
		function listed(p) { if (plans) { plans = [p].concat(plans.filter(function (x) { return x.id !== p.id; })); } }
		function unlisted(id) { if (plans) { plans = plans.filter(function (x) { return x.id !== id; }); } }

		/* ------------------------------ Saving changes ------------------------------ */

		/* The planner calls this with every save in the browser. */
		function saved(json) {
			var s = S();
			if (!mine(s) || stopped || plans === null) { return; }
			waiting[s.acct.id] = json;
			clearTimeout(timer); timer = setTimeout(pump, 1500);
		}
		/* Sends what is waiting, one plan at a time. */
		function pump() {
			clearTimeout(timer);
			if (sending) { return; }
			var id = Object.keys(waiting)[0], json, s, sig;
			if (!id) { finish(true); return; }
			json = waiting[id]; delete waiting[id]; s = JSON.parse(json); sig = core.sig(s);
			if (seen[id] && seen[id].sig === sig) { pump(); return; }
			sending = id; status();
			call('POST', 'plans/' + id, Object.assign(body(s), { rev: seen[id] ? seen[id].rev : 0 }), function (r) {
				sending = '';
				if (r.d) { trouble = ''; remember(id, r.d.rev, sig); listed(r.d); pump(); return; }
				if (r.code === 'aiww_plan_conflict') { split(id, s); return; }
				if (r.code === 'aiww_plan_gone') { delete waiting[id]; dropped(id); finish(false); return; }
				if (!waiting[id]) { waiting[id] = json; }
				if (r.status === 401 || r.status === 403) { stopped = true; }
				else { trouble = r.err; if (r.status !== 413) { timer = setTimeout(pump, 30000); } }
				finish(false);
			});
		}
		function finish(ok) { var f = after; after = []; status(); f.forEach(function (x) { x(ok); }); }
		/* Saves everything now, then says whether it all got there. */
		function flush(then) {
			if (stopped || plans === null) { then(false); return; }
			if (linked()) { waiting[S().acct.id] = JSON.stringify(S()); }
			after.push(then); pump();
		}
		/* The plan was changed here and somewhere else. Keep both. */
		function split(id, s) {
			s = isOpen(id) ? S() : s;
			sending = id;
			if (s.org) { s.org = s.org.slice(0, 113) + ' (copy)'; }
			add(s, function (err, p) {
				sending = ''; delete waiting[id]; // Later changes to the open plan go to the copy, with its next save.
				if (isOpen(id)) { link(p ? p.id : null); }
				remember(id, 0);
				P.say(err ? 'This plan was also changed on another device. Your version is still in this browser, but not in your account: ' + err : 'This plan was also changed on another device, so I kept both. You\'re in your version' + (s.org ? ', now called ' + s.org : '') + '. The other one is on the start page.');
				P.redraw();
				if (err) { finish(false); } else { pump(); }
			});
		}
		function dropped(id) {
			remember(id, 0); unlisted(id);
			if (isOpen(id)) { link(null); P.say('This plan was deleted from your account, so it is only in this browser now.'); P.redraw(); }
		}
		/* Puts a plan in the account as a new one. then(error, plan). */
		function add(s, then) {
			var sig = core.sig(s);
			call('POST', 'plans', body(s), function (r) {
				if (r.d) { remember(r.d.id, r.d.rev, sig); listed(r.d); }
				then(r.d ? '' : r.err, r.d);
			});
		}
		function keepThis() {
			if (busy || !user || !P.started() || S().sample || linked()) { return; }
			var was = S();
			busy = true; msg = ''; P.render();
			add(was, function (err, p) {
				busy = false; msg = err;
				if (p && S() === was) { link(p.id); }
				P.redraw();
			});
		}

		/* ------------------------------ Arriving ------------------------------ */
		function arrive() {
			call('GET', 'plans', null, function (r) {
				var keep = 0, s = S();
				if (!r.d) { if (r.status === 401 || r.status === 403) { stopped = true; } else { trouble = r.err; setTimeout(arrive, 30000); } P.redraw(); return; }
				trouble = ''; plans = r.d.plans; asked = Date.now();
				try { keep = Number(localStorage.getItem(KEEP)); localStorage.removeItem(KEEP); } catch (e) { /* storage blocked */ }
				if (linked()) {
					var id = s.acct.id, there = plans.filter(function (p) { return p.id === id; })[0], todo = core.reconcile(core.sig(s), seen[id], there && there.rev);
					if (todo === 'unlink') { dropped(id); }
					else if (todo === 'pull') { fetchPlan(id, function (d) { if (d && isOpen(id) && core.sig(S()) === seen[id].sig) { take(id, d); } }); }
					else if (todo === 'copy') { split(id, s); }
					else if (todo === 'push') { saved(JSON.stringify(s)); }
				} else if (keep && Date.now() - keep < HOUR) { keepThis(); }
				P.redraw();
			});
		}
		/* Other devices may have changed the list since the page loaded. */
		function refresh() {
			if (stopped || Date.now() - asked < 5000) { return; }
			asked = Date.now();
			call('GET', 'plans', null, function (r) {
				if (!r.d || sending || JSON.stringify(plans) === JSON.stringify(r.d.plans)) { return; }
				plans = r.d.plans; P.redraw();
			});
		}
		function fetchPlan(id, then) {
			call('GET', 'plans/' + id, null, function (r) {
				if (!r.d) { if (r.code === 'aiww_plan_gone') { unlisted(id); } P.say(r.err); P.redraw(); then(null); return; }
				listed(r.d); then(r.d);
			});
		}
		function take(id, d) {
			delete waiting[id];
			P.show(Object.assign(d.state, { acct: { u: user.id, id: id } }));
			remember(id, d.rev, core.sig(S())); status();
		}
		function openPlan(id) {
			if (busy) { return; }
			if (isOpen(id)) { P.show(S()); return; }
			busy = true;
			fetchPlan(id, function (d) {
				if (!d) { busy = false; return; }
				P.putAway(function (err) {
					busy = false;
					if (err) { P.say(err); P.redraw(); return; }
					take(id, d);
				});
			});
		}
		function remove(id, name) {
			if (!window.confirm('Delete ' + name + ' from your account? You can\'t undo this.')) { return; }
			var open = isOpen(id);
			delete waiting[id];
			if (open) { link(null); }
			call('DELETE', 'plans/' + id, null, function (r) {
				if (r.d) { remember(id, 0); unlisted(id); if (open) { P.say('Deleted from your account. You still have it open in this browser. Use Start over to clear it here too.'); } }
				else { if (open) { link(id); } P.say(r.err); }
				P.redraw();
			});
		}

		/* ------------------------------ Signing in and out ------------------------------ */
		function sendCode() {
			if (busy) { return; }
			if (!/^\S+@\S+\.\S+$/.test(email.trim())) { msg = 'Type your email address first.'; draw('email'); return; }
			busy = true; msg = ''; draw();
			call('POST', 'account/code', { email: email.trim() }, function (r) {
				busy = false; msg = r.err || '';
				if (r.d) { ticket = r.d.ticket; code = ''; step = 'code'; }
				draw(step);
			});
		}
		function checkCode() {
			if (busy) { return; }
			if (code.replace(/\D/g, '').length !== 8) { msg = 'The code has 8 digits.'; draw('code'); return; }
			busy = true; msg = ''; draw();
			call('POST', 'account/verify', { ticket: ticket, code: code }, function (r) {
				busy = false;
				if (r.d && r.d.details) {
					var s = S(), own = !s.sample;
					about = { name: '', org: own ? s.org : '', sector: own && s.profile.sector ? (P.sectors.indexOf(s.profile.sector) > -1 ? s.profile.sector : 'Other') : '', size: own ? s.profile.size : '' };
					step = 'details'; msg = ''; draw('name'); return;
				}
				arrived(r);
			});
		}
		function sendDetails() {
			if (busy) { return; }
			var miss = ['name', 'org', 'sector', 'size'].filter(function (k) { return !about[k].trim(); })[0];
			if (miss) { msg = { name: 'Please fill in your name.', org: 'Please fill in your organisation\'s name.', sector: 'Please choose the type of work.', size: 'Please choose how many people work there.' }[miss]; draw(miss); return; }
			busy = true; msg = ''; draw();
			call('POST', 'account/details', Object.assign({ ticket: ticket }, about), function (r) { busy = false; arrived(r); });
		}
		function arrived(r) {
			if (r.d) {
				try { if (P.started() && !S().sample) { localStorage.setItem(KEEP, String(Date.now())); } } catch (e) { /* storage blocked */ }
				reload(); return;
			}
			msg = r.err; code = '';
			if (r.code === 'aiww_expired') { step = 'email'; ticket = ''; about = {}; }
			draw(step === 'details' ? 'name' : step);
		}
		/* A fresh page brings the signed-in version, with its own security token. */
		function reload() { window.location.reload(); }
		function signOut() {
			if (busy) { return; }
			busy = true; msg = '';
			var leave = function () {
				call('POST', 'account/signout', null, function (r) {
					busy = false;
					if (!r.d) { msg = r.err; draw(); return; }
					// Someone else may use this computer next, so what is safely in the account leaves this browser.
					if (linked()) { P.clear(); }
					forget(); reload();
				});
			};
			if (!linked()) { leave(); return; }
			flush(function (ok) { if (ok) { leave(); } else { busy = false; msg = 'Your latest changes aren\'t in your account yet, so I haven\'t signed you out. Please try again in a moment.'; draw(); } });
		}
		function forget() { try { localStorage.removeItem(KEY); localStorage.removeItem(KEEP); } catch (e) { /* storage blocked */ } }
		function closeAccount() {
			if (busy || !window.confirm('Delete your account and every plan saved in it? You can\'t undo this.')) { return; }
			busy = true; stopped = true;
			call('DELETE', 'account', null, function (r) {
				busy = false;
				if (!r.d) { stopped = false; msg = r.err; draw(); return; }
				if (linked()) { P.clear(); }
				forget(); reload();
			});
		}

		/* ------------------------------ What it shows ------------------------------ */
		function draw(focus) {
			P.render();
			var el = focus && document.getElementById('aiww-acct-' + focus);
			if (el) { el.focus(); }
		}
		function link_(act, text) { return '<button type="button" class="aiww-linkbtn" data-acct="' + act + '">' + text + '</button>'; }
		function statusText() {
			var s = S();
			if (stopped) { return 'Saving to your account has paused because you\'ve been signed out. Your changes are safe in this browser. ' + link_('reload', 'Reload the page to carry on'); }
			if (linked()) {
				if (trouble) { return 'Not saved to your account yet: ' + esc(trouble) + ' Your changes are safe in this browser. ' + link_('retry', 'Try again'); }
				return sending === s.acct.id || waiting[s.acct.id] || plans === null ? 'Saving to your account…' : 'Saved to your account.';
			}
			if (trouble) { return esc(trouble); }
			if (!P.started() || s.sample) { return ''; }
			return busy ? 'Saving to your account…' : 'Saved in this browser only. ' + link_('keep', 'Save to my account');
		}
		/* Updates the line in place, so a save in the background never redraws the page. */
		function status() { Array.prototype.forEach.call(P.root.querySelectorAll('[data-acct-status]'), function (el) { var t = statusText(); if (el.innerHTML !== t) { el.innerHTML = t; } }); }
		function strip() {
			if (!A) { return ''; }
			var s = S(), own = P.started() && !s.sample, h;
			if (user) {
				return '<div class="aiww-iv-acct"><p data-acct-status role="status">' + statusText() + '</p><p>Signed in as ' + esc(user.name) + (user.plain ? ' ' + link_('signout', 'Sign out') : '') + '</p>' + (msg ? '<p class="aiww-iv-acct-msg" role="alert">' + esc(msg) + '</p>' : '') + '</div>';
			}
			if (!step) {
				return '<div class="aiww-iv-acct"><p>' + (s.acct ? 'This plan is from an account. Changes stay in this browser until you sign in again.' : (own ? 'Saved in this browser only.' : 'Used this before on another device?')) + ' ' + link_('signin', s.acct || !own ? 'Sign in' : 'Save it to an account') + '</p></div>';
			}
			h = '<div class="aiww-iv-acct is-open"><form data-acct-form="' + step + '" novalidate><h4>' + (own && !s.acct ? 'Save this plan to an account' : 'Sign in to your saved plans') + '</h4>';
			if (step === 'email') {
				h += '<p>We\'ll email you a code to sign in with, so there\'s no password to remember.' + (A.signup ? ' If you\'re new, this creates your account.' : ' New accounts are closed at the moment, so this only works if you already have one.') + '</p>'
					+ '<label for="aiww-acct-email">Email address</label><div class="aiww-iv-acct-in"><input type="email" id="aiww-acct-email" data-acct-in="email" value="' + esc(email) + '" maxlength="100" autocomplete="email" inputmode="email"' + (msg ? ' aria-invalid="true" aria-describedby="aiww-acct-msg"' : '') + '><button type="submit" class="aiww-btn"' + (busy ? ' disabled' : '') + '>' + (busy ? 'Sending…' : 'Email me a code') + '</button></div>';
			} else if (step === 'details') {
				var pick = function (k, label, list) { return '<label>' + label + '<select id="aiww-acct-' + k + '" data-acct-in="' + k + '"><option value="">Choose</option>' + list.map(function (o) { return '<option value="' + esc(o[0]) + '"' + (about[k] === o[0] ? ' selected' : '') + '>' + esc(o[1]) + '</option>'; }).join('') + '</select></label>'; };
				var type = function (k, label, auto) { return '<label>' + label + '<input type="text" id="aiww-acct-' + k + '" data-acct-in="' + k + '" value="' + esc(about[k]) + '" maxlength="120" autocomplete="' + auto + '"></label>'; };
				h += '<p>That\'s the right code. Last step: tell us who you are, to finish setting up your account.</p><div class="aiww-iv-two">' + type('name', 'Your name', 'name') + type('org', 'Organisation', 'organization') + pick('sector', 'Type of work', P.sectors.concat(['Other']).map(function (x) { return [x, x]; })) + pick('size', 'How many people work there?', P.sizes) + '</div><div><button type="submit" class="aiww-btn"' + (busy ? ' disabled' : '') + '>' + (busy ? 'Setting up…' : (own ? 'Finish and save my plan' : 'Finish')) + '</button></div>';
			} else {
				h += '<p>If ' + esc(email.trim()) + ' can be used here, a code is on its way. It can take a minute, and may land in your junk folder. Keep this page open.</p>'
					+ '<label for="aiww-acct-code">8-digit code</label><div class="aiww-iv-acct-in"><input type="text" id="aiww-acct-code" data-acct-in="code" value="' + esc(code) + '" maxlength="12" autocomplete="one-time-code" inputmode="numeric"' + (msg ? ' aria-invalid="true" aria-describedby="aiww-acct-msg"' : '') + '><button type="submit" class="aiww-btn"' + (busy ? ' disabled' : '') + '>' + (busy ? 'Checking…' : (own ? 'Sign in and save' : 'Sign in')) + '</button></div><p>' + link_('again', 'Use a different address or get a new code') + '</p>';
			}
			return h + '<p class="aiww-iv-acct-msg" id="aiww-acct-msg" role="alert">' + esc(msg) + '</p>'
				+ '<p class="aiww-note">Plans you save are kept on this website with your email address, name and organisation details. The site\'s admin screens show those details and the names and dates of your plans, not your answers. You can delete a plan or your whole account at any time.' + (A.privacy ? ' <a href="' + esc(A.privacy) + '" target="_blank" rel="noopener">Privacy policy</a>' : '') + ' ' + link_('cancel', 'Not now') + '</p></form></div>';
		}
		/* The start page's list of plans in the account. */
		function list() {
			if (!user || !plans) { return ''; }
			refresh();
			return '<section class="aiww-iv-card is-wide aiww-iv-saved"><h3>Your saved plans</h3><p class="aiww-iv-why">' + (plans.length ? 'In your account, on any device you sign in on.' : 'Nothing in your account yet. Start a plan, then choose Save to my account.') + '</p><ul>' + plans.map(function (p) {
				var here = isOpen(p.id), d = new Date(p.updated);
				return '<li><span><strong>' + esc(p.name) + '</strong><small>' + p.roles + ' role' + (p.roles === 1 ? '' : 's') + ', saved ' + esc(d.toLocaleDateString('en-AU', { day: 'numeric', month: 'short', year: 'numeric' })) + (here ? ', open now' : '') + '</small></span><span><button type="button" class="aiww-btn aiww-btn-quiet" data-acct="open" data-v="' + esc(p.id) + '" aria-label="Open ' + esc(p.name) + '">' + (here ? 'Carry on' : 'Open') + '</button> <button type="button" class="aiww-iv-chip" data-acct="delete" data-v="' + esc(p.id) + '" data-name="' + esc(p.name) + '" aria-label="Delete ' + esc(p.name) + '">Delete</button></span></li>';
			}).join('') + '</ul>' + (user.member ? '<p class="aiww-note">' + link_('close', 'Delete my account and all its plans') + '</p>' : '') + '</section>';
		}

		if (A) {
			P.root.addEventListener('click', function (ev) {
				var b = ev.target.closest('[data-acct]'); if (!b) { return; }
				var v = b.getAttribute('data-v');
				P.say('');
				switch (b.getAttribute('data-acct')) {
					case 'signin': step = ticket ? (about.name === undefined ? 'code' : 'details') : 'email'; msg = ''; draw(step === 'details' ? 'name' : step); return;
					case 'again': step = 'email'; ticket = ''; about = {}; msg = ''; draw('email'); return;
					case 'cancel': step = ''; msg = ''; draw(); return;
					case 'keep': keepThis(); return;
					case 'retry': if (plans === null) { arrive(); } else { waiting[S().acct.id] = JSON.stringify(S()); trouble = ''; pump(); } return;
					case 'reload': reload(); return;
					case 'signout': signOut(); return;
					case 'open': openPlan(v); return;
					case 'delete': remove(v, b.getAttribute('data-name')); return;
					case 'close': closeAccount(); return;
				}
			});
			P.root.addEventListener('input', function (ev) { var k = ev.target.getAttribute('data-acct-in'); if (k === 'email') { email = ev.target.value; } else if (k === 'code') { code = ev.target.value; } else if (k) { about[k] = ev.target.value; } });
			P.root.addEventListener('submit', function (ev) { var k = ev.target.getAttribute('data-acct-form'); if (!k) { return; } ev.preventDefault(); if (k === 'email') { sendCode(); } else if (k === 'details') { sendDetails(); } else { checkCode(); } });
			document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden' && Object.keys(waiting).length) { pump(); } });
			if (user) { setTimeout(arrive, 0); }
		}
		return { saved: saved, linked: linked, flush: flush, add: add, strip: strip, list: list, user: function () { return user; } };
	};
}());
