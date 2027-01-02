/*
 * Staff lists read in the browser (aiww-roster.js) and the industry comparison
 * (aiww-compare.js, data/industry-benchmarks.json). Run: node tests/roster.js
 */
const fs = require('fs'), path = require('path'), P = path.join(__dirname, '../plugin/ai-workwatch/');
const R = require(P + 'assets/aiww-roster.js'), make = require(P + 'assets/aiww-compare.js');
const B = JSON.parse(fs.readFileSync(P + 'data/industry-benchmarks.json', 'utf8')), G = JSON.parse(fs.readFileSync(P + 'data/payroll-guides.json', 'utf8'));
let bad = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) { bad++; } };
const T = '2026-12-24';

// Employment Hero Payroll: one row per person, "Title" (Mr, Ms) before "JobTitle", private columns, a leaver.
const kp = 'EmployeeId,TaxFileNumber,Title,Firstname,Surname,DateOfBirth,StartDate,EndDate,JobTitle,PrimaryLocation,HoursPerWeek,BankAccount1_BSB\n'
	+ '1,111111111,Ms,Ana,Quill,01/02/1990,01/02/2020,,Payroll officer,Head office,38,062000\n2,222222222,Mr,Bo,Quill,01/02/1991,01/02/2020,,Payroll officer,Head office,19,062000\n'
	+ '3,333333333,Mr,Cy,Quill,01/02/1992,01/02/2020,30/06/2026,Payroll officer,Head office,38,062000\n4,444444444,Dr,Di,Quill,01/02/1993,01/02/2020,30/06/2027,Accountant,Head office,40,062000\n5,555555555,Dr,Ed,Quill,01/02/1993,01/02/2020,,,Head office,40,062000\n';
let x = R.read(kp, T);
ok(!x.error && x.people && x.rows.length === 2 && x.rows[0].title === 'Payroll officer' && x.rows[0].hc === 2 && x.rows[0].fte === 1.5, 'a payroll export is added up by role: 38 and 19 hours make 1.5 FTE');
ok(x.left === 1 && x.rows[1].hc === 1 && x.rows[1].fte === 1, 'someone who has finished is left out, a future end date is kept, and 40 hours is one FTE');
ok(x.blank === 1 && /no job title/.test(R.told(x)), 'a person with no job title is left out and reported');
ok(!/Quill|Ana|\d{9}|062000|1990/.test(JSON.stringify(x) + R.slim(x) + R.told(x)), 'no name, tax file number, bank detail or birth date is kept');
ok(R.slim(x) === 'role,headcount,team,anzsco,osca\nPayroll officer,2,Head office,,\nAccountant,1,Head office,,', 'the workforce analysis is sent only role, headcount, team and codes');

x = R.read('Name,Job title,Team\nA,Cook,Kitchen\nB,Cook,Kitchen\nC,Waiter,Floor', T);
ok(x.assumed && x.rows[0].fte === 2 && x.rows[0].check, 'with no hours, each person counts as full time and is marked to check');
x = R.read('Name,Job title,Hours per week\nA,Cook,38\nB,Cook,\nC,Waiter,76', T);
ok(x.noHours === 2 && x.rows[0].fte === null && x.rows[0].hc === 2 && x.rows[1].fte === null, 'a role with missing or fortnightly-looking hours gets no FTE rather than a low one');

// Reports with a heading block, Excel's tabs, semicolons, commas inside quotes.
x = R.read('Example Pty Ltd\nEmployee Remuneration\nAs at 24 December 2026\n\nEmployee,Classification,Hours per week\nA,"Manager, payroll",38\nTotal,,38\n', T);
ok(!x.error && x.rows.length === 1 && x.rows[0].title === 'Manager, payroll', 'the heading row is found under a report title, and a total line is not a person');
ok(R.read('Job title\tTeam\tFTE\nChef, senior\tKitchen\t0.8', T).rows[0].title === 'Chef, senior', 'a comma inside a tab-separated file does not split a title');

