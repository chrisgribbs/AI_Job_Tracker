/*
 * Compares an organisation with Australian businesses in its industry and of its size.
 *
 * Like with like only: the person ticks the same items the ABS asked about, and sees
 * the share of businesses that said yes. It is not a readiness score, changes no
 * figure in the plan, and says so when the ABS has no figure. The numbers are in
 * data/industry-benchmarks.json. tests/roster.js checks it.
 */
(function () {
	'use strict';
	function make(B, esc) {
		function pc(v) { return v < 0.5 ? 'under 1%' : Math.round(v) + '%'; }
		function link(text) { return '<a href="' + esc(B.url) + '" target="_blank" rel="noopener">' + esc(text) + '</a>'; }
		function low(name) { return name.toLowerCase(); }
		/* What there is to compare with: the industry (if the survey covered it), the size, and everyone. */
		function pick(ind, size) {
			return { ind: B.industry[ind] || null, name: B.industry[ind] ? ind : '', missing: B.missing.indexOf(ind) > -1 ? ind : '', size: B.size[size] || null, any: !!(B.industry[ind] || B.size[size] || B.missing.indexOf(ind) > -1) };
		}
		function lead(P, uses) {
			var h = '<p>In ' + esc(B.period) + ', ';
			if (P.ind) { h += '<strong>' + pc(P.ind.use[0]) + '</strong> of employing businesses in ' + esc(low(P.name)) + ' said they used AI. Across all industries surveyed it was ' + pc(B.all.use[0]) + (P.size ? ', and among businesses with ' + esc(P.size.label) + ' it was ' + pc(P.size.use[0]) : '') + '.'; }
			else if (P.size) { h += '<strong>' + pc(P.size.use[0]) + '</strong> of employing businesses with ' + esc(P.size.label) + ' said they used AI. Across all industries surveyed it was ' + pc(B.all.use[0]) + '.'; }
			else { h += '<strong>' + pc(B.all.use[0]) + '</strong> of employing businesses in the industries surveyed said they used AI.'; }
			h += '</p>';
			if (P.missing) { h = '<p><strong>There is no figure for your industry.</strong> The ABS survey leaves out ' + esc(low(P.missing)) + ', so we have not borrowed one from somewhere else.</p>' + h; }
			if (uses.ai) { h += '<p>You use AI now. These figures are from mid-2025 and AI use has been growing, so this alone doesn\'t show you are ahead.</p>'; }
			return h;
		}
		function limits(P) {
			var x = P.ind || P.size; if (!x) { return ''; }
			var top = x.held.map(function (v, i) { return [v, B.factors[i]]; }).sort(function (a, b) { return b[0] - a[0]; }).slice(0, 2);
			return '<p>The most common things limiting technology of any kind ' + (P.ind ? 'in this industry' : 'in businesses this size') + ' were ' + esc(top[0][1]) + ' (' + pc(top[0][0]) + ') and ' + esc(top[1][1]) + ' (' + pc(top[1][0]) + ').</p>';
		}
		function columns(P) {
			return (P.ind ? [['Your industry', P.ind]] : []).concat(P.size ? [['Your size', P.size]] : [], [['All surveyed', B.all]]);
		}
		var note = 'These are shares of businesses that use each one at all, not how much they use it. They are not targets, and they can\'t be compared with your readiness score. They are survey estimates: the ABS flagged none of them as high-error, but one could still be out by up to about 10 percentage points. The ABS doesn\'t publish industry and size together, so they are shown apart.';
		function source() { return 'Source: ' + link(B.source) + ', released ' + esc(B.released) + ', ' + esc(B.licence) + '.'; }
		function other() { return 'Another <a href="https://ai.gov.au/news-and-insights/blog/ai-adoption-insights-december-2025-february-2026" target="_blank" rel="noopener">government survey</a>, of small and medium businesses only, put AI use at 44% in February 2026. It asked a different question of a different group, so don\'t set the two side by side.'; }

		return {
			pick: pick,
			/* The card in the planner. */
			html: function (ind, size, uses) {
				var P = pick(ind, size), opt = function (v, t, cur) { return '<option value="' + esc(v) + '"' + (v === cur ? ' selected' : '') + '>' + esc(t) + '</option>'; };
				var h = '<p>See how many Australian businesses like yours use the same technology. This compares what you use, not how ready you are, and it changes nothing in your plan.</p><div class="aiww-cmp-pick"><label>Your industry <select id="aiww-cmp-ind" data-bench="ind">' + opt('', 'Choose', ind)
					+ Object.keys(B.industry).concat(B.missing).sort().map(function (k) { return opt(k, k, ind); }).join('') + '</select></label><label>People employed <select id="aiww-cmp-size" data-bench="size">' + opt('', 'Choose', size) + Object.keys(B.size).map(function (k) { return opt(k, B.size[k].label, size); }).join('') + '</select></label></div>';
				if (!P.any) { return h; }
				var C = columns(P);
				h += '<div role="status">' + lead(P, uses) + '</div><div class="aiww-scroll"><table class="aiww-table aiww-cmp"><thead><tr><th scope="col">Tick what you use</th>' + C.map(function (c) { return '<th scope="col" class="num">' + c[0] + '</th>'; }).join('') + '</tr></thead><tbody>'
					+ B.items.map(function (x, i) {
						return '<tr' + (uses[x[0]] ? ' class="is-on"' : '') + '><th scope="row"><label><input type="checkbox" id="aiww-cmp-' + x[0] + '" data-bench="use" value="' + x[0] + '"' + (uses[x[0]] ? ' checked' : '') + '> <span>' + esc(x[1]) + '<small>' + esc(x[2]) + '</small></span></label></th>' + C.map(function (c) { return '<td class="num">' + pc(c[1].use[i]) + '</td>'; }).join('') + '</tr>';
					}).join('') + '</tbody></table></div>';
				return h + limits(P) + '<p class="aiww-note">' + note + '</p><p class="aiww-note">' + other() + '</p><p class="aiww-note">' + source() + '</p>';
			},
			/* The same comparison for the report. Empty until an industry or size is chosen. T draws a report table. */
			report: function (ind, size, uses, T) {
				var P = pick(ind, size); if (!P.any) { return ''; }
				var C = columns(P), any = Object.keys(uses).some(function (k) { return uses[k]; });
				return '<h3>Technology use in businesses like yours</h3>' + lead(P, uses) + T(['Used by the business'].concat(any ? ['This organisation'] : [], C.map(function (c) { return '#' + c[0]; })), B.items.map(function (x, i) {
					return ['<strong>' + esc(x[1]) + '</strong>'].concat(any ? [uses[x[0]] ? 'Yes' : 'Not ticked'] : [], C.map(function (c) { return pc(c[1].use[i]); }));
				})) + limits(P) + '<p class="r-note">' + note + ' ' + source() + '</p>';
			}
		};
	}
	if (typeof module !== 'undefined' && module.exports) { module.exports = make; return; }
	window.aiwwCompare = make;
}());
