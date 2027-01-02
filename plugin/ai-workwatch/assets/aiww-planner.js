/*
 * WorkWatch Detailed workplace planner: AI readiness and workforce transformation.
 * Runs entirely in the browser; the workforce, systems, capability ratings,
 * readiness answers and assumptions stay in this browser's local storage, and
 * go to the person's account only if they save the plan there (aiww-accounts.js).
 * People meet it as a guided interview (aiww-interview.js), which shares this
 * file's state and model; this file also holds the full form and the report.
 *
 * Capacity model capacity-v4 (Readiness and Transformation addendum, s.7):
 *   D = F × (1 + g)
 *   Automation   = D × Σ(a_j × p_j × s_j)
 *   Augmentation = D × Σ(u_k × p_k × q_k / (1 + q_k))
 *   Gross released = Automation + Augmentation
 *   Requirement  = D − Gross + N;   Net released = D − Requirement
 * with automation and augmentation task-time shares disjoint (a + u ≤ 1).
 * Where the employer has confirmed task lists, a and u are spread between those
 * roles by their mix of tasks (engine.spread). JSA's scores suggest the kind of
 * task; they never set a share, adoption or a saving.
 * Savings and gains may be negative: a tool can add time. Work that ordinary software already
 * does is its own kind of task and is never counted as something AI could take over.
 * Readiness is a five-domain diagnostic with critical gates. It changes
 * which uses are implementation-ready, timing and cost, never a multiplier
 * on capacity. AIWW_Planner (PHP) holds the same functions; tests/planner.php
 * checks both against the addendum's fixtures.
 */
(function () {
	'use strict';

	/* ------------------------------ Engine ------------------------------ */
	function finite(n, min, max) { return typeof n === 'number' && isFinite(n) && n >= min && n <= (max === undefined ? Infinity : max); }
	var DOMAIN_IDS = ['S', 'W', 'G', 'P', 'L'];
	var CRITICAL = ['S4', 'G2', 'G3', 'G4', 'G5'];
	var engine = {
		DOMAIN_IDS: DOMAIN_IDS,
		CRITICAL: CRITICAL,
		/* Historical capacity-v1 (single eligible share), kept for comparison and old exports. */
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
		/* What a task's JSA scores suggest: 'a' AI could do a defined part, 's' AI could help a person, 'p' people keep it. The rule is ours. */
		suggestType: function (auto, aug) { return auto >= 0.7 && auto >= aug ? 'a' : (aug >= 0.5 ? 's' : 'p'); },
		/*
		 * Spreads one share of work time over roles by their task lists. rows: [{ fte, frac }],
		 * frac being the part of a role's tasks that are of this kind. The FTE-weighted average
		 * equals the share entered, or less where the lists do not support it, and no role gets
		 * more than its frac.
		 */
		spread: function (rows, share) {
			var fte = 0, sum = 0;
			rows.forEach(function (r) { fte += r.fte; sum += r.fte * r.frac; });
			var mean = fte > 0 ? sum / fte : 0, scale = mean > 0 ? Math.min(1, share / mean) : 0;
			return rows.map(function (r) { return r.frac * scale; });
		},
		/*
		 * New work (FTE) to add for a role. Savings are entered after checking and rework, so
		 * new work described as checking or rework is already counted and adds nothing.
		 */
		addedWork: function (fte, kind) { return !finite(fte, 0) || kind === 'check' ? 0 : fte; },
		/* Confidence follows from how a time share is known; nobody picks it. */
		confidence: function (basis) { return basis === 'measured' ? 'high' : (basis === 'documented' || basis === 'agreed' ? 'medium' : 'low'); },
		/* A result is only as well tested as its weakest assumption. */
		weakest: function (a, b) { var o = ['none', 'internal', 'independent']; return o[Math.min(Math.max(0, o.indexOf(a)), Math.max(0, o.indexOf(b)))]; },
		cumulative: function (annual, years) {
			return Math.pow(1 + annual, years) - 1;
		},
		/* Historical capacity-v1 totals. */
		totals: function (rows) {
			var t = { baseline: 0, modelled_fte: 0, demand: 0, released: 0, post: 0, unmodelled_fte: 0, errors: 0 };
			rows.forEach(function (r) {
				t.baseline += r.fte || 0;
				var c = engine.calc(r.fte, r.growth, r.eligible, r.adoption, r.saving);
				if (!c || c.error) { t.unmodelled_fte += r.fte || 0; if (c && c.error) { t.errors++; } return; }
				t.modelled_fte += r.fte; t.demand += c.demand; t.released += c.released; t.post += c.post;
			});
			return t;
		},
		/* HR readiness flags: every item not rated 3 or more, and whether it was answered at all. */
		hrFlags: function (answers) {
			return ['HR1', 'HR2'].filter(function (q) { return !finite(answers[q], 3, 4); }).map(function (q) { return { id: q, known: finite(answers[q], 0, 4) }; });
		},
		/*
		 * Readiness: responses { S1: 0..4 | null, ... }. Null or missing is unknown,
		 * never zero. A domain score needs 4 of 5 answers; the overall index needs
		 * every domain and every critical item known. Returns { error } on invalid input.
		 */
		readiness: function (responses) {
			if (!responses || typeof responses !== 'object') { return { error: 'Responses required' }; }
			var domains = {}, unknown = [], bad = null;
			DOMAIN_IDS.forEach(function (id) {
				var values = [];
				for (var i = 1; i <= 5; i++) {
					var q = id + i, v = responses[q];
					if (v === null || v === undefined) { unknown.push(q); continue; }
					if (typeof v !== 'number' || Math.floor(v) !== v || v < 0 || v > 4) { bad = bad || q; continue; }
					values.push(v);
				}
				domains[id] = { answered: values.length, total: 5, coverage: values.length / 5, score: values.length >= 4 ? values.reduce(function (a, b) { return a + b; }, 0) * 25 / values.length : null, partial: values.length < 5 };
			});
			if (bad) { return { error: 'Invalid response: ' + bad }; }
			var reviewRequired = CRITICAL.filter(function (q) { return responses[q] === null || responses[q] === undefined || responses[q] <= 1; });
			var all = DOMAIN_IDS.every(function (id) { return domains[id].score !== null; });
			var crit = CRITICAL.every(function (q) { return responses[q] !== null && responses[q] !== undefined; });
			var overall = all && crit ? DOMAIN_IDS.reduce(function (a, id) { return a + domains[id].score; }, 0) / 5 : null;
			return { domains: domains, overall: overall, provisional: true, unknown: unknown, reviewRequired: reviewRequired, coverage: (25 - unknown.length) / 25, useCaseApproval: 'requires review' };
		},
		/*
		 * One role. automation: [{ share, adoption, netSaving }], augmentation:
		 * [{ share, adoption, outputGain }], proportions. Null inventories mean
		 * insufficient evidence: the role is unmodelled. Returns { error } on bad input.
		 */
		roleCapacity: function (o) {
			if (!finite(o.fte, 0) || !finite(o.growth, -1) || !finite(o.newDemand, 0)) { return { error: 'Invalid FTE, growth or additional work' }; }
			if (o.automation === null || o.automation === undefined || o.augmentation === null || o.augmentation === undefined) { return null; }
			var share = 0, autoRate = 0, augRate = 0, i, t;
			for (i = 0; i < o.automation.length; i++) {
				t = o.automation[i];
				if (!finite(t.share, 0, 1) || !finite(t.adoption, 0, 1) || !finite(t.netSaving, -1, 1)) { return { error: 'Invalid automation input' }; }
				share += t.share; autoRate += t.share * t.adoption * t.netSaving;
			}
			for (i = 0; i < o.augmentation.length; i++) {
				t = o.augmentation[i];
				if (!finite(t.share, 0, 1) || !finite(t.adoption, 0, 1) || !finite(t.outputGain, -0.5, 4)) { return { error: 'Invalid augmentation input' }; }
				share += t.share; augRate += t.share * t.adoption * t.outputGain / (1 + t.outputGain);
			}
			if (share > 1 + 1e-10) { return { error: 'Automation and augmentation shares overlap or exceed 100%' }; }
			var demand = o.fte * (1 + o.growth), autoCap = demand * autoRate, augCap = demand * augRate, gross = autoCap + augCap, projected = demand - gross + o.newDemand;
			return { fte: o.fte, demand: demand, autoCapacity: autoCap, augCapacity: augCap, grossReleased: gross, newDemand: o.newDemand, projected: projected, netReleased: demand - projected, assignedShare: share };
		},
		/* Monetary outcome for one year. All inputs required; incremental margin may be negative. */
		financial: function (o) {
			var b = [o.cashSavings, o.avoidedCost, o.incrementalMargin, o.otherBenefit];
			if (b.concat([o.cost]).some(function (v) { return v === null || v === undefined; })) { return null; }
			if (!finite(o.cashSavings, 0) || !finite(o.avoidedCost, 0) || !finite(o.otherBenefit, 0) || typeof o.incrementalMargin !== 'number' || !isFinite(o.incrementalMargin) || !finite(o.cost, 0)) { return { error: 'Invalid monetary input' }; }
			var total = b.reduce(function (x, y) { return x + y; }, 0), net = total - o.cost;
			return { totalBenefit: total, cost: o.cost, net: net, roiPct: o.cost > 0 ? 100 * net / o.cost : null };
		},
		/*
		 * Share of full adoption reached in year y (1-based): nothing before the start year, then the
		 * usual S-shaped adoption curve, slow at first and full in the last year of the build-up. A
		 * logistic curve whose steepness (6.8) follows Rogers' adopter groups, scaled to run 0 to 1.
		 */
		ramp: function (y, start, years) {
			if (!finite(y, 1) || !finite(start, 1) || !finite(years, 1)) { return null; }
			if (y < start) { return 0; }
			var x = Math.min(1, (y - start + 1) / years), s = function (v) { return 1 / (1 + Math.exp(-6.8 * (v - 0.5))); };
			return x === 1 ? 1 : (s(x) - s(0)) / (s(1) - s(0));
		},
		/*
		 * A plan's time savings against what studies have measured. gross and demand are
		 * FTE, gains the output gains (%) in use, bench from AIWW_Evidence::benchmarks().
		 * A comparison only: it never changes a result.
		 */
		benchmark: function (gross, demand, gains, bench) {
			if (!bench || !bench.time || !finite(gross, 0) || !finite(demand, 0) || demand === 0) { return null; }
			var pct = 100 * gross / demand, top = Math.max.apply(null, [0].concat((bench.gain || []).map(function (g) { return g.pct; }))), gain = Math.max.apply(null, [0].concat(gains));
			return { pct: pct, measured: bench.time.pct, times: pct / bench.time.pct, above: pct > bench.time.pct + 1e-9, atMeasured: demand * bench.time.pct / 100, gain: gain, gainTop: top, gainAbove: top > 0 && gain > top };
		},
		/*
		 * Take-up across the work AI suits, and which group of Rogers' adoption curve it reaches:
		 * innovators and early adopters to 16%, early majority to 50%, late majority to 84%.
		 */
		takeup: function (rows) {
			var suited = 0, used = 0;
			rows.forEach(function (r) { suited += r.demand * (r.autoShare + r.augShare); used += r.demand * (r.autoShare * r.autoAdopt + r.augShare * r.augAdopt); });
			if (!finite(suited, 0) || !finite(used, 0) || suited === 0) { return null; }
			var pct = used / suited;
			return { pct: pct, stage: pct <= 16 ? 'early' : (pct <= 50 ? 'majority' : (pct <= 84 ? 'late' : 'all')) };
		}
	};
	if (typeof module !== 'undefined' && module.exports) { module.exports = engine; return; }

	/* The Examples tab uses the same model and report, read-only: see the gallery below. */
	var gallery = document.getElementById('aiww-examples');
	var root = document.getElementById('aiww-planner') || gallery;
	if (!root) { return; }
	var boot = JSON.parse(document.getElementById(root.getAttribute('data-boot')).textContent);
	var OCC = {};
	boot.occ.forEach(function (o) { OCC[o.c] = o; });
	var KEY = 'aiww-planner-v2', OLD_KEY = 'aiww-planner-v1';
	var RUBRIC = 'readiness-v2 (25 items, equal domain weights, provisional)';
	var CAVEAT = 'Experimental decision-support tool: indicative results only. WorkWatch assesses potential AI opportunities, organisational readiness and conditional workforce outcomes using published research, your information and stated assumptions. The readiness diagnostic is not a validated forecast, certification or percentage of benefits achievable. Actual outcomes depend on your systems, data, workforce capability, task mix, business demand, service obligations, governance and implementation. AI exposure does not establish actual automation, productivity, job losses or savings. Validate assumptions with measured workplace evidence and relevant expert advice before making significant workforce, financial or technology decisions.';
	var CAVEAT_SHORT = 'Experimental and indicative only: scenarios under your assumptions, not forecasts, certifications or guaranteed savings.';

	/* Assumptions, in percent. Inherited organisation → department → role. */
	var FIELDS = ['growth', 'autoShare', 'augShare', 'autoAdopt', 'autoSaving', 'augAdopt', 'augGain'];
	var LABEL = {
		growth: 'Expected workload growth',
		autoShare: 'Share of work time suited to automation',
		augShare: 'Share of work time suited to augmentation',
		autoAdopt: 'Adoption on automation work',
		autoSaving: 'Net time saving on automated work',
		augAdopt: 'Adoption on augmentation work',
		augGain: 'Output-per-hour gain on augmented work'
	};
	var SHORT = { growth: 'g', autoShare: 'a', augShare: 'u', autoAdopt: 'p(a)', autoSaving: 's', augAdopt: 'p(u)', augGain: 'q' };
	var HELP = {
		growth: 'Change in total workload over the horizon, before any AI effect. Cumulative unless you switch to annual.',
		autoShare: 'Time where AI could perform a defined part of the work (for example preparing an order from validated information). Must not overlap the augmentation share.',
		augShare: 'Time where a person stays responsible and AI helps (for example comparing suppliers). Must not overlap the automation share; the two together cannot exceed 100%.',
		autoAdopt: 'How much of the automation work is actually done with AI by the horizon.',
		autoSaving: 'Time saved on that adopted work after checking and fixing it. Count only people\'s own time: minutes when AI works and the person does something else are not a cost. Because checking and rework are already taken off here, don\'t enter them again as new AI work or as a cost. Enter a minus figure if the tool adds time.',
		augAdopt: 'How much of the augmentation work is actually done with AI by the horizon.',
		augGain: 'Extra useful output per hour at equal quality, after checking and fixing what AI produced. A 25% gain saves 20% of time for the same output (q ÷ (1 + q)). If it raises quality or output instead, report that separately and set this to 0. Enter a minus figure if people get less done.'
	};
	var MAXV = { growth: 100, autoShare: 100, augShare: 100, autoAdopt: 100, autoSaving: 100, augAdopt: 100, augGain: 100 };
	var MINV = { growth: -100, autoShare: 0, augShare: 0, autoAdopt: 0, autoSaving: -100, augAdopt: 0, augGain: -50 };
	var PRESETS = {
		conservative: { label: 'Conservative', autoAdopt: 25, autoSaving: 40, augAdopt: 25, augGain: 10 },
		moderate: { label: 'Moderate', autoAdopt: 50, autoSaving: 60, augAdopt: 50, augGain: 25 },
		accelerated: { label: 'Accelerated', autoAdopt: 80, autoSaving: 70, augAdopt: 80, augGain: 40 }
	};

	/* Readiness diagnostic: five equally weighted domains, five items each (addendum s.3). */
	var DOMAINS = {
		S: { name: 'Systems and technology', advice: 'IT or systems specialist (integrations, data, identity and security)' },
		W: { name: 'Workforce capability', advice: 'HR or learning and development (skills, training, support)' },
		G: { name: 'Governance and risk', advice: 'Security and privacy specialists, and legal advice for regulated or sensitive uses' },
		P: { name: 'Business processes', advice: 'Operations or an AI specialist to map workflows and design a measured pilot' },
		L: { name: 'Leadership and investment', advice: 'Finance and leadership (budget, business case, ownership)' }
	};
	var QUESTIONS = [
		['S1', 'Is there an accurate inventory of current systems, their owners and their use?', 'A maintained system register with responsible owners'],
		['S2', 'Can data flow between core systems reliably and through approved interfaces?', 'Documented and tested integrations, permissions, supported APIs'],
		['S3', 'Is the data needed for proposed AI uses accurate, accessible and fit for purpose?', 'Data-quality checks and recorded fixes'],
		['S4', 'Are identity, access, backup and security arrangements appropriate for AI use?', 'Reviewed controls, access management and tested recovery'],
		['S5', 'Can AI features or new tools be evaluated and monitored in a controlled environment?', 'An approved test setup, compatibility checks and monitoring'],
		['W1', 'Can staff use the core digital systems their roles need?', 'Task-based skills checks or demonstrated competency'],
		['W2', 'Do staff understand AI\'s capabilities, limitations and responsible use?', 'Training plus shown ability to recognise limitations'],
		['W3', 'Can relevant staff use AI to do role-specific tasks correctly?', 'Observed use-case exercises, not just course attendance'],
		['W4', 'Can staff check AI-generated content, data, calculations and decisions?', 'Verification procedures and assessment'],
		['W5', 'Are training, support, consultation and change arrangements available?', 'Role-specific learning plans, support owners and staff feedback'],
		['G1', 'Is there an accountable executive or owner and an approved AI policy?', 'Named owners, a policy and decision procedures'],
		['G2', 'Are data sensitivity, privacy, permitted use and third-party processing risks reviewed?', 'A documented data and risk assessment and permitted workflows'],
		['G3', 'Is each use case reviewed for operational, security, fairness and safety risks?', 'A documented risk assessment and controls'],
		['G4', 'Is meaningful human review available for consequential AI-assisted outcomes, with escalation and correction?', 'Approved oversight, escalation and decision authority'],
		['G5', 'Are AI systems registered, tested, monitored and covered by change and incident procedures?', 'A register, acceptance tests, logs, monitoring and incident response'],
		['P1', 'Are priority workflows documented well enough to understand the actual sequence of work?', 'Workflow maps with inputs, outputs, exceptions and owners'],
		['P2', 'Is activity time, workload or transaction volume measured?', 'Reliable baseline samples with clear definitions'],
		['P3', 'Can repetitive activities be told apart from work needing human judgement?', 'A task list and a checked breakdown of workflow time'],
		['P4', 'Are service quality, rework and exception rates measured?', 'Defined and monitored quality and service measures'],
		['P5', 'Can workflows be piloted and redesigned without disrupting critical services?', 'Pilot plans, fallback processes and evaluation criteria'],
		['L1', 'Is there an AI strategy aligned with business objectives?', 'Documented priorities and rationale'],
		['L2', 'Is there a budget for tools, integration, training and oversight?', 'Approved budgets with cost owners'],
		['L3', 'Are there owners and realistic timelines for candidate use cases?', 'Assigned owners and staged delivery plans'],
		['L4', 'Are staff and other stakeholders included in workforce change planning?', 'Consultation records, feedback and a change plan'],
		['L5', 'Is there an investment review linking measured benefits, costs and risk?', 'A benefits register, pilot evaluation and outcome reporting']
	];
	/*
	 * HR readiness: is the purpose clear, and do staff trust the technology? Asked beside the
	 * 25 items, never scored with them, and never a multiplier: anything short of "in place" is a
	 * warning shown with the savings. [id, question, what good looks like, warning if weak, warning if not known]
	 */
	var HR = [
		['HR1', 'Is the purpose of each AI use clearly defined, and do staff know what it is for?', 'A written purpose for each use, explained to the staff it affects and understood by them', 'Staff aren\'t clear yet on what AI is for. People tend to hold back from a tool when nobody has said why it\'s there.', 'Nobody has checked whether staff know what AI is for.'],
		['HR2', 'Do staff trust the AI tools they are asked to use?', 'Staff have tried the tools on their own work, know when to check them, and their feedback shows they trust them', 'Staff don\'t trust the technology yet. Without trust, a few keen people use it and most hold back.', 'Nobody has checked whether staff trust the technology.']
	];
	var CRIT_NAME = { S4: 'security and backups', G2: 'privacy', G3: 'risk review', G4: 'human checking', G5: 'testing and monitoring' };
	var RATINGS = ['0 Not established', '1 Initial', '2 Developing', '3 Established', '4 Demonstrated'];
	var EVIDENCE = { self: 'Self-reported', documented: 'Documented', reviewed: 'Independently reviewed', observed: 'Observed', assumed: 'Starting estimate, not confirmed' };

	/* Workforce capability by department (addendum s.6). */
	var CAPS = [
		['digital', 'Digital literacy', 'Hands-on practice with the role\'s own systems'],
		['ai', 'AI literacy', 'Training on what AI can and cannot do, fabricated output and responsible use'],
		['practical', 'Practical AI skills', 'Supervised role-relevant exercises with an approved tool'],
		['data', 'Data literacy', 'Checking inputs, units, sources and exceptions'],
		['critical', 'Critical evaluation', 'Practice detecting and correcting inaccurate AI output'],
		['redesign', 'Workflow redesign', 'Mapping repeatable versus judgement-based work with staff'],
		['change', 'Change readiness', 'Time, support and consultation to adapt'],
		['oversight', 'Human oversight', 'Clear authority and procedures to verify, correct and escalate']
	];
	var CAP_EVIDENCE = { manager: 'Manager assessment', survey: 'Anonymous staff survey (aggregate)', observed: 'Observed exercise', assumed: 'Starting estimate, not confirmed' };

	/* Systems inventory (addendum s.5). Product names are examples only. */
	var SYS_CATS = {
		finance: ['Accounting and finance', ['Xero', 'MYOB', 'QuickBooks']],
		crm: ['Customer management and sales', ['Salesforce', 'HubSpot']],
		hr: ['HR and payroll', ['Employment Hero', 'Access']],
		collab: ['Communication and collaboration', ['Microsoft 365', 'Google Workspace']],
		inventory: ['Inventory and procurement', ['Unleashed', 'Cin7']],
		pos: ['Point of sale and e-commerce', ['Shopify', 'Square', 'Lightspeed']],
		ai: ['AI assistants', ['ChatGPT', 'Claude', 'Microsoft Copilot']],
		workflow: ['Workflow integration', ['Power Automate', 'Make', 'Zapier']],
		core: ['Core business applications', ['Industry-specific, legacy or locally built system']]
	};
	var SENS = { '': 'Not known', low: 'No personal data', personal: 'Personal information', sensitive: 'Sensitive (health, client, financial)' };
	var AIUSE = { '': 'Not known', none: 'No AI use', unofficial: 'Unofficial use by staff', approved: 'Approved AI feature or tool' };
	var INTEG = { '': 'Unknown: requires vendor or technical confirmation', docs: 'Vendor documentation checked for our edition', tested: 'Tested in our environment', none: 'No supported integration' };

	/* What a role's new AI work is. Checking and rework are inside the savings, so 'check' is never added. */
	var NEWKIND = { '': 'What is it?', governance: 'Governance and monitoring', training: 'Training', setup: 'Setting up and disruption', other: 'Other new work', check: 'Checking or fixing AI\'s work' };

	/* How the time for each task is known, weakest first, and how sure that makes it. */
	var BASIS = { assumed: 'Best guess', agreed: 'Agreed by the manager and someone who does the job', documented: 'From work records', measured: 'Timed here' };
	var CONF = { high: 'High', medium: 'Medium', low: 'Low' };
	/* Who has tested an adoption, saving or gain figure. Only a check by someone independent supports a return percentage. */
	var TESTS = { none: 'Not tested', internal: 'Tested by our own team or the supplier', independent: 'Tested here and checked by someone independent' };
	var TESTED = ['autoAdopt', 'autoSaving', 'augAdopt', 'augGain'];
	var OSCA = boot.osca || { occ: {}, map: {} };

	var taskCache = Object.assign({}, boot.tasks || {}), skillCache = Object.assign({}, boot.skills || {});
	var ui = { scope: 'org', open: null, search: '', searchFor: null, msg: '', closed: { review: true, systems: true, cap: true, ready: true, assume: true, results: true, money: true, report: true } };

	function blank() {
		return {
			model: boot.model, rubric: RUBRIC, view: 'interview', iv: { path: '', at: 'home', level: '', est: {}, notes: {}, money: '', example: false, team: '', auto: {}, roi: {}, ai: {}, mode: {}, seen: {} }, org: '', profile: { sector: '', size: '', service: '' }, baseline_date: new Date().toISOString().slice(0, 10),
			horizon: 3, growth_mode: 'cumulative', ramp: { start: null, years: null },
			defaults: { growth: null, autoShare: null, augShare: null, autoAdopt: null, autoSaving: null, augAdopt: null, augGain: null },
			tested: {}, depts: {}, roles: [], sample: false, seq: 1, acct: null,
			ready: { answers: {}, evidence: {}, notes: {} },
			systems: [], cap: { targets: {}, depts: {} }, bench: { ind: '', use: {} },
			fin: { cashPct: null, avoidPct: null, servicePct: null, margin: null, other: null, oneOff: null, training: null, ongoing: null, advice: null }
		};
	}
	function upgrade(s) {
		var b = blank();
		Object.keys(b).forEach(function (k) { if (s[k] === undefined) { s[k] = b[k]; } });
		['ready', 'cap', 'fin', 'ramp', 'profile', 'defaults', 'iv'].forEach(function (k) { Object.keys(b[k]).forEach(function (j) { if (s[k][j] === undefined) { s[k][j] = b[k][j]; } }); });
		s.roles.forEach(function (r) { r.ov = r.ov || {}; listFromInventory(r); });
		return s;
	}
	/* Earlier plans: tasks already ticked and classified become the role's list, for the person to confirm. */
	function listFromInventory(r) {
		var items = r.tasks && r.tasks.items, types = r.code && OCC[r.code] && OCC[r.code].t, any;
		if (r.list || !items || !types) { return; }
		any = Object.keys(items).some(function (k) { return k.indexOf(r.code + ':') === 0 && items[k].on; });
		r.list = { set: {}, ok: false };
		types.split('').forEach(function (t, i) {
			var it = items[r.code + ':' + i];
			if (any && !(it && it.on)) { r.list.set[i] = 'off'; } else if (it && it.type) { r.list.set[i] = it.type; }
		});
	}
	/* Earlier planner versions: keep the workforce, drop the old single-share assumptions. */
	function fromV1(o) {
		var s = blank();
		s.org = o.org || ''; s.baseline_date = o.baseline_date || s.baseline_date; s.horizon = o.horizon || 3; s.growth_mode = o.growth_mode || 'cumulative';
		s.defaults.growth = o.defaults && typeof o.defaults.growth === 'number' ? o.defaults.growth : null;
		(o.roles || []).forEach(function (r) {
			if (!r || typeof r.title !== 'string') { return; }
			var items = {};
			if (r.tasks && r.tasks.items) { Object.keys(r.tasks.items).forEach(function (k) { var t = r.tasks.items[k]; items[k] = { on: !!t.on, share: t.share, type: 'unknown' }; }); }
			s.roles.push({ id: 'r' + (s.seq++), title: r.title, dept: r.dept || '', code: r.code || null, status: r.status || 'unmapped', fte: r.fte, hc: r.hc, cost: r.cost, newWork: null, ov: {}, tasks: r.tasks ? { items: items, extra: r.tasks.extra || [] } : null });
		});
		return s;
	}
	var S = gallery ? blank() : load();
	function load() {
		try {
			var s = JSON.parse(localStorage.getItem(KEY));
			if (s && s.roles) { return upgrade(s); }
			var o = JSON.parse(localStorage.getItem(OLD_KEY));
			if (o && o.roles && o.roles.length) { ui.msg = 'Your workforce from the earlier planner was kept. The model now separates automation and augmentation, so please set the assumptions again.'; return fromV1(o); }
		} catch (e) {}
		return blank();
	}
	function save() {
		if (gallery) { return; }
		var json = JSON.stringify(S);
		try { localStorage.setItem(KEY, json); } catch (e) {}
		if (interview) { interview.saved(json); }
	}
	/* A plan from a file or an account may name occupations this version doesn't have. */
	function known(roles) { return roles.filter(function (r) { return r && typeof r.title === 'string'; }).map(function (r) { if (r.code && !OCC[r.code]) { r.code = null; r.status = 'unmapped'; } r.ov = r.ov || {}; return r; }); }

	/* ------------------------------ Helpers ------------------------------ */
	function esc(s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function num(v, d) { if (v === null || v === undefined || !isFinite(v)) { return '–'; } return Number(v).toLocaleString('en-AU', { minimumFractionDigits: d === undefined ? 1 : d, maximumFractionDigits: d === undefined ? 1 : d }); }
	function signed(v, d) { var p = Math.pow(10, d === undefined ? 1 : d); if (Math.round(Math.abs(v) * p) === 0) { return num(0, d); } return (v > 0 ? '+' : '') + num(v, d); }
	/* Full-time hours: 38 a week under the National Employment Standards. Small teams read capacity better in hours. */
	var WEEK_HOURS = 38;
	function hours(fte) { return num(fte * WEEK_HOURS, 0); }
	function fteText(v) { return num(v, Math.abs(v) < 1 ? 2 : 1); }
	function pct(v) { return v === null || v === undefined ? 'not set' : num(v, v % 1 ? 1 : 0) + '%'; }
	function money(v) { var r = Math.round(v); return (r < 0 ? '−' : '') + 'A$' + Math.abs(r).toLocaleString('en-AU'); }
	function isNum(v) { return typeof v === 'number' && isFinite(v); }
	function parseNum(s) { if (s === '' || s === null || s === undefined) { return null; } var n = Number(String(s).replace(/,/g, '')); return isFinite(n) ? n : NaN; }
	function norm(s) { return String(s || '').toLowerCase().replace(/&/g, ' and ').replace(/\([^)]*\)/g, ' ').replace(/[^a-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim(); }
	function rowById(id) { for (var i = 0; i < S.roles.length; i++) { if (S.roles[i].id === id) { return S.roles[i]; } } return null; }
	function depts() { var d = {}; S.roles.forEach(function (r) { d[r.dept || 'Unassigned'] = 1; }); return Object.keys(d).sort(); }

	/* ------------------------------ Model ------------------------------ */

	/* Task-derived shares (percent) from a role's task breakdown, or null when no time shares are entered. */
	function taskShares(r) {
		if (!r.tasks || !r.tasks.items) { return null; }
		var o = { auto: 0, aug: 0, soft: 0, human: 0, unknown: 0, covered: 0 }, any = false;
		Object.keys(r.tasks.items).forEach(function (k) {
			var t = r.tasks.items[k];
			if (!t.on || !isNum(t.share)) { return; }
			any = true; o.covered += t.share; o[t.type || 'unknown'] += t.share;
		});
		if (!any) { return null; }
		o.over = o.covered > 100.0001;
		o.unclassified = Math.max(0, 100 - o.covered) + o.unknown;
		return o;
	}

	/* ---- Each role's task list: the occupation's official tasks, sorted by a suggestion the employer can change and confirm. ---- */
	var KIND = { a: 'auto', s: 'aug', p: 'human' };
	/* The kind of every task on the list ('off' where the role doesn't do it), or null where the occupation has no tasks. */
	function listTypes(r) {
		var t = r.code && OCC[r.code] && OCC[r.code].t, set = (r.list || {}).set || {};
		return t ? t.split('').map(function (x, i) { return set[i] || KIND[x]; }) : null;
	}
	function listMix(r) {
		var t = listTypes(r), m = { auto: 0, aug: 0, soft: 0, human: 0, unknown: 0, n: 0 };
		(t || []).forEach(function (x) { if (x !== 'off') { m[x]++; m.n++; } });
		if (t) { ownTasks(r).forEach(function (x) { m[x.type]++; m.n++; }); }
		return m.n ? m : null;
	}
	/* Tasks the employer typed in, beside the official ones. */
	function ownTasks(r) {
		var items = r.tasks && r.tasks.items || {};
		return Object.keys(items).filter(function (k) { return k.indexOf('own:') === 0 && items[k].on; }).map(function (k) { return { key: k, task: items[k].text, type: items[k].type || 'unknown', pd: items[k].src === 'pd', like: items[k].like || '' }; });
	}
	/*
	 * Every task the role does, with its share of working time. Where nobody has entered
	 * times, each task gets an equal split as a starting estimate at low confidence.
	 */
	function taskRows(r) {
		var types = listTypes(r) || [], T = taskCache[r.code], items = r.tasks && r.tasks.items || {}, out = [], timed = !!taskShares(r);
		var add = function (key, task, type) { var it = items[key] || {}, b = isNum(it.share) && BASIS[it.basis] ? it.basis : 'assumed'; out.push({ key: key, task: task, type: type, share: isNum(it.share) ? it.share : null, basis: b, ref: it.ref || '', conf: engine.confidence(b) }); };
		if (Array.isArray(T)) { T.forEach(function (t) { if (types[t.i] !== 'off') { add(r.code + ':' + t.i, t.task, types[t.i]); } }); }
		(r.tasks && r.tasks.extra || []).forEach(function (c) { (Array.isArray(taskCache[c]) ? taskCache[c] : []).forEach(function (t) { var it = items[c + ':' + t.i]; if (it && it.on) { add(c + ':' + t.i, t.task, it.type || 'unknown'); } }); });
		ownTasks(r).forEach(function (x) { add(x.key, x.task, x.type); });
		out.forEach(function (x) { x.est = !timed; if (!timed) { x.share = 100 / out.length; } });
		return out;
	}
	/* Working time (%) by how sure it is. All low until someone enters times. */
	function timeConf(r) {
		var ts = taskShares(r), o = { high: 0, medium: 0, low: 0, timed: !!ts }, items = r.tasks && r.tasks.items || {};
		if (!ts) { return o; }
		Object.keys(items).forEach(function (k) { var it = items[k]; if (it.on && isNum(it.share)) { o[engine.confidence(it.basis)] += it.share; } });
		return o;
	}
	/* ---- OSCA: the current ABS occupation standard. Suggested only where one code fits, and confirmed by the employer. ---- */
	function oscaOf(r) {
		if (r.osca && OSCA.occ[r.osca.c]) { return r.osca; }
		var list = r.code && OSCA.map[r.code] || [], t = norm(r.title), hit = list.filter(function (c) { var o = OSCA.occ[c]; return norm(o[0]) === t || o[1].split(';').some(function (a) { return norm(a) === t; }); });
		return hit.length === 1 ? { c: hit[0], ok: false } : (list.length === 1 ? { c: list[0], ok: false } : null);
	}
	function oscaOk(r) { return !!(r.osca && r.osca.ok && OSCA.occ[r.osca.c]); }
	function oscaText(r) { var o = oscaOf(r); return o ? o.c + ' ' + OSCA.occ[o.c][0] : ''; }
	/* ---- Sign-off: lapses by itself when the occupation, the tasks or the times change. ---- */
	function signSig(r) {
		var items = r.tasks && r.tasks.items || {}, list = r.list && r.list.set || {};
		return JSON.stringify([r.code, r.osca && r.osca.c, Object.keys(list).sort().map(function (k) { return [k, list[k]]; }), Object.keys(items).sort().filter(function (k) { return items[k].on && (isNum(items[k].share) || k.indexOf('own:') === 0); }).map(function (k) { var i = items[k]; return [k, i.share, i.type, i.basis || 'assumed', i.ref || '', i.text || '']; })]);
	}
	function signOk(r) { return !!(r.sign && r.sign.sig === signSig(r) && !signGaps(r).length); }
	function signGaps(r) {
		var ts = taskShares(r), out = [];
		if (!oscaOk(r)) { out.push('confirm the OSCA occupation'); }
		if (!ts) { out.push('enter how long each task takes'); } else if (ts.over) { out.push('bring the times down to 100%'); }
		if (!listOk(r)) { out.push('confirm the task list'); }
		return out;
	}
	/* ---- Tests of the adoption, saving and gain figures. A test stops counting when the figure changes. ---- */
	function testSig(f) {
		return JSON.stringify([S.defaults[f], Object.keys(S.depts).sort().map(function (d) { return isNum(S.depts[d][f]) ? [d, S.depts[d][f]] : 0; }).filter(Boolean), S.roles.map(function (r) { return r.ov && isNum(r.ov[f]) ? [r.id, r.ov[f]] : 0; }).filter(Boolean)]);
	}
	function testOf(f) { var t = S.tested[f]; return t && TESTS[t.st] && t.st !== 'none' && t.by && t.ref && t.sig === testSig(f) ? t.st : 'none'; }
	/* How well tested the whole result is: the weakest of the figures it uses. */
	function testLevel(t) {
		var on = [];
		if (t.auto !== 0) { on.push(testOf('autoAdopt'), testOf('autoSaving')); }
		if (t.aug !== 0) { on.push(testOf('augAdopt'), testOf('augGain')); }
		return on.length ? on.reduce(engine.weakest) : 'independent';
	}
	function listOk(r) { return !!(r.list && r.list.ok && listMix(r)); }
	function setListTask(r, i, type) {
		r.list = r.list || { set: {}, ok: false };
		if (KIND[OCC[r.code].t.charAt(i)] === type) { delete r.list.set[i]; } else { r.list.set[i] = type; }
		var it = r.tasks && r.tasks.items && r.tasks.items[r.code + ':' + i];
		if (it) { it.on = type !== 'off'; if (it.on) { it.type = type; } }
	}
	/* Reused by the interview and the full form: occupation code, times and sign-off for one role. */
	function oscaHtml(r) {
		var o = oscaOf(r), list = (OSCA.map[r.code] || []).slice(), d = o && oscaCache[o.c];
		if (!r.code) { return ''; }
		if (o && list.indexOf(o.c) < 0) { list.push(o.c); }
		if (o && !d) { loadOsca(o.c); }
		return '<div class="aiww-plan-osca"><p><strong>OSCA occupation</strong> ' + (oscaOk(r) ? '<span class="aiww-emp-conf is-exact">Confirmed</span>' : '<span class="aiww-emp-conf is-possible">' + (o ? 'Suggested' : 'Please choose') + '</span>') + '</p>'
			+ '<label>The Bureau of Statistics\' current occupation code <select data-osca="pick">' + opts(list.reduce(function (m, c) { m['c' + c] = c + ' ' + OSCA.occ[c][0]; return m; }, { '': 'Choose one' }), o ? 'c' + o.c : '') + '</select></label>'
			+ '<label>None of these? Enter a six-digit code <input type="text" inputmode="numeric" maxlength="6" data-osca="code" value=""></label>'
			+ (o ? '<p class="aiww-note">' + (d && d.lead ? esc(d.lead) + (d.tasks.length ? ' <strong>Main tasks:</strong> ' + esc(d.tasks.join('; ')) + '.' : '') : (d ? 'The ABS lists no main tasks for this code, so check it carefully.' : 'Loading the description…')) + '</p>' + (oscaOk(r) ? '' : '<p><button type="button" class="aiww-btn aiww-btn-quiet" data-a="osca-yes">Yes, this fits the job</button></p>') : '')
			+ '<p class="aiww-note">JSA\'s ratings use the older ANZSCO groups, so they are approximate for an OSCA occupation.</p></div>';
	}
	var oscaCache = {};
	function loadOsca(c) {
		if (oscaCache[c] || !boot.oscaUrl) { return; }
		oscaCache[c] = { lead: '', tasks: [], wait: true };
		fetch(boot.oscaUrl + c, { credentials: 'omit' }).then(function (x) { return x.ok ? x.json() : Promise.reject(); }).then(function (d) { oscaCache[c] = d; render(); }, function () { oscaCache[c] = { lead: 'The description could not be loaded. Look the code up on the ABS website.', tasks: [] }; render(); });
	}
	function timeTotal(r) {
		var ts = taskShares(r), c = timeConf(r);
		if (!ts) { return '<p class="aiww-note">No times entered yet, so each task counts as an equal share. That is a low-confidence starting estimate.</p>'; }
		return '<p>Total <strong>' + num(ts.covered, 0) + '%</strong> of working time' + (ts.over ? '. <span class="aiww-plan-warn">That is more than 100%, so please lower some.</span>' : (ts.covered < 99.95 ? '. The other ' + num(100 - ts.covered, 0) + '% is recorded as unknown.' : '.')) + ' Confidence: high ' + num(c.high, 0) + '%, medium ' + num(c.medium, 0) + '%, low ' + num(c.low, 0) + '%.</p>';
	}
	/* Time, how it is known and the evidence for one task. */
	function timeInputs(r, key, share, evidence) {
		var it = r.tasks && r.tasks.items && r.tasks.items[key] || {};
		return (evidence ? '' : '<label>Share of working time <span><input type="number" min="0" max="100" step="any" data-time="' + esc(key) + '" data-tf="share" value="' + (isNum(it.share) ? it.share : '') + '" placeholder="' + (share ? 'about ' + num(share, 0) : '') + '">%</span></label>')
			+ (isNum(it.share) ? '<label>How do you know? <select data-time="' + esc(key) + '" data-tf="basis">' + opts(BASIS, it.basis || 'assumed') + '</select></label><label>Evidence <input type="text" maxlength="160" data-time="' + esc(key) + '" data-tf="ref" value="' + esc(it.ref || '') + '" placeholder="e.g. two-week time sheet, March"></label><small>Confidence: ' + CONF[engine.confidence(it.basis)] + '</small>' : '');
	}
	function ownHtml(r, kinds) {
		return ownTasks(r).map(function (x) { return '<li class="aiww-plan-own"><label>Task <textarea rows="2" maxlength="200" data-time="' + x.key + '" data-tf="text">' + esc(x.task) + '</textarea></label>' + (x.pd ? '<p class="aiww-note">From your position description' + (x.like ? '. Closest official task: ' + esc(x.like) : '. No official task chosen') + '.</p>' : '') + '<p><button type="button" class="aiww-linkbtn" data-a="own-drop" data-key="' + x.key + '">Remove this task</button></p><label>Kind <select data-time="' + x.key + '" data-tf="type">' + opts(kinds, x.type) + '</select></label><div class="aiww-plan-time">' + timeInputs(r, x.key) + '</div></li>'; }).join('');
	}
	function ownAdd() { return '<p class="aiww-plan-ownadd"><label>Add a task that isn\'t listed <input type="text" maxlength="200" data-own placeholder="e.g. Open and close the shop"></label> <button type="button" class="aiww-btn aiww-btn-quiet" data-a="own-add">Add task</button></p>'; }
	/*
	 * Tasks from a position description. The file or text is read in this browser
	 * (aiww-pd.js) and forgotten when the page closes. What it finds is a draft the
	 * person edits before it replaces the role's list. ui.pd holds the draft.
	 */
	var PDKINDS = { unknown: 'Not sure', auto: 'AI could do it', aug: 'AI could help', soft: 'Our software already does it', human: 'People keep it' };
	function pdHtml(r) {
		if (!window.aiwwPD || gallery || !r.code) { return ''; }
		var d = ui.pd && ui.pd.id === r.id && ui.pd.code === r.code ? ui.pd : null, T = taskCache[r.code], h;
		if (!d || !d.items) {
			return '<details class="aiww-plan-pd"' + (d ? ' open' : '') + '><summary>Use a position description instead</summary>'
				+ '<p>Open or paste the position description for this role and I\'ll draft its task list from it. You check and change every task before it is used.</p>'
				+ '<p><label class="aiww-btn aiww-btn-quiet aiww-plan-file">Open a Word or PDF file<input type="file" accept=".docx,.pdf,.txt" data-pd="file" class="aiww-iv-file"></label></p>'
				+ '<label>Or paste the text <textarea rows="5" maxlength="60000" data-pd="text" placeholder="Paste the whole description, or just the duties">' + esc(d && d.text || '') + '</textarea></label>'
				+ '<p><button type="button" class="aiww-btn" data-a="pd-read"' + (d && d.busy ? ' disabled' : '') + '>Find the tasks</button></p>'
				+ '<p role="status"' + (d && d.msg ? ' class="aiww-plan-warn"' : '') + '>' + esc(d ? (d.busy ? 'Reading the file…' : d.msg || '') : '') + '</p>'
				+ '<p class="aiww-note">The document is read in this browser. It is not sent anywhere or kept.</p></details>'
				+ (r.pdOld ? '<p class="aiww-plan-pdback"><button type="button" class="aiww-linkbtn" data-a="pd-back">Put back the list from before the position description</button></p>' : '');
		}
		var on = d.items.filter(function (x) { return x.on; }), gen = d.items.filter(function (x) { return x.general; }).length, none = on.filter(function (x) { return x.type === 'unknown'; }).length, used = {}, pick = { '': 'None of these' };
		if (Array.isArray(T)) { T.forEach(function (t) { pick['t' + t.i] = t.task; }); }
		on.forEach(function (x) { if (x.like !== null) { used[x.like] = 1; } });
		h = '<div class="aiww-plan-pd is-draft"><h4>Tasks found for ' + esc(r.title) + '</h4><p>I found ' + d.items.length + ' task' + (d.items.length === 1 ? '' : 's') + '. This is a draft: untick what doesn\'t belong, and change any wording.'
			+ (gen ? ' The ' + gen + ' unticked at the end ' + (gen === 1 ? 'is an obligation' : 'are obligations') + ' most jobs share, such as following policies.' : '') + (d.how === 'verbs' ? ' There was no clear duties heading, so check this list closely.' : '') + (d.more ? ' The description lists more than ' + d.items.length + ', and I left out the last ' + d.more + '.' : '') + '</p>';
		if (boot.match) {
			h += '<p><button type="button" class="aiww-btn" data-a="pd-match"' + (d.busy || !on.length || !Array.isArray(T) ? ' disabled' : '') + '>' + (d.busy ? 'Matching…' : 'Match them to official tasks for me') + '</button></p><p class="aiww-note">An AI compares the ticked tasks with the official list for this occupation, and can be wrong. Only the ticked tasks and the occupation are sent, through OpenRouter. Please take out any names first.</p>';
		} else { h += '<p class="aiww-note">Where a task is the same work as an official one, choose it. That brings in Jobs and Skills Australia\'s rating. Otherwise choose the kind yourself.</p>'; }
		h += '<p role="status"' + (d.msg ? ' class="aiww-iv-reply"' : '') + '>' + esc(d.msg || '') + '</p><ul class="aiww-plan-pdl">' + d.items.map(function (x, i) {
			return '<li data-task="pd' + i + '"' + (x.on ? '' : ' class="is-off"') + '><label class="aiww-plan-pdon"><input type="checkbox" data-pd="on" data-i="' + i + '"' + (x.on ? ' checked' : '') + '> <span>Use this task</span></label><textarea rows="2" maxlength="200" data-pd="task" data-i="' + i + '" aria-label="Task ' + (i + 1) + '">' + esc(x.text) + '</textarea>'
				+ (x.on ? '<div class="aiww-plan-time"><label>Closest official task <select data-pd="like" data-i="' + i + '">' + opts(pick, x.like === null ? '' : 't' + x.like) + '</select></label><label>Kind <select data-pd="type" data-i="' + i + '">' + opts(PDKINDS, x.type) + '</select></label></div>' : '') + '</li>';
		}).join('') + '</ul><p><button type="button" class="aiww-linkbtn" data-a="pd-add">Add another task</button></p>';
		if (d.left.length) { h += '<details class="aiww-plan-pdx" data-pdk="left"' + (d.show.left ? ' open' : '') + '><summary>Lines I left out (' + d.left.length + ')</summary><p class="aiww-note">Add any that are really tasks.</p><ul>' + d.left.map(function (t, i) { return '<li>' + esc(t) + ' <button type="button" class="aiww-linkbtn" data-a="pd-left" data-i="' + i + '">Add</button></li>'; }).join('') + '</ul></details>'; }
		if (Array.isArray(T)) {
			var rest = T.filter(function (t) { return !used[t.i]; });
			if (rest.length) { h += '<details class="aiww-plan-pdx" data-pdk="rest"' + (d.show.rest ? ' open' : '') + '><summary>Official tasks not linked to your description (' + rest.length + ')</summary><p class="aiww-note">These come off the role\'s list unless you tick them.</p><ul>' + rest.map(function (t) { return '<li><label><input type="checkbox" data-pd="keep" data-i="' + t.i + '"' + (d.keep[t.i] ? ' checked' : '') + '> ' + esc(t.task) + '</label></li>'; }).join('') + '</ul></details>'; }
		}
		return h + (none ? '<p class="aiww-note">' + none + ' ticked task' + (none === 1 ? ' is' : 's are') + ' marked "Not sure". Not sure counts as work AI doesn\'t change until you sort it.</p>' : '')
			+ '<p class="aiww-iv-go"><button type="button" class="aiww-btn" data-a="pd-use"' + (on.length && !d.busy ? '' : ' disabled') + '>Use ' + (on.length === 1 ? 'this task' : 'these ' + on.length + ' tasks') + '</button> <button type="button" class="aiww-btn aiww-btn-quiet" data-a="pd-stop">Cancel</button></p><p class="aiww-note">You can still change, add or remove tasks afterwards.</p></div>';
	}
	/* Redraw after something arrives, but not while someone is typing. */
	function pdDraw() {
		var a = document.activeElement;
		if (a && root.contains(a) && (a.tagName === 'TEXTAREA' || (a.tagName === 'INPUT' && a.type !== 'checkbox' && a.type !== 'file'))) { a.addEventListener('blur', function () { setTimeout(render, 0); }, { once: true }); return; }
		render();
	}
	function pdFound(d, text) {
		var got = window.aiwwPD.parse(text), item = function (t) { return { text: t.text, on: !t.general, general: t.general, like: null, type: 'unknown' }; };
		d.busy = false; d.text = text.slice(0, 60000);
		if (!got.tasks.length) { d.msg = 'I couldn\'t find any duties in that. Try pasting only the duties, one on each line.'; return; }
		d.items = got.tasks.filter(function (t) { return !t.general; }).concat(got.tasks.filter(function (t) { return t.general; })).map(item);
		d.left = got.left; d.more = got.more; d.how = got.how; d.keep = {}; d.show = {}; d.msg = ''; d.text = '';
		if (!taskCache[d.code] || taskCache[d.code] === 'error') { fetchTasks(d.code); }
	}
	function pdLink(d, x, i) { var t = OCC[d.code].t.charAt(i); x.like = i; x.type = KIND[t] || 'unknown'; }
	function pdMatch(d) {
		var on = d.items.filter(function (x) { return x.on && x.text; }).slice(0, 60), sent = on.map(function (x) { return x.text; }), oops = 'I could not match them just now. Try again in a moment, or choose them yourself.';
		d.busy = true; d.msg = ''; render();
		fetch(boot.match, { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ code: d.code, duties: sent }) })
			.then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw { say: j && j.message }; } return j.match || []; }); })
			.then(function (m) {
				var n = 0;
				// A task reworded or already linked by the person while waiting is left alone.
				on.forEach(function (x, i) { if (typeof m[i] === 'number' && x.text === sent[i] && x.like === null && x.type === 'unknown' && m[i] < OCC[d.code].t.length) { pdLink(d, x, m[i]); x.ai = true; n++; } });
				d.msg = n ? 'I matched ' + n + ' of ' + on.length + '. Please check each one. For the rest, choose the kind yourself or leave them as not sure.' : 'None of them is clearly the same as an official task. Choose the kind for each one yourself.';
			}, function (e) { d.msg = e && e.say || oops; })
			.then(function () { d.busy = false; if (ui.pd === d) { pdDraw(); } });
	}
	/* The draft becomes the role's list. The old list is kept so it can be put back. */
	function pdUse(d, r) {
		var T = taskCache[r.code], types = OCC[r.code].t;
		r.pdOld = r.pdOld || JSON.stringify([r.tasks || null, r.list || null]);
		r.tasks = r.tasks || { items: {}, extra: [] }; r.list = { set: {}, ok: false }; r.sign = null;
		Object.keys(r.tasks.items).forEach(function (k) { if (k.indexOf('own:') === 0 ? r.tasks.items[k].src === 'pd' : k.indexOf(r.code + ':') === 0) { delete r.tasks.items[k]; } });
		types.split('').forEach(function (t, i) { if (!d.keep[i] || d.items.some(function (x) { return x.on && x.like === i; })) { setListTask(r, i, 'off'); } });
		d.items.forEach(function (x) {
			if (!x.on || !x.text) { return; }
			var o = Array.isArray(T) && x.like !== null ? T.filter(function (t) { return t.i === x.like; })[0] : null;
			r.tasks.items['own:' + (S.seq++)] = { on: true, text: x.text, type: x.type, src: 'pd', like: o ? o.task : '' };
		});
		ui.pd = null;
	}
	function signHtml(r) {
		var gaps = signGaps(r), s = r.sign || {}, was = r.sign && !signOk(r);
		if (signOk(r)) { return '<div class="aiww-plan-sign"><p><span class="aiww-emp-conf is-exact">Signed off</span> by ' + esc(s.name) + ', ' + esc(s.pos) + ', ' + esc(s.date) + '. <button type="button" class="aiww-linkbtn" data-a="sign-no">Undo</button></p></div>'; }
		return '<div class="aiww-plan-sign"><p><strong>Sign off this role</strong></p>' + (was ? '<p class="aiww-plan-warn">Something changed since it was signed off, so please check it again.</p>' : '')
			+ (gaps.length ? '<p class="aiww-note">First: ' + gaps.join('; ') + '. Until then the report marks this role as not checked by the employer.</p>'
				: '<div class="aiww-plan-time"><label>Your name <input type="text" maxlength="80" data-sign="name" value="' + esc(s.name || '') + '"></label><label>Position <input type="text" maxlength="80" data-sign="pos" value="' + esc(s.pos || '') + '"></label></div><p><button type="button" class="aiww-btn" data-a="sign-yes">These tasks and times are right</button></p><p class="aiww-note">Your name goes in this plan and its report.</p>') + '</div>';
	}
	/* Who tested one of the figures. Shown beside it wherever it is set for the whole organisation. */
	function testHtml(f) {
		if (TESTED.indexOf(f) < 0) { return ''; }
		var t = S.tested[f] || {}, on = t.st && t.st !== 'none', lapsed = on && t.sig !== testSig(f);
		return '<div class="aiww-plan-test"><label>Has anyone tested this figure? <select data-test="' + f + '" data-tk="st">' + opts(TESTS, t.st || 'none') + '</select></label>'
			+ (on ? '<label>Who checked it <input type="text" maxlength="100" data-test="' + f + '" data-tk="by" value="' + esc(t.by || '') + '" placeholder="Name and position"></label><label>What it rests on <input type="text" maxlength="200" data-test="' + f + '" data-tk="ref" value="' + esc(t.ref || '') + '" placeholder="e.g. usage logs, 4-week pilot"></label>' : '')
			+ (lapsed ? '<p class="aiww-plan-warn">The figure has changed since it was tested. <button type="button" class="aiww-linkbtn" data-a="test-again" data-f="' + f + '">The test covers the new figure</button></p>' : (on && testOf(f) === 'none' ? '<p class="aiww-note">Add who checked it and what it rests on for the test to count.</p>' : ''))
			+ (t.st === 'independent' ? '<p class="aiww-note">Independent means someone who did not propose the tool and does not gain from it. A supplier\'s own figures never count.</p>' : '') + '</div>';
	}
	function confirmList(r, ok) {
		if (!listMix(r)) { return; }
		r.list = r.list || { set: {}, ok: false }; r.list.ok = ok;
		if (ok && r.status === 'suggested') { r.status = 'confirmed'; }
	}
	/* Shares spread by task list, worked out once for each calculation. */
	var pools = null;
	function groupShare(r, f) {
		var d = S.depts[r.dept || 'Unassigned'];
		return d && isNum(d[f]) ? { v: d[f], src: 'department' } : (isNum(S.defaults[f]) ? { v: S.defaults[f], src: 'organisation' } : null);
	}
	function pooled(r, f) {
		if (!pools) {
			pools = {};
			['autoShare', 'augShare'].forEach(function (g) {
				var by = {};
				S.roles.forEach(function (x) {
					var ts = taskShares(x), e = groupShare(x, g);
					if (!e || !listOk(x) || (ts && !ts.over) || (x.ov && isNum(x.ov[g]))) { return; }
					var k = e.src === 'department' ? 'd:' + (x.dept || 'Unassigned') : 'org', m = listMix(x);
					by[k] = by[k] || { v: e.v, rows: [] };
					by[k].rows.push({ id: x.id, fte: isNum(x.fte) ? x.fte : 0, frac: m[g === 'autoShare' ? 'auto' : 'aug'] / m.n });
				});
				Object.keys(by).forEach(function (k) { engine.spread(by[k].rows, by[k].v / 100).forEach(function (v, i) { pools[by[k].rows[i].id + g] = 100 * v; }); });
			});
		}
		return pools[r.id + f];
	}

	/* Effective value of a field for a row, in percent, with where it came from. */
	function eff(r, f) {
		if (f === 'autoShare' || f === 'augShare') {
			var ts = taskShares(r);
			if (ts && !ts.over) { return { v: f === 'autoShare' ? ts.auto : ts.aug, src: 'tasks' }; }
		}
		if (r.ov && isNum(r.ov[f])) { return { v: r.ov[f], src: 'role' }; }
		if (f === 'autoShare' || f === 'augShare') { var ps = pooled(r, f); if (isNum(ps)) { return { v: ps, src: 'list' }; } }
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
		var v = {};
		FIELDS.forEach(function (f) { v[f] = eff(r, f).v; });
		if (preset) { ['autoAdopt', 'autoSaving', 'augAdopt', 'augGain'].forEach(function (f) { v[f] = PRESETS[preset][f]; }); }
		var p = function (x) { return isNum(x) ? x / 100 : null; };
		var a = p(v.autoShare), u = p(v.augShare);
		var automation = a === 0 ? [] : (a !== null && isNum(v.autoAdopt) && isNum(v.autoSaving) ? [{ share: a, adoption: v.autoAdopt / 100, netSaving: v.autoSaving / 100 }] : null);
		var augmentation = u === 0 ? [] : (u !== null && isNum(v.augAdopt) && isNum(v.augGain) ? [{ share: u, adoption: v.augAdopt / 100, outputGain: v.augGain / 100 }] : null);
		return { fte: isNum(r.fte) ? r.fte : null, growth: growthProp(v.growth), automation: automation, augmentation: augmentation, newDemand: engine.addedWork(r.newWork, r.newKind), raw: v };
	}
	function compute(preset) {
		pools = null;
		var t = { baseline: 0, modelled_fte: 0, demand: 0, auto: 0, aug: 0, gross: 0, newWork: 0, projected: 0, net: 0, unmodelled_fte: 0, errors: 0, value: 0, costFte: 0, signedFte: 0, signedNet: 0 };
		var rows = S.roles.map(function (r) {
			var i = rowInputs(r, preset), why = [], c = null, err = '';
			if (!isNum(r.fte)) { why.push('FTE not entered'); }
			if (i.growth === null) { why.push('growth not set'); }
			if (i.automation === null) { why.push('automation share, adoption or saving not set'); }
			if (i.augmentation === null) { why.push('augmentation share, adoption or gain not set'); }
			var ts = taskShares(r);
			if (ts && ts.over) { why.push('task time shares add to more than 100%'); }
			if (isNum(r.fte) && i.growth !== null) {
				c = engine.roleCapacity(i);
				if (c && c.error) { err = c.error; c = null; }
			}
			t.baseline += isNum(r.fte) ? r.fte : 0;
			if (c) {
				t.modelled_fte += r.fte; t.demand += c.demand; t.auto += c.autoCapacity; t.aug += c.augCapacity; t.gross += c.grossReleased; t.newWork += c.newDemand; t.projected += c.projected; t.net += c.netReleased;
				if (signOk(r)) { t.signedFte += r.fte; t.signedNet += c.netReleased; }
				if (isNum(r.cost)) { t.value += c.netReleased * r.cost; t.costFte += r.fte; }
			} else {
				t.unmodelled_fte += isNum(r.fte) ? r.fte : 0;
				if (err) { t.errors++; }
			}
			return { r: r, i: i, c: c, err: err, why: why };
		});
		return { rows: rows, t: t };
	}

	/* How the plan compares with measured results, as text parts shared by the results and the report. */
	function benchmark(m) {
		var gains = m.rows.filter(function (x) { return x.c && x.c.augCapacity > 0; }).map(function (x) { return x.i.raw.augGain; }).filter(isNum);
		return engine.benchmark(m.t.gross, m.t.demand, gains, boot.bench);
	}
	/* How far along the usual adoption curve the plan's take-up sits. Context only: it changes no figure. */
	function takeupHtml(m) {
		var c = engine.takeup(m.rows.filter(function (x) { return x.c; }).map(function (x) { return Object.assign({ demand: x.c.demand }, x.i.raw); }));
		if (!c) { return ''; }
		return '<p>Your plan counts on AI being used for about <strong>' + num(c.pct, 0) + '% of the work it suits</strong>. New technology usually starts with a few early adopters, about one person in six, and reaches most people later. ' + {
			early: 'Early adopters alone could carry this much, so it\'s a cautious level.',
			majority: 'To get there you need the early majority as well. They usually wait to see it work for someone they trust.',
			late: 'To get there you need the late majority as well. They usually wait until most people around them use it and it has proved itself.',
			all: 'To get there you need nearly everyone, including people who are the last to change.'
		}[c.stage] + ' <a href="https://www.imd.org/blog/innovation/diffusion-of-innovation-theory/" target="_blank" rel="noopener">How new ideas spread (Rogers)</a>.</p>';
	}
	/* How businesses in the same industry and of the same size compare (aiww-compare.js). Changes no figure. */
	var COMPARE = boot.industry && window.aiwwCompare ? window.aiwwCompare(boot.industry, esc) : null;
	function compareHtml() { return COMPARE ? COMPARE.html(S.bench.ind, S.profile.size, S.bench.use) : ''; }
	function benchmarkHtml(m) {
		var b = benchmark(m), T = boot.bench && boot.bench.time;
		if (!b) { return ''; }
		var link = function (s, text) { return '<a href="' + esc(s.url) + '" target="_blank" rel="noopener">' + esc(text) + '</a>'; };
		var h = '<p>With these answers, AI saves <strong>' + num(b.pct, 1) + '% of all working time</strong> once it\'s fully in place. ' + link(T, 'A study of ' + T.where) + ' measured about <strong>' + num(b.measured, 0) + '%</strong> for people using AI chatbots.</p>'
			+ '<p>' + (b.above ? 'This plan is ' + (b.times < 1.5 ? 'a little above that' : 'about ' + num(b.times, b.times < 10 ? 1 : 0) + ' times that') + '. Newer tools may do better, but treat it as a stretch target and time a few real tasks before you rely on it. ' : 'This plan is within what has been measured. ') + 'At the measured rate, your team would save about <strong>' + hours(b.atMeasured) + ' hours a week</strong>.</p>';
		if (b.gainAbove) { h += '<p>Your figure for how much more people get done with AI (' + num(b.gain, 0) + '%) is above the averages measured inside real companies: ' + boot.bench.gain.map(function (g) { return link(g, num(g.pct, 0) + '% for ' + g.where); }).join(' and ') + '.</p>'; }
		return h + takeupHtml(m) + '<p class="aiww-note">No study in our library measures how much of a workplace will take AI up, or the time saved on fully automated work after checking. Those figures are estimates.</p>';
	}

	/*
	 * What AI could mean for a role's skills, from the same task list: tasks to hand
	 * over, tasks to learn to do with AI, and tasks people keep. Null until its tasks load.
	 */
	function outlook(r) {
		var types = listTypes(r), T = taskCache[r.code], o = { auto: [], aug: [], soft: [], human: [], unknown: [], ok: listOk(r), mix: listMix(r) };
		if (!types || !Array.isArray(T)) { return null; }
		T.forEach(function (t) { if (o[types[t.i]]) { o[types[t.i]].push(t.task); } });
		ownTasks(r).forEach(function (x) { o[x.type].push(x.task); });
		o.gaps = capGaps().filter(function (g) { return g.dept === (r.dept || 'Unassigned') && !g.unknown && /^(AI literacy|Practical AI skills|Critical evaluation|Human oversight)$/.test(g.cap); }).slice(0, 2);
		o.guess = (S.cap.depts[r.dept || 'Unassigned'] || {}).ev === 'assumed';
		o.studies = (OCC[r.code].s || []).map(function (id) { return (boot.studies || {})[id]; }).filter(Boolean).slice(0, 2);
		return o;
	}
	var OUTLOOK = [['auto', 'Hand over', 'AI could do a defined part, and a person checks it.', 'Keep in practice: do some of these without AI now and then, so mistakes still get noticed.'],
		['aug', 'Build', 'A person stays in charge and AI helps.', 'Learn to: ask AI for useful work on these, check what comes back, and fix it.'],
		['human', 'Keep', 'People do these, with little or no help from AI.', 'Protect time and training for these. They are what the role still depends on.']];
	/* The report's version: only the kinds that have tasks, since what each kind means is said once for all roles. */
	function outlookRows(o) {
		return OUTLOOK.concat([['soft', 'Existing software'], ['unknown', 'Not sorted']]).filter(function (c) { return o[c[0]].length; }).map(function (c) {
			return '<div class="r-ol is-' + c[0] + '"><strong>' + c[1] + '</strong><ul class="t">' + o[c[0]].map(function (t) { return '<li>' + esc(t) + '</li>'; }).join('') + '</ul></div>';
		}).join('');
	}
	/* The three columns for one role, for the results screen. */
	function outlookHtml(o) {
		return '<div class="aiww-ol">' + OUTLOOK.map(function (c) {
			var list = o[c[0]];
			return '<div class="is-' + c[0] + '"><h5>' + c[1] + '</h5><p>' + c[2] + '</p>' + (list.length ? '<ul>' + list.map(function (t) { return '<li>' + esc(t) + '</li>'; }).join('') + '</ul><p><em>' + c[3] + '</em>'
				+ (c[0] === 'aug' && o.gaps.length ? (o.guess ? ' Your starting estimates suggest a gap in ' : ' Your ratings show a gap in ') + o.gaps.map(function (g) { return lc(g.cap) + ' (level ' + g.v + ', target ' + g.t + ')'; }).join(' and ') + '.' : '') + '</p>' : '<p>Nothing on this list.</p>') + '</div>';
		}).join('') + '</div>' + (o.soft.length ? '<p class="aiww-note">Already done by ordinary software, so not counted as something AI could do: ' + esc(o.soft.join('; ')) + '</p>' : '') + (o.unknown.length ? '<p class="aiww-note">Not sorted yet: ' + esc(o.unknown.join(' ')) + '</p>' : '')
			+ (o.studies.length ? '<p class="aiww-note"><strong>Research on this kind of work:</strong> ' + o.studies.map(function (s) { return esc(s.f) + ' <a href="' + esc(s.u) + '" target="_blank" rel="noopener">' + esc(s.n) + '</a>.'; }).join(' ') + '</p>' : '');
	}
	/*
	 * The skills a role leans on: a starting list from the US O*NET database that the
	 * employer can cut, add to and confirm. It never feeds a figure. Changes belong to
	 * the occupation they were made for, so a new occupation starts again.
	 */
	function skillState(r) { return r.sk && r.sk.code === r.code ? r.sk : { code: r.code, off: {}, own: [], ok: false }; }
	function skillsOf(r) {
		var k = r.code && skillCache[r.code], st = skillState(r), all;
		if (!k) { return null; }
		all = k.core.map(function (x) { return { n: x[0], d: x[1], kind: 'core' }; }).concat(k.more.map(function (x) { return { n: x[0], d: x[1], kind: 'more' }; }));
		return { fit: k.fit, jobs: k.jobs, low: k.low, soft: k.soft, ok: st.ok, off: all.filter(function (x) { return st.off[x.n]; }), on: all.filter(function (x) { return !st.off[x.n]; }).concat(st.own.map(function (n) { return { n: n, d: '', kind: 'own' }; })) };
	}
	function skillsNote() {
		var s = boot.skillSource || {};
		return 'The skills are a starting point from US data, not a measure of your people. They are adapted from the <a href="' + esc(s.url || '') + '" target="_blank" rel="noopener">' + esc(s.source || '') + '</a>, <a href="' + esc(s.licenceUrl || '') + '" target="_blank" rel="noopener">' + esc(s.licence || '') + '</a>. We matched its jobs to Australian occupations, chose which skills to show and reworded their names. USDOL/ETA has not approved, endorsed or tested these changes. The list changes no figure.';
	}
	var SKILL_KIND = { core: 'Matters most', more: 'Matters more here than in most jobs', own: 'Added by you' };
	function skillsHtml(r) {
		var k = skillsOf(r), h;
		if (!k) { return ''; }
		h = '<div class="aiww-sk" data-row="' + esc(r.id) + '"><h5>Skills this job leans on <span class="aiww-emp-conf ' + (k.ok ? 'is-exact">Confirmed' : 'is-possible">Starting list') + '</span></h5>'
			+ (k.fit === 'none' ? '<p>This occupation mixes jobs that are too different to suggest a list. Add the skills that matter here.</p>' : '');
		['core', 'more', 'own'].forEach(function (g) {
			var l = k.on.filter(function (x) { return x.kind === g; });
			if (l.length) { h += '<p><strong>' + SKILL_KIND[g] + '</strong></p><ul>' + l.map(function (x) { return '<li><span><strong>' + esc(x.n) + '</strong>' + (x.d ? '<small>' + esc(x.d) + '</small>' : '') + '</span><button type="button" class="aiww-linkbtn" data-a="sk-off" data-n="' + esc(x.n) + '" aria-label="Remove ' + esc(x.n) + '">Remove</button></li>'; }).join('') + '</ul>'; }
		});
		if (k.low && k.fit !== 'none') { h += '<p>None of these general skills stands out strongly for this job. Its tasks tell you more.</p>'; }
		if (k.off.length) { h += '<p class="aiww-note">Removed: ' + k.off.map(function (x) { return esc(x.n) + ' <button type="button" class="aiww-linkbtn" data-a="sk-on" data-n="' + esc(x.n) + '" aria-label="Put back ' + esc(x.n) + '">Put back</button>'; }).join(', ') + '</p>'; }
		h += '<p class="aiww-plan-ownadd"><label>Add a skill <input type="text" maxlength="80" data-sk-own placeholder="e.g. Manual handling"></label> <button type="button" class="aiww-btn aiww-btn-quiet" data-a="sk-add">Add skill</button></p>';
		if (k.soft.length) { h += '<p><strong>Software often asked for in US job ads:</strong> ' + esc(k.soft.join(', ')) + '.</p>'; }
		return h + '<p><button type="button" class="aiww-btn aiww-btn-quiet" data-a="' + (k.ok ? 'sk-no">Change my mind' : 'sk-yes">Yes, these fit the job') + '</button></p>'
			+ (k.jobs.length ? '<p class="aiww-note">Based on the US job' + (k.jobs.length > 1 ? 's' : '') + ': ' + esc(k.jobs.join('; ')) + '.' + (k.fit === 'part' ? ' This is only a loose match, so check it carefully.' : '') + '</p>' : '') + '</div>';
	}
	/* The report's version, one line for skills and one for software. */
	function skillsRows(r) {
		var k = skillsOf(r);
		if (!k || !(k.on.length || k.soft.length)) { return ''; }
		return '<div class="r-ol is-skill"><strong>Skills</strong><div>' + (k.on.length ? '<p>' + esc(k.on.map(function (x) { return x.n; }).join(', ')) + '.</p>' : '')
			+ (k.soft.length ? '<p>Software often asked for in US job ads: ' + esc(k.soft.join(', ')) + '.</p>' : '')
			+ '<p>' + (k.ok ? 'Confirmed by the organisation.' : 'Starting list from US data' + (k.fit === 'part' ? ', a loose match' : '') + ', not confirmed.') + '</p></div></div>';
	}
	/* Why each column is there, with its source. */
	function outlookWhy() {
		var E = boot.bench && boot.bench.skills || {}, row = function (k, t) { var e = E[k]; return e ? '<li><strong>' + t + '</strong> ' + esc(e.text) + ' <a href="' + esc(e.url) + '" target="_blank" rel="noopener">' + esc(e.name) + '</a>.</li>' : ''; };
		return '<ul class="t aiww-emp-list">' + row('hand', 'Keep practising what you hand over.') + row('build', 'Build checking skills, not only AI skills.') + row('keep', 'Keep people on what AI does badly.') + '</ul>';
	}
	function listNote() {
		var s = boot.taskSource || {};
		return 'The tasks are the official ones for each occupation (ANZSCO v1.3). How they are sorted starts as an estimate from <a href="' + esc(s.url || '') + '" target="_blank" rel="noopener">Jobs and Skills Australia\'s task scores</a>, which JSA made with an AI model. Our rule: a task is one AI could do when its automation score is at least 0.7 and no lower than its augmentation score, one AI could help with when its augmentation score is at least 0.5, and otherwise one for people. Until you enter times, every task counts the same, because we found no reliable data on how long each takes. Work that ordinary software already does is kept apart from AI.';
	}
	/* Loads the official tasks for these occupations, then calls back once. */
	function loadTasks(codes, then) {
		var left = codes.filter(function (c, i) { return c && OCC[c] && OCC[c].t && !Array.isArray(taskCache[c]) && codes.indexOf(c) === i; }), n = left.length;
		if (!n) { then(); return; }
		left.forEach(function (c) {
			taskCache[c] = 'loading';
			fetch(boot.tasksUrl + c, { credentials: 'omit' }).then(function (r) { return r.ok ? r.json() : Promise.reject(); })
				.then(function (d) { taskCache[c] = d.tasks; skillCache[c] = d.skills; }, function () { taskCache[c] = 'error'; })
				.then(function () { if (!--n) { then(); } });
		});
	}
	function roleCodes() { return S.roles.map(function (r) { return r.code; }); }

	/*
	 * A percentage return reads as a promise. While a critical check is open it is left
	 * out everywhere, and the payback and dollar figures stay as they are.
	 */
	function returnHeld(R, t) {
		var n = (R || readinessState()).reviewRequired.length, lv = testLevel(t || compute().t);
		return n || lv !== 'independent' ? { n: n, test: lv } : null;
	}
	function heldWhy(h) { return [h.n ? h.n + ' critical safety check' + (h.n > 1 ? 's are' : ' is') + ' open' : '', h.test === 'none' ? 'the adoption and time figures have not been tested' : (h.test === 'internal' ? 'no one independent has checked the tests' : '')].filter(Boolean).join(' and '); }
	function heldText(h) { return 'The return percentage is left out while ' + heldWhy(h) + '. ' + (h.test === 'none' ? 'Payback and dollar figures are an illustration only, and are not reduced.' : 'Payback and dollar figures are shown, and are not reduced.'); }

	/* Readiness, with answers stored as 0..4, 'u' (not known / need advice) or absent. */
	function readinessState() {
		var resp = {};
		QUESTIONS.forEach(function (q) { var a = S.ready.answers[q[0]]; resp[q[0]] = isNum(a) ? a : null; });
		var R = engine.readiness(resp);
		R.needAdvice = QUESTIONS.filter(function (q) { return S.ready.answers[q[0]] === 'u'; }).map(function (q) { return q[0]; });
		R.answeredAny = QUESTIONS.some(function (q) { return S.ready.answers[q[0]] !== undefined && S.ready.answers[q[0]] !== ''; });
		R.evidence = {};
		Object.keys(EVIDENCE).forEach(function (k) { R.evidence[k] = 0; });
		QUESTIONS.forEach(function (q) { if (isNum(S.ready.answers[q[0]])) { var e = S.ready.evidence[q[0]] || 'self'; R.evidence[e]++; } });
		// A critical item is never cleared by a starting estimate, whatever its value.
		R.reviewRequired = engine.CRITICAL.filter(function (q) { return R.reviewRequired.indexOf(q) > -1 || S.ready.evidence[q] === 'assumed'; });
		R.hr = engine.hrFlags(S.ready.answers);
		return R;
	}
	/*
	 * The warning shown wherever savings are shown. The figures themselves are never reduced.
	 * link(id, text) makes a link to the question where there is one; brief leaves out the evidence.
	 */
	function warnings(R, link, brief) {
		var n = R.reviewRequired.length, ev = boot.bench && boot.bench.people || {}, list = [];
		link = link || function (id, text) { return text; };
		if (!n && !R.hr.length) { return ''; }
		if (n) { list.push('<strong>Not implementation-ready.</strong> ' + n + ' critical safety check' + (n > 1 ? 's aren\'t' : ' isn\'t') + ' settled: ' + R.reviewRequired.map(function (q) { return link(q, CRIT_NAME[q]) + ' (' + q + ')'; }).join(', ') + '.'); }
		R.hr.forEach(function (f) {
			var q = HR.filter(function (x) { return x[0] === f.id; })[0], e = ev[f.id];
			list.push('<strong>' + (f.id === 'HR1' ? 'Clear purpose' : 'Trust in the technology') + ': ' + (f.known ? 'not in place yet' : 'not checked yet') + '.</strong> ' + esc(q[f.known ? 3 : 4]) + (brief || !e ? '' : ' ' + esc(e.text) + ' <a href="' + esc(e.url) + '" target="_blank" rel="noopener">' + esc(e.name) + '</a>.') + (link(f.id, '') ? ' ' + link(f.id, f.known ? 'Change this answer' : 'Answer this') : ''));
		});
		return '<div class="aiww-plan-alert" role="note"><p class="aiww-plan-alert-h"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M12 3 1.8 21h20.4z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M12 9.5v5M12 17.2v.6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg> Warning: don\'t count on these savings yet</p><ul><li>' + list.join('</li><li>') + '</li></ul>'
			+ '<p>' + (R.hr.length && ev.backing && !brief ? esc(ev.backing.text) + ' <a href="' + esc(ev.backing.url) + '" target="_blank" rel="noopener">' + esc(ev.backing.name) + '</a>. ' : '') + 'The savings figures have not been reduced for any of this. Treat them as what might be possible once these are settled.</p></div>';
	}
	/* How a critical item stands, for the lists of what to review. */
	function ratedText(q) { var v = S.ready.answers[q]; return S.ready.evidence[q] === 'assumed' && isNum(v) ? 'starting estimate, not confirmed' : (isNum(v) ? 'rated ' + v : 'unknown'); }
	/* The person has set this value themselves: it is no longer a starting estimate. */
	function own(k) { delete S.iv.est[k]; delete S.iv.ai[k]; }
	/* Assumptions still on an estimate, by name: all of them, or only those from the level (false) or suggested by AI (true). */
	function estimated(ai) {
		var on = function (f) { return S.iv.est[f] && (ai === undefined || !!S.iv.ai[f] === ai); };
		return FIELDS.filter(on).map(function (f) { return lc(LABEL[f]); }).concat(on('start') || on('years') ? ['deployment timing'] : []).concat(on('horizon') ? ['planning horizon'] : []);
	}
	function lc(t) { return /^[A-Z]{2}/.test(t) ? t : t.charAt(0).toLowerCase() + t.slice(1); }
	function stage(score) {
		if (!isNum(score)) { return 'Not available'; }
		return score < 25 ? 'Initial' : score < 50 ? 'Developing' : score < 75 ? 'Established' : 'Demonstrated';
	}
	function hrRated(id) { var a = S.ready.answers[id]; return isNum(a) ? 'Rated ' + a + ' of 4' : (a === 'u' ? 'Not known' : 'Not answered'); }
	function qText(id) { for (var i = 0; i < QUESTIONS.length; i++) { if (QUESTIONS[i][0] === id) { return QUESTIONS[i][1]; } } return id; }

	/* Who to involve, from weak or unknown domains and open critical items. Fair Work advice always applies to staff changes. */
	function adviceRouting(R) {
		var out = [];
		engine.DOMAIN_IDS.forEach(function (d) {
			var s = R.domains[d].score;
			if (s === null || s < 50 || R.reviewRequired.some(function (q) { return q.charAt(0) === d; })) { out.push({ domain: DOMAINS[d].name, score: s, who: DOMAINS[d].advice, why: DOMAINS[d].name + (s === null ? ': not enough answers to score' : ': ' + Math.round(s) + ' of 100') }); }
		});
		if (R.hr.length) { out.push({ who: 'Your HR or people lead', why: 'Purpose and trust: agree what AI is for, tell staff plainly, and let them test the tools before they rely on them' }); }
		out.push({ who: 'HR and your own Fair Work or employment-law advice', why: 'Any change to roles, duties, hours or headcount, including consultation about major change' });
		return out;
	}
	/* A timing suggestion the user can choose to apply. A planning heuristic, not a multiplier on capacity. */
	function suggestedTiming(R) {
		if (R.reviewRequired.length || R.overall === null) { return { start: 2, years: 3, why: 'critical controls are unknown or weak, so year 1 is for resolving them and a supervised pilot' }; }
		if (R.overall < 50) { return { start: 1, years: 3, why: 'readiness is developing, so start with a measured pilot and scale over three years' }; }
		if (R.overall < 75) { return { start: 1, years: 2, why: 'readiness is established, so a two-year ramp after a pilot is plausible' }; }
		return { start: 1, years: 1, why: 'readiness is demonstrated, though each use case still needs its own review' };
	}

	/* Hours of AI learning per person in each year after the first: ongoing learning, and induction for the share who are new. */
	function learnAgain(first, refresh, turnover) { return refresh + first * turnover / 100; }
	/* Year-by-year capacity and money, from the deployment ramp. */
	function yearly(t) {
		if (!isNum(S.ramp.start) || !isNum(S.ramp.years)) { return null; }
		var F = S.fin, rows = [], cum = 0, payback = null;
		var finKeys = ['cashPct', 'avoidPct', 'servicePct', 'margin', 'other', 'oneOff', 'training', 'ongoing', 'advice'];
		var missing = finKeys.filter(function (k) { return !isNum(F[k]); });
		var alloc = (F.cashPct || 0) + (F.avoidPct || 0) + (F.servicePct || 0);
		for (var y = 1; y <= S.horizon; y++) {
			var k = engine.ramp(y, S.ramp.start, S.ramp.years), net = t.net * k, value = t.value * k, row = { y: y, k: k, net: net, value: value, fin: null };
			if (!missing.length && alloc <= 100.0001) {
				var pos = Math.max(0, value);
				var cost = (y === S.ramp.start ? F.oneOff + F.training : 0) + (y >= S.ramp.start ? F.ongoing : 0) + (y > S.ramp.start ? F.learning || 0 : 0) + (y === 1 ? F.advice : 0) + Math.max(0, -value);
				row.cash = pos * F.cashPct / 100; row.avoided = pos * F.avoidPct / 100; row.margin = F.margin * k; row.other = F.other * k; row.cost = cost;
				row.fin = engine.financial({ cashSavings: row.cash, avoidedCost: row.avoided, incrementalMargin: row.margin, otherBenefit: row.other, cost: cost });
				if (row.fin && !row.fin.error) { cum += row.fin.net; row.cum = cum; if (payback === null && cum >= 0 && y >= S.ramp.start) { payback = y; } }
			}
			rows.push(row);
		}
		return { rows: rows, missing: missing, alloc: alloc, payback: payback, cum: cum };
	}

	/* Occupation search: official names and known titles; the user always confirms. */
	function search(q) { return (matcher() ? matcher().search(q) : []).map(function (c) { return OCC[c]; }); }
	/* The occupation a title is certain enough to be, or null: then the person picks. Same rules as the quick tools (aiww-titles.js). */
	var titles = null;
	function matcher() {
		if (!titles && window.AIWWTitles) {
			var names = {};
			boot.occ.forEach(function (o) { names[o.c] = o.n; });
			titles = new window.AIWWTitles(boot.titles, names);
		}
		return titles;
	}
	function matchTitle(title) { return matcher() ? matcher().match(title) : { code: '', how: '', alternatives: [] }; }
	function exact(title) { return matchTitle(title).code || null; }
	function severalNote(title) { return matchTitle(title).how === 'several' ? 'This title is used for different jobs, so I haven\'t guessed. Pick the one closest to the work.' : ''; }
	/* The closest occupations for a role with none, one press each, and a search for the rest. */
	function quickPick(r) {
		if (r.code || ui.searchFor === r.id) { return ''; }
		if (r.left) { return '<span class="aiww-map-quick">Left without an occupation. <button type="button" class="aiww-linkbtn" data-a="map">Choose one</button></span>'; }
		var m = matchTitle(r.title), why = { several: 'Used for different jobs. Which is closest?', unscored: 'There is no AI exposure score for this job. Pick the nearest one.' }[m.how] || (m.alternatives.length ? 'I don\'t know this title. Is one of these close?' : 'I don\'t know this title. Search for a job like it.');
		return '<span class="aiww-map-quick"><span>' + why + '</span>' + m.alternatives.slice(0, 4).map(function (c) { return '<button type="button" class="aiww-map-chip" data-a="pick" data-code="' + c + '" aria-label="' + esc(r.title + ': ' + OCC[c].n) + '">' + esc(OCC[c].n) + '</button>'; }).join('') + '<button type="button" class="aiww-linkbtn" data-a="map" aria-label="Search for an occupation for ' + esc(r.title) + '">' + (m.alternatives.length ? 'Something else' : 'Search') + '</button></span>';
	}
	/* How much of the team is matched to an occupation. People with no match still count in the time figures, on general answers only. */
	function covered() {
		var out = { all: 0, on: 0, open: [] };
		S.roles.forEach(function (r) { var f = isNum(r.fte) ? r.fte : 0; out.all += f; if (r.code) { out.on += f; } else { out.open.push(r); } });
		out.pct = out.all ? 100 * out.on / out.all : 0;
		out.say = out.open.length && out.pct > 99 ? 'over 99%' : num(out.pct, 0) + '%';
		return out;
	}
	function coverText(c) {
		var n = c.open.length;
		if (!c.all) { return [n + ' of ' + S.roles.length + ' roles ' + (n > 1 ? 'are' : 'is') + ' not matched to an occupation.', 'Task lists, skills, exposure scores and research don\'t cover ' + (n > 1 ? 'them' : 'it') + '. Enter each role\'s full-time equivalent as well, to see results.']; }
		return ['Only ' + num(c.on, 1) + ' of ' + num(c.all, 1) + ' FTE (' + c.say + ') is in roles matched to an occupation.', 'The other ' + num(c.all - c.on, 1) + ' FTE, in ' + n + ' role' + (n > 1 ? 's' : '') + ', ' + 'use' + (n > 1 ? '' : 's') + ' your general answers only. Task lists, skills, exposure scores and research don\'t cover ' + (n > 1 ? 'them' : 'it') + ', so don\'t read this as an assessment of the whole organisation.'];
	}
	/* Above the list of roles: how many still need an occupation. */
	function todoNote() {
		var c = covered(), n = c.open.filter(function (r) { return !r.left; }).length;
		return n ? '<div class="aiww-cover is-part" role="status"><p class="aiww-cover-h"><strong>' + n + ' of your ' + S.roles.length + ' roles still need' + (n > 1 ? '' : 's') + ' an occupation.</strong></p><span class="aiww-cover-bar" aria-hidden="true"><i style="width:' + num(100 * (S.roles.length - c.open.length) / S.roles.length, 1) + '%"></i></span><p>Press the closest one under each role. Nothing has to be entered again, and roles with the same title are matched together.</p></div>' : '';
	}
	function coverNote(button) {
		var c = covered();
		if (!S.roles.length || !c.open.length) { return ''; }
		var t = coverText(c);
		return '<div class="aiww-cover is-part" role="note"><p class="aiww-cover-h"><strong>' + esc(t[0]) + '</strong></p><span class="aiww-cover-bar" aria-hidden="true"><i style="width:' + num(c.pct, 1) + '%"></i></span><p>' + esc(t[1]) + ' ' + button + '</p></div>';
	}
	function mapper(r) {
		var q = ui.search !== '' ? ui.search : r.title, m = ui.search === '' ? matchTitle(r.title) : null;
		// Until they search: the match and its close alternatives, then a word search only if there are none.
		var res = m ? (m.code ? [m.code] : []).concat(m.alternatives).map(function (c) { return OCC[c]; }) : [];
		if (!res.length) { res = search(q); }
		var why = m && severalNote(r.title);
		var h = (why ? '<p class="aiww-note">' + why + '</p>' : '') + '<div class="aiww-plan-map"><label>Search occupations by title or code <input type="search" data-a="search" value="' + esc(q) + '"></label><ul>';
		res.forEach(function (o) {
			h += '<li><button type="button" class="aiww-linkbtn" data-a="pick" data-code="' + o.c + '"><strong>' + esc(o.n) + '</strong> ' + o.c + '</button> <small>' + esc(o.g) + '</small></li>';
		});
		if (!res.length) { h += '<li class="aiww-note">No occupation found. Try another word, or keep it unmapped.</li>'; }
		return h + '</ul><button type="button" class="aiww-linkbtn" data-a="unmap">Keep unmapped</button> · <button type="button" class="aiww-linkbtn" data-a="close-map">Close</button></div>';
	}


	/* ------------------------------ Rendering ------------------------------ */
	var STEPS = [
		['org', 'Organisation and workforce', 'Workforce'], ['review', 'Composition and research context', 'Context'], ['systems', 'Systems', 'Systems'], ['cap', 'Workforce capability', 'Capability'],
		['ready', 'Readiness diagnostic', 'Readiness'], ['assume', 'Assumptions and timing', 'Assumptions'], ['results', 'Capacity results', 'Results'], ['money', 'Costs and ROI scenario', 'Costs'], ['report', 'Roadmap, report and export', 'Report']
	];
	function stepDone(id) {
		switch (id) {
			case 'org': return S.roles.length > 0;
			case 'review': return S.roles.length > 0 && S.roles.every(function (r) { return r.status !== 'suggested'; });
			case 'systems': return S.systems.length > 0;
			case 'cap': return Object.keys(S.cap.depts).length > 0;
			case 'ready': return readinessState().overall !== null;
			case 'assume': return S.roles.length > 0 && compute().t.unmodelled_fte === 0;
			case 'results': return compute().t.modelled_fte > 0;
			case 'money': var y = yearly(compute().t); return !!(y && !y.missing.length);
			default: return false;
		}
	}
	function focusKey() {
		var a = document.activeElement;
		if (!a || !root.contains(a) || !a.attributes) { return null; }
		var sel = '';
		for (var i = 0; i < a.attributes.length; i++) { var n = a.attributes[i].name; if (/^data-/.test(n) && n !== 'data-row' && n !== 'data-task') { sel += '[' + n + '="' + String(a.attributes[i].value).replace(/"/g, '\\"') + '"]'; } }
		if (!sel) { return null; }
		var c = a.closest('[data-task]') || a.closest('[data-row]') || a.closest('[data-sys]');
		if (!c) { return sel; }
		var at = c.hasAttribute('data-task') ? 'data-task' : (c.hasAttribute('data-row') ? 'data-row' : 'data-sys');
		return '[' + at + '="' + c.getAttribute(at) + '"] ' + sel;
	}
	var interview = null;
	function render() {
		if (interview && S.view !== 'form' && interview.hold()) { save(); return; }
		var fk = focusKey();
		if (interview && S.view !== 'form') {
			interview.render();
			labelCells(root);
			if (fk) { var f = root.querySelector(fk); if (f) { f.focus({ preventScroll: true }); } }
			save();
			return;
		}
		var h = interview ? '<p class="aiww-iv-switch">You are in the full form, with every number on one page. <button type="button" class="aiww-linkbtn" data-iv="guided">Back to the guided version</button> · <button type="button" class="aiww-linkbtn" data-iv="neworg">New organisation</button> · <button type="button" class="aiww-linkbtn" data-iv="clearall">Start over</button></p>' + interview.account() : '';
		h += '<nav class="aiww-plan-nav" aria-label="Planner steps"><ol>';
		STEPS.forEach(function (s, i) { h += '<li><a href="#aiww-step-' + s[0] + '"' + (stepDone(s[0]) ? ' class="is-done"' : '') + ' title="' + esc(s[1]) + '"><span>' + (i + 1) + '</span>' + esc(s[2]) + (stepDone(s[0]) ? '<span class="aiww-sr"> (done)</span>' : '') + '</a></li>'; });
		h += '</ol></nav><div class="aiww-plan-steps">';
		var bodies = { org: workforce, review: review, systems: systemsPanel, cap: capabilityPanel, ready: readinessPanel, assume: assumptions, results: function () { return '<div id="aiww-plan-res">' + results() + '</div>'; }, money: function () { return '<div id="aiww-plan-money">' + moneyPanel() + '</div>'; }, report: reportControls };
		STEPS.forEach(function (s, i) { h += section(i + 1, s[0], s[1], bodies[s[0]]()); });
		h += '</div><div class="aiww-plan-report" id="aiww-plan-report" hidden></div>';
		root.innerHTML = h;
		labelCells(root);
		if (fk) { var el = root.querySelector(fk); if (el) { el.focus({ preventScroll: true }); } }
		save();
	}
	/* Copies each column heading onto its cells, so narrow screens can stack rows instead of scrolling sideways. */
	function labelCells(el) {
		Array.prototype.forEach.call(el.querySelectorAll('.aiww-scroll > table'), function (t) {
			var heads = Array.prototype.map.call(t.tHead.rows[0].cells, function (c) { return c.textContent; });
			Array.prototype.forEach.call(t.tBodies[0].rows, function (r) {
				var col = 0;
				Array.prototype.forEach.call(r.cells, function (c) { if (c.colSpan === 1 && heads[col]) { c.setAttribute('data-label', heads[col]); } col += c.colSpan; });
			});
		});
	}
	/* Opens one step and brings it to the top, whether it was closed or already open. */
	function goStep(id) {
		var d = document.getElementById('aiww-step-' + id);
		if (!d) { return; }
		ui.closed[id] = false;
		d.open = true;
		d.scrollIntoView();
		d.querySelector('summary').focus({ preventScroll: true });
	}
	function section(n, id, title, body) {
		var next = STEPS[n];
		if (next) { body += '<p class="aiww-plan-next"><button type="button" class="aiww-btn aiww-btn-quiet" data-a="go" data-step-to="' + next[0] + '">Next: ' + esc(next[1]) + '</button></p>'; }
		return '<details class="aiww-panel aiww-plan-sec" id="aiww-step-' + id + '" data-step="' + id + '"' + (ui.closed[id] ? '' : ' open') + '><summary class="aiww-panel-head"><h3><span class="aiww-plan-n">' + n + '</span>' + esc(title) + '</h3></summary><div class="aiww-plan-body">' + body + '</div></details>';
	}
	function caveat(short) { return '<p class="aiww-plan-caveat" role="note"><strong>' + (short ? esc(CAVEAT_SHORT) : esc(CAVEAT)) + '</strong></p>'; }
	/* 'Starting estimate' is listed only where it is the current value; nobody picks it. */
	function evOpts(map, cur) { var o = Object.assign({}, map); if (cur !== 'assumed') { delete o.assumed; } return o; }
	function opts(map, cur) { return Object.keys(map).map(function (k) { return '<option value="' + esc(k) + '"' + (String(cur === undefined || cur === null ? '' : cur) === k ? ' selected' : '') + '>' + esc(map[k]) + '</option>'; }).join(''); }

	function workforce() {
		var h = '';
		if (S.sample) { h += '<p class="aiww-stale"><strong>Fictional sample.</strong> The organisation, roles, FTE, costs, systems, ratings, assumptions and readiness answers are fictional and illustrative. They are not research estimates, Australian averages or a real organisation.</p>'; }
		if (ui.msg) { h += '<p class="aiww-plan-msg" role="status">' + esc(ui.msg) + '</p>'; }
		h += '<div class="aiww-plan-bar">'
			+ '<label>Organisation name (optional) <input type="text" data-k="org" value="' + esc(S.org) + '" maxlength="120"></label>'
			+ '<label>Sector <input type="text" data-p="sector" value="' + esc(S.profile.sector) + '" maxlength="80" placeholder="e.g. Community services"></label>'
			+ '<label>Size <select data-p="size">' + opts({ '': 'Choose', micro: 'Micro (1–4 staff)', small: 'Small (5–19)', medium: 'Medium (20–199)', large: 'Large (200+)' }, S.profile.size) + '</select></label>'
			+ '<label>Service model <input type="text" data-p="service" value="' + esc(S.profile.service) + '" maxlength="80" placeholder="e.g. Retail store and online"></label>'
			+ '<label>Baseline date <input type="date" data-k="baseline_date" value="' + esc(S.baseline_date) + '"></label></div>';
		h += '<div class="aiww-plan-actions">'
			+ (boot.examples ? '<a class="aiww-btn aiww-btn-quiet" href="' + esc(boot.examples) + '">See finished examples</a>' : '')
			+ (localStorage.getItem('aiww-planner-import') ? '<button type="button" class="aiww-btn" data-a="import-analysis">Bring in my workforce analysis</button>' : '')
			+ '<label class="aiww-btn aiww-plan-file">Import CSV<input type="file" accept=".csv,.txt,.xls,.xlsx,text/csv,text/plain" data-a="csv" hidden></label>'
			+ '<a class="aiww-btn" download="workforce-template.csv" href="data:text/csv;charset=utf-8,' + encodeURIComponent('role,department,fte,headcount,anzsco_code,osca_code,annual_cost_per_fte\nCustomer service officer,Service centre,12.5,14,5411,551131,\nAccountant,Finance,3,3,,,\n') + '">Example CSV</a>'
			+ '<a class="aiww-btn aiww-btn-quiet" href="#aiww-payroll">Get a list from payroll</a>'
			+ (S.roles.length ? '<button type="button" class="aiww-btn aiww-btn-quiet" data-a="clear">Clear everything</button>' : '')
			+ '</div>';
		h += '<form class="aiww-plan-add" data-a="add"><label>Role title <input type="text" name="title" required maxlength="150" placeholder="e.g. Case manager"></label>'
			+ '<label>Department <input type="text" name="dept" maxlength="80" placeholder="Unassigned" list="aiww-plan-depts"></label>'
			+ '<label>FTE <input type="number" name="fte" min="0" step="any" required></label>'
			+ '<label>Headcount <input type="number" name="hc" min="0" step="1"></label>'
			+ '<button type="submit" class="aiww-btn">Add role</button></form>'
			+ '<datalist id="aiww-plan-depts">' + depts().map(function (d) { return '<option value="' + esc(d) + '">'; }).join('') + '</datalist>';
		if (!S.roles.length) { return h + '<p class="aiww-empty">Add the types of roles you employ or import a CSV. Enter roles and FTE only, never names or details of individual staff.</p>'; }
		h += todoNote();
		h += '<div class="aiww-scroll"><table class="aiww-table aiww-plan-wf"><thead><tr><th>Role</th><th>Department</th><th>Occupation and tasks</th><th class="num">FTE</th><th class="num">Headcount</th><th class="num">Cost per FTE (A$/yr)</th><th class="num">New AI work (FTE)</th><th></th></tr></thead><tbody>';
		S.roles.forEach(function (r) {
			var o = r.code ? OCC[r.code] : null, ts = taskShares(r);
			var st = r.status === 'confirmed' ? '<span class="aiww-emp-conf is-exact">Confirmed</span>' : (r.status === 'suggested' ? '<span class="aiww-emp-conf is-possible">Suggested, please confirm</span>' : '<span class="aiww-emp-conf">Unmapped</span>');
			h += '<tr data-row="' + esc(r.id) + '"><td><input type="text" data-f="title" value="' + esc(r.title) + '" aria-label="Role title"></td>'
				+ '<td><input type="text" data-f="dept" value="' + esc(r.dept) + '" list="aiww-plan-depts" aria-label="Department"></td>'
				+ '<td>' + (o ? '<strong>' + esc(o.n) + '</strong> <small>ANZSCO ' + esc(o.c) + '</small><br><small>OSCA ' + (oscaText(r) ? esc(oscaText(r)) + (oscaOk(r) ? '' : ' (suggested)') : 'not chosen yet') + (signOk(r) ? ' · <strong>signed off</strong>' : '') + '</small><br>' : '') + st
				+ (o ? ' <button type="button" class="aiww-linkbtn" data-a="map">Change</button>' : '<br>' + quickPick(r))
				+ (r.status === 'suggested' ? ' <button type="button" class="aiww-linkbtn" data-a="confirm">Confirm</button>' : '')
				+ (o ? ' <button type="button" class="aiww-linkbtn" data-a="tasks">' + 'Task list</button>' + (listMix(r) ? '<br><small>' + mixText(r) + ' · <strong>' + (listOk(r) ? 'confirmed' : 'suggested, please confirm') + '</strong></small>' : '') : '')
				+ (ts ? '<br><small>Your time shares: ' + num(ts.auto, 0) + '% automation, ' + num(ts.aug, 0) + '% augmentation, ' + num(ts.soft, 0) + '% existing software, ' + num(ts.human, 0) + '% human-led, ' + num(ts.unclassified, 0) + '% unknown or unclassified</small>' : '')
				+ (r.fteCheck ? '<br><small class="aiww-plan-warn">Imported from a headcount column: check this is FTE.</small>' : '') + '</td>'
				+ '<td class="num"><input type="number" data-f="fte" min="0" step="any" value="' + (isNum(r.fte) ? r.fte : '') + '" aria-label="FTE"></td>'
				+ '<td class="num"><input type="number" data-f="hc" min="0" step="1" value="' + (isNum(r.hc) ? r.hc : '') + '" aria-label="Headcount"></td>'
				+ '<td class="num"><input type="number" data-f="cost" min="0" step="any" value="' + (isNum(r.cost) ? Math.round(r.cost) : '') + '" aria-label="Fully loaded annual cost per FTE">' + (r.costEst ? '<small>' + (payGuess(r) ? 'Estimate from ABS data' : 'ABS average') + '</small>' : (r.payFrom ? '<small>AI pay check</small>' : '')) + '</td>'
				+ '<td class="num"><input type="number" data-f="newWork" min="0" step="any" value="' + (isNum(r.newWork) ? r.newWork : '') + '" placeholder="0" aria-label="Additional FTE for new AI-related work, not checking or rework">'
				+ (r.newWork > 0 ? '<select data-f="newKind" aria-label="What the new AI work is">' + opts(NEWKIND, r.newKind || '') + '</select>' + (r.newKind === 'check' ? '<small class="aiww-plan-warn">Not added: your time savings already allow for this.</small>' : (r.newKind ? '' : '<small class="aiww-plan-warn">Say what this covers, so it isn\'t counted twice.</small>')) : '') + '</td>'
				+ '<td><button type="button" class="aiww-linkbtn" data-a="remove" aria-label="Remove ' + esc(r.title) + '">Remove</button></td></tr>';
			if (ui.searchFor === r.id) { h += '<tr class="aiww-plan-sub"><td colspan="8">' + mapper(r) + '</td></tr>'; }
			if (ui.open === r.id) { h += '<tr class="aiww-plan-sub"><td colspan="8">' + taskPanel(r) + '</td></tr>'; }
		});
		h += '</tbody></table></div><p class="aiww-note">Cost per FTE is the organisation\'s own fully loaded figure, never inferred. New AI work is extra work such as governance, training or support. Leave out checking and fixing AI\'s output: your time savings already allow for those. Leave it blank for none.</p>';
		if (S.roles.some(function (r) { return r.status === 'suggested'; })) { h += '<p><button type="button" class="aiww-btn" data-a="confirm-all">Confirm all suggested occupations</button></p>'; }
		var open = S.roles.filter(function (r) { return listMix(r) && !listOk(r); }).length;
		if (open) { h += '<p><button type="button" class="aiww-btn aiww-btn-quiet" data-a="lists-ok">Confirm all ' + open + ' task lists</button></p><p class="aiww-note">Open each task list first and change what doesn\'t fit. A list changes no figure until you confirm it. Confirmed roles then share your automation and augmentation figures by their mix of tasks.</p>'; }
		return h;
	}

	/* What the new work in the report covers, and any left out because the savings already allow for it. */
	function newWorkNote(m) {
		var on = m.rows.filter(function (x) { return x.r.newWork > 0; }), say = function (x) { return esc(x.r.title) + ' (' + num(x.r.newWork, 2) + ' FTE: ' + (x.r.newKind ? lc(NEWKIND[x.r.newKind]) : 'not described') + ')'; };
		var add = on.filter(function (x) { return x.r.newKind !== 'check'; }), out = on.filter(function (x) { return x.r.newKind === 'check'; });
		return (add.length ? ' New work: ' + add.map(say).join('; ') + '.' : '') + (out.length ? ' Left out, to avoid counting it twice: ' + out.map(say).join('; ') + '.' : '');
	}
	function mixText(r) { var m = listMix(r); return m.n + ' tasks: ' + m.auto + ' automation, ' + m.aug + ' augmentation, ' + (m.soft ? m.soft + ' existing software, ' : '') + m.human + ' people' + (m.unknown ? ', ' + m.unknown + ' not known' : ''); }
	var TTYPES = { '': 'Not classified', auto: 'Automation', aug: 'Augmentation', soft: 'Existing software', human: 'Human-led', unknown: 'Unknown' };
	function taskPanel(r) {
		var codes = [r.code].concat((r.tasks && r.tasks.extra) || []);
		var h = '<div class="aiww-plan-tasks" data-row="' + esc(r.id) + '"><p><strong>Task list.</strong> These are the official ANZSCO tasks for the occupation, sorted by a suggestion from JSA\'s scores. Untick what this role doesn\'t do and change any that are sorted wrongly: <em>automation</em> (AI performs a defined part), <em>augmentation</em> (a person stays responsible and AI helps), <em>existing software</em> (fixed rules, macros or standard features already do it, with no AI), <em>human-led</em> (largely unchanged, or AI is inappropriate) or <em>unknown</em>. Then confirm the list. If you know how long each task takes, enter shares of working time (they cannot overlap), and the role\'s automation and augmentation shares come from those instead. JSA\'s scores rate potential exposure, never time saved.</p><p>' + (listOk(r) ? 'You have confirmed this list. <button type="button" class="aiww-linkbtn" data-a="list-no">Mark it as not confirmed</button>' : '<span class="aiww-emp-conf is-possible">Suggested, please confirm</span> <button type="button" class="aiww-btn" data-a="list-yes">Confirm this list</button>') + '</p>';
		var missing = codes.filter(function (c) { return !taskCache[c]; });
		if (missing.length) { missing.forEach(fetchTasks); return h + '<p class="aiww-note">Loading tasks…</p></div>'; }
		h += pdHtml(r);
		if (ui.pd && ui.pd.id === r.id && ui.pd.items) { return h + '</div>'; }
		var items = (r.tasks && r.tasks.items) || {};
		var sel = [], types = listTypes(r) || [];
		/* Tasks from a position description come first: they are the role's own list. */
		var own = '<ul class="aiww-plan-owns">' + ownHtml(r, { auto: TTYPES.auto, aug: TTYPES.aug, soft: TTYPES.soft, human: TTYPES.human, unknown: TTYPES.unknown }) + '</ul>' + ownAdd();
		if (r.pdOld) { h += '<h4>From your position description</h4>' + own + '<p class="aiww-note">Below are the official tasks for the occupation. Tick any this role also does.</p>'; }
		codes.forEach(function (c) {
			if (taskCache[c] === 'error' || taskCache[c] === 'loading') { h += '<p class="aiww-stale">Tasks for ' + esc(c) + (taskCache[c] === 'error' ? ' could not be loaded.' : ' are loading.') + '</p>'; return; }
			h += '<h4>' + esc(OCC[c].n) + ' <small>' + c + '</small>' + (c !== r.code ? ' <button type="button" class="aiww-linkbtn" data-a="drop-occ" data-code="' + c + '">Remove these tasks</button>' : '') + '</h4>';
			h += '<div class="aiww-scroll"><table class="aiww-table aiww-plan-tt"><thead><tr><th>Does it</th><th>Task (ANZSCO v1.3)</th><th class="num">Time share %</th><th>Classification</th><th class="num">JSA automation</th><th class="num">JSA augmentation</th></tr></thead><tbody>';
			taskCache[c].forEach(function (t) {
				var k = c + ':' + t.i, it = items[k] || {}, own_ = c === r.code, on = own_ ? types[t.i] !== 'off' : it.on, type = own_ ? (on ? types[t.i] : KIND[OCC[c].t.charAt(t.i)]) : it.type || '';
				if (on) { sel.push(t); }
				h += '<tr data-task="' + k + '"><td><input type="checkbox" data-t="on"' + (on ? ' checked' : '') + ' aria-label="Role does this task"></td>'
					+ '<td>' + esc(t.task) + '<details><summary>JSA\'s reasons</summary><p><strong>Automation:</strong> ' + esc(t.why_auto) + '</p><p><strong>Augmentation:</strong> ' + esc(t.why_aug) + '</p><p class="aiww-note">AI-generated by JSA (GPT-4), published in its bespoke tables.</p></details>' + (isNum(it.share) ? '<div class="aiww-plan-time">' + timeInputs(r, k, 0, true) + '</div>' : '') + '</td>'
					+ '<td class="num"><input type="number" data-t="share" min="0" max="100" step="any" value="' + (isNum(it.share) ? it.share : '') + '" aria-label="Share of working time"></td>'
					+ '<td><select data-t="type" aria-label="Classification">' + opts(own_ ? { auto: TTYPES.auto, aug: TTYPES.aug, soft: TTYPES.soft, human: TTYPES.human, unknown: TTYPES.unknown } : TTYPES, type) + '</select></td>'
					+ '<td class="num">' + num(t.auto, 2) + '</td><td class="num">' + num(t.aug, 2) + '</td></tr>';
			});
			h += '</tbody></table></div>';
		});
		var ts = taskShares(r);
		var ma = sel.length ? sel.reduce(function (s, t) { return s + t.auto; }, 0) / sel.length : null;
		var mg = sel.length ? sel.reduce(function (s, t) { return s + t.aug; }, 0) / sel.length : null;
		h += '<div class="aiww-plan-tsum"><p><strong>' + (sel.length + ownTasks(r).length) + '</strong> tasks on this list.';
		if (ts) {
			h += ' Time entered <strong>' + num(ts.covered, 0) + '%</strong>: automation <strong>' + num(ts.auto, 1) + '%</strong>, augmentation <strong>' + num(ts.aug, 1) + '%</strong>, existing software ' + num(ts.soft, 1) + '%, human-led ' + num(ts.human, 1) + '%, unknown or unclassified ' + num(ts.unclassified, 1) + '%.';
			if (ts.over) { h += ' <span class="aiww-plan-warn">Shares add to more than 100%; fix them to use this inventory.</span>'; }
		} else { h += ' No time shares entered, so every task counts the same.'; }
		h += '</p>';
		if (ma !== null) { h += '<p>JSA exposure of the ticked tasks, averaged the way JSA averages an occupation: automation <strong>' + num(ma, 2) + '</strong>, augmentation <strong>' + num(mg, 2) + '</strong> (occupation: ' + num(OCC[r.code].a, 2) + ' and ' + num(OCC[r.code].u, 2) + '). They suggest the kind of task and never set a share, adoption or saving.</p>'; }
		h += timeTotal(r) + (r.pdOld ? '' : own) + oscaHtml(r) + signHtml(r) + skillsHtml(r) + '<p class="aiww-note">' + skillsNote() + '</p>';
		h += '<label>Add tasks from another occupation <input type="search" data-a="task-search" placeholder="e.g. bookkeeper" value=""></label><ul class="aiww-plan-tadd"></ul>';
		h += '<p><button type="button" class="aiww-linkbtn" data-a="clear-tasks">Remove the time shares</button> · <button type="button" class="aiww-linkbtn" data-a="close-tasks">Done</button></p></div>';
		return h;
	}

	function fetchTasks(c) {
		if (taskCache[c] === 'loading') { return; }
		taskCache[c] = 'loading';
		fetch(boot.tasksUrl + c, { credentials: 'omit' }).then(function (r) { return r.ok ? r.json() : Promise.reject(); })
			.then(function (d) { taskCache[c] = d.tasks; skillCache[c] = d.skills; render(); })
			.catch(function () { taskCache[c] = 'error'; render(); });
	}

	/* People behind the FTE. all is false when any role has no headcount; over lists roles with more FTE than people. */
	function staff() {
		var out = { n: 0, all: S.roles.length > 0, over: [] };
		S.roles.forEach(function (r) {
			if (!isNum(r.hc)) { out.all = false; return; }
			out.n += r.hc;
			if (isNum(r.fte) && r.fte > r.hc + 1e-9) { out.over.push(r); }
		});
		return out;
	}
	function roleCount() { return S.roles.length + ' job role' + (S.roles.length > 1 ? 's' : ''); }
	/* One person is at most 1 FTE unless they work more than full-time hours, so more FTE than people is usually a typing slip. */
	function overNote(cls) {
		var o = staff().over;
		return o.length ? '<p class="' + cls + '"><strong>More FTE than people.</strong> ' + o.map(function (r) { return esc(r.title) + ' (' + num(r.fte, r.fte % 1 ? 2 : 0) + ' FTE, ' + num(r.hc, 0) + (r.hc === 1 ? ' person' : ' people') + ')'; }).join(', ') + '. One full-time person is 1 FTE, so check these numbers. They are used as entered.</p>' : '';
	}
	/* Why the FTE needed without AI differs from today's: it is assumed growth in the work, not extra staff. */
	function growthText(t, yrs) {
		var g = t.modelled_fte ? 100 * (t.demand / t.modelled_fte - 1) : 0, now = num(t.modelled_fte, 1) + ' FTE';
		if (Math.abs(g) < 0.05) { return 'The amount of work is assumed to stay the same over ' + yrs + ', so without AI it would still need ' + now + '.'; }
		return 'The amount of work is assumed to ' + (g > 0 ? 'grow' : 'shrink') + ' by ' + num(Math.abs(g), Math.abs(g - Math.round(g)) < 0.05 ? 0 : 1) + '% over ' + yrs + '. Without AI, that would take ' + num(t.demand, 2) + ' FTE instead of today\'s ' + now + '.';
	}

	function review() {
		if (!S.roles.length) { return '<p class="aiww-empty">Nothing to review yet.</p>'; }
		var tot = 0, hc = 0, hcRows = 0, mapped = 0, occs = {}, unm = [], sug = 0, asm = 0;
		var c = compute();
		S.roles.forEach(function (r, i) {
			var f = isNum(r.fte) ? r.fte : 0;
			tot += f;
			if (isNum(r.hc)) { hc += r.hc; hcRows++; }
			if (r.code && r.status === 'confirmed') { mapped += f; occs[r.code] = 1; } else { unm.push(r); }
			if (r.status === 'suggested') { sug++; }
			if (c.rows[i].c) { asm += f; }
		});
		var p = function (x) { return tot ? num(100 * x / tot, 0) + '%' : '–'; };
		var h = '<div class="aiww-emp-tiles">'
			+ tile(num(tot, 1), 'Total FTE' + (hcRows ? ' (headcount ' + num(hc, 0) + ')' : ''))
			+ tile(Object.keys(occs).length, 'Distinct occupations, ' + depts().length + ' departments')
			+ tile(p(mapped), 'FTE with a confirmed occupation (and so JSA exposure data)')
			+ tile(p(asm), 'FTE with all planning assumptions set')
			+ tile(p(S.roles.reduce(function (n, r) { return n + (listOk(r) && isNum(r.fte) ? r.fte : 0); }, 0)), 'FTE with a confirmed task list')
			+ tile(p(S.roles.reduce(function (n, r) { return n + (oscaOk(r) && isNum(r.fte) ? r.fte : 0); }, 0)), 'FTE with a confirmed OSCA code')
			+ tile(p(S.roles.reduce(function (n, r) { return n + (signOk(r) && isNum(r.fte) ? r.fte : 0); }, 0)), 'FTE signed off by the employer')
			+ '</div>' + overNote('aiww-stale');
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
		h += '</tbody></table></div><p class="aiww-note">Exposure scores are JSA\'s measures of potential task change, shown for context. They suggest the kind of task on each role\'s list, and never set a share, adoption, saving or gain. Readiness never scales them. Sources: ' + boot.vintages.map(esc).join('; ') + '.</p>';
		return h;
	}
	function tile(v, l) { return '<div><span class="aiww-num">' + v + '</span><span class="aiww-lbl">' + esc(l) + '</span></div>'; }

	function systemsPanel() {
		var h = '<p>List the systems the organisation actually uses. Product names in the suggestions are examples only. Integrations, AI features and data handling are recorded as <em>unknown, requires vendor or technical confirmation</em> until you have checked the vendor documentation for your edition or tested it; a brand name alone proves nothing. Never enter passwords or API keys here.</p>';
		h += '<div class="aiww-plan-actions"><select data-a="sys-cat" aria-label="System category">' + Object.keys(SYS_CATS).map(function (k) { return '<option value="' + k + '"' + (ui.sysCat === k ? ' selected' : '') + '>' + esc(SYS_CATS[k][0]) + '</option>'; }).join('') + '</select><button type="button" class="aiww-btn" data-a="sys-add">Add system</button></div>';
		Object.keys(SYS_CATS).forEach(function (k) { h += '<datalist id="aiww-sys-' + k + '">' + SYS_CATS[k][1].map(function (p) { return '<option value="' + esc(p) + '">'; }).join('') + '</datalist>'; });
		if (!S.systems.length) { return h + '<p class="aiww-empty">No systems listed yet.</p>'; }
		h += '<div class="aiww-plan-sys">';
		S.systems.forEach(function (s) {
			h += '<fieldset data-sys="' + esc(s.id) + '"><legend>' + esc(SYS_CATS[s.cat] ? SYS_CATS[s.cat][0] : 'System') + '</legend><div class="aiww-plan-grid">'
				+ '<label>Product and edition <input type="text" data-y="name" list="aiww-sys-' + esc(s.cat) + '" value="' + esc(s.name) + '" maxlength="100"></label>'
				+ '<label>Used by (departments or processes) <input type="text" data-y="usedBy" value="' + esc(s.usedBy) + '" maxlength="150"></label>'
				+ '<label>Data held <select data-y="sens">' + opts(SENS, s.sens) + '</select></label>'
				+ '<label>Current AI use <select data-y="ai">' + opts(AIUSE, s.ai) + '</select></label>'
				+ '<label>Integration evidence <select data-y="integ">' + opts(INTEG, s.integ) + '</select></label>'
				+ '<label>Current constraint <input type="text" data-y="constraint" value="' + esc(s.constraint) + '" maxlength="200" placeholder="e.g. manual re-keying of orders"></label>'
				+ '<label>Possible opportunity <input type="text" data-y="opportunity" value="' + esc(s.opportunity) + '" maxlength="200"></label>'
				+ '<label>Next action <input type="text" data-y="next" value="' + esc(s.next) + '" maxlength="200" placeholder="e.g. IT review, pilot with human checking"></label>'
				+ '</div>' + sysFlags(s) + '<button type="button" class="aiww-linkbtn" data-a="sys-remove">Remove</button></fieldset>';
		});
		return h + '</div>';
	}
	function sysFlags(s) {
		var f = [];
		if (!s.integ) { f.push('Integration unknown: requires vendor or technical confirmation before any automation is planned.'); }
		if (s.integ === 'none') { f.push('No supported integration: consider a safely scoped manual pilot, not full automation.'); }
		if (s.sens === 'sensitive' || s.sens === 'personal') { f.push('Holds personal information: a privacy and permitted-use review (G2) is needed before AI processes this data.'); }
		if (s.ai === 'unofficial') { f.push('Unofficial AI use: replace personal accounts with an approved tool and set rules for data entered into it.'); }
		return f.length ? '<ul class="aiww-plan-flags">' + f.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul>' : '';
	}

	function capabilityPanel() {
		var h = '<p>Rate each department\'s capability as a group, never named people. Use 0 (not established) to 4 (demonstrated), or "Not known". Self-reported confidence is not the same as demonstrated skill, so record how you know. Target levels default to 3 and can be changed.</p>';
		if (!S.roles.length) { return h + '<p class="aiww-empty">Add your workforce first.</p>'; }
		var CAPOPT = { '': '–', u: 'Not known', 0: '0', 1: '1', 2: '2', 3: '3', 4: '4' };
		h += '<div class="aiww-scroll"><table class="aiww-table aiww-plan-cap"><thead><tr><th>Department</th>' + CAPS.map(function (c) { return '<th title="' + esc(c[2]) + '">' + esc(c[1]) + '</th>'; }).join('') + '<th>How assessed</th></tr></thead><tbody>';
		h += '<tr class="aiww-plan-target"><td><strong>Target level</strong></td>' + CAPS.map(function (c) { var t = S.cap.targets[c[0]]; return '<td><select data-ct="' + c[0] + '" aria-label="Target for ' + esc(c[1]) + '">' + opts({ 1: '1', 2: '2', 3: '3', 4: '4' }, isNum(t) ? t : 3) + '</select></td>'; }).join('') + '<td></td></tr>';
		depts().forEach(function (d) {
			var row = S.cap.depts[d] || { v: {}, ev: '' };
			h += '<tr><td>' + esc(d) + '</td>' + CAPS.map(function (c) { var v = row.v[c[0]]; return '<td><select data-cd="' + esc(d) + '" data-cc="' + c[0] + '" aria-label="' + esc(d + ': ' + c[1]) + '">' + opts(CAPOPT, v === undefined ? '' : v) + '</select></td>'; }).join('')
				+ '<td><select data-cd="' + esc(d) + '" data-cc="_ev" aria-label="' + esc(d) + ': how assessed">' + opts(evOpts(Object.assign({ '': 'Not recorded' }, CAP_EVIDENCE), row.ev), row.ev) + '</select></td></tr>';
		});
		h += '</tbody></table></div>';
		var gaps = capGaps();
		if (gaps.length) {
			h += '<h4>Training and support priorities</h4><ul class="aiww-emp-pri">' + gaps.slice(0, 12).map(function (g) { return '<li><strong>' + esc(g.dept) + ': ' + esc(g.cap) + '</strong> ' + (g.unknown ? 'not yet assessed. Assess it before relying on it.' : 'at ' + g.v + ', target ' + g.t + '. ' + esc(g.how) + '.') + '</li>'; }).join('') + '</ul>';
			if (gaps.length > 12) { h += '<p class="aiww-note">' + (gaps.length - 12) + ' more in the report.</p>'; }
		}
		return h + '<p class="aiww-note">Training costs and time belong in the costs step as your own estimates or quotes. Reassess after training and after any pilot.</p>';
	}
	function capGaps() {
		var out = [];
		depts().forEach(function (d) {
			var row = S.cap.depts[d];
			if (!row) { return; }
			CAPS.forEach(function (c) {
				var v = row.v[c[0]], t = isNum(S.cap.targets[c[0]]) ? S.cap.targets[c[0]] : 3;
				if (v === 'u') { out.push({ dept: d, cap: c[1], unknown: true, gap: 9 }); } else if (isNum(v) && v < t) { out.push({ dept: d, cap: c[1], v: v, t: t, gap: t - v, how: c[2] }); }
			});
		});
		return out.sort(function (a, b) { return b.gap - a.gap; });
	}

	function readinessPanel() {
		var R = readinessState();
		var h = caveat(false) + '<p>Rate each item 0 to 4 against the evidence you have, or choose "Not known / need advice". Unknown is kept as missing, never scored as 0. A domain is scored once 4 of its 5 items are answered; the overall index appears only when every domain is scored and the five critical items (S4, G2, G3, G4, G5) are known. Domains are equally weighted as a transparent design choice, not a measured coefficient. Scores are not probabilities, benchmarks, certifications or percentages of savings, and readiness never scales the capacity results: it decides what is implementation-ready, what must be fixed first, and suggests timing.</p>';
		h += '<div class="aiww-emp-tiles aiww-plan-dom">';
		engine.DOMAIN_IDS.forEach(function (d) {
			var x = R.domains[d];
			h += '<div><span class="aiww-num">' + (x.score === null ? '–' : Math.round(x.score)) + '</span><span class="aiww-lbl">' + esc(DOMAINS[d].name) + ': ' + esc(stage(x.score)) + ' · ' + x.answered + ' of 5 answered' + (x.partial && x.score !== null ? ' (partial)' : '') + '</span></div>';
		});
		h += '<div class="is-overall"><span class="aiww-num">' + (R.overall === null ? '–' : Math.round(R.overall)) + '</span><span class="aiww-lbl">Overall (provisional): ' + esc(R.overall === null ? 'not available until coverage is adequate' : stage(R.overall)) + ' · ' + Math.round(100 * R.coverage) + '% answered</span></div></div>';
		var ev = Object.keys(EVIDENCE).filter(function (k) { return R.evidence[k]; }).map(function (k) { return R.evidence[k] + ' ' + EVIDENCE[k].toLowerCase(); });
		if (ev.length) { h += '<p class="aiww-note">Evidence behind the answers: ' + esc(ev.join(', ')) + '.</p>'; }
		if (R.answeredAny || R.needAdvice.length) {
			h += '<div class="aiww-plan-gates"><h4>' + (R.reviewRequired.length ? 'Not implementation-ready: review required' : 'No critical item flagged') + '</h4>';
			if (R.reviewRequired.length) { h += '<ul>' + R.reviewRequired.map(function (q) { return '<li><strong>' + q + '</strong> ' + esc(qText(q)) + ' <em>(' + ratedText(q) + ')</em></li>'; }).join('') + '</ul><p>Use cases that depend on these remain exploratory. Resolve them, with specialist advice where needed, before deployment.</p>'; } else { h += '<p>Even so, each proposed use case needs its own evidence and approval; a high average never approves a use.</p>'; }
			h += '</div>';
		}
		h += '<div class="aiww-plan-q">';
		engine.DOMAIN_IDS.forEach(function (d) {
			h += '<fieldset><legend>' + d + ' · ' + esc(DOMAINS[d].name) + '</legend>';
			QUESTIONS.filter(function (q) { return q[0].charAt(0) === d; }).forEach(function (q) {
				var a = S.ready.answers[q[0]], crit = engine.CRITICAL.indexOf(q[0]) > -1;
				h += '<div class="aiww-plan-qi' + (crit ? ' is-critical' : '') + '"><label for="aiww-q-' + q[0] + '"><strong>' + q[0] + '</strong>' + (crit ? ' <span class="aiww-tag">Critical</span>' : '') + ' ' + esc(q[1]) + '</label><small>High maturity looks like: ' + esc(q[2]) + '</small>'
					+ '<div class="aiww-plan-qc"><select id="aiww-q-' + q[0] + '" data-q="' + q[0] + '">' + '<option value=""' + (a === undefined || a === '' ? ' selected' : '') + '>Not answered</option><option value="u"' + (a === 'u' ? ' selected' : '') + '>Not known / need advice</option>' + RATINGS.map(function (l, i) { return '<option value="' + i + '"' + (a === i ? ' selected' : '') + '>' + esc(l) + '</option>'; }).join('') + '</select>'
					+ '<select data-qe="' + q[0] + '" aria-label="Evidence for ' + q[0] + '"' + (isNum(a) ? '' : ' disabled') + '>' + opts(evOpts(EVIDENCE, S.ready.evidence[q[0]]), S.ready.evidence[q[0]] || 'self') + '</select></div></div>';
			});
			h += '</fieldset>';
		});
		h += '<fieldset><legend>HR · Purpose and trust</legend><p class="aiww-note">Kept apart from the 25 items: these are not scored and never change a savings figure. Anything below 3, or not known, puts a warning beside the savings.</p>' + HR.map(function (q) {
			var a = S.ready.answers[q[0]];
			return '<div class="aiww-plan-qi"><label for="aiww-q-' + q[0] + '"><strong>' + q[0] + '</strong> ' + esc(q[1]) + '</label><small>High maturity looks like: ' + esc(q[2]) + '</small><div class="aiww-plan-qc"><select id="aiww-q-' + q[0] + '" data-q="' + q[0] + '"><option value="">Not answered</option><option value="u"' + (a === 'u' ? ' selected' : '') + '>Not known / need advice</option>' + RATINGS.map(function (l, i) { return '<option value="' + i + '"' + (a === i ? ' selected' : '') + '>' + esc(l) + '</option>'; }).join('') + '</select></div></div>';
		}).join('') + '</fieldset></div>';
		var adv = adviceRouting(R);
		h += '<h4>Who to involve</h4><ul class="aiww-emp-pri">' + adv.map(function (a) { return '<li><strong>' + esc(a.who) + '.</strong> ' + esc(a.why) + '</li>'; }).join('') + '</ul>';
		var st = suggestedTiming(R);
		h += '<p>Suggested deployment timing: benefits starting in <strong>year ' + st.start + '</strong>, reaching full adoption over <strong>' + st.years + ' year' + (st.years > 1 ? 's' : '') + '</strong>, because ' + esc(st.why) + '. This is a planning suggestion, not a measured value. <button type="button" class="aiww-linkbtn" data-a="apply-timing">Use this timing</button></p>';
		h += '<p class="aiww-note">Frameworks behind the items: the Australian Government\'s <a href="https://www.industry.gov.au/publications/guidance-for-ai-adoption" target="_blank" rel="noopener">Guidance for AI Adoption</a> (AI6) and NIST\'s <a href="https://www.nist.gov/itl/ai-risk-management-framework" target="_blank" rel="noopener">AI Risk Management Framework</a>. They inform the design; they do not validate this 25-item instrument, its equal weights or its thresholds. Rubric: ' + esc(RUBRIC) + '.</p>';
		return h;
	}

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
		var h = caveat(true) + '<div class="aiww-plan-bar"><label>Apply to <select data-a="scope"><option value="org"' + (ui.scope === 'org' ? ' selected' : '') + '>Whole organisation (defaults)</option>';
		depts().forEach(function (d) { h += '<option value="d:' + esc(d) + '"' + (ui.scope === 'd:' + d ? ' selected' : '') + '>Department: ' + esc(d) + '</option>'; });
		S.roles.forEach(function (r) { h += '<option value="r:' + esc(r.id) + '"' + (ui.scope === 'r:' + r.id ? ' selected' : '') + '>Role: ' + esc(r.title) + (r.dept ? ' (' + esc(r.dept) + ')' : '') + '</option>'; });
		h += '</select></label>'
			+ '<label>Planning horizon <select data-k="horizon">' + [1, 2, 3, 4, 5].map(function (y) { return '<option' + (S.horizon === y ? ' selected' : '') + ' value="' + y + '">' + y + ' year' + (y > 1 ? 's' : '') + '</option>'; }).join('') + '</select></label>'
			+ '<label>Growth entered as <select data-k="growth_mode"><option value="cumulative"' + (S.growth_mode === 'cumulative' ? ' selected' : '') + '>Total over the horizon</option><option value="annual"' + (S.growth_mode === 'annual' ? ' selected' : '') + '>Per year (compounded)</option></select></label>'
			+ '<label>Benefits start in <select data-r="start">' + opts(Object.assign({ '': 'Not set' }, { 1: 'Year 1', 2: 'Year 2', 3: 'Year 3', 4: 'Year 4', 5: 'Year 5' }), S.ramp.start) + '</select></label>'
			+ '<label>Years to full adoption <select data-r="years">' + opts(Object.assign({ '': 'Not set' }, { 1: '1', 2: '2', 3: '3', 4: '4', 5: '5' }), S.ramp.years) + '</select></label></div>';
		h += '<p class="aiww-note">A role\'s own value wins over its department\'s, which wins over the organisation default. ' + overrides() + ' department or role overrides are set. Values stay "not set" until you choose them; no share, adoption or saving is filled in from exposure scores or readiness. Roles with a confirmed task list share the automation and augmentation figures between them by their mix of tasks: the average never goes above what you set, and no role gets more than its list supports. A role where you entered time for each task uses those instead.</p>';
		h += '<div class="aiww-plan-presets"><span>Example adoption, saving and gain for this scope:</span>';
		Object.keys(PRESETS).forEach(function (k) { var p = PRESETS[k]; h += ' <button type="button" class="aiww-btn aiww-btn-quiet" data-a="preset" data-p="' + k + '">' + p.label + ' (' + p.autoAdopt + '/' + p.autoSaving + ', ' + p.augAdopt + '/' + p.augGain + ')</button>'; });
		h += '<p class="aiww-note">Uncalibrated examples for sensitivity testing, not measured Australian values. Prefer pilot evidence.</p></div>';
		var sumWarn = isNum(o.autoShare) && isNum(o.augShare) && o.autoShare + o.augShare > 100;
		FIELDS.forEach(function (f) {
			var here = o[f], isG = f === 'growth', min = isG ? -50 : MINV[f], max = MAXV[f];
			var inherited = '';
			if (ui.scope.indexOf('r:') === 0) { var e = eff(rowById(ui.scope.slice(2)), f); inherited = e.src === 'role' ? '' : 'Using ' + pct(e.v) + ' from ' + e.src; }
			else if (ui.scope.indexOf('d:') === 0 && !isNum(here)) { inherited = isNum(S.defaults[f]) ? 'Using organisation default ' + pct(S.defaults[f]) : ''; }
			h += '<div class="aiww-plan-slider"><label for="aiww-pl-' + f + '">' + esc(LABEL[f]) + ' <span class="aiww-plan-sym">' + SHORT[f] + '</span>' + (isG && S.growth_mode === 'annual' ? ' (per year)' : '') + '</label>'
				+ '<input type="range" id="aiww-pl-' + f + '" data-s="' + f + '" min="' + min + '" max="' + max + '" step="1" value="' + (isNum(here) ? Math.max(min, Math.min(max, here)) : 0) + '"' + (isNum(here) ? '' : ' class="is-unset"') + ' aria-describedby="aiww-pl-' + f + '-h">'
				+ '<span class="aiww-plan-val"><input type="number" data-n="' + f + '" step="any" min="' + MINV[f] + '" max="' + (isG ? 1000 : 100) + '" value="' + (isNum(here) ? here : '') + '" aria-label="' + esc(LABEL[f]) + ' in percent">%</span>'
				+ '<span class="aiww-plan-state">' + (isNum(here) ? 'Set here · <button type="button" class="aiww-linkbtn" data-a="reset" data-f="' + f + '">' + (ui.scope === 'org' ? 'Clear' : 'Reset') + '</button>' : 'Not set here') + (inherited ? ' · ' + esc(inherited) : '') + '</span>'
				+ '<small id="aiww-pl-' + f + '-h">' + esc(HELP[f]) + '</small>' + (ui.scope === 'org' ? testHtml(f) : '') + '</div>';
		});
		if (sumWarn) { h += '<p class="aiww-plan-warn" role="alert">Automation and augmentation shares add to more than 100% here. Time cannot be counted twice; the rows using these values will be flagged.</p>'; }
		if (ui.scope !== 'org') { h += '<p><button type="button" class="aiww-linkbtn" data-a="reset-scope">Reset every override in this scope</button></p>'; }
		return h;
	}

	function results() {
		if (!S.roles.length) { return '<p class="aiww-empty">Results appear once you add roles.</p>'; }
		var m = compute(), t = m.t, R = readinessState();
		var h = caveat(true) + coverNote('<button type="button" class="aiww-linkbtn" data-a="go" data-step-to="org">Match them now</button>');
		h += '<div class="aiww-emp-tiles">'
			+ tile(num(t.baseline, 1), 'Baseline FTE (all rows)')
			+ tile(num(t.demand, 1), 'FTE needed without AI in ' + S.horizon + ' yr, after assumed growth (modelled rows)')
			+ tile(fteText(t.auto), 'Automation capacity (FTE), about ' + hours(t.auto) + ' h a week')
			+ tile(fteText(t.aug), 'Augmentation capacity (FTE), about ' + hours(t.aug) + ' h a week')
			+ tile(fteText(t.newWork), 'New AI-related work added (FTE)')
			+ tile(fteText(t.net), 'Net capacity released (FTE), about ' + hours(t.net) + ' h a week')
			+ tile(num(t.projected, 1), 'Modelled requirement with AI (FTE)')
			+ '</div>';
		if (t.unmodelled_fte > 0) { h += '<p class="aiww-stale"><strong>Partial result.</strong> ' + num(t.modelled_fte, 1) + ' of ' + num(t.baseline, 1) + ' FTE is modelled. The other ' + num(t.unmodelled_fte, 1) + ' FTE is unmodelled, not zero: see the reasons below.</p>'; }
		h += overNote('aiww-stale');
		h += warnings(R);
		if (m.rows.some(function (x) { return x.c && x.c.demand > 0 && x.c.grossReleased / x.c.demand >= 0.9; })) { h += '<p class="aiww-stale">At least one row releases 90% or more of its workload. This is an extreme hypothetical, not a recommendation; check those assumptions.</p>'; }
		if (t.gross > 0) { h += '<h4>Against the evidence</h4>' + benchmarkHtml(m); }
		if (t.value && t.costFte) { h += '<p>Potential capacity value (net released FTE × your cost per FTE): <strong>' + money(t.value) + ' a year</strong> at full adoption, for ' + num(100 * t.costFte / (t.modelled_fte || 1), 0) + '% of modelled FTE. This is not a cash saving; see the costs and ROI step for how it could be realised.</p>'; }
		var maxD = 0;
		m.rows.forEach(function (x) { if (x.c) { maxD = Math.max(maxD, x.c.demand, x.r.fte, x.c.projected); } });
		h += '<div class="aiww-scroll"><table class="aiww-table aiww-plan-out"><thead><tr><th>Role</th><th>Department</th><th class="num">Now</th><th class="num">Without AI</th><th class="num">Automation</th><th class="num">Augmentation</th><th class="num">New work</th><th class="num">With AI</th><th class="num">Change vs now</th><th>Now · without AI · with AI</th><th>Assumptions</th></tr></thead><tbody>';
		m.rows.forEach(function (x) {
			var r = x.r;
			if (!x.c) { h += '<tr class="is-unmodelled"><td>' + esc(r.title) + '</td><td>' + esc(r.dept || 'Unassigned') + '</td><td class="num">' + num(r.fte, 1) + '</td><td colspan="8">Unmodelled: ' + esc(x.err || x.why.join(', ')) + '</td></tr>'; return; }
			var w = function (v) { return maxD ? Math.max(1, 100 * v / maxD) : 0; };
			h += '<tr><td>' + esc(r.title) + '</td><td>' + esc(r.dept || 'Unassigned') + '</td><td class="num">' + num(r.fte, 1) + '</td><td class="num">' + num(x.c.demand, 2) + '</td><td class="num">' + num(x.c.autoCapacity, 2) + '</td><td class="num">' + num(x.c.augCapacity, 2) + '</td><td class="num">' + num(x.c.newDemand, 2) + '</td><td class="num">' + num(x.c.projected, 2) + '</td><td class="num">' + signed(x.c.projected - r.fte, 2) + '</td>'
				+ '<td class="aiww-plan-bars"><i class="b0" style="width:' + w(r.fte) + '%"></i><i class="b1" style="width:' + w(x.c.demand) + '%"></i><i class="b2" style="width:' + w(x.c.projected) + '%"></i></td>'
				+ '<td class="aiww-plan-asm"><small>' + FIELDS.map(function (f) { var e = eff(r, f); return SHORT[f] + '\u00a0' + pct(e.v) + (e.src === 'organisation' ? '' : '<sup title="' + esc(e.src) + '">' + esc(e.src.charAt(0).toUpperCase()) + '</sup>'); }).join(' · ') + '</small></td></tr>';
		});
		h += '</tbody></table></div><p class="aiww-note">Assumptions are organisation defaults unless marked D (department), R (role), L (your figure, spread by confirmed task lists) or T (time you entered for each task). Bars: now, without AI and with AI, on the same scale. Augmentation counts only time saved for the same output (q ÷ (1 + q)); quality or output gains are not turned into FTE. Capacity released is a theoretical unit of workload, not a number of people who can or should go.</p>';
		var dd = {};
		m.rows.forEach(function (x) { var k = x.r.dept || 'Unassigned'; dd[k] = dd[k] || { fte: 0, mf: 0, d: 0, n: 0, p: 0 }; dd[k].fte += x.r.fte || 0; if (x.c) { dd[k].mf += x.r.fte; dd[k].d += x.c.demand; dd[k].n += x.c.netReleased; dd[k].p += x.c.projected; } });
		h += '<h4>By department</h4><div class="aiww-scroll"><table class="aiww-table"><thead><tr><th>Department</th><th class="num">FTE now</th><th class="num">Modelled FTE</th><th class="num">Without AI</th><th class="num">Net released</th><th class="num">With AI</th></tr></thead><tbody>';
		Object.keys(dd).sort().forEach(function (k) { var d = dd[k]; h += '<tr><td>' + esc(k) + '</td><td class="num">' + num(d.fte, 1) + '</td><td class="num">' + num(d.mf, 1) + '</td><td class="num">' + num(d.d, 2) + '</td><td class="num">' + num(d.n, 2) + '</td><td class="num">' + num(d.p, 2) + '</td></tr>'; });
		h += '</tbody></table></div>';
		h += '<h4>Compare scenarios</h4>' + scenTable() + '<p class="aiww-note">The examples keep your growth, shares and new work, and replace adoption, saving and gain everywhere. Uncalibrated, for sensitivity only, not confidence intervals.</p>';
		var Y = yearly(t);
		if (Y) {
			h += '<h4>Year by year</h4><div class="aiww-scroll"><table class="aiww-table"><thead><tr><th>Year</th><th class="num">Share of full adoption</th><th class="num">Net released (FTE)</th><th class="num">Hours a week</th><th class="num">Capacity value</th></tr></thead><tbody>' + Y.rows.map(function (r) { return '<tr><td>Year ' + r.y + '</td><td class="num">' + num(100 * r.k, 0) + '%</td><td class="num">' + num(r.net, 2) + '</td><td class="num">' + hours(r.net) + '</td><td class="num">' + (t.costFte ? money(r.value) : '–') + '</td></tr>'; }).join('') + '</tbody></table></div><p class="aiww-note">Benefits start in year ' + S.ramp.start + ' and reach full adoption over ' + S.ramp.years + ' year' + (S.ramp.years > 1 ? 's' : '') + ', measured against the horizon workload. Take-up follows the usual S-shaped adoption curve: slow while early adopters try it, faster as most people join, then levelling off. Suggested planning horizons, not predicted adoption dates.</p>';
		} else { h += '<p class="aiww-note">Set when benefits start and the years to full adoption (step 6) to see year-by-year figures and the ROI scenario.</p>'; }
		if (COMPARE) { h += '<h4>How do you compare with your industry?</h4>' + compareHtml(); }
		return h;
	}
	/* Your assumptions first, then the example presets, each with its totals. */
	/*
	 * ROI estimate for people who have not entered their own costs. Salaries start
	 * from ABS averages, and costs and the share of time put to use from editable
	 * examples. It values time put to use against the cost of AI: time, not cash.
	 */
	function roiVal(k) {
		var d = boot.interview.roi, v = S.iv.roi[k];
		if (isNum(v)) { return v; }
		return k === 'setup' ? Math.round(Math.max(d.setupMin, d.setupFte * compute().t.modelled_fte) / 100) * 100 : d[k];
	}
	function fillPay() {
		var pay = (boot.pay || {}).pay || {};
		S.roles.forEach(function (r) {
			if (r.code && pay[r.code] && (r.costEst || (!isNum(r.cost) && !r.costOff))) { r.pay = pay[r.code]; r.cost = costOf(r); r.costEst = true; }
		});
	}
	/* Yearly cost of a full-time load: pay, the casual loading if it applies, then super and on-costs. */
	function costOf(r) { return r.pay * (r.casual ? 1 + boot.interview.roi.casual / 100 : 1) * (1 + roiVal('on') / 100); }
	function setCasual(r, on) {
		if (!isNum(r.pay)) { r.pay = payOf(r); }
		r.casual = !!on; if (isNum(r.pay)) { r.cost = costOf(r); }
	}
	/* Whether the starting figure for this occupation is our estimate rather than the published group average. */
	function payGuess(r) { return !!(((boot.pay || {}).group || {})[r.code]); }
	/* Back to the ABS average for the occupation, or blank where there is none. */
	function avgPay(r) { r.payFrom = ''; r.costEst = r.costOff = false; r.pay = r.cost = null; fillPay(); }
	/* Pay found by the web check: advertised pay (the middle of the range, never under the award minimum) or the award minimum. */
	function foundPay(r, from) {
		var L = r.look || {}, a = L.award && isNum(L.award.low) ? L.award.low : 0;
		return from === 'market' && L.market && isNum(L.market.low) && isNum(L.market.high) ? Math.max(a, Math.round((L.market.low + L.market.high) / 200) * 100) : (from === 'award' && a ? a : null);
	}
	function usePay(r, from) {
		if (from === 'avg') { avgPay(r); return; }
		var v = foundPay(r, from);
		if (v !== null) { setPay(r, v); r.payFrom = from; }
	}
	/* Fills pay from the web check, unless the person entered or cleared it. */
	function lookedUp(r) {
		if (!(r.costEst || r.payFrom || (!isNum(r.cost) && !r.costOff))) { return; }
		var a = foundPay(r, 'award'), v = payOf(r);
		if (foundPay(r, 'market') !== null) { usePay(r, 'market'); } else if (a && (!isNum(v) || v < a)) { usePay(r, 'award'); }
	}
	function payFound() { return S.roles.filter(function (r) { return r.payFrom && isNum(r.cost); }); }
	function setPay(r, v) { r.payFrom = ''; r.costEst = false; r.pay = isNum(v) && v >= 0 ? v : null; r.cost = isNum(r.pay) ? costOf(r) : null; r.costOff = r.cost === null; }
	function setRoi(k, v) {
		delete S.iv.ai['roi:' + k];
		if (isNum(v)) { S.iv.roi[k] = v; } else { delete S.iv.roi[k]; }
		if (k === 'on') { S.roles.forEach(function (r) { if (isNum(r.pay)) { r.cost = costOf(r); } }); }
	}
	/* An average belongs to the occupation it came from. */
	function clearPay(r) { if (r.costEst) { r.costEst = false; r.cost = r.pay = null; } }
	function payOf(r) { return isNum(r.pay) ? r.pay : (isNum(r.cost) ? r.cost / (1 + roiVal('on') / 100) / (r.casual ? 1 + boot.interview.roi.casual / 100 : 1) : null); }
	function payEst() { return S.roles.filter(function (r) { return r.costEst; }).length; }
	function roi() {
		var m = compute(), t = m.t;
		if (!isNum(S.ramp.start) || !isNum(S.ramp.years) || !t.costFte) { return null; }
		var use = roiVal('use') / 100, staff = 0, train = 0, again = 0, out = { rows: [], worth: 0, cost: 0, payback: null, time: t.value, left: t.modelled_fte - t.costFte };
		m.rows.forEach(function (x) {
			if (!x.c || !isNum(x.r.cost)) { return; }
			var n = isNum(x.r.hc) && x.r.hc > 0 ? x.r.hc : x.r.fte;
			staff += n; train += n * roiVal('train') * use * x.r.cost / (52 * WEEK_HOURS); again += n * learnAgain(roiVal('train'), roiVal('refresh'), roiVal('turnover')) * use * x.r.cost / (52 * WEEK_HOURS);
		});
		out.tools = staff * roiVal('tool') * 12; out.train = train; out.learning = again; out.setup = roiVal('setup'); out.staff = staff;
		for (var y = 1; y <= S.horizon; y++) {
			var worth = Math.max(0, t.value) * engine.ramp(y, S.ramp.start, S.ramp.years) * roiVal('use') / 100;
			var cost = (y === S.ramp.start ? out.setup + train : 0) + (y >= S.ramp.start ? out.tools : 0) + (y > S.ramp.start ? again : 0) + Math.max(0, -t.value) * engine.ramp(y, S.ramp.start, S.ramp.years);
			out.worth += worth; out.cost += cost;
			if (out.payback === null && y >= S.ramp.start && out.worth >= out.cost) { out.payback = y; }
			out.rows.push({ y: y, worth: worth, cost: cost, cum: out.worth - out.cost });
		}
		out.net = out.worth - out.cost; out.per = out.cost > 0 ? out.worth / out.cost : null;
		// Paid back only if it is still ahead at the end.
		if (out.net < 0) { out.payback = null; }
		return out;
	}
	function payNote() {
		var n = payEst(), w = payFound().length, g = S.roles.filter(function (r) { return r.costEst && payGuess(r); }).length;
		return (n ? 'Pay for ' + n + ' of ' + S.roles.length + ' role' + (S.roles.length > 1 ? 's' : '') + ' is a starting figure, not this organisation\'s own: ' + boot.pay.source + ', full-time ordinary pay for the wider occupation group' + (g ? ', with ' + g + ' of them estimated for the occupation from ABS pay and hours data (not published ABS figures)' : '') + ', plus ' + pct(roiVal('on')) + ' for super and on-costs' + (S.roles.some(function (r) { return r.casual; }) ? ', with a ' + boot.interview.roi.casual + '% loading for casual roles' : '') + '.' : '')
			+ (w ? (n ? ' ' : '') + 'Pay for ' + w + ' role' + (w > 1 ? 's' : '') + ' comes from an AI web check of advertised pay or the award minimum, and has not been confirmed. Fair Work\'s pay calculator shows the award rate that applies.' : '');
	}

	function scenarios() {
		return [{ name: 'Your assumptions', set: 'as set', t: compute().t }].concat(Object.keys(PRESETS).map(function (k) { var p = PRESETS[k]; return { name: p.label + ' (example)', set: p.autoAdopt + '/' + p.autoSaving + ' · ' + p.augAdopt + '/' + p.augGain, t: compute(k).t }; }));
	}
	function scenTable() {
		return '<div class="aiww-scroll"><table class="aiww-table"><thead><tr><th>Scenario</th><th class="num">Adoption / saving · adoption / gain</th><th class="num">Modelled FTE</th><th class="num">Without AI</th><th class="num">Gross released</th><th class="num">Net released</th><th class="num">With AI</th></tr></thead><tbody>'
			+ scenarios().map(function (s) { var t = s.t; return '<tr><td>' + esc(s.name) + '</td><td class="num">' + esc(s.set) + '</td><td class="num">' + num(t.modelled_fte, 1) + '</td><td class="num">' + num(t.demand, 2) + '</td><td class="num">' + num(t.gross, 2) + '</td><td class="num">' + num(t.net, 2) + '</td><td class="num">' + num(t.projected, 2) + '</td></tr>'; }).join('') + '</tbody></table></div>';
	}

	var FIN = [
		['cashPct', 'Share of capacity value realised as cash savings', '%', 'Only where an actual operational action would follow, for example not renewing a contract. Released time with unchanged staffing saves no cash.'],
		['avoidPct', 'Share used to avoid future hiring', '%', 'Against a documented no-AI hiring plan; not a budget cut.'],
		['servicePct', 'Share used for better service or quality', '%', 'Reported as capacity, not money.'],
		['margin', 'Incremental contribution margin a year at full adoption', 'A$', 'Extra revenue minus its variable costs, never gross revenue. May be negative.'],
		['other', 'Other evidenced benefit a year at full adoption', 'A$', 'Only if separately evidenced and not overlapping the above.'],
		['oneOff', 'One-off implementation cost', 'A$', 'Integration, setup and staff time, in the start year. Use quotes or your own estimates. Leave out staff time already entered as new AI work.'],
		['training', 'One-off training cost', 'A$', 'Courses, supervised practice and staff time, in the start year. Leave out staff time already entered as new AI work.'],
		['ongoing', 'Ongoing cost a year', 'A$', 'Subscriptions, support, monitoring, and AI training for new starters and existing staff, from the start year. Leave out staff time spent checking or fixing AI\'s work (already taken off the savings) or entered as new AI work.'],
		['advice', 'Report and advice cost', 'A$', 'This report and any professional advice, in year 1.']
	];
	function moneyPanel() {
		if (!S.roles.length) { return '<p class="aiww-empty">Build your workforce first.</p>'; }
		var m = compute(), t = m.t, Y = yearly(t);
		var h = caveat(true) + '<p>Potential capacity value, cash savings, avoided hiring and new contribution margin are different things. The same released hour is counted once: the allocation shares below cannot add to more than 100%, and the remainder stays unrealised. Every amount here is your own assumption or quote; none is inferred.' + (payNote() ? ' ' + esc(payNote()) : '') + '</p>';
		h += '<div class="aiww-plan-grid aiww-plan-fin">';
		FIN.forEach(function (f) { var v = S.fin[f[0]]; h += '<label>' + esc(f[1]) + ' <span class="aiww-plan-val">' + (f[2] === 'A$' ? 'A$' : '') + '<input type="number" data-fin="' + f[0] + '" step="any"' + (f[2] === '%' ? ' min="0" max="100"' : (f[0] === 'margin' ? '' : ' min="0"')) + ' value="' + (isNum(v) ? v : '') + '" placeholder="not set">' + (f[2] === '%' ? '%' : '') + '</span><small>' + esc(f[3]) + '</small></label>'; });
		h += '</div>';
		if (!t.costFte) { h += '<p class="aiww-stale">No role has a cost per FTE, so capacity value is zero. Add fully loaded costs in step 1.</p>'; } else if (t.costFte < t.modelled_fte) { h += '<p class="aiww-note">Cost per FTE covers ' + num(100 * t.costFte / t.modelled_fte, 0) + '% of modelled FTE; the rest has no capacity value.</p>'; }
		if (t.newWork > 0) { h += '<p class="aiww-stale">You entered ' + num(t.newWork, 2) + ' FTE of new AI work. It already lowers the capacity value, so leave that staff time out of the costs above.</p>'; }
		if (!Y) { return h + '<p class="aiww-note">Set the deployment timing in step 6 to calculate the ROI scenario.</p>'; }
		if (Y.alloc > 100.0001) { return h + '<p class="aiww-plan-warn" role="alert">The allocation shares add to ' + num(Y.alloc, 0) + '%. They cannot exceed 100%, because the same hour cannot be counted twice.</p>'; }
		if (Y.missing.length) { return h + '<p class="aiww-note">ROI is unavailable until every amount is entered (enter 0 where none applies). Missing: ' + Y.missing.map(function (k) { return FIN.filter(function (f) { return f[0] === k; })[0][1].toLowerCase(); }).join('; ') + '.</p>'; }
		var held = returnHeld();
		h += '<div class="aiww-scroll"><table class="aiww-table"><thead><tr><th>Year</th><th class="num">Capacity value</th><th class="num">Cash savings</th><th class="num">Avoided hiring</th><th class="num">Contribution margin</th><th class="num">Other</th><th class="num">Costs</th><th class="num">Net benefit</th>' + (held ? '' : '<th class="num">Scenario ROI</th>') + '<th class="num">Cumulative net</th></tr></thead><tbody>';
		Y.rows.forEach(function (r) { var f = r.fin; h += '<tr><td>Year ' + r.y + '</td><td class="num">' + money(r.value) + '</td><td class="num">' + money(r.cash) + '</td><td class="num">' + money(r.avoided) + '</td><td class="num">' + money(r.margin) + '</td><td class="num">' + money(r.other) + '</td><td class="num">' + money(r.cost) + '</td><td class="num">' + (f && !f.error ? money(f.net) : '–') + '</td>' + (held ? '' : '<td class="num">' + (f && !f.error && f.roiPct !== null ? num(f.roiPct, 0) + '%' : 'Unavailable') + '</td>') + '<td class="num">' + (isNum(r.cum) ? money(r.cum) : '–') + '</td></tr>'; });
		h += '</tbody></table></div>';
		h += '<p>' + (Y.payback ? 'Cumulative net benefit turns positive in <strong>year ' + Y.payback + '</strong> in this scenario.' : '<strong>No payback within the horizon</strong> in this scenario. A negative result is a valid answer.') + ' Cumulative net over ' + S.horizon + ' years: <strong>' + money(Y.cum) + '</strong>. ' + (held ? heldText(held) : 'Scenario ROI is net benefit ÷ costs for the year, shown only when costs are above zero.') + ' Capacity value itself is not counted as a benefit unless allocated.</p>';
		return h;
	}

	/* Roadmap horizons (addendum s.10), filled from this organisation's gaps. */
	function roadmap() {
		var R = readinessState(), gaps = capGaps(), unk = S.systems.filter(function (s) { return !s.integ; });
		var weakest = engine.DOMAIN_IDS.filter(function (d) { return R.domains[d].score === null || R.domains[d].score < 50; }).map(function (d) { return DOMAINS[d].name.toLowerCase(); });
		return [
			['First 30–90 days', [R.reviewRequired.length ? 'Resolve critical items ' + R.reviewRequired.join(', ') : 'Confirm each use case\'s own risk review'].concat(R.hr.length ? ['Agree what AI is for, explain it to staff and let a few keen people try it and show the others'] : [], S.roles.some(function (r) { return listMix(r) && !listOk(r); }) ? ['Check the suggested task lists with people who do each job'] : [], ['Map priority workflows and measure baseline time and quality', unk.length ? 'Confirm integrations for ' + unk.length + ' system' + (unk.length > 1 ? 's' : '') + ' with the vendor or IT' : 'Check system access for the pilot', 'Run one narrow, supervised pilot']).join('; '), 'Documented workflow, validated access, pilot plan and agreed measures'],
			['3–12 months', ['Training for ' + (gaps.length ? gaps.slice(0, 3).map(function (g) { return g.dept + ' (' + lc(g.cap) + ')'; }).join(', ') : 'the roles in the pilot'), 'Supervised pilots with human checking', 'Selective integration', weakest.length ? 'Raise ' + weakest.join(', ') : 'Keep measuring'].join('; '), 'Actual adoption, quality and rework measures, verified costs and review'],
			['12–24 months', 'Scale validated workflows; redesign affected roles with consultation and Fair Work advice; refresh skill requirements', 'Consistent outcomes, support and monitoring'],
			['24–36 months', 'Reassess workforce composition, demand and investment; re-run this assessment and compare with what happened', 'Updated assumptions, observed outcomes and revised strategy']
		];
	}

	/* The full report and its results file need a plan once the site's free and paid split is on. */
	function canReport() { return !boot.offer || boot.offer.report; }
	/* What stands in for the report button without a plan: what it is, what it costs, a finished one to read. */
	function reportOffer() {
		var o = boot.offer, a = boot.account, u = a && a.user;
		return '<div class="aiww-plan-offer"><p><strong>The full report comes with the ' + esc(o.name) + ' (' + esc(o.price) + ').</strong> You get this plan as a one-page summary and full report in a PDF to share, plus the results as a spreadsheet file. You can make it again as often as you like for 12 months. Everything on this screen stays free.</p>'
			+ (o.ended ? '<p>Yours ended on ' + esc(o.ended) + '.</p>' : '')
			+ '<p class="aiww-plan-actions">' + (o.buy ? '<a class="aiww-btn" href="' + esc(o.buy) + '" target="_blank" rel="noopener">' + esc(o.buyText) + '</a>' : '') + '<a class="aiww-btn aiww-btn-quiet" href="' + esc(o.example) + '">See a finished full report</a></p>'
			+ '<p class="aiww-note">' + (o.buy ? '' : 'It is not on sale yet. ') + (u ? (o.ended ? '' : 'You\'re signed in as ' + esc(u.name) + ', which doesn\'t have it yet.') : 'Already have it? ' + (a ? '<button type="button" class="aiww-linkbtn" data-acct="signin">Sign in</button>' : '<a href="' + esc(o.login) + '">Sign in</a>')) + '</p></div>';
	}

	function reportControls() {
		if (!S.roles.length) { return '<p class="aiww-empty">Add roles to create a report.</p>'; }
		var h = '<h4>Implementation roadmap</h4><div class="aiww-scroll"><table class="aiww-table"><thead><tr><th>Horizon</th><th>Focus for this organisation</th><th>Evidence of completion</th></tr></thead><tbody>' + roadmap().map(function (r) { return '<tr><td>' + esc(r[0]) + '</td><td>' + esc(r[1]) + '</td><td>' + esc(r[2]) + '</td></tr>'; }).join('') + '</tbody></table></div><p class="aiww-note">Suggested planning horizons, not predicted dates. Sequence depends on readiness, dependencies, budget and governance review.</p>';
		h += canReport() ? '<label class="aiww-plan-ack"><input type="checkbox" data-a="ack"' + (ui.ack ? ' checked' : '') + '> I understand the results are experimental, indicative scenarios under my assumptions, not predictions of job losses, staffing recommendations, certifications or guaranteed savings, and that staff changes need Fair Work advice and consultation.</label>' : reportOffer();
		h += '<div class="aiww-plan-actions">' + (canReport() ? '<button type="button" class="aiww-btn" data-a="report"' + (ui.ack ? '' : ' disabled') + '>Create report (print or save as PDF)</button>' : '')
			+ '<button type="button" class="aiww-btn aiww-btn-quiet" data-a="export-json">Export inputs (JSON)</button>'
			+ (canReport() ? '<button type="button" class="aiww-btn aiww-btn-quiet" data-a="export-csv">Export results (CSV)</button>' : '')
			+ '<label class="aiww-btn aiww-btn-quiet aiww-plan-file">Open saved inputs<input type="file" accept=".json,application/json" data-a="import-json" hidden></label></div>'
			+ '<p class="aiww-note">The JSON export holds your exact inputs, the model and rubric versions and the data vintages, so the assessment can be re-run and compared later. Nothing is sent anywhere unless you send the file yourself.</p>';
		return h;
	}

	/* ------------------------------ Report ------------------------------ */
	/* The shared report design (assets/aiww-rep.css): cover, tables and charts. Everything in a chart is also in a table or label. */
	var RC = { blue: '#1f5fae', soft: '#9db4d1', teal: '#14a898', amber: '#c2620a', grid: '#dfe5ee', axis: '#8b98ab' };
	var REP_MARK = '<svg viewBox="0 0 40 40" aria-hidden="true"><rect x="1" y="1" width="38" height="38" rx="9"/><path d="M7 22h7l3-9 5 16 4-11 2 4h5"/></svg>';
	var RS = '<span class="r-nw">';
	/* cols: a leading '#' marks a right-aligned number column. A row may carry .cls. Cells are HTML; escape before calling. */
	function repTable(cols, rows, cls) {
		var isN = cols.map(function (c) { return c.charAt(0) === '#'; });
		return '<table class="' + (cls || '') + '"><thead><tr>' + cols.map(function (c, k) { return '<th' + (isN[k] ? ' class="r-num"' : '') + '>' + (isN[k] ? c.slice(1) : c) + '</th>'; }).join('') + '</tr></thead><tbody>'
			+ rows.map(function (r) { return '<tr' + (r.cls ? ' class="' + r.cls + '"' : '') + '>' + r.map(function (c, k) { return '<td' + (isN[k] ? ' class="r-num"' : '') + '>' + c + '</td>'; }).join('') + '</tr>'; }).join('') + '</tbody></table>';
	}
	function marked(row, cls) { row.cls = cls; return row; }
	function svgText(x, y, s, cls, anchor) { return '<text x="' + x + '" y="' + y + '"' + (cls ? ' class="' + cls + '"' : '') + (anchor ? ' text-anchor="' + anchor + '"' : '') + '>' + esc(s) + '</text>'; }
	function svgLine(x1, y1, x2, y2, c, w) { return '<line x1="' + x1 + '" y1="' + y1 + '" x2="' + x2 + '" y2="' + y2 + '" stroke="' + (c || RC.grid) + '" stroke-width="' + (w || 0.7) + '"/>'; }
	function svgWrap(w, h, body, label) { return '<svg viewBox="0 0 ' + w + ' ' + h + '" role="img" aria-label="' + esc(label) + '">' + body + '</svg>'; }
	/* Bars grow from a square baseline to a rounded end; w or the y difference may be negative. */
	function hBar(x, y, w, h, c) {
		if (Math.abs(w) < 0.4) { return ''; }
		var r = Math.min(2.5, Math.abs(w)), s = w < 0 ? -1 : 1;
		return '<path d="M' + x + ' ' + y + 'H' + (x + w - s * r) + 'Q' + (x + w) + ' ' + y + ' ' + (x + w) + ' ' + (y + r) + 'V' + (y + h - r) + 'Q' + (x + w) + ' ' + (y + h) + ' ' + (x + w - s * r) + ' ' + (y + h) + 'H' + x + 'z" fill="' + c + '"/>';
	}
	function vBar(x, y0, w, y1, c) {
		var h = Math.abs(y1 - y0), r = Math.min(2.5, h), s = y1 < y0 ? -1 : 1;
		if (h < 0.4) { return ''; }
		return '<path d="M' + x + ' ' + y0 + 'V' + (y1 - s * r) + 'Q' + x + ' ' + y1 + ' ' + (x + r) + ' ' + y1 + 'H' + (x + w - r) + 'Q' + (x + w) + ' ' + y1 + ' ' + (x + w) + ' ' + (y1 - s * r) + 'V' + y0 + 'z" fill="' + c + '"/>';
	}
	/* Round axis: { lo, hi, step } covering the values and zero in about four steps. */
	function axis(vals) {
		var lo = Math.min.apply(null, vals.concat([0])), hi = Math.max.apply(null, vals.concat([0])), raw = (hi - lo) / 4;
		if (!(raw > 0)) { return { lo: 0, hi: 1, step: 1 }; }
		var p = Math.pow(10, Math.floor(Math.log(raw) / Math.LN10)), m = raw / p, step = (m <= 1.5 ? 1 : m <= 3 ? 2 : m <= 7 ? 5 : 10) * p;
		return { lo: Math.floor(lo / step + 1e-9) * step, hi: Math.ceil(hi / step - 1e-9) * step, step: step };
	}
	function ticks(a) { var out = [], n = Math.round((a.hi - a.lo) / a.step); for (var i = 0; i <= n; i++) { out.push(a.lo + i * a.step); } return out; }
	function fig(title, sub, body, key) { return '<div class="r-fig"><h3>' + title + '</h3><p class="s">' + sub + '</p>' + (key || '') + body + '</div>'; }
	function figKey(items) { return '<div class="r-key">' + items.map(function (x) { return '<span><i class="' + (x[2] || '') + '" style="background:' + x[1] + '"></i>' + x[0] + '</span>'; }).join('') + '</div>'; }
	function repSec(n, title, body, fresh) { return '<section' + (fresh ? ' class="r-new"' : '') + '><h2><span>' + n + '</span>' + title + '</h2>' + body + '</section>'; }
	function rNote(t) { return '<p class="r-note">' + t + '</p>'; }
	/* A long name on two lines at most, split at a space. */
	function twoLines(s, max) {
		if (s.length <= max) { return [s]; }
		var cut = s.lastIndexOf(' ', max), a, b;
		if (cut < 1) { cut = max; }
		a = s.slice(0, cut); b = s.slice(cut).trim();
		return [a, b.length > max ? b.slice(0, max - 1).trim() + '…' : b];
	}

	function exposureChart(list) {
		var W = 520, L = 196, P = 490, row = 26, H = 6 + list.length * row, b = '', X = function (v) { return L + (P - L) * v; };
		[0, 0.25, 0.5, 0.75, 1].forEach(function (v) { b += svgLine(X(v), 6, X(v), H) + svgText(X(v), H + 11, v % 1 ? num(v, 2) : String(v), 'm', 'middle'); });
		list.forEach(function (o, i) {
			var y = 6 + row * i + row / 2, nm = twoLines(o.n, 34), d = o.a <= o.u ? -1 : 1;
			b += nm.length > 1 ? svgText(0, y - 2, nm[0]) + svgText(0, y + 8, nm[1]) : svgText(0, y + 3, nm[0]);
			b += svgLine(X(o.a), y, X(o.u), y, '#b9c6d8', 1.6);
			[[o.u, RC.blue, -d], [o.a, RC.teal, d]].forEach(function (p) {
				b += '<circle cx="' + X(p[0]) + '" cy="' + y + '" r="4.6" fill="' + p[1] + '" stroke="#fff" stroke-width="1.5"/>' + svgText(X(p[0]) + 8 * p[2], y + 3, num(p[0], 2), 'b', p[2] < 0 ? 'end' : 'start');
			});
		});
		return svgWrap(W, H + 14, b, 'Automation and augmentation exposure by occupation');
	}
	function domainChart(list) {
		var W = 520, L = 140, P = 430, H = 6 + list.length * 20, b = '', X = function (v) { return L + (P - L) * v / 100; };
		['Initial', 'Developing', 'Established', 'Demonstrated'].forEach(function (s, i) { b += '<rect x="' + X(25 * i) + '" y="14" width="' + (X(25) - X(0) - 1.5) + '" height="' + (H - 2) + '" fill="' + (i % 2 ? '#f6f8fb' : '#eef2f7') + '"/>' + svgText(X(25 * i + 12.5), 9, s, 'm', 'middle'); });
		list.forEach(function (d, i) {
			var y = 19 + i * 20;
			b += svgText(0, y + 8.5, d.name) + (d.score === null ? svgText(X(0) + 5, y + 9, 'Not enough answers to score', 'm') : hBar(X(0), y, X(d.score) - X(0), 12, RC.blue) + svgText(X(d.score) + 5, y + 9, Math.round(d.score), 'b')) + svgText(W, y + 9, d.answered + ' of 5 answered', 'm', 'end');
		});
		[0, 25, 50, 75, 100].forEach(function (v) { b += svgText(X(v), H + 23, v, 'm', 'middle'); });
		return svgWrap(W, H + 26, b, 'Readiness score by domain');
	}
	function scenarioChart(rows) {
		var vals = rows.map(function (r) { return r.t.net; }), lo = Math.min.apply(null, vals.concat([0])), hi = Math.max.apply(null, vals.concat([0])), span = (hi - lo) || 1, b = '';
		var x0 = lo < 0 ? 100 : 88, X = function (v) { return x0 + (212 - x0) * (v - lo) / span; };
		rows.forEach(function (r, i) {
			var y = 6 + i * 27, v = r.t.net;
			b += svgText(0, y + 10, r.name.replace(' (example)', ''), i ? '' : 'b') + hBar(X(0), y, X(v) - X(0), 14, i ? RC.soft : RC.blue) + svgText(Math.max(X(0), X(v)) + 5, y + 10.5, num(v, 2), 'b');
		});
		return svgWrap(250, 118, b + svgLine(X(0), 2, X(0), 112, RC.axis, 0.9), 'Net capacity released by scenario, FTE');
	}
	function hoursChart(rows) {
		var v = rows.map(function (r) { return Math.round(r.net * WEEK_HOURS); }), a = axis(v), b = '', Y = function (x) { return 98 - 86 * (x - a.lo) / (a.hi - a.lo); }, slot = 218 / rows.length;
		ticks(a).forEach(function (t) { b += svgLine(30, Y(t), 250, Y(t), Math.abs(t) < 1e-9 ? RC.axis : RC.grid) + svgText(25, Y(t) + 3, num(t, a.step < 1 ? 1 : 0), 'm', 'end'); });
		v.forEach(function (x, i) { var c = 32 + slot * (i + 0.5); b += vBar(c - 11, Y(0), 22, Y(x), RC.blue) + svgText(c, Y(x) + (x < 0 ? 10 : -4), num(x, 0), 'b', 'middle') + svgText(c, 113, 'Year ' + rows[i].y, '', 'middle'); });
		return svgWrap(250, 118, b, 'Hours released a week, by year');
	}
	function moneyChart(rows) {
		var a = axis([].concat.apply([], rows.map(function (r) { return [r.fin.net, r.cum]; }))), b = '', Y = function (x) { return 12 + 128 * (a.hi - x) / (a.hi - a.lo); }, slot = 448 / rows.length, w = rows.length > 3 ? 16 : 22;
		ticks(a).forEach(function (t) { b += svgLine(70, Y(t), 520, Y(t), Math.abs(t) < 1e-9 ? RC.axis : RC.grid) + svgText(64, Y(t) + 3, money(t), 'm', 'end'); });
		rows.forEach(function (r, i) {
			var c = 71 + slot * (i + 0.5);
			[[r.fin.net, -w - 1, RC.blue], [r.cum, 1, RC.amber]].forEach(function (p, k) {
				b += vBar(c + p[1], Y(0), w, Y(p[0]), p[2]);
				/* Up to three years the labels sit beside the bars; beyond that the table under the chart carries the values. */
				if (rows.length < 4) { b += svgText(c + (k ? w + 5 : -w - 5), (Y(0) + Y(p[0])) / 2 + 3, money(p[0]), 'b', k ? 'start' : 'end'); }
			});
			b += svgText(c, 154, 'Year ' + r.y, '', 'middle');
		});
		return svgWrap(520, 158, b, 'Net result for each year and cumulative net');
	}
	var ROAD_SHORT = ['Fix and pilot', 'Train and integrate', 'Scale what works', 'Reassess'];
	function roadChart() {
		var b = '', X = function (m) { return 4 + 512 * m / 36; }, at = [0, 3, 12, 24, 36], fill = ['#1f3a5f', '#1f5fae', '#3f7cc0', '#86aedb'];
		ROAD_SHORT.forEach(function (s, i) {
			var x = X(at[i]) + (i ? 1 : 0);
			b += '<rect x="' + x + '" y="4" width="' + (X(at[i + 1]) - x) + '" height="22" rx="3" fill="' + fill[i] + '"/>' + (i ? '<text x="' + (x + 7) + '" y="18" style="font-weight:700;fill:' + (i === 3 ? '#0f1e33' : '#fff') + '">' + s + '</text>' : '');
		});
		at.forEach(function (m, i) { b += svgLine(X(m), 28, X(m), 32, RC.axis) + svgText(X(m), 42, m ? m + ' months' : 'Start', 'm', i === 0 ? 'start' : i === 4 ? 'end' : 'middle'); });
		return svgWrap(520, 48, b, 'Roadmap timeline over 36 months');
	}
	function bullets(text) { return '<ul class="t">' + text.split('; ').map(function (x) { return '<li>' + esc(x.charAt(0).toUpperCase() + x.slice(1)) + '</li>'; }).join('') + '</ul>'; }

	/* Capability: a grid of group ratings, then one row of training per capability with the gap in each department. */
	function capabilityReport() {
		var list = depts().filter(function (d) { return S.cap.depts[d]; });
		if (!list.length) { return '<p>Not assessed.</p>'; }
		var ramp = ['#eaf1f9', '#c3d7ee', '#86aedb', '#3f7cc0', '#1f3a5f'];
		var val = function (d, c) { return S.cap.depts[d].v[c[0]]; }, target = function (c) { var t = S.cap.targets[c[0]]; return isNum(t) ? t : 3; };
		var same = CAPS.every(function (c) { return target(c) === target(CAPS[0]); });
		var h = '<div class="r-fig"><h3>Capability by department</h3><p class="s">Rated 0 to 4' + (same ? ', target ' + target(CAPS[0]) : '') + '. Darker is stronger; ? means not known. Self-reported confidence is not demonstrated skill.</p><table class="r-heat"><thead><tr><th>Department</th>'
			+ CAPS.map(function (c) { return '<th>' + esc(c[1]).replace(/ (?=\S+$)/, '<br>') + '</th>'; }).join('') + '<th>How assessed</th></tr></thead><tbody>'
			+ list.map(function (d) {
				return '<tr><td>' + esc(d) + '</td>' + CAPS.map(function (c) { var v = val(d, c); return isNum(v) ? '<td style="background:' + ramp[v] + (v > 2 ? ';color:#fff' : '') + '">' + v + '</td>' : '<td class="r-unk">' + (v === 'u' ? '?' : '–') + '</td>'; }).join('') + '<td>' + esc(CAP_EVIDENCE[S.cap.depts[d].ev] || 'Not recorded') + '</td></tr>';
			}).join('') + '</tbody></table></div>';
		var rows = CAPS.map(function (c) {
			var g = list.map(function (d) { var v = val(d, c); return isNum(v) ? Math.max(0, target(c) - v) : (v === 'u' ? 1 : 0); });
			return { c: c, max: Math.max.apply(null, g), sum: g.reduce(function (a, b) { return a + b; }, 0) };
		}).filter(function (x) { return x.sum > 0; }).sort(function (a, b) { return b.max - a.max || b.sum - a.sum; });
		if (rows.length) {
			var state = function (d, c) { var v = val(d, c); return v === 'u' ? '<span class="r-tag w r-nw">Not assessed</span>' : !isNum(v) ? '–' : v >= target(c) ? 'At target' : RS + 'Level ' + v + ' → ' + target(c) + '</span>'; };
			var wide = list.length <= 3;
			h += '<h3>Training priorities, largest gap first</h3>' + repTable(['Capability', 'Suggested training or support'].concat(wide ? list.map(esc) : ['Departments below target']), rows.map(function (x) {
				return ['<strong class="r-nw">' + esc(x.c[1]) + '</strong>', esc(x.c[2])].concat(wide ? list.map(function (d) { return state(d, x.c); }) : [list.filter(function (d) { var v = val(d, x.c); return v === 'u' || (isNum(v) && v < target(x.c)); }).map(function (d) { return RS + esc(d) + ': ' + state(d, x.c) + '</span>'; }).join('<br>')]);
			}), wide ? 'r-train' : '');
		}
		return h;
	}

	function roiReport(X, pay) {
		var ex = function (k) { return isNum(S.iv.roi[k]) ? 'Entered' : 'Example'; };
		return '<p>An estimate of what the time AI frees up is worth, set against what AI might cost. It is the value of time, not a cash saving: money is saved only if spending really changes.</p>'
			+ repTable(['Year', '#Value of time put to use', '#Costs', '#Running total'], X.rows.map(function (r) { return ['Year ' + r.y, money(r.worth), money(r.cost), money(r.cum)]; }).concat([marked(['Total', money(X.worth), money(X.cost), money(X.net)], 'r-tot')]))
			+ '<h3>What it rests on</h3>' + repTable(['Input', '#Value', 'Where it came from'], [
				['Freed time put to good use', pct(roiVal('use')), ex('use')], ['AI tools, per person a month', 'A$' + num(roiVal('tool'), 2), isNum(S.iv.roi.tool) ? 'Entered' : 'Example: ' + esc(boot.interview.roi.toolSource)],
				['Training, hours per person', num(roiVal('train'), 1), ex('train')], ['Ongoing AI learning, hours per person each later year', num(roiVal('refresh'), 1), ex('refresh')], ['Staff who are new each year, trained at induction', num(roiVal('turnover'), 1) + '%', isNum(S.iv.roi.turnover) ? 'Entered' : 'Example: ' + esc(boot.interview.roi.turnoverSource)], ['Setup and advice, once', money(roiVal('setup')), ex('setup')], ['Super and on-costs on top of pay', pct(roiVal('on')), isNum(S.iv.roi.on) ? 'Entered' : esc(boot.interview.roi.onSource)]
			]) + rNote('Learning time counts at the same ' + pct(roiVal('use')) + ' as the time AI frees, so an hour is worth the same both ways. If people are paid extra hours to learn, the real cost is higher. ' + esc(pay + '. ' + payNote()) + (X.left > 0.001 ? ' ' + num(X.left, 1) + ' FTE have no pay entered and are left out.' : '')) + payTable();
	}
	/* Where each pay figure from the web check came from. */
	function payTable() {
		var rows = payFound();
		return rows.length ? '<h3>Pay found by the AI web check</h3>' + repTable(['Role', '#Full-time pay used', 'Pages it was read from'], rows.map(function (r) {
			return [esc(r.title), money(payOf(r)), ['market', 'award'].filter(function (k) { return r.look && r.look[k]; }).map(function (k) { var x = r.look[k]; return (k === 'award' ? 'Award minimum ' : 'Advertised ') + money(x.low) + (x.high > x.low ? ' to ' + money(x.high) : '') + ': ' + esc(x.name) + ', ' + esc(x.url) + ' (' + esc(x.on) + ')'; }).join('<br>')];
		})) : '';
	}
	function reportHtml() {
		var m = compute(), t = m.t, R = readinessState(), Y = yearly(t), today = new Date().toLocaleDateString('en-AU', { day: 'numeric', month: 'long', year: 'numeric' });
		var mapped = S.roles.filter(function (r) { return r.code && r.status === 'confirmed'; }).reduce(function (a, r) { return a + (r.fte || 0); }, 0);
		var moneyOk = !!(Y && !Y.missing.length && Y.alloc <= 100.0001 && Y.rows.every(function (r) { return r.fin && !r.fin.error; }));
		var est = estimated(false), estAi = estimated(true), estR = R.evidence.assumed, modelled = t.modelled_fte > 0, road = roadmap(), nd = depts().length;
		var pay = !moneyOk ? '' : (Y.payback ? 'Cumulative net turns positive in year ' + Y.payback : 'No payback within the horizon');
		var ROI = moneyOk ? null : roi(), yrs = S.horizon + ' year' + (S.horizon > 1 ? 's' : '');
		/* The money figures leave out time reused for service, so the report says how much that is. */
		var named = (namedSavings(m) || {}).sum, inCash = (S.fin.cashPct || 0) + (S.fin.avoidPct || 0), timeWorth = moneyOk && t.value > 0 && inCash < 100 ? ' This counts only the ' + num(inCash, 0) + '% of freed time expected to turn into money. All of the freed time is worth about ' + money(t.value) + ' a year at full adoption, as time and not cash.' : '';
		/* A plan can end before take-up is complete, so the last year and the total fall short of the full-adoption figures. */
		var last = Y && Y.rows[Y.rows.length - 1], partWay = last && last.k < 0.995 ? ', ' + hours(last.net) + ' in year ' + last.y : '';
		if (timeWorth && Y.rows.some(function (r) { return r.k < 0.995; })) { timeWorth += ' Take-up builds over time, so the ' + yrs + ' here add up to about ' + num(Y.rows.reduce(function (a, r) { return a + r.k; }, 0), 1) + ' years of the full saving.'; }
		var held = returnHeld(R, t), roiPay = !ROI ? '' : (ROI.payback ? 'Pays for itself in year ' + ROI.payback : 'Doesn\'t pay for itself within ' + yrs);
		var kpi = function (l, v, n) { return '<div class="r-kpi"><div class="l">' + l + '</div><b>' + v + '</b>' + n + '</div>'; }, kn = function (x) { return '<div class="n">' + x + '</div>'; };

		// Cover and executive summary.
		var warn = warnings(R, null, true), h = '<div class="r-cover' + (warn || covered().open.length ? ' r-warned' : '') + '"><div class="r-hero"><div class="r-brand">' + REP_MARK + esc(boot.brand) + '<span>' + esc(boot.site || '') + '</span></div><p class="r-sub">AI workforce transformation assessment</p><h1>' + esc(S.org || 'Workforce assessment') + '</h1><dl>'
			+ [['Prepared', today], ['Baseline', S.baseline_date], ['Horizon', yrs]].concat(S.profile.sector ? [['Sector', S.profile.sector]] : []).map(function (x) { return '<div><dt>' + x[0] + '</dt><dd>' + esc(x[1]) + '</dd></div>'; }).join('') + '</dl></div><div class="r-cbody">';
		if (S.sample) { h += '<div class="r-sample"><strong>This report uses a fictional sample organisation.</strong> Every figure, system, rating and assumption in it is illustrative.</div>'; }
		var who = staff();
		h += '<h2>Executive summary</h2><div class="r-kpis">'
			+ kpi('Workforce', num(t.baseline, 1) + ' <small>FTE</small>', kn((who.all ? num(who.n, 0) + (who.n === 1 ? ' person' : ' people') + ' in ' : '') + roleCount() + ' across ' + nd + ' department' + (nd > 1 ? 's' : '')))
			+ (R.overall === null ? kpi('AI readiness', '–', kn('Not available yet: ' + Math.round(100 * R.coverage) + '% of items answered')) : kpi('AI readiness', Math.round(R.overall) + ' <small>of 100</small>', '<div class="r-meter"><i style="width:' + Math.round(R.overall) + '%"></i></div>' + kn(stage(R.overall) + ' stage, provisional')))
			+ (modelled ? kpi('Net capacity released', num(t.net, 2) + ' <small>FTE</small>', kn('About ' + hours(t.net) + ' hours a week at full adoption' + partWay)) : kpi('Net capacity released', '–', kn('Assumptions not complete')))
			+ (held && (moneyOk || ROI) ? kpi(moneyOk ? 'Payback in money' : 'Payback', (moneyOk ? Y.payback : ROI.payback) ? 'Year ' + (moneyOk ? Y.payback : ROI.payback) : 'None <small>in ' + yrs + '</small>', kn('Net ' + money(moneyOk ? Y.cum : ROI.net) + ' over ' + yrs + (moneyOk ? '' : ', in time not cash') + '. ' + heldWhy(held).replace(/^./, function (x) { return x.toUpperCase(); }))) : moneyOk ? kpi('Cumulative net', money(Y.cum), kn('Over ' + yrs + '. ' + pay)) : (ROI ? kpi('Estimated net value', money(ROI.net), kn('Over ' + yrs + ', in time not cash. ' + roiPay)) : kpi('Cumulative net', '–', kn('Timing, costs or allocations not complete')))) + '</div>';
		var cov = covered(), covT = cov.open.length ? coverText(cov) : null;
		h += (covT ? '<p class="r-partial"><strong>' + esc(covT[0]) + '</strong> ' + esc(covT[1]) + '</p>' : '') + warn + overNote('r-sample');
		h += '<table class="r-find r-plain"><tbody>' + [
			['Workforce', (who.all ? num(who.n, 0) + (who.n === 1 ? ' person' : ' people') + ' in ' + roleCount() + ', whose hours add up to ' + num(t.baseline, 1) + ' FTE (full-time equivalent).' : num(t.baseline, 1) + ' FTE (full-time equivalent) across ' + roleCount() + '. A role can cover more than one person.') + ' Occupation mapping confirmed for ' + num(100 * mapped / (t.baseline || 1), 0) + '% of FTE.'],
			['Capacity', modelled ? growthText(t, yrs) + ' Automation of ' + num(t.auto, 2) + ' and augmentation of ' + num(t.aug, 2) + ' FTE, less ' + num(t.newWork, 2) + ' FTE of new work, gives a net ' + num(t.net, 2) + ' FTE at full adoption, under the stated assumptions (modelled rows, ' + num(t.modelled_fte, 1) + ' FTE' + (t.unmodelled_fte ? '; ' + num(t.unmodelled_fte, 1) + ' FTE unmodelled, not zero' : '') + ').' + (S.sample ? '' : ' ' + (t.signedFte ? num(t.signedNet, 2) + ' FTE of that comes from roles the employer has signed off (' + num(t.signedFte, 1) + ' of ' + num(t.modelled_fte, 1) + ' FTE).' : 'No role has been signed off by the employer, so this is illustrative.')) + (testLevel(t) === 'none' ? ' The adoption and time figures have not been tested.' : '') : 'Not modelled: ' + num(t.unmodelled_fte, 1) + ' FTE have assumptions still to be set. Unmodelled is not zero.'],
			['Cost and ROI', moneyOk ? 'Cumulative net ' + money(Y.cum) + ' over ' + yrs + '. ' + pay + '.' + timeWorth : (ROI ? 'Estimate: time put to use worth ' + money(ROI.worth) + ' against costs of ' + money(ROI.cost) + ' over ' + yrs + '. ' + roiPay + '. This is the value of time, not a cash saving.' : 'Not available until timing and every cost and allocation are entered.')]
		].concat(sampleRules() ? [[esc(sampleRules().name) + ' limits', esc(sampleRules().find) + ' See section 5.']] : []).concat(named ? [['Everyday examples', esc((sampleEveryday() || { what: 'Policies, website updates, student records, marketing set-up, calls' }).what) + ' and similar work free about ' + num((named.auto + named.aug) * WEEK_HOURS, 1) + ' hours a week at full adoption, worth about ' + money(named.value) + ' a year as staff time, not cash. See section 7.']] : []).concat((moneyOk || ROI) && focusLine(m) ? [['Where to focus', focusLine(m)]] : []).concat(warn ? [] : [['Readiness', 'Purpose and trust are in place and no critical item is flagged; each use case still needs its own review.']]).concat(est.length || estAi.length || estR ? [['Starting estimates', '<strong>Some inputs are estimates, not this organisation\'s answers:</strong> ' + [est.length + estAi.length ? est.length + estAi.length + ' planning assumption' + (est.length + estAi.length > 1 ? 's' : '') + (estAi.length ? ' (' + estAi.length + ' suggested by AI)' : '') : '', estR ? estR + ' of ' + QUESTIONS.length + ' readiness ratings' : ''].filter(Boolean).join(' and ') + ', loaded from the AI level chosen. They are uncalibrated examples; confirm them before relying on these results.']] : []).map(function (r) { return '<tr><td>' + r[0] + '</td><td>' + r[1] + '</td></tr>'; }).join('') + '</tbody></table>';
		h += '<div class="r-first"><h3>' + esc(road[0][0]) + '</h3>' + bullets(road[0][1]) + '</div>';
		h += '<div class="r-legal"><strong>' + esc(boot.notice.short) + '</strong> See section 12.<br><strong>' + esc(CAVEAT.split('. ')[0]) + '.</strong> ' + esc(CAVEAT.split('. ').slice(1).join('. ')) + '<br>Model ' + esc(boot.model) + ' · Rubric ' + esc(RUBRIC) + '</div></div></div>';

		// 1. Profile.
		var maxFte = Math.max.apply(null, S.roles.map(function (r) { return r.fte || 0; })) || 1;
		h += repSec(1, 'Organisation and workforce', repTable(['Role', 'Department', 'Occupation (ANZSCO)', 'OSCA 2024 code', 'Mapping', '#Headcount', '#FTE', '<span class="r-w30">Share of workforce</span>'], S.roles.map(function (r) {
			var o = r.code ? OCC[r.code] : null, f = r.fte || 0;
			return ['<strong>' + esc(r.title) + '</strong>', esc(r.dept || 'Unassigned'), o ? esc(o.n) + ' ' + RS + o.c + '</span>' : '–', oscaText(r) ? esc(oscaText(r)) + (oscaOk(r) ? '' : '<small>Suggested, not confirmed</small>') : (r.code ? 'Not chosen' : '–'), esc(r.status.charAt(0).toUpperCase() + r.status.slice(1)), isNum(r.hc) ? num(r.hc, 0) : '–', num(r.fte, 1), svgWrap(100, 10, hBar(0, 1, 60 * f / maxFte, 8, RC.blue) + svgText(60 * f / maxFte + 4, 8.2, num(100 * f / (t.baseline || 1), 0) + '%'), 'Share of workforce')];
		}).concat([marked(['Total', '', '', '', '', who.all ? num(who.n, 0) : '–', num(t.baseline, 1), ''], 'r-tot')])));

		// 2. Research context.
		var by = {};
		S.roles.forEach(function (r) { if (r.code && OCC[r.code] && r.status === 'confirmed') { by[r.code] = (by[r.code] || 0) + (r.fte || 0); } });
		var occ = Object.keys(by).map(function (c) { return OCC[c]; }).sort(function (a, b) { return b.a - a.a; });
		var shown = occ.length > 15 ? occ.slice().sort(function (a, b) { return by[b.c] - by[a.c]; }).slice(0, 15).sort(function (a, b) { return b.a - a.a; }) : occ;
		h += repSec(2, 'Occupational AI exposure (research context)', (occ.length ? fig('Automation and augmentation exposure by occupation', 'JSA score from 0 to 1, most automation-exposed first' + (shown.length < occ.length ? '. The 15 occupations with the most FTE; the table lists all ' + occ.length : ''), exposureChart(shown), figKey([['Automation', RC.teal, 'd'], ['Augmentation', RC.blue, 'd']]))
			+ repTable(['Occupation', '#FTE', '#JSA automation', '#JSA augmentation', '#Skill change', '#Entry-level ads'], occ.map(function (o) { return [esc(o.n) + ' ' + o.c, num(by[o.c], 1), num(o.a, 2), num(o.u, 2), o.k === null ? 'Unknown' : num(o.k, 1), o.e === null ? 'Unknown' : num(o.e, 0) + '%']; }))
			+ rNote('JSA scores (0 to 1) are contextual measures of potential task exposure for the occupation. They are not shares of time saved, adoption, redundancy probabilities or revenue uplift, and set no share, adoption or saving here. They suggest how each role\'s tasks are sorted in section 5.') : '<p>No occupation has been confirmed yet.</p>')
			+ (boot.tests && boot.tests.length ? '<h3>What our own Australian tests show so far</h3>' + repTable(['Question', 'Result', 'What it means for this plan'], boot.tests.map(function (x) { return [esc(x.ask) + ' ' + RS + esc(x.id) + '</span>', '<strong>' + esc(x.label) + '</strong>', esc(x.means)]; })) + rNote('From the WorkWatch research tracker. Inconclusive means the data cannot yet tell a small effect from none, not that there is no effect.') : '')
			+ (COMPARE ? COMPARE.report(S.bench.ind, S.profile.size, S.bench.use, repTable) : ''));

		// 3. Systems.
		h += repSec(3, 'Systems and integration readiness', S.systems.length ? repTable(['<span class="r-w36">System</span>', 'Data held and AI use now', 'Integration evidence', 'Constraint', 'Opportunity', 'Next action'], S.systems.map(function (s) {
			return ['<strong>' + esc(s.name || 'Unnamed') + '</strong>' + (SYS_CATS[s.cat] ? '<small>' + esc(SYS_CATS[s.cat][0]) + '</small>' : '') + (s.usedBy ? '<small>Used by: ' + esc(s.usedBy) + '</small>' : ''), esc(SENS[s.sens || '']) + '<br><span class="r-tag' + (s.ai === 'unofficial' ? ' w' : '') + '">' + esc(s.ai ? AIUSE[s.ai] : 'AI use not known') + '</span>', esc(INTEG[s.integ || '']), esc(s.constraint) || '–', esc(s.opportunity) || '–', s.next ? '<strong>' + esc(s.next) + '</strong>' : '–'];
		})) + rNote('Customer-reported. Product capabilities are unverified unless marked as checked against vendor documentation or tested.') : '<p>No systems listed.</p>', S.systems.length > 0);

		// 4. Capability.
		h += repSec(4, 'Workforce capability and training priorities', capabilityReport());

		// 5. Tasks and skills.
		h += repSec(5, 'Tasks and skills outlook by role', rulesReport() + skillsReport(m), true);

		// 6. Readiness.
		var dom = engine.DOMAIN_IDS.map(function (d) { return { id: d, name: DOMAINS[d].name, score: R.domains[d].score, answered: R.domains[d].answered }; });
		var ranked = dom.slice().sort(function (a, b) { return (a.score === null ? 101 : a.score) - (b.score === null ? 101 : b.score); }), low = ranked[0];
		var rated = function (q) { var a = S.ready.answers[q]; return S.ready.evidence[q] === 'assumed' && isNum(a) ? 'Estimate only' : isNum(a) ? 'Rated ' + a + ' of 4' : (a === 'u' ? 'Not known' : 'Not answered'); };
		var items = dom.map(function (d) {
			return '<tr class="r-grp"><td>' + esc(d.name) + '</td><td>' + (d.score === null ? '–' : Math.round(d.score) + ' of 100') + '</td><td class="r-nw">' + esc(stage(d.score)) + '</td></tr>' + QUESTIONS.filter(function (q) { return q[0].charAt(0) === d.id; }).map(function (q) {
				var a = S.ready.answers[q[0]], p = '';
				for (var i = 1; i <= 4; i++) { p += '<i' + (isNum(a) && i <= a ? ' class="on"' : '') + '></i>'; }
				return '<tr><td><strong>' + q[0] + '</strong>&ensp;' + (engine.CRITICAL.indexOf(q[0]) > -1 ? '<span class="r-tag w">Critical</span> ' : '') + esc(q[1]) + '</td><td class="r-nw">' + (isNum(a) ? '<span class="r-pips">' + p + '</span><strong>' + a + '</strong>' : (a === 'u' ? 'Not known' : 'Not answered')) + '</td><td class="r-nw">' + (isNum(a) ? esc(EVIDENCE[S.ready.evidence[q[0]] || 'self']) : '–') + '</td></tr>';
			}).join('');
		}).join('');
		h += repSec(6, 'AI readiness (provisional)', '<p class="r-lead">' + (R.overall === null ? 'Overall score not available: it needs every domain and every critical item answered. ' + Math.round(100 * R.coverage) + '% of items are answered.' : 'Overall score <strong>' + Math.round(R.overall) + ' of 100</strong> (' + stage(R.overall).toLowerCase() + ' stage), with ' + Math.round(100 * R.coverage) + '% of items answered.') + (low.score === null ? '' : ' Lowest domain: <strong>' + esc(low.name.toLowerCase()) + '</strong>, ' + Math.round(low.score) + ' of 100.') + '</p>'
			+ fig('Readiness by domain', 'Score of 100, weakest first, against the four stages', domainChart(ranked))
			+ (R.reviewRequired.length ? '<div class="r-call"><h3>' + R.reviewRequired.length + ' critical barrier' + (R.reviewRequired.length > 1 ? 's' : '') + ' to resolve first</h3><table class="r-plain"><tbody>' + R.reviewRequired.map(function (q) { return '<tr><td class="r-id"><strong>' + q + '</strong></td><td>' + esc(qText(q)) + '</td><td class="r-num">' + rated(q) + '</td></tr>'; }).join('') + '</tbody></table><p>Use cases depending on these are not implementation-ready.</p></div>' : '<p>No critical item flagged. This is not an implementation approval.</p>')
			+ '<h3>HR readiness: purpose and trust</h3>' + repTable(['Item', '<span class="r-w30">Rating (0 to 4)</span>'], HR.map(function (q) { return ['<strong>' + q[0] + '</strong>&ensp;' + esc(q[1]), hrRated(q[0])]; }))
			+ '<h3>All ' + QUESTIONS.length + ' items</h3><table><thead><tr><th>Item</th><th>Rating (0 to 4)</th><th>Evidence</th></tr></thead><tbody>' + items + '</tbody></table>'
			+ rNote('Scores are the mean of answered items × 25, equally weighted across domains. They are not probabilities, benchmarks, certifications or percentages of benefit, and they do not scale the capacity figures. HR1 and HR2 are kept apart and not scored.'), true);

		// 7. Capacity.
		var scen = scenarios(), step = function (l, v, c) { return '<div class="' + (c || '') + '"><span>' + l + '</span><b>' + v + '</b></div>'; };
		var charts = scen.some(function (s) { return s.t.modelled_fte > 0; }) ? fig('Net capacity released, by scenario', 'FTE at the horizon', scenarioChart(scen)) : '';
		if (Y && modelled) { charts += fig('Hours released a week, by year', 'Your assumptions', hoursChart(Y.rows)); }
		h += repSec(7, 'Capacity scenarios', (modelled ? warnings(R) : '') + (modelled ? '<div class="r-flow">' + step(t.unmodelled_fte ? 'FTE now (modelled)' : 'FTE now', num(t.modelled_fte, 1)) + step('Without AI', num(t.demand, 2)) + step('Automation', (t.auto < 0 ? '+' : '−') + num(Math.abs(t.auto), 2), 'op') + step('Augmentation', (t.aug < 0 ? '+' : '−') + num(Math.abs(t.aug), 2), 'op') + step('New work', '+' + num(t.newWork, 2), 'op') + step('With AI', num(t.projected, 2), 'end') + '</div>' : '')
			+ (charts ? '<div class="r-two">' + charts + '</div>' : '')
			+ (modelled && t.gross > 0 ? '<h3>Against the evidence</h3>' + benchmarkHtml(m) : '') + experienceReport(m) + everydayReport(m)
			+ '<h3>By role (FTE)</h3>' + repTable(['Role', 'Department', '#Now', '#Without AI', '#Automation', '#Augmentation', '#New work', '#With AI'], m.rows.map(function (x) {
				var c = x.c, a = ['<strong>' + esc(x.r.title) + '</strong>' + (c ? '' : '<small>Unmodelled: ' + esc(x.err || x.why.join(', ')) + '</small>'), esc(x.r.dept || 'Unassigned'), num(x.r.fte, 1)];
				return a.concat(c ? [num(c.demand, 2), num(c.autoCapacity, 2), num(c.augCapacity, 2), num(c.newDemand, 2), num(c.projected, 2)] : ['–', '–', '–', '–', '–']);
			}).concat(modelled ? [marked([t.unmodelled_fte ? 'Total, modelled roles' : 'Total', '', num(t.modelled_fte, 1), num(t.demand, 2), num(t.auto, 2), num(t.aug, 2), num(t.newWork, 2), num(t.projected, 2)], 'r-tot')] : []))
			+ rNote('Figures are rounded, so rows may not add exactly to totals. Savings are after checking and rework, so new work leaves those out.' + newWorkNote(m))
			+ '<h3>Scenarios (FTE)</h3>' + repTable(['Scenario', '#Adoption / saving · adoption / gain', '#Modelled', '#Without AI', '#Gross released', '#Net released', '#With AI'], scen.map(function (s, i) { return marked([esc(s.name), esc(s.set)].concat(s.t.modelled_fte > 0 ? [num(s.t.modelled_fte, 1), num(s.t.demand, 2), num(s.t.gross, 2), num(s.t.net, 2), num(s.t.projected, 2)] : ['–', '–', '–', '–', '–']), i ? '' : 'r-own'); }))
			+ (Y ? '<h3>Year by year</h3>' + repTable(['Year', '#Share of full adoption', '#Net released (FTE)', '#Hours a week'], Y.rows.map(function (r) { return ['Year ' + r.y, num(100 * r.k, 0) + '%', num(r.net, 2), hours(r.net)]; })) + rNote('Take-up follows the usual S-shaped adoption curve: slow while early adopters try it, faster as most people join, then levelling off. A planning assumption, not a measured path.') : ''), true);

		// 8. Money.
		h += repSec(8, 'Costs and ROI scenario', (moneyOk || ROI ? warn : '') + (moneyOk ? fig('Net result each year and running total', 'Benefits counted in the scenario minus costs. Cumulative net reaches ' + money(Y.cum) + ' by year ' + S.horizon + '.', moneyChart(Y.rows), figKey([['Net for the year', RC.blue], ['Cumulative net', RC.amber]]))
			+ repTable(['Year', '#Capacity value', '#Cash', '#Avoided hiring', '#Margin', '#Other', '#Costs', '#Net', '#Cumulative'].concat(held ? [] : ['#Scenario ROI']), Y.rows.map(function (r) { return ['Year ' + r.y].concat([r.value, r.cash, r.avoided, r.margin, r.other, r.cost].map(money), ['<strong>' + money(r.fin.net) + '</strong>', money(r.cum)], held ? [] : [r.fin.roiPct === null ? 'Unavailable' : num(r.fin.roiPct, 0).replace('-', '−') + '%']); }), 'r-money')
			+ '<h3>How released capacity is allocated</h3>' + repTable(['Cash', 'Avoided hiring', 'Service', 'Unrealised'], [[pct(S.fin.cashPct), pct(S.fin.avoidPct), pct(S.fin.servicePct), num(100 - Y.alloc, 0) + '%']])
			+ rNote(pay + '. ' + (held ? heldText(held) : 'Scenario ROI, not realised ROI; it may be negative.') + (payNote() ? ' ' + esc(payNote()) : '')) + focusReport(m) + aiCostReport(m) + payTable() : (ROI ? roiReport(ROI, roiPay) + focusReport(m) : '<p>Not available: deployment timing, allocations or costs are incomplete.</p>')), moneyOk || !!ROI);

		// 9–10. Roadmap and advice.
		h += repSec(9, 'Implementation roadmap', waitReport(m) + '<h3>The steps</h3>' + roadChart() + repTable(['Horizon', 'Focus', 'Evidence of completion'], road.map(function (r, i) { return ['<strong class="r-nw">' + esc(r[0]) + '</strong><small>' + ROAD_SHORT[i] + '</small>', bullets(r[1]), esc(r[2])]; })) + rNote('Suggested planning horizons, not predicted dates.'), true);
		h += repSec(10, 'Who to involve', repTable(['Adviser', 'What for', 'Related readiness domain', '#Score of 100'], adviceRouting(R).map(function (a) {
			var p = /^(.*?)(?: \((.*)\)| ((?:for|to) .*))$/.exec(a.who), what = p ? p[2] || p[3] : '';
			return ['<strong>' + esc(p ? p[1] : a.who) + '</strong>', esc(a.domain ? what.charAt(0).toUpperCase() + what.slice(1) : a.why), a.domain ? esc(a.domain) : 'Applies to any staff change', a.domain ? (a.score === null ? 'Not scored' : Math.round(a.score)) : '–'];
		})) + rNote('This report can identify questions for advisers. It does not certify compliance, approve deployment or replace qualified advice.'));

		// 11. Method and assumptions. Few scopes read best as columns, many as rows.
		var reg = [['Organisation default', FIELDS.map(function (f) { return pct(S.defaults[f]); })]];
		Object.keys(S.depts).forEach(function (d) { if (FIELDS.some(function (f) { return isNum(S.depts[d][f]); })) { reg.push(['Department: ' + d, FIELDS.map(function (f) { return isNum(S.depts[d][f]) ? pct(S.depts[d][f]) : '–'; })]); } });
		S.roles.forEach(function (r) { var ts = taskShares(r); if (ts || listOk(r) || FIELDS.some(function (f) { return r.ov && isNum(r.ov[f]); })) { reg.push(['Role: ' + r.title, FIELDS.map(function (f) { var e = eff(r, f); return e.src === 'tasks' ? pct(e.v) + ' (time)' : e.src === 'list' ? pct(e.v) + ' (list)' : (r.ov && isNum(r.ov[f]) ? pct(r.ov[f]) : '–'); })]); } });
		var regT = reg.length <= 3 ? repTable(['Assumption', 'Symbol'].concat(reg.map(function (r) { return '#' + esc(r[0]); })), FIELDS.map(function (f, i) { return [esc(LABEL[f]), SHORT[f]].concat(reg.map(function (r) { return r[1][i]; })); }))
			: repTable(['Scope'].concat(FIELDS.map(function (f) { return '#' + SHORT[f]; })), reg.map(function (r) { return [esc(r[0])].concat(r[1]); })) + rNote(FIELDS.map(function (f) { return SHORT[f] + ': ' + lc(LABEL[f]); }).join('; ') + '.');
		h += repSec(11, 'Method, assumptions and sources', '<div class="r-formula"><strong>For each modelled role</strong><table><tbody>' + [['Workload at the horizon', 'D = FTE × (1 + g)'], ['Automation capacity', 'D × a × p(a) × s'], ['Augmentation capacity', 'D × u × p(u) × q ÷ (1 + q)'], ['Requirement with AI', 'D − automation − augmentation + new work']].map(function (r) { return '<tr><td>' + r[0] + '</td><td><strong>' + r[1] + '</strong></td></tr>'; }).join('') + '</tbody></table></div>'
			+ '<p>Automation and augmentation shares are disjoint and cannot exceed 100% together. Totals are sums of roles. Growth is ' + (S.growth_mode === 'annual' ? 'entered per year and compounded' : 'cumulative over the horizon') + '.</p>' + regT
			+ (S.roles.some(listOk) ? '<p>Shares marked (list) are the organisation or department figure, spread between roles whose task lists are confirmed. Each role gets its own fraction of tasks of that kind × min(1, the figure ÷ the FTE-weighted average fraction). The average never goes above the figure entered, and falls below it where the lists do not support that much.</p>' : '')
			+ rNote((reg.length > 1 ? 'A dash means the wider default applies. ' : '') + 'Provenance: ' + (S.sample ? 'illustrative sample values' : 'user assumptions') + '. ' + (est.length ? 'Uncalibrated starting estimates, loaded from the level "' + esc(levelName()) + '" and not changed: ' + esc(est.join('; ')) + '. ' : '') + (estAi.length ? 'Suggested by AI from the organisation\'s own description and not confirmed: ' + esc(estAi.join('; ')) + '. ' : '') + 'No share, adoption or saving was derived from exposure scores or readiness; scores only suggested how tasks were sorted. Deployment timing: ' + (isNum(S.ramp.start) && isNum(S.ramp.years) ? 'start year ' + S.ramp.start + ', ' + S.ramp.years + ' year' + (S.ramp.years > 1 ? 's' : '') + ' to full adoption' : 'not set') + '.')
			+ testsReport() + notesReport() + '<h3>Sources</h3><ul class="t">' + boot.vintages.map(function (v) { return '<li>' + esc(v) + '</li>'; }).join('') + '<li>' + esc(OSCA.source || '') + '</li><li>Australian Government, Guidance for AI Adoption (AI6), and NIST AI Risk Management Framework (design references only)</li><li>Model ' + esc(boot.model) + '; rubric ' + esc(RUBRIC) + '</li></ul>', true);

		// 12. Limitations.
		h += repSec(12, 'Limitations', '<div class="r-call" id="aiww-ex-general"><h3>' + esc(boot.notice.title) + '</h3><p>' + esc(boot.notice.text) + '</p></div><p>Published statistics describe their original populations and periods; they do not establish this organisation\'s future requirements. The model is a simplified capacity relationship and may omit fixed staffing, regulated activities, service quality, demand changes, implementation problems, task redistribution and new work. The readiness rubric has not been validated for reliability or prediction. Capacity released is a theoretical unit of workload, not a number of employees who can or should be dismissed. Capacity value is not cash. Results are experimental and indicative, not validated forecasts, employment advice or guarantees. Independent review, consultation with affected staff and organisation-specific verification are needed before consequential decisions.</p>'
			+ '<div class="r-call"><h3>Fair Work obligations apply</h3><p>Any change to staff roles, duties, hours or headcount is subject to the Fair Work Act 2009, modern awards and enterprise agreements, including the duty to consult about major workplace change, and to work health and safety law. Obtain your own Fair Work or employment-law advice.</p></div>'
			+ rNote('Generated in the browser by the ' + esc(boot.brand) + ' planner on ' + esc(boot.site || '') + '. Every figure is computed from the inputs listed; no AI model produced them.'));
		return h;
	}

	/* What a sample's regulator requires, kept apart from its guidance and from the example's own choices. Samples only. */
	function sampleRules() { var d = gallery && S.sample && SAMPLES[gallery.getAttribute('data-org')]; return d && d.rules || null; }
	function rulesReport() {
		var x = sampleRules();
		if (!x) { return ''; }
		return '<h3 id="aiww-ex-rules">' + esc(x.heading || 'What ' + x.name + ' limits') + '</h3><p>' + esc(x.lead) + '</p>'
			+ repTable(['Work', 'Required', esc(x.guide || x.name + ' guidance'), 'In this example', 'Source'], x.rows.map(function (r) {
				return ['<strong>' + esc(r[0]) + '</strong>', esc(r[2]), esc(r[3]) || '–', esc(r[1]), r[4].map(function (k) { return '<a href="' + esc(x.sources[k][1]) + '" target="_blank" rel="noopener">' + esc(x.sources[k][0]) + '</a>'; }).join('<br>')];
			})) + rNote(esc(x.note) + ' Checked ' + esc(x.checked) + '.');
	}
	function sampleExperience() { var d = gallery && S.sample && SAMPLES[gallery.getAttribute('data-org')]; return d && d.experience || null; }
	/* A sample's everyday admin, when no practitioner gave examples of it. */
	function sampleEveryday() { var d = gallery && S.sample && SAMPLES[gallery.getAttribute('data-org')]; return d && d.everyday || null; }
	/*
	 * The modelled saving split by the kinds of work a practitioner named, or by everyday admin. Uses the same
	 * inputs as roleCapacity, so the kinds, the other work and the new work add to the net result.
	 */
	function namedSavings(m) {
		var x = sampleExperience() || sampleEveryday(), sum = { fte: 0, auto: 0, aug: 0, value: 0 }, by = {};
		if (!x) { return null; }
		Object.keys(x.kinds).forEach(function (k) { by[k] = { fte: 0, auto: 0, aug: 0, value: 0 }; });
		m.rows.forEach(function (row) {
			var items = row.r.tasks && row.r.tasks.items || {}, v = row.i.raw, q = v.augGain / 100;
			if (!row.c) { return; }
			Object.keys(items).forEach(function (key) {
				var it = items[key], o = by[it.tag], fte = row.c.demand * it.share / 100;
				if (!o || !it.on || !isNum(it.share)) { return; }
				var auto = it.type === 'auto' ? fte * v.autoAdopt / 100 * v.autoSaving / 100 : 0, aug = it.type === 'aug' ? fte * v.augAdopt / 100 * q / (1 + q) : 0;
				[o, sum].forEach(function (a) { a.fte += fte; a.auto += auto; a.aug += aug; a.value += (auto + aug) * (row.r.cost || 0); });
			});
		});
		return { by: by, sum: sum };
	}
	function namedReport(m, monthly) {
		var x = sampleExperience(), n = namedSavings(m), t = m.t, h = function (v) { return num(v * WEEK_HOURS, 1); }, timed = 0;
		var newValue = m.rows.reduce(function (a, r) { return a + (r.c ? r.c.newDemand * (r.r.cost || 0) : 0); }, 0);
		var rows = Object.keys(x.kinds).map(function (k) {
			var d = x.kinds[k], o = n.by[k];
			timed += d[1] ? 1 : 0;
			return ['<strong>' + esc(d[0]) + '</strong>' + (d[2] ? '<small>' + esc(d[2]) + '</small>' : ''), h(o.fte), h(o.auto), h(o.aug), money(o.value), d[1] ? num(monthly, 1) : esc(d[3] || 'No time given')];
		});
		return '<h3 id="aiww-ex-named">Savings from the examples one practitioner gave</h3><p>' + esc(x.who) + ' named the kinds of work below. In this example they free about <strong>' + h(n.sum.auto + n.sum.aug) + ' of the ' + h(t.gross) + ' hours a week</strong> that AI frees across the organisation, before ' + h(t.newWork) + ' hours of new work. The money is the value of staff time freed. It is not cash saved.</p>'
			+ repTable(['Work', '#Hours a week', '#Freed: AI does it', '#Freed: AI helps', '#Worth a year', '#Freed on their times'], rows.concat([
				marked(['Subtotal, their examples', h(n.sum.fte), h(n.sum.auto), h(n.sum.aug), money(n.sum.value), num(timed * monthly, 1)], 'r-tot'),
				['All other work', h(t.demand - n.sum.fte), h(t.auto - n.sum.auto), h(t.aug - n.sum.aug), money(t.value + newValue - n.sum.value), '–'],
				['Less new work to manage AI', '–', '–', '–', money(-newValue), '–'],
				marked(['Whole organisation', h(t.demand), h(t.auto), h(t.aug), money(t.value), '–'], 'r-tot')
			]))
			+ rNote('Hours include planned growth, and are at full take-up, when AI is used for ' + num(S.defaults.autoAdopt, 0) + '% of the work it suits. New work takes ' + h(t.newWork) + ' hours a week, which leaves ' + h(t.net) + ' hours. Task times are best guesses. The last column uses their recalled times, with each kind of job done once a month. It is not added to the others.');
	}
	function kindsByWorth(x, n) { return Object.keys(x.kinds).sort(function (a, b) { return n.by[b].value - n.by[a].value; }); }
	/* One sentence naming the four kinds of work that save the most, as a share of all freed time (worth). */
	function topKinds(x, n, worth) {
		var top = kindsByWorth(x, n).slice(0, 4), sum = top.reduce(function (a, k) { return a + n.by[k].value; }, 0);
		var list = top.map(function (k) { return '<strong>' + esc(lc(x.kinds[k][0])) + '</strong> (' + money(n.by[k].value) + ' a year)'; });
		return 'About ' + num(100 * sum / worth, 0) + '% of the value of the time AI frees comes from four kinds of work: ' + list.slice(0, 3).join(', ') + ' and ' + list[3] + '.';
	}
	/* The same split for everyday admin, with no practitioner's times beside it. */
	function everydayReport(m) {
		var x = sampleEveryday(), n = namedSavings(m), t = m.t, h = function (v) { return num(v * WEEK_HOURS, 1); };
		if (!x || !(t.demand > 0)) { return ''; }
		var newValue = m.rows.reduce(function (a, r) { return a + (r.c ? r.c.newDemand * (r.r.cost || 0) : 0); }, 0);
		var ranked = kindsByWorth(x, n), worth = t.value + newValue, teams = {};
		m.rows.forEach(function (r) {
			var o = teams[r.r.dept] = teams[r.r.dept] || { fte: 0, freed: 0, value: 0 }, f = r.c ? r.c.autoCapacity + r.c.augCapacity : 0;
			o.fte += r.c ? r.c.demand : 0; o.freed += f; o.value += f * (r.r.cost || 0);
		});
		return '<h3 id="aiww-ex-where">Where the savings happen</h3><p>' + topKinds(x, n, worth) + ' ' + esc(x.where) + '</p>'
			+ repTable(['Team', '#Hours a week', '#Hours AI frees', '#Share of the team\'s time', '#Worth a year', '#Share of the saving'], Object.keys(teams).sort(function (a, b) { return teams[b].value - teams[a].value; }).map(function (k) {
				var o = teams[k];
				return ['<strong>' + esc(k) + '</strong>', h(o.fte), h(o.freed), num(100 * o.freed / o.fte, 1) + '%', money(o.value), num(100 * o.value / worth, 0) + '%'];
			}).concat([marked(['All teams, before new work', h(t.demand), h(t.gross), num(100 * t.gross / t.demand, 1) + '%', money(worth), '100%'], 'r-tot')]))
			+ '<h3 id="aiww-ex-named">Savings from everyday admin</h3><p>In this example, everyday admin accounts for about <strong>' + h(n.sum.auto + n.sum.aug) + ' of the ' + h(t.gross) + ' hours a week</strong> that AI frees across the organisation, before ' + h(t.newWork) + ' hours of new work. The money is the value of staff time freed. It is not cash saved.</p>'
			+ repTable(['Work', '#Hours a week', '#Freed: AI does it', '#Freed: AI helps', '#Worth a year'], ranked.map(function (k) {
				var d = x.kinds[k], o = n.by[k];
				return ['<strong>' + esc(d[0]) + '</strong>' + (d[1] ? '<small>' + esc(d[1]) + '</small>' : ''), h(o.fte), h(o.auto), h(o.aug), money(o.value)];
			}).concat([
				marked(['Subtotal, everyday admin', h(n.sum.fte), h(n.sum.auto), h(n.sum.aug), money(n.sum.value)], 'r-tot'),
				['All other work', h(t.demand - n.sum.fte), h(t.auto - n.sum.auto), h(t.aug - n.sum.aug), money(t.value + newValue - n.sum.value)],
				['Less new work to manage AI', '–', '–', '–', money(-newValue)],
				marked(['Whole organisation', h(t.demand), h(t.auto), h(t.aug), money(t.value)], 'r-tot')
			]))
			+ rNote('Hours include planned growth, and are at full take-up, when AI is used for ' + num(S.defaults.autoAdopt, 0) + '% of the work it suits. New work takes ' + h(t.newWork) + ' hours a week, which leaves ' + h(t.net) + ' hours. Task times are best guesses.')
			+ sampleNotes(x);
	}
	/*
	 * A focused plan: AI only for the areas whose counted savings beat what giving them AI costs
	 * (licences and learning time) within the horizon. Everyone else gets no licence and no saving.
	 * A sample uses its own prices; anyone else's plan uses the ROI estimate's price and hours per person.
	 */
	function focusPlan(m) {
		var d = gallery && S.sample && SAMPLES[gallery.getAttribute('data-org')], P = AI_PRICES, F = S.fin, own = isNum(F.cashPct) && isNum(F.avoidPct);
		if (!isNum(S.ramp.start) || !isNum(S.ramp.years) || S.ramp.start > S.horizon) { return null; }
		var share = (own ? F.cashPct + F.avoidPct : roiVal('use')) / 100, seat = (d ? P[d.ai.tool].month : roiVal('tool')) * 12, learn = d ? P.learn.hours : roiVal('train'), again = d ? learnAgain(learn, P.learn.refresh, P.learn.turnover) : learnAgain(learn, roiVal('refresh'), roiVal('turnover'));
		var active = S.horizon - S.ramp.start + 1, full = 0, y, areas = [], calls = null, extra = 0;
		for (y = S.ramp.start; y <= S.horizon; y++) { full += engine.ramp(y, S.ramp.start, S.ramp.years); }
		if (d && d.ai.calls) { calls = { title: 'AI answering routine calls', dept: 'A phone plan, not a licence', calls: true, n: 0, fte: 0, value: 0, auto: 0, aug: 0, year: d.ai.calls * P[d.ai.plan || 'calls'].month * 12, once: 0, more: 0 }; }
		m.rows.forEach(function (x) {
			if (!x.c || !isNum(x.r.cost)) { return; }
			var n = isNum(x.r.hc) && x.r.hc > 0 ? x.r.hc : x.r.fte, fte = x.c.autoCapacity + x.c.augCapacity, phone = 0, v = x.i.raw, items = x.r.tasks && x.r.tasks.items || {};
			extra += x.c.newDemand * x.r.cost;
			if (calls && d.ai.callsRole === x.r.title) { phone = x.c.autoCapacity; } else if (calls) {
				Object.keys(items).forEach(function (k) { var it = items[k]; if (it.on && it.tag === 'calls' && it.type === 'auto' && isNum(it.share)) { phone += x.c.demand * it.share / 100 * v.autoAdopt / 100 * v.autoSaving / 100; } });
			}
			if (phone) { calls.fte += phone; calls.auto += phone; calls.value += phone * x.r.cost; }
			areas.push({ title: x.r.title, dept: x.r.dept, n: n, size: x.r.fte, r: x.r, auto: x.c.autoCapacity - phone, aug: x.c.augCapacity, fte: fte - phone, value: (fte - phone) * x.r.cost, year: d && (d.ai.without || []).indexOf(x.r.title) > -1 ? 0 : n * seat, once: share * n * learn * x.r.cost / (52 * WEEK_HOURS), more: share * n * again * x.r.cost / (52 * WEEK_HOURS) });
		});
		if (calls) { areas.push(calls); }
		if (!areas.length) { return null; }
		areas.forEach(function (a) { a.money = a.value * share * full; a.cost = a.year * active + a.once + a.more * (active - 1); a.on = a.money > a.cost; });
		areas.sort(function (a, b) { return (b.money - b.cost) - (a.money - a.cost); });
		/* The result of giving AI to some of the areas, run on for up to 15 years to find the payback. */
		var run = function (list) {
			var o = { people: 0, more: 0, year: d ? d.ai.help * P.help : 0, once: 0, fte: 0, value: -extra, cum: 0, payback: null }, size = 0, sum = 0, once = d ? setupCost(d) : null, advice = d ? once.advice : 0;
			list.forEach(function (a) { o.people += a.n; o.year += a.year; o.once += a.once; o.more += a.more; o.fte += a.fte; o.value += a.value; size += a.size || 0; });
			o.once += d ? (d.setup.by === 'pilot' && o.people <= P.pilotSmall.upTo ? P.pilotSmall.price : once.outside) + once.own : isNum(S.iv.roi.setup) ? S.iv.roi.setup : Math.round(Math.max(boot.interview.roi.setupMin, boot.interview.roi.setupFte * size) / 100) * 100;
			o.year = Math.round(o.year); o.more = Math.round(o.more); o.once = Math.round(o.once);
			for (var i = 1; i <= 15; i++) {
				var k = engine.ramp(i, S.ramp.start, S.ramp.years);
				sum += Math.max(0, o.value) * k * share + (d ? (F.margin + F.other) * k : 0) - (i === S.ramp.start ? o.once : 0) - (i >= S.ramp.start ? o.year : 0) - (i > S.ramp.start ? o.more : 0) - (i === 1 ? advice : 0) - Math.max(0, -o.value) * k;
				if (i === S.horizon) { o.cum = sum; }
				if (sum < 0) { o.payback = null; } else if (o.payback === null && i >= S.ramp.start) { o.payback = i; }
			}
			o.once += advice;
			return o;
		};
		var on = areas.filter(function (a) { return a.on; });
		/* Payback as each area is added, the one that gains most first. */
		var steps = areas.map(function (a, i) { return run(areas.slice(0, i + 1)); });
		return { areas: areas, on: on, steps: steps, all: run(areas), focus: on.length ? run(on) : null, compare: !!d || !own, share: share, active: active, sample: !!d };
	}
	/* Whether AI doing the task (automate) or AI helping with it (augment) frees more of the time. Both when neither is 60%. */
	function effortOf(auto, aug) { var k = auto + aug > 0 ? auto / (auto + aug) : 0; return k >= 0.6 ? 'auto' : k <= 0.4 ? 'aug' : 'both'; }
	/* The task of that kind that takes the most time in the role, once its task list has loaded. */
	function firstTask(a, kind) {
		var items = a.r.tasks && a.r.tasks.items || {}, list = taskRows(a.r).filter(function (t) { return t.type === kind && t.task && !(kind === 'auto' && a.phone && (items[t.key] || {}).tag === 'calls'); });
		if (taskShares(a.r)) { list.sort(function (x, y) { return (y.share || 0) - (x.share || 0); }); return list.length ? list[0].task : ''; }
		/* With no times to rank by, name a task only if it is paperwork or information work, which today's AI tools handle. */
		list = list.filter(function (t) { return /\b(record|report|document|submission|correspond|writ|draft|filing|files|invoice|statement|campaign|information|schedul|roster|orders|computer)/i.test(t.task); });
		return list.length ? list[0].task : '';
	}
	/* Where to focus: how many roles, what each added role does to payback, and whether to automate or augment. */
	function whereToFocus(X, yrs, back) {
		var roles = X.on.filter(function (a) { return !a.calls; }), phone = X.on.length > roles.length, all = X.on.length === X.areas.length, F = X.focus, h = function (v) { return num(v * WEEK_HOURS, 1); };
		var general = rNote(esc(boot.notice.short) + ' See section 12.');
		if (!roles.length) { return '<h3 id="aiww-ex-advice">Where to focus</h3>' + general + '<p><strong>The figures do not support rolling AI out yet.</strong> No role saves enough to cover its own AI cost within ' + yrs + '. Get records, rules and skills ready, try a free or low-cost tool with one or two people, and measure the time it saves.</p>'; }
		var auto = X.on.reduce(function (n, a) { return n + a.auto; }, 0), aug = X.on.reduce(function (n, a) { return n + a.aug; }, 0), e = effortOf(auto, aug), top = Math.round(100 * Math.max(auto, aug) / (auto + aug));
		var pays = !X.compare ? '' : F.payback && F.payback <= S.horizon ? ' On these figures it pays for itself in year ' + F.payback + '.' : ' Even so, it does not pay for itself within ' + yrs + (F.payback ? '; that takes until year ' + F.payback : '') + '. Start as a small trial, and expand only when measured savings beat the plan.';
		var N = roles.length + ' role' + (roles.length > 1 ? 's' : '') + (phone ? ' and AI answering routine calls' : '');
		var out = '<h3 id="aiww-ex-advice">Where to focus</h3>' + general + '<p><strong>' + (all ? 'Use AI across every role in this plan.' : 'Focus on ' + N + ', not the whole organisation.') + '</strong> ' + (all ? 'Each one saves more than its own AI costs.' : (X.areas.length - X.on.length === 1 ? 'The other one does' : 'The other ' + (X.areas.length - X.on.length) + ' do') + ' not save enough to cover ' + (X.areas.length - X.on.length === 1 ? 'its' : 'their') + ' own AI cost yet.') + pays + '</p>'
			+ '<p><strong>' + (e === 'auto' ? 'Put most effort into automating.' : e === 'aug' ? 'Put most effort into augmenting.' : 'Split the effort between automating and augmenting.') + '</strong> ' + (e === 'both' ? 'Each frees a similar share of the time' : 'It frees ' + top + '% of the time saved') + ' in the areas to start with. ' + (e === 'auto' ? 'That means choosing a few routine tasks, connecting the systems they use, and setting up checks.' : e === 'aug' ? 'That means training, shared examples and time to practise, so people do their own work faster and better.' : 'Set up a few routine tasks for AI to do, and train people to use it in the rest of their work.') + (e === 'auto' ? '' : ' <strong>Test it before relying on it.</strong> Across 106 experiments, people working with AI did better than people alone, but on average worse than the better of the two. Do a few jobs each way, count checking time, and keep whichever works better. <a href="https://www.nature.com/articles/s41562-024-02024-1" target="_blank" rel="noopener">Nature Human Behaviour</a>') + '</p>'
			+ '<h3>Automate or augment, role by role</h3>' + repTable(['Role', 'Put most effort into', '#Hours AI does', '#Hours AI helps save', 'Start with'], X.on.map(function (a) {
				var k = effortOf(a.auto, a.aug), t = a.calls ? 'Routine questions, with a person on hand' : firstTask(Object.assign({ phone: phone }, a), k === 'aug' ? 'aug' : 'auto');
				return ['<strong>' + esc(a.title) + '</strong>', k === 'auto' ? 'Automating' : k === 'aug' ? 'Augmenting' : 'Both', h(a.auto), h(a.aug), t ? esc(t) : '–'];
			}).concat([marked(['Together', e === 'auto' ? 'Automating' : e === 'aug' ? 'Augmenting' : 'Both', h(auto), h(aug), ''], 'r-tot')]))
			+ rNote('Automating means AI does the task and a person checks it. Augmenting means a person does the task with AI\'s help. Hours are a week, at full take-up. "Both" means neither frees 60% of the time. The task to start with is the one of that kind that takes the most time in the role' + (roles.some(function (a) { return !taskShares(a.r); }) ? '. Where no times are entered, it is the first piece of paperwork or information work on the role\'s list, and a dash means there is none' : '') + '. Check the rules and risks for it first.');
		if (X.compare && X.areas.length > 1) {
			/* Long lists show every step up to where the advice stops, then the last. */
			var show = X.steps.map(function (o, i) { return i; }).filter(function (i) { return X.steps.length <= 12 || i < 5 || i === X.on.length - 1 || i === X.steps.length - 1 || (i + 1) % 5 === 0; });
			out += '<h3>Payback as roles are added</h3>' + repTable(['AI for', 'Pays for itself', '#Result after ' + yrs, '#People', '#One-off cost', '#Cost a year, after the first'], show.map(function (i) {
				var o = X.steps[i], a = X.areas[i];
				return marked(['<strong>' + (i ? (i + 1) + ' areas' : '1 area') + '</strong><small>' + (i ? (show.indexOf(i - 1) < 0 ? 'up to ' : 'adds ') : '') + esc(a.title) + (i === X.on.length - 1 && i < X.areas.length - 1 ? '. Suggested focus ends here' : '') + '</small>', back(o), money(o.cum), num(o.people, 0), money(o.once), money(o.year + o.more)], i === X.on.length - 1 ? 'r-own' : '');
			})) + rNote('The area with the biggest gain comes first. The shaded row is where this suggestion stops. Set-up, support and the time to manage AI cost much the same for one role as for several, so a few roles share them better than one.');
		}
		return out;
	}
	function focusReport(m) {
		var X = focusPlan(m), yrs = S.horizon + ' year' + (S.horizon > 1 ? 's' : '');
		if (!X) { return ''; }
		var back = function (o) { return o.payback ? 'Year ' + o.payback : 'Not within 15 years'; };
		var line = function (name, o) { return ['<strong>' + name + '</strong>', num(o.people, 0), num((o.fte) * WEEK_HOURS, 1), money(o.once), money(o.year + o.more), money(o.cum), back(o)]; };
		return whereToFocus(X, yrs, back) + '<h3 id="aiww-ex-focus">Where AI pays for itself</h3><p>' + (X.on.length ? 'AI does not have to go to everyone. Each area below is set against what giving it AI would cost over the ' + yrs + ' of this plan.' : 'In this plan, no single area saves enough to cover its own AI cost within ' + yrs + '. A longer plan, a cheaper tool or a faster start could change that.') + '</p>'
			+ repTable(['Area', '#People', '#Hours a week freed', '#Savings counted', '#AI cost', 'Verdict'], X.areas.map(function (a) {
				return marked(['<strong>' + esc(a.title) + '</strong>' + (a.dept ? '<small>' + esc(a.dept) + '</small>' : ''), a.calls ? '–' : num(a.n, 0), num(a.fte * WEEK_HOURS, 1), money(a.money), money(a.cost), a.on ? '<strong>Start here</strong>' : 'Leave out for now'], a.on ? 'r-own' : '');
			}))
			+ rNote('Savings counted are ' + pct(Math.round(X.share * 100)) + ' of the value of freed time, building up as people take AI up. AI cost is licences for ' + X.active + ' year' + (X.active > 1 ? 's' : '') + ' of use, first training, and then induction for new starters and ongoing learning' + (X.sample ? '' : ', at the example price and hours unless you entered your own') + '. Learning time counts at the same ' + pct(Math.round(X.share * 100)) + ' as freed time. An area is left out when its savings do not cover that. Its work carries on as it does now.')
			+ (X.compare && X.focus && X.on.length < X.areas.length ? '<h3>A focused plan against AI for everyone</h3>' + repTable(['Plan', '#People with AI', '#Hours a week freed', '#One-off cost', '#Cost a year, after the first', '#Result after ' + yrs, 'Pays for itself'], [line('Everyone', X.all), marked(line('Only where it pays', X.focus), 'r-own')])
				+ rNote('Hours are at full take-up, before new work to manage AI. Both plans carry the same yearly cost for that new work' + (X.sample ? ', outside support and advice' : '') + '. Results include it.') : '');
	}
	/* Start now or wait: evidence on each side, then our judgement, kept apart. */
	function waitReport(m) {
		var X = focusPlan(m), on = X ? X.on.filter(function (a) { return !a.calls; }) : [], a = function (t, u) { return '<a href="' + u + '" target="_blank" rel="noopener">' + t + '</a>'; };
		/* Two lists, not two columns: a column can sit off the edge of a phone screen. */
		var list = function (x) { return '<ul class="t"><li>' + x.join('</li><li>') + '</li></ul>'; };
		var here = !X ? '' : on.length ? '<p>In this plan, the place to start is with <strong>' + esc(on.slice(0, 3).map(function (x) { return x.title; }).join(', ')) + '</strong>' + (on.length > 3 ? ' and ' + (on.length - 3) + ' more role' + (on.length > 4 ? 's' : '') : '') + '. Section 8 shows why.</p>' : '<p>No role covers its own AI cost in this plan yet. That is a reason to prepare people and records now, and to buy later.</p>';
		return '<h3 id="aiww-ex-wait">Start now or wait?</h3><p>Starting too early can waste money on tools that do not last. Starting too late can leave an organisation without the skills to use the ones that do. The payback figures count neither.</p>' + here
			+ '<h3>What the evidence says</h3><p><strong>For starting now</strong></p>' + list([
				'<strong>Earlier adopters often do better later, after a dip.</strong> Among US manufacturers, AI hurt productivity and profit at first. Earlier adopters then grew more strongly, if they survived. ' + a('US Census Bureau', 'https://www.census.gov/library/working-papers/2025/adrm/CES-WP-25-27.html'),
				'<strong>A lead can last.</strong> Spanish savings banks that adopted cash machines early earned higher returns for years, even after others had as many machines. ' + a('MIS Quarterly', 'https://aisel.aisnet.org/misq/vol48/iss3/7'),
				'<strong>Skill seems to build with use.</strong> People who had used Claude for six months or more succeeded about 3 to 5 percentage points more often. Some of that may be who they are, not what they learned. ' + a('Anthropic, which makes Claude', 'https://anthropic.com/research/economic-index-march-2026-report')
			]) + '<p><strong>For waiting</strong></p>' + list([
				'<strong>The technology gets cheaper.</strong> The price of a given level of AI performance has fallen at least ninefold a year. Subscription prices do not always follow. ' + a('Epoch AI', 'https://epoch.ai/data-insights/ai-inference-price-trends'),
				'<strong>Many early projects are dropped.</strong> In a 2025 survey in North America and Europe, 42% of businesses had scrapped most of their AI projects. ' + a('S&amp;P Global, reported by CIO Dive', 'https://www.ciodive.com/news/AI-project-fail-data-SPGlobal/742590/')
			]) + rNote('These studies cover other industries and countries, and some cover older technology. We found no study showing that catching up later costs more.')
			+ '<h3>Our judgement</h3><p>AI looks likely to stay, though many of today\'s tools will not. Tools get cheaper and get replaced, so waiting to buy one costs little. Skills, clean records, clear rules and better ways of working take time to build and carry over to the next tool, so waiting on those is the bigger risk.</p>'
			+ bullets(['Start small, where AI already pays.', 'Put more effort into people and ways of working than into any one product.', 'Make AI part of induction, and give everyone who uses it time each year to keep up.', 'Avoid long contracts, and keep your data easy to move.', 'Review every 6 to 12 months. Expand what is proven and stop what is not.'].join('; '));
	}
	/* One line for the summary. */
	function focusLine(m) {
		var X = focusPlan(m);
		if (!X || !X.on.some(function (a) { return !a.calls; })) { return ''; }
		var top = X.on.slice(0, 4).map(function (a) { return a.calls ? 'routine calls' : a.title; });
		var some = X.on.length < X.areas.length;
		var e = effortOf(X.on.reduce(function (n, a) { return n + a.auto; }, 0), X.on.reduce(function (n, a) { return n + a.aug; }, 0));
		return '<strong>' + (some ? 'Focus on ' + X.on.length + ' of ' + X.areas.length + ' areas' : 'Use AI in all ' + X.areas.length + ' areas') + ', and put most effort into ' + (e === 'auto' ? 'automating' : e === 'aug' ? 'augmenting' : 'both automating and augmenting') + '.</strong> Start with ' + esc(top.join(', ')) + '.' + (X.compare ? ' ' + (some ? 'AI only there' : 'It') + (X.focus.payback ? ' pays for itself in year ' + X.focus.payback : ' does not pay for itself within 15 years') + (!some ? '' : X.all.payback === X.focus.payback ? ', the same as giving AI to everyone' : X.all.payback ? ', against year ' + X.all.payback + ' for everyone' : ', while giving AI to everyone does not within 15 years') + '.' + (X.focus.payback && X.focus.payback <= S.horizon ? '' : ' This plan ends sooner than that, so start as a small trial.') : '') + ' See section 8.';
	}
	/* How a sample's AI running cost was worked out, and what other choices would do to it. Samples only. */
	function aiCostReport(m) {
		var t = m.t, d = gallery && S.sample && SAMPLES[gallery.getAttribute('data-org')], P = AI_PRICES;
		if (!d) { return ''; }
		var c = aiCost(d), once = setupCost(d), by = P[d.setup.by], calls = P[d.ai.plan || 'calls'], T = P[d.ai.tool], all = d.roles.reduce(function (n, x) { return n + x[4]; }, 0), links = function (x) { return x.src.map(function (l) { return '<a href="' + esc(l[1]) + '" target="_blank" rel="noopener">' + esc(l[0]) + '</a>'; }).join('<br>'); };
		/* The same plan, run on until it pays for itself in money. */
		var years = function (ongoing) {
			var h = S.horizon, o = S.fin.ongoing, y;
			S.horizon = 15; S.fin.ongoing = ongoing;
			y = yearly(t);
			S.horizon = h; S.fin.ongoing = o;
			return y && y.payback ? 'Year ' + y.payback : 'Not within 15 years';
		};
		var other = [['This example', c]].concat(c.seats < all ? [['A licence for all ' + all + ' staff', aiCost(d, null, true)]] : [], [['No extra licences, if software already paid for includes enough AI', aiCost(d, 0)], ['The dearer way: ' + P.addon.name + ', at A$' + num(P.addon.month, 2) + ' a month', aiCost(d, P.addon.month)]]);
		return '<h3 id="aiww-ex-aicost">How the yearly cost of AI was worked out</h3>' + repTable(['Cost', 'How it was worked out', '#A year', 'Price from'], [
			['<strong>Licences</strong><small>' + esc(T.name) + '</small>', c.seats + ' of ' + all + ' staff × A$' + num(c.month, 2) + ' × 12 months (' + esc(T.how) + '). ' + esc(d.ai.why || 'Everyone has one, because the plan counts some time saved in every role.'), money(c.licences), links(T)]
		].concat(c.calls ? [['<strong>AI for routine calls</strong>', (d.ai.calls > 1 ? d.ai.calls + ' plans' : 'One plan') + ' × A$' + calls.month + ' × 12 months (' + esc(calls.how) + ')', money(c.calls), links(calls)]] : [], [
			['<strong>Outside support</strong>', d.ai.help + ' hours × A$' + P.help + '. Both are our guess', money(c.help), '–'],
			marked(['Total in the first year of use, before GST', '', money(c.total), ''], 'r-tot'),
			['<strong>Learning, every later year</strong><small>Induction and keeping up</small>', P.learn.refresh + ' hours a year for each of ' + all + ' staff, because AI keeps changing, and the first ' + P.learn.hours + ' hours for new starters (' + num(P.learn.turnover, 1) + '% of staff a year, the average across Australian employers in late 2026). At their own pay × ' + pct(Math.round(once.share * 100)) + '. The ' + P.learn.refresh + ' hours are our guess', money(once.learning), links({ src: P.learn.turnoverSrc })],
			marked(['Total in each later year, before GST', '', money(c.total + once.learning), ''], 'r-tot')
		])) + '<h3>How the one-off costs were worked out</h3>' + repTable(['Cost', 'How it was worked out', '#Once', 'Price from'], [
			['<strong>Outside help to start</strong><small>' + esc(by.name) + '</small>', esc(by.how.charAt(0).toUpperCase() + by.how.slice(1)), money(once.outside), links(by)],
			['<strong>Staff time to set it up</strong>', d.setup.own + ' hours × A$' + num(once.hour, 0) + ', this example\'s average staff cost, × ' + pct(Math.round(once.share * 100)) + '. The hours are our guess', money(once.own), '–'],
			['<strong>Staff time to learn it</strong>', P.learn.hours + ' hours for each of ' + all + ' staff × their own pay × ' + pct(Math.round(once.share * 100)) + ': a free 2.5-hour course and 1.5 hours of practice', money(once.training), links(P.learn)],
			['<strong>Privacy and legal advice</strong>', d.setup.advice + ' hours × A$' + P.advice.hour + '. The hours are our guess, and the rate is one consultant\'s. A lawyer may charge more', money(once.advice), links(P.advice)],
			marked(['Total, before GST', '', money(once.total), ''], 'r-tot')
		]) + '<h3>What other choices would cost</h3>' + repTable(['Choice', '#Cost in each later year', 'Pays for itself in money'], other.map(function (o, i) { return marked([esc(o[0]), money(o[1].total + once.learning), years(o[1].total)], i ? '' : 'r-own'); }))
			+ rNote('Prices checked ' + P.checked + ', before GST, on yearly billing. They can change at renewal. They are examples, not quotes. Staff time spent setting up and learning counts at the same ' + pct(Math.round(once.share * 100)) + ' as the time AI frees, so an hour is worth the same both ways. Where people are paid extra hours to learn, as some casual staff are, the real cost is higher. Staff time spent checking and managing AI is already taken off the savings, so it is not repeated here. Charities may get discounts, which are not counted. The payback column runs this plan on past its ' + S.horizon + ' years, with the same yearly savings and costs once AI is fully in use.');
	}
	function sampleNotes(x) {
		return x.notes.map(function (n) { return '<p><strong>' + esc(n[0]) + '</strong> ' + esc(n[1]) + (n[2].length ? ' Sources: ' + n[2].map(function (s) { return '<a href="' + esc(s[1]) + '" target="_blank" rel="noopener">' + esc(s[0]) + '</a>'; }).join(', ') + '.' : '') + '</p>'; }).join('');
	}
	/* What a practitioner's own before and after times would mean at different frequencies. Changes no figure. */
	function experienceReport(m) {
		var x = sampleExperience(), t = m.t;
		if (!x || !(t.costFte > 0)) { return ''; }
		var pay = S.roles.reduce(function (a, r) { return a + (isNum(r.cost) ? r.cost * r.fte : 0); }, 0) / t.costFte / (52 * WEEK_HOURS), saved = x.before - x.after - x.check, slow = x.before - x.after - x.slow;
		return namedReport(m, 12 * saved / 52) + '<h3>What their own times would mean</h3><p>They recalled that ' + esc(x.what) + ' fell from about ' + num(x.before, 0) + ' hours each to about ' + num(60 * x.after, 0) + ' minutes with AI. They could do other work while the AI ran. They said the jobs come up at least once a month and need minimal checking. That could mean once a month overall or for each kind of job, so the table shows both, then busier months.</p>'
			+ repTable(['Jobs a month, whole team', '#Hours saved a week, ' + num(60 * x.check, 0) + ' minutes of checking', '#Hours saved a week, ' + num(x.slow, 0) + ' hour of checking', '#Worth a year with ' + num(60 * x.check, 0) + ' minutes of checking, as time'], x.perMonth.map(function (n) { return ['<strong>' + n[0] + '</strong>' + (n[1] ? '<small>' + esc(n[1]) + '</small>' : ''), num(n[0] * 12 * saved / 52, 1), num(n[0] * 12 * slow / 52, 1), money(n[0] * 12 * saved * pay)]; }))
			+ rNote('One person\'s recollection, not a measurement. We read minimal checking as ' + num(60 * x.check, 0) + ' minutes, and show an hour in case it takes longer. This table changes no other figure. Do not add it to the results above, because they already count some time saved on the same work. Time is valued at this example\'s average staff cost, ' + money(pay) + ' an hour.')
			+ sampleNotes(x);
	}
	/* Each study once, with the roles it is about. */
	function roleStudies(rows) {
		var by = {};
		rows.forEach(function (x) { (OCC[x.r.code].s || []).forEach(function (id) { (by[id] = by[id] || []).push(x.r.title); }); });
		var ids = Object.keys(by).filter(function (id) { return (boot.studies || {})[id]; });
		return ids.length ? '<h3>Research on these kinds of work</h3>' + repTable(['Roles', 'What was found', 'Limits', 'Study'], ids.map(function (id) {
			var s = boot.studies[id];
			return [esc(by[id].filter(function (t, i, a) { return a.indexOf(t) === i; }).join(', ')), esc(s.f), esc(s.l), '<a href="' + esc(s.u) + '" target="_blank" rel="noopener">' + esc(s.n) + '</a>'];
		})) : '';
	}
	/* What each role does, sorted, with what it could mean for skills. */
	function skillsReport(m) {
		var rows = m.rows.filter(function (x) { return listMix(x.r); }), sug = rows.filter(function (x) { return !listOk(x.r); }).length;
		if (!rows.length) { return '<p>No role is matched to an occupation with official tasks yet.</p>'; }
		return '<p>' + (sug ? '<strong>' + (sug === rows.length ? 'These lists are' : sug + ' of these ' + rows.length + ' lists are') + ' estimates, not confirmed by the organisation.</strong> An unconfirmed list changes no figure in this report. ' : (S.sample ? 'In this example, every list has been confirmed. ' : 'The organisation has confirmed every list. ')) + 'They show the kind of task, not how much time AI saves.</p>'
			+ repTable(['Role', '#Tasks', '#AI could do', '#AI could help', '#Existing software', '#People keep', '#Time open to automation', '#Time open to augmentation', 'List'], rows.map(function (x) {
				var k = listMix(x.r);
				return ['<strong>' + esc(x.r.title) + '</strong>', k.n, k.auto, k.aug, k.soft, k.human, pct(x.i.raw.autoShare), pct(x.i.raw.augShare), listOk(x.r) ? 'Confirmed' : '<span class="r-tag w r-nw">Suggested</span>'];
			})) + rNote('The two time columns are the shares used in section 7. They rest on the figures in section 11, and with a confirmed list they follow the role\'s mix of tasks.')
			+ evidenceReport(rows)
			+ '<h3>How to read the lists</h3>' + repTable(['Heading', 'What it means', 'What to do about skills'], OUTLOOK.map(function (c) { return ['<strong>' + c[1] + '</strong>', c[2], c[3]]; }))
			+ '<h3>Why it matters</h3>' + outlookWhy()
			+ rows.map(function (x) { var o = outlook(x.r); return '<div class="r-role"><h3>' + esc(x.r.title) + ' <small>' + esc(OCC[x.r.code].n) + (o && !o.ok ? ' · suggested, not confirmed' : '') + '</small></h3>' + (o ? outlookRows(o) + skillsRows(x.r) + timesReport(x.r) : '<p>The task list could not be loaded.</p>') + '</div>'; }).join('') + roleStudies(rows)
			+ rNote(listNote()) + rNote(skillsNote());
	}
	/* How far each role has been checked, and who by. */
	function evidenceReport(rows) {
		return '<h3>How far each role has been checked</h3>' + repTable(['Role', 'OSCA occupation', '#Time entered', '#High', '#Medium', '#Low', 'Signed off by'], rows.map(function (x) {
			var ts = taskShares(x.r), c = timeConf(x.r), s = x.r.sign;
			return ['<strong>' + esc(x.r.title) + '</strong>', oscaOk(x.r) ? 'Confirmed' : 'Not confirmed', ts ? num(ts.covered, 0) + '%' : 'None', num(c.high, 0) + '%', num(c.medium, 0) + '%', ts ? num(c.low, 0) + '%' : 'All', signOk(x.r) ? esc(s.name) + ', ' + esc(s.pos) + '<small>' + esc(s.date) + '</small>' : '<span class="r-tag w">Not checked by the employer</span>'];
		})) + rNote('High: timed in this organisation. Medium: work records, or agreed by the manager and someone who does the job. Low: a best guess. Where no times were entered, tasks count equally, which is a low-confidence starting estimate.');
	}
	function timesReport(r) {
		var rows = taskRows(r);
		if (!rows.length) { return ''; }
		if (rows[0].est) { return rNote('No times entered. Starting estimate: about ' + num(rows[0].share, 0) + '% of working time for each of ' + rows.length + ' tasks, low confidence.'); }
		return repTable(['Task', 'Kind', '#Time', 'How it is known', 'Confidence', 'Evidence'], rows.map(function (x) { return [esc(x.task), TTYPES[x.type], isNum(x.share) ? num(x.share, 0) + '%' : 'Not entered', isNum(x.share) ? BASIS[x.basis] : '–', isNum(x.share) ? CONF[x.conf] : '–', esc(x.ref) || 'None given']; }));
	}
	function testsReport() {
		return '<h3>Tests of the adoption and time figures</h3>' + repTable(['Figure', 'Status', 'Checked by', 'Rests on', 'Date'], TESTED.map(function (f) { var t = S.tested[f] || {}, st = testOf(f), was = st === 'none' && t.st && t.st !== 'none'; return [esc(LABEL[f]), TESTS[st] + (was ? '<small>An earlier entry is incomplete or the figure has changed</small>' : ''), st === 'none' ? '–' : esc(t.by), st === 'none' ? '–' : esc(t.ref), st === 'none' ? '–' : esc(t.date)]; }))
			+ rNote('A result is only as well tested as its weakest figure. A return percentage is shown only when every figure it uses has been checked by someone independent.');
	}
	function levelName() { var L = boot.interview && boot.interview.levels[S.iv.level]; return L ? L.label : 'not recorded'; }
	/* Notes the person added in their own words, beside the question they belong to. */
	function notesReport() {
		var rows = interview ? interview.notes() : [];
		return rows.length ? '<h3>Notes from the interview</h3>' + repTable(['Question', 'Note'], rows.map(function (n) { return [esc(n[0]), esc(n[1])]; })) : '';
	}

	/* The report names each role's tasks, so they are loaded first. */
	function report() { loadTasks(roleCodes(), printReport); }
	function printReport() {
		var el = document.getElementById('aiww-plan-report') || document.createElement('div'), title = document.title;
		el.id = 'aiww-plan-report';
		el.className = 'aiww-plan-report aiww-rep';
		document.body.appendChild(el);
		el.innerHTML = reportHtml();
		el.hidden = false;
		document.body.classList.add('aiww-printing-plan');
		// The page title is the suggested PDF file name.
		document.title = (S.org || 'Workforce assessment') + ' - ' + boot.brand + ' report';
		var done = function () { document.title = title; document.body.classList.remove('aiww-printing-plan'); el.remove(); window.removeEventListener('afterprint', done); };
		window.addEventListener('afterprint', done);
		var go = function () { if (go.ran) { return; } go.ran = true; window.print(); };
		// Print once the report font is in, or after a second without it.
		if (document.fonts && document.fonts.load) { document.fonts.load('500 12px "WorkWatch Report"').then(go, go); setTimeout(go, 1000); } else { go(); }
	}

	/* ------------------------------ Export ------------------------------ */
	function exportJson() {
		var m = compute(), R = readinessState(), Y = yearly(m.t), held = returnHeld(R, m.t);
		if (Y && held) { Y.rows.forEach(function (r) { if (r.fin) { r.fin.roiPct = null; } }); Y.roi_withheld = heldText(held); }
		download('workforce-assessment.json', 'application/json', JSON.stringify({ notice: boot.notice.title + ' ' + boot.notice.text, model_version: boot.model, rubric_version: RUBRIC, adoption_curve: 'logistic, steepness 6.8', exported: new Date().toISOString(), data_vintages: boot.vintages, inputs: Object.assign({}, S, { acct: undefined }), results: { totals: m.t, readiness: R, yearly: Y, rows: m.rows.map(function (x) { return { role: x.r.title, department: x.r.dept, fte: x.r.fte, inputs: x.i.raw, task_list: listMix(x.r) ? { confirmed: listOk(x.r), kinds: listTypes(x.r) } : null, result: x.c, unmodelled: x.c ? null : (x.err || x.why.join('; ')) }; }) } }, null, 2));
	}
	function cell(v) { v = v === null || v === undefined ? '' : String(v); if (/^[=+\-@\t\r]/.test(v) && !isFinite(Number(v))) { v = "'" + v; } return /[",\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; }
	function exportCsv() {
		var m = compute(), R = readinessState(), Y = yearly(m.t), held = returnHeld(R, m.t);
		var lines = [['Role', 'Department', 'ANZSCO', 'Occupation', 'OSCA code', 'OSCA occupation', 'OSCA confirmed', 'Signed off by', 'Mapping', 'FTE now'].concat(FIELDS.map(function (f) { return LABEL[f] + ' %'; })).concat(['New work FTE', 'Without AI', 'Automation', 'Augmentation', 'With AI', 'Net released', 'Tasks AI could do', 'Tasks AI could help with', 'Tasks existing software does', 'Tasks people keep', 'Task list', 'Note']).join(',')];
		m.rows.forEach(function (x) {
			var r = x.r, o = r.code ? OCC[r.code] : null, k = listMix(r), tl = k ? [k.auto, k.aug, k.soft, k.human, listOk(r) ? 'confirmed' : 'suggested estimate'] : ['', '', '', '', 'none'];
			lines.push([r.title, r.dept, r.code || '', o ? o.n : '', oscaOf(r) ? oscaOf(r).c : '', oscaOf(r) ? OSCA.occ[oscaOf(r).c][0] : '', oscaOk(r) ? 'yes' : 'no', signOk(r) ? r.sign.name + ', ' + r.sign.pos + ', ' + r.sign.date : '', r.status, r.fte].concat(FIELDS.map(function (f) { var v = eff(r, f).v; return isNum(v) ? Math.round(v * 100) / 100 : v; })).concat([x.i.newDemand]).concat(x.c ? [x.c.demand, x.c.autoCapacity, x.c.augCapacity, x.c.projected, x.c.netReleased] : ['', '', '', '', '']).concat(tl).concat(x.c ? [''] : ['Unmodelled: ' + (x.err || x.why.join('; '))]).map(cell).join(','));
		});
		lines.push('');
		lines.push('Role,Task,Kind,Share of working time %,How it is known,Confidence,Evidence');
		S.roles.forEach(function (r) { taskRows(r).forEach(function (x) { lines.push([r.title, x.task, TTYPES[x.type], isNum(x.share) ? Math.round(x.share * 10) / 10 : '', x.est ? 'Equal split, starting estimate' : (isNum(x.share) ? BASIS[x.basis] : ''), isNum(x.share) ? CONF[x.conf] : '', x.ref].map(cell).join(',')); }); });
		lines.push('');
		lines.push('Role,Skill or software,Kind,Status');
		S.roles.forEach(function (r) { var sk = skillsOf(r); if (sk) { sk.on.map(function (x) { return [r.title, x.n, SKILL_KIND[x.kind], sk.ok ? 'confirmed' : 'starting list, US data']; }).concat(sk.soft.map(function (x) { return [r.title, x, 'Software in US job ads', 'US data']; })).forEach(function (x) { lines.push(x.map(cell).join(',')); }); } });
		lines.push(cell(skillsNote().replace(/<[^>]+>/g, '')));
		lines.push('');
		lines.push('Figure,Test status,Checked by,Rests on,Date');
		TESTED.forEach(function (f) { var v = S.tested[f] || {}, st = testOf(f); lines.push([LABEL[f], TESTS[st]].concat(st === 'none' ? ['', '', ''] : [v.by, v.ref, v.date]).map(cell).join(',')); });
		lines.push('');
		lines.push(['Readiness domain', 'Score of 100', 'Answered of 5'].join(','));
		engine.DOMAIN_IDS.forEach(function (d) { var x = R.domains[d]; lines.push([DOMAINS[d].name, x.score === null ? '' : x.score, x.answered].map(cell).join(',')); });
		lines.push(['Overall (provisional)', R.overall === null ? 'not available' : R.overall, 'critical review: ' + (R.reviewRequired.join(' ') || 'none')].map(cell).join(','));
		HR.forEach(function (q) { lines.push([q[0] + ' ' + q[1], hrRated(q[0]), R.hr.some(function (f) { return f.id === q[0]; }) ? 'WARNING: do not count on the savings until this is settled' : ''].map(cell).join(',')); });
		if (Y) { lines.push(''); lines.push('Year,Share of full adoption,Net released FTE,Capacity value,Costs,Net benefit' + (held ? '' : ',Scenario ROI %')); Y.rows.forEach(function (r) { lines.push([r.y, r.k, r.net, r.value, isNum(r.cost) ? r.cost : '', r.fin && !r.fin.error ? r.fin.net : ''].concat(held ? [] : [r.fin && !r.fin.error && r.fin.roiPct !== null ? r.fin.roiPct : '']).map(cell).join(',')); }); if (held) { lines.push(cell(heldText(held))); } }
		if (covered().open.length) { lines.push(''); lines.push(cell('PARTIAL COVERAGE: ' + coverText(covered()).join(' '))); }
		lines.push(''); lines.push(cell('Model ' + boot.model + '; rubric ' + RUBRIC + '; ' + CAVEAT_SHORT + ' ' + boot.notice.short));
		download('workforce-assessment.csv', 'text/csv', '\ufeff' + lines.join('\n'));
	}

	/* ------------------------------ Import ------------------------------ */
	/* The list is read by aiww-roster.js, which keeps only the columns named there. */
	function importCsv(text) {
		var x = window.aiwwRoster.read(text);
		if (x.error) { ui.msg = window.aiwwRoster.problem(x); return; }
		x.rows.forEach(function (r) {
			var code = r.code, st = 'unmapped', from = OSCA.occ[r.osca] ? Object.keys(OSCA.map).filter(function (k) { return OCC[k] && OSCA.map[k].indexOf(r.osca) > -1; }) : [];
			if (!code && from.length === 1) { code = from[0]; }
			if (code && OCC[code]) { st = 'confirmed'; } else { code = exact(r.title); st = code ? 'suggested' : 'unmapped'; }
			S.roles.push({ id: 'r' + (S.seq++), title: r.title, dept: r.dept, code: code || null, status: st, fte: r.fte, fteCheck: !!r.check, hc: r.hc, cost: r.cost, ov: {}, osca: OSCA.occ[r.osca] ? { c: r.osca, ok: true } : null });
		});
		S.sample = false;
		ui.msg = window.aiwwRoster.told(x)
			+ (x.assumed ? ' The file had no hours, so each person is counted as full time: change the full-time equivalent for part-time roles.' : '')
			+ (x.noHours ? ' ' + x.noHours + (x.noHours === 1 ? ' person has no usable weekly hours, so their role needs' : ' people have no usable weekly hours, so their roles need') + ' a full-time equivalent from you.' : '')
			+ ' Check the suggested occupations.' + (covered().open.length ? ' ' + covered().open.length + ' of ' + S.roles.length + ' roles still need one from you.' : '');
	}
	function download(name, type, text) {
		var a = document.createElement('a');
		a.href = URL.createObjectURL(new Blob([text], { type: type }));
		a.download = name; document.body.appendChild(a); a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
	}

	/* ------------------------------ Fictional samples ------------------------------ */
	/* Every organisation, role, cost, system, rating and answer below is fictional and illustrative. */
	function ans(S5, W5, G5, P5, L5) { var o = {}; [['S', S5], ['W', W5], ['G', G5], ['P', P5], ['L', L5]].forEach(function (d) { d[1].forEach(function (v, i) { o[d[0] + (i + 1)] = v; }); }); return o; }
	function sys(cat, name, usedBy, sens, ai, integ, constraint, opportunity, next) { return { cat: cat, name: name, usedBy: usedBy, sens: sens, ai: ai, integ: integ, constraint: constraint, opportunity: opportunity, next: next }; }
	var SAMPLE_OSCA = {
		'Accountant': '211131', 'Accounts officer': '541131', 'Chief executive officer': '121131', 'Compliance and quality manager': '111631', 'Enrolments and administration officer': '561131', 'Learning resource developer': '222431', 'Marketing and student recruitment coordinator': '221534', 'Student support officer': '259933', 'Trainer and assessor': '252231', 'Training manager': '141499', 'Administration and finance officer': '561131', 'Administration officer': '561131', 'Bookkeeper': '542131', 'Case manager': '261331', 'Communications officer': '221231',
		'Community support worker': '411232', 'Counsellor': '261131', 'Delivery driver': '712231', 'Disability support worker': '422231', 'Executive officer': '141335', 'Fundraising and communications officer': '221231', 'HR advisor': '222131',
		'Intake officer': '551131', 'Online store and social media coordinator': '221534', 'Owner-manager': '162131', 'Parts interpreter': '631432', 'Payroll officer': '541331', 'Retail sales assistant': '631131', 'Rostering coordinator': '511231',
		'Sales assistant': '631131', 'Small engine mechanic': '351437', 'Store manager': '162131', 'Storeperson': '721131', 'Visual merchandiser': '619135', 'Youth worker': '411636',
		'Director': '121131', 'Disability support team leader': '422131', 'HR and recruitment officer': '222131', 'Intake and administration officer': '561131', 'Marketing and community engagement officer': '221534', 'NDIS claims and payroll officer': '541131', 'Operations manager': '141399', 'Quality and compliance manager': '111631', 'Support coordinator': '411232'
	};
	/* Published prices behind the samples' AI running costs. A$ before GST, per person a month on yearly billing unless it says otherwise. */
	var AI_PRICES = {
		checked: '23 December 2026',
		m365: { name: 'Microsoft 365 Business Standard with Copilot, on top of Business Standard alone', month: 14.2, how: 'A$35.20 less the A$21.00 it already pays', src: [['Microsoft', 'https://www.microsoft.com/en-au/microsoft-365/business/microsoft-365-business-standard']] },
		chatgpt: { name: 'ChatGPT Business, standard seat', month: 28, how: 'US$20 list price, about A$28', src: [['OpenAI', 'https://help.openai.com/en/articles/8792536'], ['Australian price check', 'https://www.appliedagents.com.au/resources/chatgpt-price-australia/']] },
		addon: { name: 'Microsoft 365 Copilot Business, bought as an add-on', month: 31.4, src: [['Microsoft', 'https://www.microsoft.com/en-au/microsoft-365-copilot/pricing']] },
		calls: { month: 249, how: 'one provider\'s published plan for 250 calls or chats a month. Across eight providers the middle entry price was A$99, though what each includes varies', src: [['LeadAI price guide', 'https://www.leadai.com.au/guides/ai-receptionist-cost']] },
		entryCalls: { month: 99, how: 'the middle entry price across eight providers. What each plan includes varies', src: [['LeadAI price guide', 'https://www.leadai.com.au/guides/ai-receptionist-cost']] },
		help: 180,
		check: { name: 'AI opportunity assessment', price: 990, how: 'one consultant\'s published price. Staff then do the set-up themselves', src: [['Price comparison', 'https://getworkingwithai.com/blog/best-ai-consultants-australia']] },
		pilot: { name: '90-day pilot with a consultant', price: 8500, how: 'one consultant\'s published starting price for 20 to 50 staff', src: [['Price comparison', 'https://getworkingwithai.com/blog/best-ai-consultants-australia']] },
		pilotSmall: { name: 'The same pilot for up to 20 staff', price: 5500, upTo: 20, src: [['Price comparison', 'https://getworkingwithai.com/blog/best-ai-consultants-australia']] },
		sprint: { name: '90-day project with a consultant', price: 45000, how: 'middle of one firm\'s published A$40,000 to A$50,000', src: [['Price comparison', 'https://getworkingwithai.com/blog/best-ai-consultants-australia']] },
		advice: { hour: 200, src: [['Price comparison', 'https://getworkingwithai.com/blog/best-ai-consultants-australia']] },
		/* Hours of learning for each person: a free course of 2.5 hours, and 1.5 hours of practice. Then, each later year, refresh hours for everyone and the first course again for new starters. */
		learn: { hours: 4, refresh: 4, turnover: 13.6, turnoverSrc: [['AHRI staff turnover', 'https://www.ahri.com.au/wp-content/uploads/AHRI-WorkOutlook-Report-December-2026.pdf']], src: [['Free course', 'https://www.nsw.gov.au/media-releases/one-million-introduction-to-ai-scholarships-available-to-australians']] }
	};
	/* A sample's yearly AI running cost. ai: tool, without (roles needing no licence), why, calls (phone plans), help (outside support, hours a year). */
	function aiCost(d, month, everyone) {
		var a = d.ai, seats = month === 0 ? 0 : d.roles.reduce(function (n, x) { return n + (!everyone && (a.without || []).indexOf(x[0]) > -1 ? 0 : x[4]); }, 0), c = { seats: seats, month: month || AI_PRICES[a.tool].month };
		c.licences = Math.round(seats * c.month * 12);
		c.calls = (a.calls || 0) * AI_PRICES[a.plan || 'calls'].month * 12;
		c.help = a.help * AI_PRICES.help;
		c.total = c.licences + c.calls + c.help;
		return c;
	}
	/* Staff time spent on AI counts as money at the same share as the time AI frees, so an hour is worth the same both ways. */
	/* A sample's one-off costs. setup: by (outside help), own (staff hours setting it up), advice (hours of privacy and legal advice). */
	function setupCost(d) {
		var share = (d.fin.cashPct + d.fin.avoidPct) / 100, a = d.setup, P = AI_PRICES, fte = 0, pay = 0, learn = 0, again = 0, c = {};
		d.roles.forEach(function (x) { fte += x[3]; pay += x[3] * x[5]; learn += x[4] * P.learn.hours * x[5] / (52 * WEEK_HOURS); again += x[4] * learnAgain(P.learn.hours, P.learn.refresh, P.learn.turnover) * x[5] / (52 * WEEK_HOURS); });
		c.hour = pay / fte / (52 * WEEK_HOURS);
		c.share = share;
		c.outside = P[a.by].price;
		c.own = Math.round(share * a.own * c.hour);
		c.training = Math.round(share * learn);
		c.learning = Math.round(share * again);
		c.advice = a.advice * P.advice.hour;
		c.total = c.outside + c.own + c.training + c.advice;
		return c;
	}
	var SAMPLES = {
		ngo: {
			industry: 'Health Care and Social Assistance', label: 'Small community NGO (7 staff)', org: 'Sample: small community NGO (fictional)', profile: { sector: 'Community services', size: 'small', service: 'Case support and youth programs' },
			defaults: { growth: 5, autoShare: 10, augShare: 25, autoAdopt: 40, autoSaving: 50, augAdopt: 40, augGain: 20 }, depts: { Programs: { autoShare: 5, augShare: 15 } }, ramp: { start: 2, years: 3 },
			ready: ans([1, 1, 1, 1, 0], [3, 1, 1, 1, 1], [1, 1, 0, 0, 0], [1, 0, 1, 1, 1], [0, 1, 1, 2, 0]),
			roles: [['Executive officer', 'Management', '1342', 1, 1, 115000], ['Community support worker', 'Programs', '4117', 2.4, 3, 82000], ['Youth worker', 'Programs', '2726', 0.8, 1, 82000], ['Fundraising and communications officer', 'Fundraising', '2253', 0.6, 1, 88000], ['Administration and finance officer', 'Office', '5311', 0.8, 1, 76000]],
			systems: [sys('finance', 'Xero', 'Office', 'personal', 'none', '', 'Receipts keyed in by hand', 'Assisted coding of transactions with human checking', 'Confirm features for our plan'), sys('collab', 'Microsoft 365', 'Everyone', 'sensitive', 'unofficial', '', 'Case notes typed from handwritten notes', 'Drafting summaries with human review', 'Privacy review before any client data is used'), sys('core', 'Client case management system', 'Programs', 'sensitive', 'none', 'none', 'Double entry into funder reports', 'Report drafting from exported data', 'Ask the vendor about exports')],
			cap: { Programs: { ev: 'manager', v: { digital: 2, ai: 1, practical: 0, data: 1, critical: 1, redesign: 1, change: 2, oversight: 2 } }, Office: { ev: 'manager', v: { digital: 3, ai: 1, practical: 1, data: 2, critical: 1, redesign: 1, change: 2, oversight: 'u' } }, Management: { ev: 'manager', v: { digital: 3, ai: 2, practical: 1, data: 2, critical: 2, redesign: 2, change: 2, oversight: 2 } } },
			ai: { tool: 'm365', help: 2 },
			setup: { by: 'check', own: 16, advice: 2 },
			fin: { cashPct: 0, avoidPct: 50, servicePct: 50, margin: 0, other: 0 }
		},
		mower: {
			industry: 'Retail Trade', label: 'Mower sales and service business', org: 'Sample: mower sales and service shop (fictional)', profile: { sector: 'Retail and repair', size: 'small', service: 'Showroom, workshop and deliveries' },
			defaults: { growth: 5, autoShare: 10, augShare: 20, autoAdopt: 40, autoSaving: 50, augAdopt: 40, augGain: 20 }, depts: { Workshop: { autoShare: 5, augShare: 10 }, Office: { autoShare: 25, augShare: 30 } }, ramp: { start: 1, years: 3 },
			ready: ans([2, 1, 2, 2, 0], [2, 1, 1, 1, 1], [0, 0, 0, 1, 0], [1, 1, 1, 1, 2], [1, 1, 1, 2, 0]),
			roles: [['Owner-manager', 'Management', '1421', 1, 1, 120000], ['Sales assistant', 'Sales', '6211', 1.6, 2, 68000], ['Small engine mechanic', 'Workshop', '3212', 3, 3, 85000], ['Parts interpreter', 'Sales', '6213', 1, 1, 72000], ['Bookkeeper', 'Office', '5512', 0.4, 1, 78000], ['Delivery driver', 'Workshop', '7321', 0.6, 1, 65000]],
			systems: [sys('finance', 'MYOB', 'Office', 'personal', 'none', '', 'Supplier invoices keyed by hand', 'Assisted invoice capture with checking', 'Confirm features for our edition'), sys('pos', 'Point of sale system', 'Sales', 'personal', 'none', '', 'Parts lookups by phone and catalogue', 'Assisted parts search', 'Ask the vendor about integrations'), sys('ai', 'ChatGPT (personal accounts)', 'Owner, sales', 'low', 'unofficial', '', 'No rules on use', 'Drafting quotes and emails', 'Approve one tool and set rules')],
			cap: { Sales: { ev: 'manager', v: { digital: 2, ai: 1, practical: 1, data: 1, critical: 1, redesign: 1, change: 2, oversight: 1 } }, Workshop: { ev: 'manager', v: { digital: 1, ai: 0, practical: 0, data: 1, critical: 1, redesign: 1, change: 2, oversight: 'u' } }, Office: { ev: 'manager', v: { digital: 3, ai: 1, practical: 1, data: 3, critical: 2, redesign: 1, change: 2, oversight: 2 } } },
			ai: { tool: 'chatgpt', help: 2 },
			setup: { by: 'check', own: 16, advice: 2 },
			fin: { cashPct: 0, avoidPct: 40, servicePct: 40, margin: 0, other: 0 }
		},
		fashion: {
			industry: 'Retail Trade', label: 'Clothing shop', org: 'Sample: independent clothing shop (fictional)', profile: { sector: 'Retail', size: 'small', service: 'Store and online shop' },
			defaults: { growth: 0, autoShare: 10, augShare: 20, autoAdopt: 50, autoSaving: 50, augAdopt: 50, augGain: 20 }, depts: { Online: { autoShare: 20, augShare: 40 } }, ramp: { start: 1, years: 2 },
			ready: ans([2, 2, 2, 2, 1], [3, 2, 1, 1, 2], [1, 1, 1, 1, 0], [1, 1, 2, 1, 2], [1, 1, 2, 2, 1]),
			roles: [['Store manager', 'Store', '1421', 1, 1, 90000], ['Retail sales assistant', 'Store', '6211', 3.5, 6, 62000], ['Visual merchandiser', 'Store', '6395', 0.5, 1, 66000], ['Online store and social media coordinator', 'Online', '2251', 0.8, 1, 78000], ['Storeperson', 'Store', '7411', 0.5, 1, 62000], ['Bookkeeper', 'Office', '5512', 0.3, 1, 78000]],
			systems: [sys('pos', 'Shopify', 'Store, online', 'personal', 'approved', 'docs', 'Product descriptions written one by one', 'Drafting descriptions with review', 'Pilot on new season stock'), sys('inventory', 'Stock spreadsheet', 'Store', 'low', 'none', 'none', 'Stock counts reconciled by hand', 'Assisted reorder suggestions', 'Clean the data first'), sys('finance', 'Xero', 'Office', 'personal', 'none', '', 'Bank reconciliation time', 'Assisted reconciliation with checking', 'Confirm features for our plan')],
			cap: { Store: { ev: 'manager', v: { digital: 2, ai: 1, practical: 1, data: 1, critical: 1, redesign: 1, change: 3, oversight: 2 } }, Online: { ev: 'observed', v: { digital: 4, ai: 3, practical: 2, data: 2, critical: 2, redesign: 2, change: 3, oversight: 2 } }, Office: { ev: 'manager', v: { digital: 3, ai: 1, practical: 1, data: 3, critical: 2, redesign: 1, change: 2, oversight: 2 } } },
			ai: { tool: 'chatgpt', help: 2 },
			setup: { by: 'check', own: 16, advice: 2 },
			fin: { cashPct: 20, avoidPct: 30, servicePct: 30, margin: 5000, other: 0 }
		},
		community: {
			industry: 'Health Care and Social Assistance', label: 'Community services organisation (90 FTE)', org: 'Sample: community services organisation (fictional)', profile: { sector: 'Community services', size: 'medium', service: 'Case management and disability support' },
			defaults: { growth: 10, autoShare: 15, augShare: 25, autoAdopt: 50, autoSaving: 60, augAdopt: 50, augGain: 25 }, depts: { 'Client services': { autoShare: 10, augShare: 15 } }, ramp: { start: 1, years: 3 },
			ready: ans([2, 2, 2, 3, 1], [3, 2, 1, 2, 2], [2, 2, 1, 2, 1], [2, 1, 2, 2, 2], [1, 2, 2, 2, 1]),
			roles: [['Case manager', 'Client services', '2725', 18, 20, 98000], ['Disability support worker', 'Client services', '4231', 42, 58, 76000], ['Counsellor', 'Client services', '2721', 6, 8, 102000], ['Intake officer', 'Client services', '5411', 5, 6, 74000], ['Accounts officer', 'Finance', '5511', 3, 3, 78000], ['Accountant', 'Finance', '2211', 2, 2, 110000], ['Payroll officer', 'Finance', '5513', 1.6, 2, 80000], ['HR advisor', 'People and culture', '2231', 2, 2, 105000], ['Administration officer', 'Operations', '5311', 6.5, 8, 72000], ['Communications officer', 'Operations', '2253', 1.5, 2, 92000], ['Rostering coordinator', 'Operations', '5111', 2, 2, 82000]],
			systems: [sys('core', 'Client management system', 'Client services', 'sensitive', 'none', '', 'Progress notes and funder reporting', 'Note summaries with human review', 'Vendor confirmation and privacy review'), sys('hr', 'Employment Hero', 'People and culture, rostering', 'personal', 'none', '', 'Manual roster changes', 'Assisted rostering suggestions', 'Confirm features for our plan'), sys('collab', 'Microsoft 365', 'Everyone', 'sensitive', 'unofficial', '', 'Unapproved AI use by some staff', 'Approved assistant with rules', 'Policy and training first')],
			cap: { 'Client services': { ev: 'survey', v: { digital: 2, ai: 1, practical: 1, data: 1, critical: 1, redesign: 1, change: 2, oversight: 2 } }, Finance: { ev: 'manager', v: { digital: 3, ai: 2, practical: 1, data: 3, critical: 2, redesign: 2, change: 2, oversight: 2 } }, Operations: { ev: 'manager', v: { digital: 3, ai: 1, practical: 1, data: 2, critical: 1, redesign: 1, change: 2, oversight: 'u' } } },
			ai: { tool: 'm365', without: ['Disability support worker'], why: 'Support workers need no licence, because this example assumes the care software already in use includes help with notes. Some products include it on every plan.', calls: 3, callsRole: 'Intake officer', help: 24 },
			setup: { by: 'sprint', own: 80, advice: 30 },
			fin: { cashPct: 10, avoidPct: 50, servicePct: 40, margin: 0, other: 0 }
		},
		rto: {
			industry: 'Education and Training', label: 'Registered training organisation (20 staff)', org: 'Sample: registered training organisation (fictional)', profile: { sector: 'Vocational education and training', size: 'medium', service: 'Community services, early childhood and business qualifications' },
			defaults: { growth: 5, autoShare: 5, augShare: 25, autoAdopt: 40, autoSaving: 50, augAdopt: 40, augGain: 20 }, depts: { Compliance: { autoShare: 0, augShare: 20 }, 'Student services': { autoShare: 15, augShare: 25 } }, ramp: { start: 2, years: 3 },
			ready: ans([2, 2, 2, 2, 1], [3, 2, 1, 2, 2], [2, 1, 1, 1, 1], [1, 1, 2, 2, 2], [2, 2, 2, 2, 1]),
			roles: [['Chief executive officer', 'Management', '1111', 1, 1, 170000], ['Training manager', 'Training', '1344', 1, 1, 135000], ['Trainer and assessor', 'Training', '2422', 7.2, 9, 112000], ['Learning resource developer', 'Training', '2233', 0.8, 1, 110000], ['Compliance and quality manager', 'Compliance', '1399', 1, 1, 130000], ['Student support officer', 'Student services', '2721', 1.6, 2, 88000], ['Enrolments and administration officer', 'Student services', '5311', 2.6, 3, 76000], ['Marketing and student recruitment coordinator', 'Marketing', '2251', 0.8, 1, 95000], ['Accounts officer', 'Finance', '5511', 0.6, 1, 80000]],
			/* What this organisation changed on its task lists. set: official task number to kind. own: tasks it added. time: percent of working time. tags, or a fourth part in own: the kind of work in experience.kinds. */
			lists: {
				'Chief executive officer': {
					set: { 0: 'human', 1: 'human', 2: 'human', 3: 'aug', 4: 'human', 5: 'aug', 6: 'human', 7: 'human', 8: 'human' }, time: { 0: 12, 1: 20, 2: 8, 3: 10, 4: 12, 5: 10, 6: 14, 7: 4, 8: 4 }, basis: 'assumed',
					own: [['aug', 'Draft tenders, funding submissions and board papers', 6]]
				},
				'Training manager': {
					set: { 0: 'human', 1: 'aug', 2: 'human', 3: 'human', 4: 'human', 5: 'human', 6: 'aug', 7: 'aug', 8: 'aug' }, time: { 0: 18, 1: 6, 2: 8, 3: 8, 4: 14, 5: 6, 6: 4, 7: 6, 8: 6 }, tags: { 1: 'policies' }, basis: 'assumed',
					own: [['human', 'Decide who may train and assess, and who works under direction', 6], ['human', 'Arrange work placements with host employers', 10], ['aug', 'Draft timetables, trainer rosters and placement paperwork', 8]]
				},
				'Trainer and assessor': {
					set: { 3: 'human', 4: 'human', 5: 'human', 6: 'soft', 7: 'human' }, time: { 0: 5, 1: 4, 2: 10, 3: 4, 4: 32, 5: 14, 6: 6, 7: 3 },
					own: [['aug', 'Draft the wording of feedback after the assessor has made the judgement', 6], ['human', 'Check that assessment evidence is the student\'s own work, and question the student where unsure', 5], ['human', 'Observe students\' practical skills in class and on work placement', 6], ['human', 'Assess recognition of prior learning', 3], ['human', 'Take part in assessment validation', 2]],
					basis: 'agreed', ref: 'Agreed at a training team meeting (fictional)', sign: ['Fictional manager', 'Training manager']
				},
				'Learning resource developer': {
					set: { 1: 'off', 2: 'aug', 3: 'off', 4: 'off', 5: 'off', 7: 'aug', 8: 'off' }, time: { 0: 6, 2: 36, 6: 10, 7: 12 }, basis: 'assumed',
					own: [['aug', 'Draft assessment tools and check them against the unit of competency', 16], ['human', 'Test materials with trainers and industry', 8], ['human', 'Approve training and assessment materials before students use them', 12]]
				},
				'Compliance and quality manager': {
					set: { 0: 'off', 1: 'off', 2: 'off', 3: 'human', 4: 'off' }, time: { 3: 18 }, basis: 'assumed', newWork: [0.1, 'governance'],
					own: [['aug', 'Write and update policies and procedures', 20, 'policies'], ['aug', 'Summarise changes to the Standards and compare policies with them', 8], ['aug', 'Prepare papers and samples for assessment validation', 8], ['human', 'Check student files and training records against the Standards', 20], ['human', 'Settle validation outcomes with qualified validators', 10], ['human', 'Approve AI tools, check how they are used and keep the AI register', 4], ['human', 'Answer ASQA and sign off compliance declarations', 12]]
				},
				'Student support officer': {
					set: { 0: 'human', 1: 'aug', 2: 'off', 3: 'off', 4: 'off', 5: 'off', 6: 'off', 7: 'human', 8: 'off' }, time: { 0: 16, 1: 5, 7: 14 }, basis: 'assumed',
					own: [['human', 'Decide on support and reasonable adjustments with the student and trainer', 14], ['human', 'Handle complaints and appeals', 6], ['human', 'Talk with students who are struggling or may leave', 15], ['auto', 'Answer routine student questions about dates, logins and forms, with a hand-over to a person', 10, 'calls'], ['aug', 'Draft reminders and general study information', 10], ['aug', 'Write up contact notes and list students to follow up', 10]]
				},
				'Accounts officer': {
					set: { 0: 'auto', 1: 'soft', 2: 'aug', 3: 'soft', 4: 'auto', 5: 'soft', 6: 'off', 7: 'off', 8: 'aug', 9: 'off', 10: 'aug', 11: 'off' }, time: { 0: 14, 1: 10, 2: 4, 3: 10, 4: 6, 5: 6, 8: 6, 10: 6 }, basis: 'assumed',
					own: [['human', 'Set up payment plans and talk with students about overdue fees', 14], ['human', 'Approve payments and refunds', 8], ['human', 'Check funding claims against student records', 10], ['aug', 'Draft fee reminders and answers to billing questions', 6]]
				},
				'Enrolments and administration officer': {
					set: { 1: 'soft', 2: 'off', 3: 'soft', 4: 'off', 5: 'auto', 6: 'off', 7: 'aug', 8: 'human' }, time: { 0: 10, 1: 2, 3: 4, 5: 5, 7: 10, 8: 4 }, tags: { 5: 'calls', 7: 'calls', 8: 'calls' }, basis: 'assumed',
					own: [['soft', 'Update student details that arrive through online forms, with no retyping', 6, 'details'], ['auto', 'Turn emailed or scanned student details into a record update for a person to check', 8, 'details'], ['auto', 'Add student cohorts in bulk and allocate them to courses and trainers, for a person to check', 6, 'cohorts'], ['auto', 'Answer routine calls and messages about dates, fees and forms, with a hand-over to a person', 7, 'calls'], ['human', 'Take complex, upset or sensitive calls', 6, 'calls'], ['human', 'Advise each applicant whether a course suits them', 12], ['human', 'Check an assessor has signed off every unit before a certificate is issued', 8], ['soft', 'Produce certificates in bulk by mail merge from the student management system', 8, 'certificates'], ['soft', 'Check and lodge national training data', 4]]
				},
				'Marketing and student recruitment coordinator': {
					set: { 0: 'human', 1: 'off', 3: 'aug', 4: 'off', 5: 'off', 6: 'human', 7: 'off', 8: 'off' }, time: { 0: 8, 2: 6, 3: 6, 6: 8 }, tags: { 2: 'marketing' }, basis: 'assumed',
					own: [['aug', 'Write and update website pages and course details', 18, 'website'], ['aug', 'Set up campaigns, audiences, enquiry forms and email sequences', 10, 'marketing'], ['aug', 'Draft advertisements, emails and social media posts', 10, 'marketing'], ['soft', 'Publish approved pages and send scheduled posts', 4], ['human', 'Talk with prospective students and partners', 22], ['human', 'Check every course claim against the scope of registration before it is published', 8]]
				}
			},
			rules: {
				name: 'ASQA', checked: '23 December 2026',
				find: 'ASQA does not ban AI, but the Standards require qualified assessors to make every assessment judgement. In this example no assessment, validation or student support decision is counted as work AI could do or help with.',
				lead: 'The Australian Skills Quality Authority (ASQA) does not ban AI or publish a list of banned tasks. Its AI principles of 30 July 2026 say they "do not introduce new regulatory requirements". The firm limits come from the 2025 Standards for RTOs, which do not mention AI but say who must make certain decisions. The tasks in this example were sorted to fit.',
				rows: [
					['Deciding whether a student is competent', 'Kept for people. A qualified assessor makes and records every judgement. AI may help word feedback afterwards.', 'Assessors must make individual judgements justified by the rules of evidence (Standard 1.4).', 'ASQA treats relying only on AI for an assessment judgement as misuse to detect.', ['out', 'ai']],
					['Staff working under direction', 'Kept for people. They may help gather evidence, but not judge it, with or without AI.', 'They must not make assessment judgements (Standard 3.2).', '', ['out']],
					['Checking the work is the student\'s own', 'Kept for people. Students declare any AI use, and assessors ask questions or watch the skill being done. No one relies on an AI detector alone.', 'The assessor must be assured the evidence is the student\'s own genuine work (Standard 1.4).', 'Ask students to declare AI use, and design tasks so that AI cannot replace the skill being assessed.', ['out', 'assess']],
					['Validating assessment', 'The outcome is kept for people. AI may help prepare papers.', 'Validators need set skills and credentials, and the outcome cannot rest only with whoever designed or delivered the training or assessment (Standard 1.5).', 'Include assessments involving AI in the sample.', ['out', 'assess']],
					['Writing training and assessment materials', 'AI may draft. A qualified person checks each draft against the unit of competency before use.', 'Assessment must be fit for purpose and consistent with the training product (Standard 1.3).', 'Review, tailor and verify anything AI produces.', ['out', 'ai']],
					['Entry advice, support, adjustments, complaints and appeals', 'Decisions are kept for people. AI may draft reminders and general information.', 'Students must get advice on whether the course suits them, support and reasonable adjustments (Standards 2.2 to 2.4), and fair complaints and appeals (2.7 and 2.8).', 'Qualified staff stay responsible for decisions that affect students.', ['out', 'ai']],
					['Using students\' personal information', 'Online forms update most student details with ordinary software. AI may read emailed forms or add cohorts in bulk only in an approved tool that has passed a privacy check, and a person checks each update.', 'Personal information must be handled under privacy law (Compliance Requirements, section 20).', 'Plan how to get students\' written consent before an AI system processes their personal information.', ['comp', 'ai']],
					['Writing policies and procedures', 'AI may draft and compare versions. The compliance manager checks and approves each policy.', 'Roles must be clear, risks managed, and performance monitored and improved (Standards 4.2 to 4.4).', 'Be clear who is accountable for AI use, and verify what it produces.', ['out', 'ai']],
					['Answering calls and enquiries', 'AI may answer routine questions from approved information and take messages. Callers are told it is AI and can reach a person. Course advice, complaints and upset callers go to people.', 'Information must be clear and accurate (Standard 2.1), and students must get advice on whether the course suits them before they enrol (Standard 2.2).', '', ['out']],
					['Website, course information, advertising and campaign set-up', 'AI may draft pages and help set up campaigns and emails. A person checks every claim before it is published or sent.', 'Information must be clear and accurate (Standard 2.1), and advertising must represent services accurately (Compliance Requirements, section 7).', '', ['out', 'comp']],
					['Issuing certificates and keeping records', 'A person first confirms an assessor has signed off every unit for each student. A mail merge, which is ordinary software, then produces hundreds at once. AI may help set up the merge, but never decides who is eligible.', 'Certificates go only to students assessed as meeting the requirements, within 30 days of finishing if fees are paid (Compliance Requirements, section 9). Student assessments are kept for 2 years after completion (section 10).', 'Decide how records made by AI will be kept.', ['comp', 'ai']]
				],
				note: 'Marking multiple-choice questions by a fixed answer key is automation, not AI, in ASQA\'s guidance. The "In this example" column is our own cautious choice, and is stricter than the wording of the rules in places. The Standards are paraphrased. This covers providers registered with ASQA: those registered with the Victorian or Western Australian regulator, and those teaching overseas students, have other rules to check. It is not legal or compliance advice.',
				sources: {
					ai: ['ASQA: Responsible use of AI in VET', 'https://www.asqa.gov.au/for-providers/guidance-and-resources-providers/artificial-intelligence-ai-use-in-vocational-education-training-vet/responsible-use'],
					assess: ['ASQA: Assessment Practice Guide, version 2.0', 'https://www.asqa.gov.au/sites/default/files/2026-10/Practice%20Guide%20-%20Assessment.pdf'],
					out: ['Outcome Standards for RTOs 2025', 'https://www.legislation.gov.au/F2025L00354/asmade/text'],
					comp: ['Compliance Requirements 2025', 'https://www.legislation.gov.au/F2025L00355/asmade/2025-03-14/text/original/pdf']
				}
			},
			/* One practitioner's recollection. Shown beside the result, never fed into it. Times in hours. */
			experience: {
				who: 'One person who works in a training organisation', what: 'jobs such as adding student cohorts in bulk and allocating them, updating student details, website changes and policies',
				/* The work they named. true: they gave before and after times for it. */
				kinds: { policies: ['Policies and procedures', true], website: ['Website updates', true], details: ['Updating student details', true], cohorts: ['Adding and allocating student cohorts', true], marketing: ['Marketing set-up and drafts', false], calls: ['Calls, enquiries and reception', false], certificates: ['Certificates in bulk', false, 'Mail merge is ordinary software, so not an AI saving', 'Minutes, not hours'] },
				notes: [
					['Calls and reception.', 'The same person expects this work to become highly automated. The evidence is more mixed. In a trial on a large online shopping platform, AI settled 35% of the chats it handled with no help from the person supervising it, but only 6% of all chats suited it, and customers rated those lower. Those were typed chats, not phone calls. In one firm\'s support centre, AI that helped staff raised the number of problems solved an hour by about 15%. Commonwealth Bank dropped plans to cut 45 roles after bringing in a voice bot, and called the plan an error. So in this example AI does the routine questions and messages, helps with other enquiries, and leaves complex calls and the front desk to people.', [['Shopping platform trial', 'https://chuanzhu.site/papers/Agentic%20AI%20and%20Human-in-the-Loop%20Interventions_2026-0511_corrected-original.pdf'], ['Support centre study', 'https://doi.org/10.1093/qje/qjae044'], ['Commonwealth Bank report', 'https://ia.acs.org.au/article/2025/cba-reverses-ai-driven-job-cuts--admits--error-.html']]],
					['Savings from ordinary software.', 'They also produced 400 to 500 certificates by mail merge in minutes instead of hours. That is a real saving, but mail merge is ordinary software, so it is not counted as an AI saving here. AI would earn credit only for a part it did, such as preparing the data.', []]
				],
				before: 4, after: 0.25, check: 0.25, slow: 1, perMonth: [[1, 'the least they described'], [4, 'if each of the four kinds comes up monthly'], [8, ''], [16, '']]
			},
			systems: [sys('core', 'Student management system', 'Student services, training', 'sensitive', 'none', '', 'Enrolment details keyed twice', 'Standard reports and reminders, without AI', 'Ask the vendor which AI features exist and where data is stored'), sys('core', 'Learning management system', 'Training, students', 'personal', 'none', '', 'Feedback typed from scratch for each student', 'Draft feedback wording after the assessor has decided', 'Keep any AI marking feature switched off'), sys('collab', 'Microsoft 365', 'Everyone', 'sensitive', 'none', '', 'Policies and validation papers written by hand', 'Drafting with human review', 'Privacy check before any student data is used'), sys('ai', 'ChatGPT (personal accounts)', 'Some trainers', 'personal', 'unofficial', '', 'Student work may have been pasted in', 'One approved tool for drafting session plans', 'Stop student data going in, then set rules')],
			cap: { Training: { ev: 'manager', v: { digital: 3, ai: 1, practical: 1, data: 1, critical: 2, redesign: 1, change: 2, oversight: 2 } }, Compliance: { ev: 'manager', v: { digital: 3, ai: 2, practical: 1, data: 3, critical: 3, redesign: 2, change: 2, oversight: 2 } }, 'Student services': { ev: 'manager', v: { digital: 3, ai: 1, practical: 1, data: 2, critical: 1, redesign: 1, change: 2, oversight: 'u' } } },
			ai: { tool: 'm365', calls: 1, plan: 'entryCalls', help: 2 },
			setup: { by: 'check', own: 40, advice: 4 },
			fin: { cashPct: 0, avoidPct: 30, servicePct: 60, margin: 0, other: 0 }
		},
		ndis: {
			industry: 'Health Care and Social Assistance', label: 'NDIS provider (25 staff)', org: 'Sample: NDIS provider (fictional)', profile: { sector: 'Disability support', size: 'medium', service: 'In-home and community support, one shared home, and support coordination' },
			defaults: { growth: 5, autoShare: 5, augShare: 15, autoAdopt: 40, autoSaving: 50, augAdopt: 40, augGain: 20 }, depts: { Support: { autoShare: 0, augShare: 10 }, Office: { autoShare: 15, augShare: 20 } }, ramp: { start: 2, years: 3 },
			ready: ans([2, 2, 1, 2, 1], [3, 1, 1, 2, 2], [1, 1, 1, 1, 1], [1, 1, 1, 2, 2], [1, 2, 2, 2, 1]),
			roles: [['Director', 'Management', '1111', 1, 1, 172000], ['Operations manager', 'Management', '1342', 1, 1, 145000], ['Quality and compliance manager', 'Quality', '1399', 0.8, 1, 135000], ['Disability support team leader', 'Support', '4117', 2, 2, 105000], ['Disability support worker', 'Support', '4231', 8.4, 12, 88000], ['Support coordinator', 'Support coordination', '4117', 1.8, 2, 102000], ['Rostering coordinator', 'Office', '5111', 1, 1, 88000], ['Intake and administration officer', 'Office', '5311', 1.6, 2, 80000], ['NDIS claims and payroll officer', 'Office', '5511', 1, 1, 86000], ['HR and recruitment officer', 'Office', '2231', 0.6, 1, 105000], ['Marketing and community engagement officer', 'Office', '2251', 0.4, 1, 98000]],
			lists: {
				'Director': {
					set: { 0: 'human', 1: 'human', 2: 'human', 3: 'aug', 4: 'human', 5: 'aug', 6: 'human', 7: 'human', 8: 'human' }, time: { 0: 12, 1: 18, 2: 8, 3: 10, 4: 12, 5: 10, 6: 14, 7: 5, 8: 5 }, basis: 'assumed',
					own: [['aug', 'Draft board papers, letters and business cases', 6]]
				},
				'Operations manager': {
					set: { 0: 'human', 1: 'aug', 2: 'human', 3: 'aug', 4: 'aug', 5: 'human', 6: 'off', 7: 'human', 8: 'human' }, time: { 0: 16, 1: 6, 2: 14, 3: 6, 4: 10, 5: 8, 7: 4, 8: 12 }, tags: { 1: 'policies' }, basis: 'assumed',
					own: [['human', 'Be on call for incidents and urgent staffing decisions', 12], ['human', 'Meet participants, families and guardians', 6], ['aug', 'Draft reports for the director and gather evidence for audits', 6]]
				},
				'Quality and compliance manager': {
					set: { 0: 'off', 1: 'off', 2: 'off', 3: 'human', 4: 'off' }, time: { 3: 16 }, basis: 'assumed', newWork: [0.1, 'governance'],
					own: [['aug', 'Write and update policies and procedures', 18, 'policies'], ['aug', 'Summarise changes to NDIS rules and compare policies with them', 8, 'policies'], ['aug', 'Draft incident and complaint paperwork once the facts are recorded', 8, 'incidents'], ['aug', 'Summarise incident and complaint trends with names taken out', 6, 'incidents'], ['human', 'Decide whether an incident is reportable, and notify the NDIS Commission', 8, 'incidents'], ['human', 'Look into incidents and complaints with the people affected', 14, 'incidents'], ['human', 'Check participant files, worker screening and training records', 14], ['human', 'Approve AI tools, check how they are used and keep the AI register', 4], ['human', 'Answer auditors and the NDIS Commission', 4]]
				},
				'Disability support team leader': {
					set: { 0: 'human', 1: 'human', 2: 'aug', 3: 'human', 4: 'off', 5: 'human', 6: 'human', 7: 'off', 8: 'off', 9: 'off' }, time: { 0: 10, 1: 6, 2: 8, 3: 2, 5: 5, 6: 26 }, tags: { 2: 'notes' }, basis: 'assumed',
					own: [['human', 'Decide on risks and changes to supports with the participant', 10], ['aug', 'Write up support plans once the participant has agreed what they want', 8, 'plans'], ['human', 'Supervise, coach and debrief support workers', 14], ['aug', 'Draft shift handovers, team updates and meeting notes', 6, 'notes'], ['human', 'Respond to incidents and check incident reports', 5, 'incidents']]
				},
				'Disability support worker': {
					set: { 0: 'human', 1: 'human', 2: 'human', 3: 'human', 4: 'human', 5: 'human', 6: 'human', 7: 'human', 8: 'human' }, time: { 0: 22, 1: 10, 2: 10, 3: 6, 4: 10, 5: 14, 6: 10, 7: 5, 8: 4 },
					own: [['aug', 'Write shift progress notes, typed or dictated, and check them before saving', 5, 'notes'], ['human', 'Record medication and support at the time it is given', 2], ['human', 'Report incidents and concerns straight away', 1, 'incidents'], ['soft', 'Clock on and off and read the roster in the rostering app', 1, 'rostering']],
					basis: 'agreed', ref: 'Agreed at a support team meeting (fictional)', sign: ['Fictional manager', 'Operations manager']
				},
				'Support coordinator': {
					set: { 0: 'human', 1: 'human', 2: 'aug', 3: 'human', 4: 'off', 5: 'human', 6: 'off', 7: 'off', 8: 'off', 9: 'aug' }, time: { 0: 14, 1: 12, 2: 8, 3: 12, 5: 12, 9: 10 }, tags: { 2: 'notes', 9: 'notes' }, basis: 'assumed',
					own: [['human', 'Help participants compare and choose providers, and explain any conflict of interest', 12], ['aug', 'Write up contact notes and draft emails to providers', 10, 'notes'], ['aug', 'Research local services from public information', 5], ['soft', 'Track plan budgets and hours in the client management system', 5]]
				},
				'Rostering coordinator': {
					set: { 0: 'off', 1: 'human', 2: 'soft', 3: 'off', 4: 'human', 5: 'off', 6: 'off', 7: 'aug', 8: 'off' }, time: { 1: 14, 2: 8, 4: 6, 7: 6 }, basis: 'assumed',
					own: [['soft', 'Build repeating rosters and list available, screened and qualified workers', 18, 'rostering'], ['auto', 'Read sick calls and messages, suggest cover and draft shift offers, for the coordinator to choose and send', 14, 'rostering'], ['aug', 'Draft roster change notices for workers and participants', 8, 'rostering'], ['human', 'Match workers with participants, and agree changes with the participant', 16, 'rostering'], ['human', 'Handle urgent gaps, fatigue and safety concerns by phone', 10, 'rostering']]
				},
				'Intake and administration officer': {
					set: { 1: 'soft', 2: 'off', 3: 'soft', 4: 'off', 5: 'auto', 6: 'off', 7: 'aug', 8: 'human' }, time: { 0: 10, 1: 2, 3: 4, 5: 6, 7: 8, 8: 6 }, tags: { 0: 'records', 5: 'calls', 7: 'calls', 8: 'calls' }, basis: 'assumed',
					own: [['human', 'Talk with new participants and families about what they need', 14], ['human', 'Decide with the operations manager whether the service can support someone', 6], ['auto', 'Answer routine calls and messages about visits, hours and services, with a hand-over to a person', 6, 'calls'], ['human', 'Take complex, upset or urgent calls', 8, 'calls'], ['soft', 'Update participant details that arrive through online forms, with no retyping', 4, 'records'], ['auto', 'Turn emailed or scanned referrals into a draft record for a person to check', 8, 'records'], ['aug', 'Draft service agreements and easy-read information from approved wording', 8, 'plans'], ['human', 'Explain service agreements and ask for consent', 6, 'plans'], ['soft', 'Send reminders for expiring plans, consents and agreements', 4, 'records']]
				},
				'NDIS claims and payroll officer': {
					set: { 0: 'auto', 1: 'soft', 2: 'off', 3: 'soft', 4: 'auto', 5: 'soft', 6: 'off', 7: 'off', 8: 'aug', 9: 'off', 10: 'aug', 11: 'off' }, time: { 0: 10, 1: 8, 3: 6, 4: 5, 5: 4, 8: 4, 10: 4 }, tags: { 0: 'claims' }, basis: 'assumed',
					own: [['soft', 'Create NDIS claims in bulk from approved rosters and timesheets', 12, 'claims'], ['auto', 'Compare claims with shift notes and flag mismatches for a person to check', 8, 'claims'], ['human', 'Confirm supports were delivered, fix rejected claims and approve each batch', 14, 'claims'], ['aug', 'Draft replies to plan managers and overdue invoice reminders', 8, 'claims'], ['soft', 'Run payroll with award rules built in', 10], ['human', 'Approve payments and pay runs', 7]]
				},
				'HR and recruitment officer': {
					set: { 0: 'human', 1: 'soft', 2: 'human', 3: 'aug', 4: 'off', 5: 'off', 6: 'human', 7: 'aug', 8: 'off', 9: 'off' }, time: { 0: 14, 1: 10, 2: 8, 3: 8, 6: 6, 7: 6 }, basis: 'assumed',
					own: [['aug', 'Draft job advertisements, interview questions and contracts from approved wording', 12], ['soft', 'Track expiry dates for worker screening, first aid and training', 10], ['human', 'Check worker screening, identity and references', 14], ['aug', 'Draft induction guides and training materials', 12]]
				},
				'Marketing and community engagement officer': {
					set: { 0: 'human', 1: 'off', 3: 'aug', 4: 'off', 5: 'off', 6: 'human', 7: 'off', 8: 'off' }, time: { 0: 8, 2: 8, 3: 6, 6: 10 }, tags: { 2: 'marketing' }, basis: 'assumed',
					own: [['aug', 'Write and update website pages', 16, 'marketing'], ['aug', 'Draft newsletters, social media posts and event flyers', 14, 'marketing'], ['soft', 'Publish approved pages and send scheduled posts', 4, 'marketing'], ['human', 'Meet families, support coordinators and community groups', 26], ['human', 'Get consent for participants\' photos and stories, and check every claim', 8, 'marketing']]
				}
			},
			rules: {
				name: 'NDIS', heading: 'What the NDIS rules mean for AI', guide: 'Official guidance', checked: '23 December 2026',
				find: 'The NDIS rules we checked do not ban AI or mention it, but privacy, safety and record-keeping duties still apply to anything AI touches. In this example no personal care, and no decision about supports, incidents or complaints, is counted as work AI could do or help with.',
				lead: 'We found no NDIS rule that bans AI, and none that mentions it. The firm limits come from rules that apply to all of a provider\'s work: the NDIS Code of Conduct, the Practice Standards, the rules on incidents, complaints, behaviour support and worker screening, and the Privacy Act. The NDIS Quality and Safeguards Commission has said something specific about AI only for behaviour support. In a February 2026 position statement it "does not endorse or approve" AI tools for behaviour support plans. We found no NDIS Commission guidance on using AI for progress notes, rostering or claims. The tasks in this example were sorted to fit.',
				rows: [
					['Personal care and daily support', 'Kept for people. No support worker\'s time with a participant is counted as AI work.', 'Supports must be provided safely and competently, with care and skill (Code of Conduct, section 6), by workers competent for the role (Practice Standards, Schedule 1, clause 15).', '', ['code', 'std']],
					['Support plans, risk assessments and choice of provider', 'Decisions are kept for the participant and staff. AI may tidy the wording after they have agreed what they want.', 'Each participant must be actively involved in developing their support plan, which must reflect their needs, preferences and goals (clause 19). Providers must respect people\'s right to make their own decisions (Code of Conduct, section 6).', 'Review each plan with the participant at least once a year, and give it to them in the language and way of communicating they are most likely to understand (Quality Indicators, section 20).', ['std', 'code', 'qi']],
					['Behaviour support plans and restrictive practices', 'No AI at all. This provider does not write these plans, and staff do not put them into AI tools.', 'A plan that includes a regulated restrictive practice must be developed by an NDIS behaviour support practitioner, and use of the practice must be reported to the Commission every month (Behaviour Support Rules, sections 14 and 18).', 'The Commission does not endorse or approve AI for these plans. If AI is used, it expects information to be de-identified and no participant\'s personal information to go into the AI system.', ['bsp', 'ai']],
					['Participants\' personal and health information', 'Only in an approved tool that has passed a privacy check, and only with the participant\'s consent. Never in a public chatbot or a personal account.', 'Respect people\'s privacy (Code of Conduct, section 6). Keep their information accurate, current and confidential (clause 12). The Privacy Act covers disability providers of any size that handle health information, and collecting it usually needs consent.', 'Get the participant\'s consent to collect, use, keep or share their information, and say what it is for (Quality Indicators, section 14). The privacy regulator (OAIC) recommends never entering personal information, above all sensitive information, into public AI chatbots. For behaviour support, the NDIS Commission goes further and expects none to go into any AI system. A provider could choose to apply that to all its work.', ['code', 'std', 'qi', 'health', 'oaic', 'ai']],
					['Progress notes', 'The worker types or dictates the note, and AI may tidy it. The worker checks it against what happened before saving it. AI never fills a gap.', 'Each participant\'s information must be accurately recorded and current (clause 12).', 'The NDIA says case notes should describe the activity and how it relates to the support and the person\'s goals. The OAIC says to check AI output for accuracy and record that AI was used.', ['std', 'rec', 'oaic']],
					['Incidents', 'People respond, decide whether it is reportable, and notify. AI may help word paperwork once the facts are recorded, and only in the approved tool.', 'The Commission must be told of deaths, serious injuries, abuse, neglect and other listed incidents within 24 hours, and of other reportable incidents within 5 business days. Each incident must be assessed, taking in the views of the people affected, and records kept for 7 years (Incident Rules, sections 10, 12, 20 and 21).', '', ['inc']],
					['Complaints', 'Kept for people. AI may help word a reply after a person has decided the outcome.', 'Complaints must be handled fairly, promptly and in confidence, with help for the person complaining, and records kept for 7 years (Complaints Rules, sections 8 to 10).', '', ['com']],
					['Intake and who gets a service first', 'Kept for people. AI may turn a referral into a draft record, but does not score or rank anyone.', 'From 10 December 2026, if a computer program makes, or substantially helps make, a decision that could significantly affect someone, the provider\'s privacy policy must say so (Privacy Act, APP 1.7 to 1.9).', 'The OAIC lists programs that prioritise people for health or disability services as an example.', ['adm']],
					['Rostering', 'Ordinary rostering software applies the rules on availability, qualifications and screening. AI may read messages and suggest cover. The coordinator chooses, and agrees changes with the participant.', 'Only a worker with an NDIS worker screening clearance may work in a risk assessed role, with limited exceptions (Worker Screening Rules, section 13). Workers must be competent for the role (clause 15).', '', ['scr', 'std']],
					['NDIS claims and invoices', 'Ordinary software builds claims from approved rosters and timesheets. AI may flag a claim that does not match the shift notes. A person confirms the support was delivered and approves each batch.', 'The NDIA requires claims to be complete, truthful and accurate, with records to back them. Since 1 December 2026 a claim made more than 90 days after the support is not paid unless exceptional circumstances apply.', '', ['rec', 'late']],
					['Service agreements and easy-read information', 'AI may draft from approved wording. A person checks it, explains it and asks for consent.', 'Participants must have a clear understanding of the supports they have chosen and how they will be provided (clause 20).', 'Use the language and way of communicating the participant is most likely to understand (Quality Indicators, section 9).', ['std', 'qi']],
					['Answering calls and enquiries', 'AI may answer routine questions from approved information and take messages. Callers are told it is AI and can reach a person. Anyone upset, unsafe or reporting an incident goes straight to a person.', 'Act with integrity, honesty and transparency, and act promptly on safety concerns (Code of Conduct, section 6).', 'The OAIC says chatbots should be clearly identified as AI.', ['code', 'oaic']],
					['Policies, website and marketing', 'AI may draft. The quality manager approves each policy. A person checks every public claim, and no participant\'s photo or story is used without consent.', 'Act with integrity, honesty and transparency, and respect people\'s privacy (Code of Conduct, section 6).', '', ['code']]
				],
				note: 'The "In this example" column is our own cautious choice, and is stricter than the rules in places. The rules are paraphrased. Clause numbers are from Schedule 1 of the Practice Standards rules. Those standards, and most of the rules on incidents, complaints and worker screening, are for registered providers. The Code of Conduct applies to registered and unregistered providers and their workers. Supported independent living providers must be registered from 1 July 2026 and meet extra standards, with a changeover period for existing providers. State and territory rules, and funding agreements, may add more. It is not legal or compliance advice.',
				sources: {
					ai: ['NDIS Commission: AI in behaviour support plans (February 2026)', 'https://www.ndiscommission.gov.au/sites/default/files/2026-02/Position%20statement%20-%20Use%20of%20artificial%20intelligence%20in%20development%20of%20behaviour%20support%20plans.pdf'],
					code: ['NDIS Code of Conduct Rules', 'https://www.legislation.gov.au/F2018L00629/2023-12-19/2023-12-19/text/original/epub/OEBPS/document_1/document_1.html'],
					std: ['NDIS Practice Standards Rules (July 2026)', 'https://www.legislation.gov.au/F2018L00631/2026-07-01/2026-07-01/text/original/epub/OEBPS/document_1/document_1.html'],
					qi: ['NDIS Quality Indicators', 'https://www.legislation.gov.au/F2018N00041/2024-07-05/2024-07-05/text/original/epub/OEBPS/document_1/document_1.html'],
					bsp: ['NDIS Behaviour Support Rules', 'https://www.legislation.gov.au/F2018L00632/2020-12-01/2020-12-01/text/original/epub/OEBPS/document_1/document_1.html'],
					inc: ['NDIS Incident Rules', 'https://www.legislation.gov.au/F2018L00633/asmade/2018-05-18/text/original/pdf'],
					com: ['NDIS Complaints Rules', 'https://www.legislation.gov.au/F2018L00634/2026-01-28/2026-01-28/text/original/epub/OEBPS/document_1/document_1.html'],
					scr: ['NDIS Worker Screening Rules', 'https://www.legislation.gov.au/F2018L00887/2021-07-31/2021-07-31/text/original/epub/OEBPS/document_1/document_1.html'],
					rec: ['NDIA: Record keeping', 'https://www.ndis.gov.au/print/pdf/node/11385'],
					late: ['NDIA: 90-day claiming timeframe', 'https://www.ndis.gov.au/news/11764-new-90-day-claiming-timeframe-starts-1-december-2026'],
					oaic: ['OAIC: Using commercial AI products', 'https://www.oaic.gov.au/privacy/privacy-guidance-for-organisations-and-government-agencies/guidance-on-privacy-and-the-use-of-commercially-available-ai-products'],
					health: ['OAIC: What is a health service provider?', 'https://www.oaic.gov.au/privacy/your-privacy-rights/health-information/what-is-a-health-service-provider'],
					adm: ['OAIC: Automated decisions fact sheet', 'https://www.oaic.gov.au/__data/assets/pdf_file/0021/269013/APP-1.7-1.9-Transparency-Obligation-Fact-Sheet.PDF']
				}
			},
			/* Everyday admin, shown as a subtotal of the result. kinds: name, then an optional note. */
			everyday: {
				where: 'The saving is in paperwork and office work. Personal care, community support and decisions about participants stay with people, so AI frees very little time there. Freed time turns into money only when it avoids overtime, agency shifts or a new hire, or is used for more billable support.',
				what: 'Rostering, progress notes, claims, records, policies, incident paperwork, calls, marketing',
				kinds: { rostering: ['Rostering', 'The rostering software\'s own work is not counted as an AI saving'], notes: ['Progress notes, handovers and reports'], claims: ['NDIS claims and invoicing', 'Bulk claiming is ordinary software, so not an AI saving'], records: ['Participant records and referrals', 'Online forms and reminders are ordinary software'], policies: ['Policies and procedures'], incidents: ['Incident and complaint paperwork', 'Only wording and summaries. People respond, decide and notify'], plans: ['Support plans, agreements and easy-read information', 'Only the writing up'], calls: ['Calls, enquiries and reception'], marketing: ['Website and marketing'] },
				notes: [
					['Progress notes.', 'The evidence is mixed, and we found no controlled study of disability support workers. In a randomised trial of 238 doctors at one US health service, one AI note-taking tool cut the time spent on each note by about 10% more than usual care, and the other made no clear difference. Doctors reported that important mistakes happened occasionally. An evaluation at an English council reported 48% less time writing up social care assessments, but it relied largely on staff reports and mentions no comparison group. This example assumes much less than that.', [['US randomised trial', 'https://pmc.ncbi.nlm.nih.gov/articles/PMC12768499/'], ['English council evaluation', 'https://healthinnovation-kss.com/ai-scribe-reduces-admin-time-by-almost-50-in-adult-social-care-assessments-independent-evaluation/']]],
					['Support workers.', 'They are the largest group here, and nearly all their time is spent with participants. That is why the saving is small for the size of the team. Time freed from notes is only a minute or two a shift, so it is unlikely to become money.', []]
				]
			},
			systems: [sys('core', 'Client management system', 'Support, support coordination, office', 'sensitive', 'none', '', 'Notes finished after the shift, and referrals retyped', 'Draft wording for notes, with the worker checking', 'Ask the vendor which AI features exist and where data is stored'), sys('hr', 'Rostering and payroll software', 'Office, support', 'personal', 'none', '', 'Sick calls handled one by one by phone', 'Standard availability and screening rules first, then suggested cover', 'Switch on the features already paid for'), sys('collab', 'Microsoft 365', 'Everyone', 'sensitive', 'none', '', 'Policies and incident paperwork written from scratch', 'Drafting with human review', 'Privacy check before any participant data is used'), sys('ai', 'ChatGPT (personal accounts)', 'Some support workers', 'sensitive', 'unofficial', '', 'Participant details may have been pasted in', 'One approved tool with clear rules', 'Stop participant data going in, then set rules')],
			cap: { Support: { ev: 'manager', v: { digital: 2, ai: 1, practical: 1, data: 1, critical: 1, redesign: 1, change: 2, oversight: 2 } }, 'Support coordination': { ev: 'manager', v: { digital: 3, ai: 1, practical: 1, data: 2, critical: 2, redesign: 1, change: 2, oversight: 2 } }, Office: { ev: 'manager', v: { digital: 3, ai: 1, practical: 1, data: 2, critical: 1, redesign: 1, change: 2, oversight: 'u' } } },
			/* Same money shares as the training organisation. */
			ai: { tool: 'm365', without: ['Disability support worker'], why: 'Support workers need no licence, because this example assumes the care software already in use includes help with notes. Some products include it on every plan.', calls: 1, help: 4 },
			setup: { by: 'pilot', own: 40, advice: 10 },
			fin: { cashPct: 0, avoidPct: 30, servicePct: 60, margin: 0, other: 0 }
		}
	};
	function sample(kind) {
		var d = SAMPLES[kind] || SAMPLES.ngo;
		var view = S.view;
		S = blank();
		S.view = view; S.org = d.org; S.sample = true; S.profile = Object.assign({}, d.profile); S.bench = { ind: d.industry || '', use: {} };
		S.defaults = Object.assign({}, S.defaults, d.defaults);
		S.depts = JSON.parse(JSON.stringify(d.depts));
		S.ramp = Object.assign({}, d.ramp);
		d.roles.forEach(function (x) { S.roles.push({ id: 'r' + (S.seq++), title: x[0], dept: x[1], code: x[2], status: 'confirmed', fte: x[3], hc: isNum(x[4]) ? x[4] : null, cost: isNum(x[5]) ? x[5] : null, newWork: null, ov: {}, list: { set: {}, ok: true }, osca: { c: SAMPLE_OSCA[x[0]], ok: true } }); });
		S.roles.forEach(function (r) { if (d.lists && d.lists[r.title]) { sampleList(r, d.lists[r.title]); } });
		S.ready.answers = Object.assign({ HR1: 2, HR2: 1 }, d.ready);
		d.systems.forEach(function (s) { S.systems.push(Object.assign({ id: 's' + (S.seq++) }, s)); });
		S.cap.depts = JSON.parse(JSON.stringify(d.cap));
		var once = setupCost(d);
		S.fin = Object.assign({ ongoing: aiCost(d).total, oneOff: once.outside + once.own, training: once.training, advice: once.advice, learning: once.learning }, d.fin);
	}

	/* A sample role whose task list, times or sign-off differ from the starting suggestion. */
	function sampleList(r, x) {
		var put = function (key, share, more, tag) { r.tasks.items[key] = Object.assign({ on: true }, tag ? { tag: tag } : {}, isNum(share) ? { share: share, basis: x.basis, ref: x.ref } : {}, more); };
		r.list.set = Object.assign({}, x.set);
		r.tasks = { items: {}, extra: [] };
		if (x.time) { listTypes(r).forEach(function (type, i) { if (type !== 'off') { put(r.code + ':' + i, x.time[i], { type: type }, (x.tags || {})[i]); } }); }
		(x.own || []).forEach(function (o) { put('own:' + (S.seq++), o[2], { type: o[0], text: o[1] }, o[3]); });
		if (x.newWork) { r.newWork = x.newWork[0]; r.newKind = x.newWork[1]; }
		if (x.sign) { r.sign = { name: x.sign[0], pos: x.sign[1], date: S.baseline_date }; r.sign.sig = signSig(r); }
	}

	/* A new plan in the same view, for when someone starts their own from the sample. */
	function fresh() { var view = S.view; S = blank(); S.view = view; }
	/* Swaps in another plan, such as a saved one. */
	function replace(o) { var view = S.view; S = upgrade(Object.assign(blank(), o)); S.view = view; S.roles = known(S.roles); }

	/* ------------------------------ Examples tab ------------------------------ */
	/*
	 * One finished sample, shown as the same report a person gets for their own
	 * organisation. Read-only: nothing is loaded from or saved to this browser,
	 * so a plan someone has started is never touched.
	 */
	if (gallery) {
		sample(gallery.getAttribute('data-org'));
		var paper = document.createElement('div'), cover = document.createElement('div');
		paper.className = cover.className = 'aiww-rep';
		paper.innerHTML = reportHtml();
		cover.appendChild(paper.querySelector('.r-cover'));
		// Wide tables scroll inside the page on a phone, and each section can be linked to.
		[cover, paper].forEach(function (el) {
			Array.prototype.forEach.call(el.querySelectorAll('table'), function (t) {
				var w = document.createElement('div');
				w.className = 'aiww-ex-scroll' + (t.classList.contains('r-plain') || t.closest('.r-formula') ? ' is-plain' : '');
				t.parentNode.insertBefore(w, t);
				w.appendChild(t);
			});
		});
		var toc = '';
		Array.prototype.forEach.call(paper.querySelectorAll('section'), function (s, i) {
			s.id = 'aiww-ex-s' + (i + 1);
			toc += '<li><a href="#' + s.id + '">' + esc(s.querySelector('h2').lastChild.textContent) + '</a></li>';
		});
		gallery.querySelector('[data-ex=summary]').replaceChildren(cover);
		gallery.querySelector('[data-ex=toc]').innerHTML = toc;
		gallery.querySelector('[data-ex=report]').replaceChildren(paper);
		gallery.addEventListener('click', function (ev) {
			var b = ev.target.closest('[data-ex-do]'), what = b && b.getAttribute('data-ex-do');
			if (what === 'pdf') { report(); } else if (what === 'csv') { exportCsv(); } else if (what === 'json') { exportJson(); }
		});
		Array.prototype.forEach.call(gallery.querySelectorAll('[data-ex-do]'), function (b) { b.hidden = false; });
		// The report is drawn after the page loads, so a link to one of its parts has to be followed again.
		var part = /^#aiww-ex-[a-z0-9]+$/.test(location.hash) && document.querySelector(location.hash);
		if (part) { part.scrollIntoView(); }
		return;
	}

	/* ------------------------------ Events ------------------------------ */
	function refreshLive() {
		var r = document.getElementById('aiww-plan-res'); if (r) { r.innerHTML = results(); labelCells(r); }
		var mo = document.getElementById('aiww-plan-money'); if (mo) { mo.innerHTML = moneyPanel(); labelCells(mo); }
		save();
	}
	root.addEventListener('toggle', function (ev) { var d = ev.target; if (d && d.hasAttribute && d.hasAttribute('data-pdk') && ui.pd && ui.pd.show) { ui.pd.show[d.getAttribute('data-pdk')] = d.open; } if (d && d.hasAttribute && d.hasAttribute('data-step')) { ui.closed[d.getAttribute('data-step')] = !d.open; } }, true);
	root.addEventListener('click', function (ev) {
		var jump = ev.target.closest('.aiww-plan-nav a');
		if (jump) { ev.preventDefault(); goStep(jump.hash.replace('#aiww-step-', '')); return; }
		// "Match them now" leads to the first role that needs an occupation, not to the top of a long step.
		if (ev.target.closest('.aiww-cover[role="note"] button')) { setTimeout(function () { var at = root.querySelector('.aiww-cover[role="status"]'); if (at) { at.scrollIntoView(); } }, 60); }
		var b = ev.target.closest('[data-a]'); if (!b || b.tagName === 'INPUT' || b.tagName === 'FORM' || b.tagName === 'SELECT') { return; }
		var a = b.getAttribute('data-a'), tr = b.closest('[data-row]'), r = tr ? rowById(tr.getAttribute('data-row')) : null;
		var openRow = ui.open ? rowById(ui.open) : null, fs = b.closest('[data-sys]');
		ui.msg = '';
		switch (a) {
			case 'clear': if (!window.confirm('Remove your workforce, systems, ratings, answers and assumptions from this browser?')) { return; } var kept = S.view; S = blank(); S.view = kept; localStorage.removeItem('aiww-planner-import'); localStorage.removeItem(OLD_KEY); ui.scope = 'org'; break;
			case 'import-analysis':
				try { JSON.parse(localStorage.getItem('aiww-planner-import')).forEach(function (x) { S.roles.push({ id: 'r' + (S.seq++), title: x.role, dept: x.team || '', code: x.code && OCC[x.code] ? x.code : null, status: x.code && OCC[x.code] ? (x.picked ? 'confirmed' : 'suggested') : 'unmapped', fte: isNum(x.count) ? x.count : null, fteCheck: true, hc: isNum(x.count) ? x.count : null, cost: null, newWork: null, ov: {} }); }); S.sample = false; ui.msg = 'Workforce analysis brought in. Confirm the occupations and check the FTE figures.'; } catch (e) { ui.msg = 'Could not read the workforce analysis.'; }
				localStorage.removeItem('aiww-planner-import'); break;
			case 'remove': S.roles = S.roles.filter(function (x) { return x !== r; }); if (ui.scope === 'r:' + r.id) { ui.scope = 'org'; } break;
			case 'map': ui.searchFor = r.id; ui.search = ''; ui.open = null; break;
			case 'close-map': ui.searchFor = null; break;
			case 'pick':
				r = r || rowById(ui.searchFor); ui.searchFor = null;
				[r].concat(S.roles.filter(function (x) { return x !== r && !x.code && norm(x.title) === norm(r.title); })).forEach(function (x) {
					x.code = b.getAttribute('data-code'); x.status = 'confirmed'; x.tasks = x.list = x.osca = x.sign = null; delete x.left; clearPay(x);
				});
				render();
				var mb = root.querySelector('[data-row="' + r.id + '"] [data-a="map"]'); if (mb) { mb.focus({ preventScroll: true }); }
				return;
			case 'unmap': r = r || rowById(ui.searchFor); r.code = null; r.status = 'unmapped'; r.left = true; r.tasks = r.list = r.osca = r.sign = null; ui.searchFor = null; clearPay(r); break;
			case 'confirm': r.status = 'confirmed'; break;
			case 'confirm-all': S.roles.forEach(function (x) { if (x.status === 'suggested') { x.status = 'confirmed'; } }); break;
			case 'lists-ok': S.roles.forEach(function (x) { confirmList(x, true); }); break;
			case 'list-yes': case 'list-no': if (openRow) { confirmList(openRow, a === 'list-yes'); } break;
			case 'tasks': ui.open = r.id; ui.searchFor = null; r.tasks = r.tasks || { items: {}, extra: [] }; break;
			case 'close-tasks': ui.open = null; break;
			case 'osca-yes': r.osca = { c: oscaOf(r).c, ok: true }; break;
			case 'own-add': var ow = tr.querySelector('[data-own]'), ot = ow.value.trim().slice(0, 200); if (!ot) { ow.focus(); return; } r.tasks = r.tasks || { items: {}, extra: [] }; r.tasks.items['own:' + (S.seq++)] = { on: true, text: ot, type: 'human' }; break;
			case 'pd-read':
				var pt = tr.querySelector('[data-pd="text"]').value;
				ui.pd = { id: r.id, code: r.code, items: null, text: pt, msg: '' };
				if (pt.trim()) { pdFound(ui.pd, pt); } else { ui.pd.msg = 'Open a file or paste some text first.'; } break;
			case 'pd-match': if (ui.pd && !ui.pd.busy) { pdMatch(ui.pd); } return;
			case 'pd-add': ui.pd.items.push({ text: '', on: true, general: false, like: null, type: 'unknown' }); render(); var nt = root.querySelectorAll('[data-pd="task"]'); if (nt.length) { nt[nt.length - 1].focus(); } return;
			case 'pd-left': ui.pd.items.push({ text: ui.pd.left.splice(Number(b.getAttribute('data-i')), 1)[0], on: true, general: false, like: null, type: 'unknown' }); break;
			case 'pd-use': pdUse(ui.pd, r); break;
			case 'pd-stop': ui.pd = null; break;
			case 'pd-back': var po = JSON.parse(r.pdOld); r.tasks = po[0]; r.list = po[1]; r.sign = null; delete r.pdOld; break;
			case 'own-drop': delete r.tasks.items[b.getAttribute('data-key')]; break;
			case 'sign-yes': var sg = {}; ['name', 'pos'].forEach(function (k) { sg[k] = tr.querySelector('[data-sign="' + k + '"]').value.trim().slice(0, 80); }); if (!sg.name || !sg.pos) { tr.querySelector('[data-sign="' + (sg.name ? 'pos' : 'name') + '"]').focus(); return; } sg.date = new Date().toISOString().slice(0, 10); sg.sig = signSig(r); r.sign = sg; break;
			case 'sign-no': r.sign = null; break;
			case 'sk-off': case 'sk-on': case 'sk-add': case 'sk-yes': case 'sk-no':
				var sk = skillState(r), sn = b.getAttribute('data-n');
				if (a === 'sk-add') {
					var si = tr.querySelector('[data-sk-own]'), sv = si.value.trim().slice(0, 80);
					if (!sv) { si.focus(); return; }
					if (!skillsOf(r).on.some(function (x) { return x.n.toLowerCase() === sv.toLowerCase(); })) { sk.own.push(sv); }
				} else if (a === 'sk-on') { delete sk.off[sn]; } else if (a === 'sk-off') { if (sk.own.indexOf(sn) >= 0) { sk.own.splice(sk.own.indexOf(sn), 1); } else { sk.off[sn] = 1; } }
				sk.ok = a === 'sk-yes'; r.sk = sk; break;
			case 'test-again': var tf = S.tested[b.getAttribute('data-f')]; tf.sig = testSig(b.getAttribute('data-f')); tf.date = new Date().toISOString().slice(0, 10); break;
			case 'clear-tasks': if (openRow && openRow.tasks) { Object.keys(openRow.tasks.items).forEach(function (k) { var i = openRow.tasks.items[k]; i.share = null; delete i.basis; delete i.ref; }); } ui.open = null; break;
			case 'add-occ': if (openRow) { var c = b.getAttribute('data-code'); if (c !== openRow.code && openRow.tasks.extra.indexOf(c) < 0 && openRow.tasks.extra.length < 3) { openRow.tasks.extra.push(c); } } break;
			case 'drop-occ': if (openRow) { var d = b.getAttribute('data-code'); openRow.tasks.extra = openRow.tasks.extra.filter(function (x) { return x !== d; }); Object.keys(openRow.tasks.items).forEach(function (k) { if (k.indexOf(d + ':') === 0) { delete openRow.tasks.items[k]; } }); } break;
			case 'preset': var o = scopeObj(), p = PRESETS[b.getAttribute('data-p')]; ['autoAdopt', 'autoSaving', 'augAdopt', 'augGain'].forEach(function (f) { o[f] = p[f]; if (ui.scope === 'org') { own(f); } }); break;
			case 'reset': delete scopeObj()[b.getAttribute('data-f')]; if (ui.scope === 'org') { S.defaults[b.getAttribute('data-f')] = null; own(b.getAttribute('data-f')); } break;
			case 'reset-scope': var so = scopeObj(); FIELDS.forEach(function (f) { delete so[f]; }); break;
			case 'sys-add': S.systems.push({ id: 's' + (S.seq++), cat: ui.sysCat || 'finance', name: '', usedBy: '', sens: '', ai: '', integ: '', constraint: '', opportunity: '', next: '' }); break;
			case 'sys-remove': if (fs) { var sid = fs.getAttribute('data-sys'); S.systems = S.systems.filter(function (x) { return x.id !== sid; }); } break;
			case 'apply-timing': var st = suggestedTiming(readinessState()); S.ramp = { start: st.start, years: st.years }; own('start'); own('years'); ui.msg = 'Deployment timing set from the readiness suggestion. You can change it in step 6.'; break;
			case 'go': goStep(b.getAttribute('data-step-to')); return;
			case 'report': if (canReport()) { report(); } return;
			case 'export-json': exportJson(); return;
			case 'export-csv': if (canReport()) { loadTasks(roleCodes(), exportCsv); } return;
			default: return;
		}
		render();
	});
	root.addEventListener('submit', function (ev) {
		var f = ev.target;
		if (f.getAttribute('data-a') !== 'add') { return; }
		ev.preventDefault();
		var el = f.elements, title = el.title.value.trim(), fte = parseNum(el.fte.value), hc = el.hc ? parseNum(el.hc.value) : null;
		if (!title || !isNum(fte) || fte < 0) { return; }
		var code = exact(title);
		var row = { id: 'r' + (S.seq++), title: title.slice(0, 150), dept: el.dept.value.trim().slice(0, 80), code: code, status: code ? 'suggested' : 'unmapped', fte: fte, hc: isNum(hc) && hc >= 0 ? hc : null, cost: null, newWork: null, ov: {} };
		S.roles.push(row);
		S.sample = false;
		if (S.view !== 'form') {
			// In the interview a known title needs no search; the match is shown on the role and confirmed with the team.
			ui.searchFor = code ? null : row.id; ui.search = ''; ui.msg = '';
			render();
			var next = root.querySelector(code ? '[data-a="add"] [name="title"]' : '[data-a="search"]'); if (next) { next.focus(); }
			return;
		}
		ui.searchFor = row.id; ui.search = ''; ui.msg = code ? 'Check the suggested occupation, or pick another.' : 'Pick the occupation that fits, or keep it unmapped.';
		render();
		var s = root.querySelector('[data-a="search"]'); if (s) { s.focus(); }
	});
	root.addEventListener('input', function (ev) {
		var t = ev.target;
		if (t.hasAttribute('data-s') || t.hasAttribute('data-n')) {
			var f = t.getAttribute('data-s') || t.getAttribute('data-n'), v = parseNum(t.value);
			if (!isNum(v)) { return; }
			v = f === 'growth' ? Math.max(-100, v) : Math.max(MINV[f], Math.min(MAXV[f], v));
			scopeObj()[f] = v;
			if (ui.scope === 'org') { own(f); }
			var pair = root.querySelector(t.hasAttribute('data-s') ? '[data-n="' + f + '"]' : '[data-s="' + f + '"]');
			if (pair) { pair.value = v; pair.classList.remove('is-unset'); }
			t.classList.remove('is-unset');
			refreshLive();
		} else if (t.hasAttribute('data-fin')) {
			var fv = parseNum(t.value);
			S.fin[t.getAttribute('data-fin')] = isNum(fv) ? fv : null;
			delete S.iv.ai['fin:' + t.getAttribute('data-fin')];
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
			if (t.files[0].size > 10485760) { ui.msg = 'That file is larger than 10 MB. Remove the columns you don\'t need.'; render(); return; }
			if (/\.xlsx?$/i.test(t.files[0].name)) { ui.msg = 'That is an Excel file. Open it, choose Save as, and pick CSV.'; render(); return; }
			t.files[0].text().then(function (x) { importCsv(x); render(); }, function () { ui.msg = 'That file could not be read.'; render(); });
			return;
		}
		if (t.getAttribute('data-a') === 'import-json' && t.files[0]) {
			t.files[0].text().then(function (x) {
				try {
					var d = JSON.parse(x), inp = d.inputs || d;
					if (!inp.roles || !Array.isArray(inp.roles)) { throw new Error(); }
					var v1 = !inp.ready || !inp.fin || (d.model_version && /capacity-v1/.test(d.model_version)) || inp.model === 'capacity-v1';
					var view = S.view;
					S = v1 ? fromV1(inp) : upgrade(Object.assign(blank(), inp));
					S.view = view; S.iv.at = S.roles.length ? 'results' : 'home';
					S.acct = null; S.roles = known(S.roles);
					ui.msg = v1 ? 'Saved inputs from model capacity-v1 opened: the workforce was kept and the assumptions need setting for ' + boot.model + '.' : 'Saved inputs opened' + (d.model_version && d.model_version !== boot.model ? ' (made with model ' + d.model_version + ', now ' + boot.model + ')' : '') + '.';
				} catch (e) { ui.msg = 'That file is not a planner export.'; }
				render();
			});
			return;
		}
		if (t.hasAttribute('data-q')) { var q = t.getAttribute('data-q'); delete S.iv.ai[q]; if (t.value === '') { delete S.ready.answers[q]; } else { S.ready.answers[q] = t.value === 'u' ? 'u' : Number(t.value); } if (S.ready.evidence[q] === 'assumed') { delete S.ready.evidence[q]; } render(); return; }
		if (t.hasAttribute('data-qe')) { S.ready.evidence[t.getAttribute('data-qe')] = t.value; render(); return; }
		if (t.hasAttribute('data-ct')) { S.cap.targets[t.getAttribute('data-ct')] = Number(t.value); render(); return; }
		if (t.hasAttribute('data-cd')) {
			var dn = t.getAttribute('data-cd'), cc = t.getAttribute('data-cc');
			S.cap.depts[dn] = S.cap.depts[dn] || { v: {}, ev: '' };
			if (S.cap.depts[dn].ev === 'assumed') { S.cap.depts[dn].ev = ''; }
			if (cc === '_ev') { S.cap.depts[dn].ev = t.value; } else if (t.value === '') { delete S.cap.depts[dn].v[cc]; } else { S.cap.depts[dn].v[cc] = t.value === 'u' ? 'u' : Number(t.value); }
			render(); return;
		}
		if (t.hasAttribute('data-y')) { var fs = t.closest('[data-sys]'), sid = fs.getAttribute('data-sys'); S.systems.forEach(function (s) { if (s.id === sid) { s[t.getAttribute('data-y')] = t.value.slice(0, 200); } }); render(); return; }
		if (t.hasAttribute('data-fin')) { render(); return; }
		if (t.hasAttribute('data-bench')) {
			var bw = t.getAttribute('data-bench'), bid = t.id;
			if (bw === 'ind') { S.bench.ind = t.value; } else if (bw === 'size') { S.profile.size = t.value; } else { S.bench.use[t.value] = t.checked; }
			render();
			if (document.getElementById(bid)) { document.getElementById(bid).focus({ preventScroll: true }); }
			return;
		}
		if (t.hasAttribute('data-p')) { S.profile[t.getAttribute('data-p')] = t.value.slice(0, 80); save(); return; }
		if (t.hasAttribute('data-r')) { own(t.getAttribute('data-r')); S.ramp[t.getAttribute('data-r')] = t.value === '' ? null : Number(t.value); render(); return; }
		if (t.getAttribute('data-a') === 'sys-cat') { ui.sysCat = t.value; return; }
		if (t.getAttribute('data-a') === 'ack') { ui.ack = t.checked; render(); return; }
		if (t.getAttribute('data-a') === 'scope') { ui.scope = t.value; render(); return; }
		if (t.hasAttribute('data-s') || t.hasAttribute('data-n')) { render(); return; }
		if (k) { own(k); S[k] = k === 'horizon' ? Number(t.value) : t.value.slice(0, 120); render(); return; }
		if (t.hasAttribute('data-test')) {
			var tn = t.getAttribute('data-test'), tv = S.tested[tn] = S.tested[tn] || {};
			tv[t.getAttribute('data-tk')] = t.value.trim().slice(0, 200);
			if (t.getAttribute('data-tk') === 'st') { if (t.value === 'none') { delete S.tested[tn]; } else { tv.sig = testSig(tn); tv.date = new Date().toISOString().slice(0, 10); } }
			render(); return;
		}
		if (tr && t.hasAttribute('data-pd')) {
			var pw = t.getAttribute('data-pd'), pr = rowById(tr.getAttribute('data-row')), px = ui.pd && ui.pd.items && ui.pd.items[Number(t.getAttribute('data-i'))];
			if (pw === 'text') { ui.pd = { id: pr.id, code: pr.code, items: null, text: t.value, msg: '' }; return; }
			if (pw === 'file') {
				if (!t.files || !t.files[0]) { return; }
				var pd = ui.pd = { id: pr.id, code: pr.code, items: null, text: '', msg: '', busy: true };
				window.aiwwPD.read(t.files[0], boot.pdfUrl).then(function (x) { pdFound(pd, x); }, function (e) { pd.busy = false; pd.msg = e && e.say || 'That file could not be read. Please paste the text.'; }).then(function () { if (ui.pd === pd) { pdDraw(); } });
				render(); return;
			}
			if (pw === 'keep') { ui.pd.keep[t.getAttribute('data-i')] = t.checked; return; }
			if (!px) { return; }
			if (pw === 'on') { px.on = t.checked; } else if (pw === 'task') { px.text = t.value.replace(/\s+/g, ' ').trim().slice(0, 200); if (!px.text) { px.on = false; } }
			else if (pw === 'type') { px.type = t.value; } else if (pw === 'like') { if (t.value) { pdLink(ui.pd, px, Number(t.value.slice(1))); } else { px.like = null; px.type = 'unknown'; } }
			render(); return;
		}
		if (tr && t.hasAttribute('data-osca')) {
			var oc = t.value.replace(/\D/g, ''), or = rowById(tr.getAttribute('data-row'));
			if (t.getAttribute('data-osca') === 'code' && !OSCA.occ[oc]) { t.setCustomValidity('No OSCA occupation has that code.'); t.reportValidity(); t.setCustomValidity(''); return; }
			or.osca = oc ? { c: oc, ok: false } : null; render(); return;
		}
		if (tr && t.hasAttribute('data-time')) {
			var tw = rowById(tr.getAttribute('data-row')), tkey = t.getAttribute('data-time'), what = t.getAttribute('data-tf'), ti, own_i;
			tw.tasks = tw.tasks || { items: {}, extra: [] };
			ti = tw.tasks.items[tkey] = tw.tasks.items[tkey] || {};
			if (what === 'share') { own_i = parseNum(t.value); ti.share = isNum(own_i) ? Math.max(0, Math.min(100, own_i)) : null; if (isNum(ti.share)) { ti.on = true; if (!ti.type) { ti.type = tkey.indexOf(tw.code + ':') === 0 ? listTypes(tw)[Number(tkey.split(':')[1])] : 'unknown'; } } }
			else if (what === 'text' && !t.value.trim()) { render(); return; } // An emptied task keeps its wording; Remove takes it away.
			else { ti[what] = t.value.replace(/\s+/g, ' ').trim().slice(0, 200); }
			render(); return;
		}
		if (tr && t.hasAttribute('data-f')) {
			var r = rowById(tr.getAttribute('data-row')), f = t.getAttribute('data-f');
			if (f === 'title' && r.look) { delete r.look; if (r.payFrom) { avgPay(r); } }
			if (f === 'newKind') { r.newKind = NEWKIND[t.value] ? t.value : ''; } else if (f === 'title' || f === 'dept') { r[f] = t.value.trim().slice(0, f === 'title' ? 150 : 80); } else { var v = parseNum(t.value); r[f] = isNum(v) && v >= 0 ? v : null; if (f === 'fte') { r.fteCheck = false; } if (f === 'cost') { r.payFrom = ''; r.costEst = false; r.pay = null; r.costOff = r.cost === null; } }
			render(); return;
		}
		var task = t.closest('[data-task]');
		if (task && ui.open) {
			var row = rowById(ui.open), key = task.getAttribute('data-task'), it = row.tasks.items[key] = row.tasks.items[key] || {};
			var w = t.getAttribute('data-t'); if (!w) { return; }
			if (w === 'share') { var sv = parseNum(t.value); it.share = isNum(sv) ? Math.max(0, Math.min(100, sv)) : null; if (isNum(it.share)) { it.on = true; if (!it.type) { it.type = t.closest('tr').querySelector('[data-t="type"]').value; } } } else if (w === 'type') { it.type = t.value; if (t.value) { it.on = true; } } else { it[w] = t.checked; if (t.checked && !it.type) { it.type = t.closest('tr').querySelector('[data-t="type"]').value; } }
			if (key.indexOf(row.code + ':') === 0) { setListTask(row, Number(key.split(':')[1]), it.on ? it.type : 'off'); }
			render();
		}
	});

	// Links to a step of the full form, such as the readiness assessment, open the form.
	function hashStep() { var m = /^#aiww-step-([a-z]+)$/.exec(location.hash); return m && STEPS.some(function (s) { return s[0] === m[1]; }) ? m[1] : ''; }
	if (hashStep()) { S.view = 'form'; ui.closed[hashStep()] = false; }
	window.addEventListener('hashchange', function () { if (hashStep() && S.view !== 'form') { S.view = 'form'; render(); goStep(hashStep()); } });
	if (typeof window.aiwwInterview === 'function' && boot.interview && boot.interview.questions) {
		interview = window.aiwwInterview({
			root: root, boot: boot, iv: boot.interview, engine: engine, ui: ui, OCC: OCC,
			state: function () { return S; }, render: render, save: save, compute: compute, yearly: yearly, benchmarkHtml: benchmarkHtml, compareHtml: compareHtml, warnings: warnings, HR: HR, readiness: readinessState, roadmap: roadmap, canReport: canReport, reportOffer: reportOffer, depts: depts, own: own, estimated: estimated,
			listTypes: listTypes, listMix: listMix, listOk: listOk, setListTask: setListTask, confirmList: confirmList, listNote: listNote, tasksOf: function (r) { return taskCache[r.code]; }, loadTasks: function (then) { loadTasks(roleCodes(), then); }, outlook: outlook, outlookHtml: outlookHtml, skillsHtml: skillsHtml, skillsNote: skillsNote, outlookWhy: outlookWhy, returnHeld: returnHeld, heldText: heldText,
			oscaHtml: oscaHtml, oscaOk: oscaOk, signOk: signOk, signHtml: signHtml, timeInputs: timeInputs, timeTotal: timeTotal, ownHtml: ownHtml, ownAdd: ownAdd, pdHtml: pdHtml, pdOpen: function (r) { return !!(ui.pd && ui.pd.id === r.id && ui.pd.items); }, testHtml: testHtml, testLevel: testLevel, MINV: MINV,
			mapper: mapper, quickPick: quickPick, coverNote: coverNote, todoNote: todoNote, fresh: fresh, replace: replace, OLD_KEY: OLD_KEY, roi: roi, roiVal: roiVal, setRoi: setRoi, setPay: setPay, setCasual: setCasual, payOf: payOf, payEst: payEst, payNote: payNote, payFound: payFound, payGuess: payGuess, foundPay: foundPay, usePay: usePay, lookedUp: lookedUp, fillPay: fillPay, exact: exact, samples: SAMPLES, sysFlags: sysFlags, caveat: caveat, goStep: goStep, opts: opts,
			esc: esc, num: num, hours: hours, isNum: isNum, parseNum: parseNum, money: money, weekHours: WEEK_HOURS,
			FIELDS: FIELDS, QUESTIONS: QUESTIONS, DOMAINS: DOMAINS, EVIDENCE: EVIDENCE, CAPS: CAPS, CAP_EVIDENCE: CAP_EVIDENCE, SYS_CATS: SYS_CATS, SENS: SENS, AIUSE: AIUSE, INTEG: INTEG, FIN: FIN
		});
	}
	render();
	if (hashStep()) { goStep(hashStep()); }
}());
