/*
 * The occupation picker under the quick workforce analysis: live search and a
 * running total of who the results would cover. Nothing is sent until the form
 * is. Without this script the same form still works (AIWW_Employer::fix_panel).
 */
(function () {
	'use strict';
	var form = document.getElementById('aiww-fix'), data = document.getElementById('aiww-fix-data');
	if (!form) { return; }
	var D = data ? JSON.parse(data.textContent) : null, titles = null;
	var LEFT_OUT = '0000';
	function each(el, sel, fn) { Array.prototype.forEach.call(el.querySelectorAll(sel), fn); }
	function num(v) { return v.toLocaleString('en-AU', { maximumFractionDigits: 1 }); }
	function search(q) {
		if (!D || !window.AIWWTitles) { return []; }
		titles = titles || new window.AIWWTitles(D.titles, D.occ);
		return titles.search(q, 8);
	}

	/* Who the results would cover with the choices ticked now. */
	function total() {
		var all = Number(form.getAttribute('data-total')), on = Number(form.getAttribute('data-matched')), n = 0;
		each(form, '.aiww-fix-role', function (f) {
			var now = f.querySelector('input[type=radio]:checked'), was = f.querySelector('input[type=radio][checked]'), p = Number(f.getAttribute('data-people'));
			var a = was && was.value !== LEFT_OUT, b = now && now.value !== LEFT_OUT;
			if ((now && now.value) !== (was && was.value)) { n++; }
			on += (b ? p : 0) - (a ? p : 0);
		});
		var pc = all ? Math.round(100 * on / all) : 0;
		if (on < all && pc === 100) { pc = 99; }
		each(form, '.aiww-fix-live', function (s) { s.textContent = n ? 'Your results will cover ' + num(on) + ' of ' + num(all) + ' people (' + pc + '%).' : ''; });
	}

	function show(box) {
		var ul = box.querySelector('ul'), q = box.querySelector('input').value, list = search(q);
		ul.textContent = '';
		ul.hidden = q.trim().length < 2;
		list.forEach(function (c) {
			var li = document.createElement('li'), b = document.createElement('button'), s = document.createElement('small');
			b.type = 'button'; b.className = 'aiww-fix-hit'; b.setAttribute('data-code', c);
			b.textContent = D.occ[c] + ' ';
			s.textContent = c; b.appendChild(s); li.appendChild(b); ul.appendChild(li);
		});
		if (!list.length) {
			var none = document.createElement('li');
			none.textContent = 'No occupation found. Try another word for the job.';
			ul.appendChild(none);
		}
	}
	function pick(role, code) {
		var opts = role.querySelector('.aiww-fix-opts'), input = opts.querySelector('input[value="' + code + '"]');
		if (!input) {
			var last = opts.lastElementChild, l = last.cloneNode(true);
			input = l.querySelector('input');
			input.value = code; input.checked = false; input.removeAttribute('checked');
			l.querySelector('strong').textContent = D.occ[code];
			opts.insertBefore(l, last);
		}
		input.checked = true;
		input.focus();
		clear(role);
		total();
	}
	function clear(role) {
		var box = role.querySelector('.aiww-fix-find');
		box.querySelector('input').value = '';
		box.querySelector('ul').hidden = true;
	}

	form.addEventListener('input', function (ev) { if (ev.target.type === 'search') { show(ev.target.closest('.aiww-fix-find')); } });
	form.addEventListener('change', function (ev) { if (ev.target.type === 'radio') { clear(ev.target.closest('.aiww-fix-role')); total(); } });
	form.addEventListener('click', function (ev) {
		var b = ev.target.closest('.aiww-fix-hit');
		if (b) { pick(b.closest('.aiww-fix-role'), b.getAttribute('data-code')); }
	});
	// Enter in the search box takes the first result instead of sending the form.
	form.addEventListener('keydown', function (ev) {
		if (ev.key !== 'Enter' || ev.target.type !== 'search') { return; }
		ev.preventDefault();
		var first = ev.target.closest('.aiww-fix-find').querySelector('.aiww-fix-hit');
		if (first) { pick(ev.target.closest('.aiww-fix-role'), first.getAttribute('data-code')); }
	});
	// A link to the matched titles opens the panel they are folded into.
	document.addEventListener('click', function (ev) {
		var a = ev.target.closest && ev.target.closest('a[href="#aiww-fix-done"]'), d = document.getElementById('aiww-fix-done');
		if (a && d) { d.open = true; }
	});
	total();
}());