// Role lists behave as before.
x = R.read('\ufeffrole,department,fte,headcount,anzsco_code,osca_code,annual_cost_per_fte\nCustomer service officer,Service centre,12.5,14,5411,551131,\nAccountant,Finance,3,3,,,"$90,000"\n', T);
ok(!x.people && x.rows.length === 2 && x.rows[0].fte === 12.5 && x.rows[0].hc === 14 && x.rows[0].code === '5411' && x.rows[0].osca === '551131' && x.rows[1].cost === 90000, 'the example CSV reads as a list of roles');
x = R.read('role,fte\nNurse,3\nCook,1', T);
ok(!x.people && x.rows[0].fte === 3 && x.rows[0].hc === null, 'roles with FTE and no headcount are not treated as people');
x = R.read('role,headcount,team\nSupport worker,3,Care\nHR lead,,HR\n', T);
ok(x.assumed && x.rows[0].fte === 3 && x.rows[0].check && x.rows[1].fte === null, 'a headcount with no FTE column counts each person as full time, to check');
x = R.read('role\nNurse\nCook', T);
ok(!x.people && x.rows[0].fte === null, 'a bare list of roles leaves the FTE to fill in');

// Files that would mislead.
ok(R.read('First Name,Last Name,Role,Stress Profile,Deputy ID,Classification\nA,B,Employee,x,1,Level 2', T).error === 'deputy', 'Deputy\'s access level is not taken as a job');
ok(R.read('Title,Surname,Hours per week\nMr,A,38\nMs,B,38', T).error === 'title', 'Mr and Ms are not job titles');
x = R.read('Employee,Email\nA,b@c.d', T); ok(x.error === 'title' && x.person && /Add a column headed/.test(R.problem(x)), 'a staff list with no job titles says what to add');
ok(R.read('', T).error === 'empty' && R.read('role,fte\n', T).error === 'norows', 'empty files are explained');

// Guides.
ok(G.checked && G.systems.length >= 8 && G.systems.every(s => s.steps.length && s.keep && s.note && s.sources.every(u => /^https:\/\//.test(u[1]))), 'every guide has steps, what to keep, limits and https sources');
ok(G.systems.filter(s => !s.sources.length).length === 1, 'only the "any other system" guide has no vendor source');

// Benchmarks: shape, and figures checked by hand against ABS data cube 6, tables 2, 4 and 5.
const all = [B.all].concat(Object.values(B.size), Object.values(B.industry));
ok(Object.keys(B.industry).length === 17 && all.every(r => r.use.length === B.items.length && r.held.length === B.factors.length && r.use.concat(r.held).every(v => v >= 0 && v <= 100)), '17 industries and four sizes, every figure present');
ok(B.all.use[0] === 12.1 && B.industry['Information Media and Telecommunications'].use[0] === 38.1 && B.industry['Health Care and Social Assistance'].use[0] === 17.4 && B.size.medium.use[0] === 22.3 && B.industry['Health Care and Social Assistance'].use[5] === 11.6 && B.industry.Mining.held[3] === 14, 'figures match the ABS tables');
const C = make(B, s => String(s)), H = 'Health Care and Social Assistance';
let h = C.html(H, 'medium', { ai: true });
ok(/<strong>17%<\/strong> of employing businesses in health care and social assistance/.test(h) && /20–199 people it was 22%/.test(h) && /enough staff skills \(23%\)/.test(h) && /can't be compared with your readiness score/.test(h), 'the card gives the industry, the size, the limits and the warning');
h = C.html('Education and Training', '', {});
ok(/There is no figure for your industry/.test(h) && !/Your industry<\/th>/.test(h) && /12%/.test(h), 'education has no ABS figure and the card says so');
ok(!/<table/.test(C.html('', '', {})) && C.report('', '', {}, () => 'T') === '', 'nothing is compared until an industry or size is chosen');
h = C.report(H, 'medium', {}, (c, r) => c.join('|') + r.map(x => x.join('|')).join()); ok(!/This organisation/.test(h), 'an unticked list is not reported as "not used"');

console.log(bad ? bad + ' failed' : 'All passed'); process.exit(bad ? 1 : 0);
