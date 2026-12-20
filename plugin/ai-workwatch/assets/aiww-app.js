/* AI WorkWatch: help guide, section navigation and table tools for [ai_workwatch_app]. No dependencies. */
(function () {
	'use strict';
	var app = document.getElementById('aiww-app');
	if (!app) { return; }

	/* ---------- Help guide ---------- */
	var dlg = document.getElementById('aiww-help');
	var opener = null;
	function openHelp(e) {
		if (e) { e.preventDefault(); }
		if (!dlg) { return; }
		opener = document.activeElement;
		if (typeof dlg.showModal === 'function') { if (!dlg.open) { dlg.showModal(); } } else { dlg.setAttribute('open', ''); }
		document.documentElement.classList.add('aiww-noscroll');
	}
	function closeHelp() {
		if (!dlg) { return; }
		if (typeof dlg.close === 'function' && dlg.open) { dlg.close(); } else { dlg.removeAttribute('open'); }
	}
	if (dlg) {
		dlg.addEventListener('close', function () {
			document.documentElement.classList.remove('aiww-noscroll');
			if (opener && opener.focus) { opener.focus(); }
		});
		// A click on the backdrop (outside the panel) closes it.
		dlg.addEventListener('click', function (e) { if (e.target === dlg) { closeHelp(); } });
	}
	app.addEventListener('click', function (e) {
		var t = e.target.closest ? e.target.closest('[data-aiww-help],[data-aiww-close]') : null;
		if (!t) { return; }
		if (t.hasAttribute('data-aiww-close')) { closeHelp(); } else { openHelp(e); }
	});
	document.addEventListener('keydown', function (e) {
		if (e.key !== '?' || e.ctrlKey || e.metaKey || e.altKey) { return; }
		var el = document.activeElement, tag = el ? el.tagName : '';
		if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (el && el.isContentEditable)) { return; }
		openHelp(e);
	});

	/* ---------- Section navigation: keep the current section in view, show fades where more items are hidden ---------- */
	var nav = app.querySelector('.aiww-nav ul');
	if (nav) {
		var box = nav.parentNode;
		var cur = nav.querySelector('[aria-current="page"]');
		if (cur && nav.scrollWidth > nav.clientWidth) {
			nav.scrollLeft = Math.max(0, cur.offsetLeft - (nav.clientWidth - cur.offsetWidth) / 2);
		}
		var fades = function () {
			box.classList.toggle('is-more-left', nav.scrollLeft > 4);
			box.classList.toggle('is-more-right', nav.scrollLeft + nav.clientWidth < nav.scrollWidth - 4);
		};
		nav.addEventListener('scroll', fades, { passive: true });
		window.addEventListener('resize', fades);
		fades();
	}

	/* ---------- Tables: sort by column, search, show more ---------- */
	Array.prototype.forEach.call(app.querySelectorAll('[data-aiww-table]'), function (table) {
		var tbody = table.tBodies[0];
		var rows = Array.prototype.slice.call(tbody.rows);
		var scope = table.closest('.aiww-panel') || table.parentNode.parentNode;
		var input = scope.querySelector('[data-aiww-filter]');
		var more = scope.querySelector('[data-aiww-more]');
		var count = scope.querySelector('[data-aiww-count]');
		var step = parseInt(table.getAttribute('data-page'), 10) || 0;
		var limit = step;
		var q = '';

		function draw() {
			var shown = 0, match = 0;
			rows.forEach(function (r) {
				var ok = !q || (r.getAttribute('data-s') || r.textContent.toLowerCase()).indexOf(q) > -1;
				if (ok) { match++; }
				var vis = ok && (!limit || match <= limit);
				r.hidden = !vis;
				if (vis) { shown++; }
			});
			if (more) {
				more.hidden = !(limit && match > limit);
				more.textContent = more.hidden ? '' : 'Show ' + Math.min(step, match - limit) + ' more (' + (match - limit) + ' left)';
			}
			if (count) {
				count.textContent = match === 0 ? 'No occupations match "' + q + '".' : 'Showing ' + shown + ' of ' + match + (q ? ' matching' : '') + (match === rows.length ? '' : ' (of ' + rows.length + ')') + '.';
			}
		}
		if (input) {
			input.addEventListener('input', function () { q = input.value.trim().toLowerCase(); limit = step; draw(); });
		}
		if (more) {
			more.addEventListener('click', function () { limit += step; draw(); });
		}
		Array.prototype.forEach.call(table.tHead.rows[0].cells, function (th, col) {
			var btn = th.querySelector('button[data-sort]');
			if (!btn) { return; }
			btn.addEventListener('click', function () {
				var num = btn.getAttribute('data-sort') === 'num';
				var dir = th.getAttribute('aria-sort') === 'descending' ? 'ascending' : (th.getAttribute('aria-sort') === 'ascending' ? 'descending' : (num ? 'descending' : 'ascending'));
				Array.prototype.forEach.call(table.tHead.rows[0].cells, function (c) { c.setAttribute('aria-sort', 'none'); });
				th.setAttribute('aria-sort', dir);
				var sign = dir === 'ascending' ? 1 : -1;
				rows.sort(function (a, b) {
					var x = a.cells[col].getAttribute('data-v') || a.cells[col].textContent, y = b.cells[col].getAttribute('data-v') || b.cells[col].textContent;
					if (num) {
						x = parseFloat(x); y = parseFloat(y);
						// Missing values (-1) always go last.
						if (x < 0 && y >= 0) { return 1; }
						if (y < 0 && x >= 0) { return -1; }
						return sign * (x - y);
					}
					return sign * x.localeCompare(y);
				});
				rows.forEach(function (r) { tbody.appendChild(r); });
				draw();
			});
		});
		draw();
	});
}());
