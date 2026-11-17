const puppeteer = require('puppeteer-core');
const base = process.env.BASE || 'http://localhost:8069';
(async () => {
  const b = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', args: ['--no-sandbox'] });
  const p = await b.newPage(); await p.setViewport({ width: 1440, height: 1200 });
  const errs = []; p.on('pageerror', e => errs.push(e.message));
  p.on('console', m => { if (m.type() === 'error' && !/favicon|404|NAME_NOT|TUNNEL/.test(m.text())) errs.push('console ' + m.text()); });
  await p.setCookie({ name: 'force_rtl', value: '1', domain: 'localhost' });
  await p.goto(base + '/wp-login.php', { waitUntil: 'networkidle0' });
  await p.type('#user_login', 'admin'); await p.type('#user_pass', 'password123');
  await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('#wp-submit')]);
  const sleep = (ms) => new Promise(r => setTimeout(r, ms));
  const axe = require('fs').readFileSync(require.resolve('axe-core/axe.min.js'), 'utf8');
  const routes = ['#/tasks', '#/', '#/progress', '#/decisions', '#/broken', '#/audit', '#/orphans', '#/images', '#/refresh', '#/taxonomies', '#/visibility', '#/inventory', '#/links', '#/topics', '#/clusters', '#/changes', '#/redirects', '#/notfound', '#/gsc', '#/cm-import', '#/auto', '#/profile', '#/wizard', '#/export', '#/activity', '#/settings', '#/support', '#/welcome', '#/license'];
  const totals = {}; const cc = {};
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress#/tasks', { waitUntil: 'networkidle0' }); await sleep(1500);
  await p.evaluate(axe);
  for (const r of routes) {
    await p.evaluate((h) => { window.location.hash = h; }, r); await sleep(1800);
    const res = await p.evaluate(async () => (await window.axe.run(document.querySelector('#paydarpress-app'), { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] } })).violations.map(v => ({ id: v.id, impact: v.impact, n: v.nodes.length, help: v.help, sample: v.nodes.slice(0, 2).map(n => n.target.join(' ') + ' :: ' + n.html.slice(0, 120)), cc: v.id === 'color-contrast' ? v.nodes.map(n => { const d = (n.any[0] || {}).data || {}; const cls = (n.html.match(/class="([^"]*)"/) || [, n.html.slice(0, 30)])[1].split(' ').filter(c => /^pp-|is-|components-/.test(c)).slice(0, 2).join('.'); return `${cls} ${d.fgColor}/${d.bgColor} ${d.contrastRatio}`; }) : [], lab: v.id !== 'color-contrast' ? v.nodes.map(n => n.html.slice(0, 160)) : [] })));
    if (process.env.CC) for (const v of res) { for (const c of v.cc) cc[c] = (cc[c] || 0) + 1; for (const l of v.lab) console.log(r, v.id, l); }
    for (const v of res) { totals[v.id] = totals[v.id] || { impact: v.impact, help: v.help, n: 0, pages: [], sample: v.sample }; totals[v.id].n += v.n; totals[v.id].pages.push(r); }
  }
  for (const [id, t] of Object.entries(totals).sort((a, b) => b[1].n - a[1].n)) console.log(`${id} [${t.impact}] x${t.n} on ${t.pages.length} pages — ${t.help}\n   ${t.sample.join('\n   ')}`);
  if (process.env.CC) console.log(Object.entries(cc).sort((a, b) => b[1] - a[1]).map(([k, v]) => v + ' ' + k).join('\n'));
  console.log(errs.length ? errs.join('\n') : 'no JS errors');
  await b.close();
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
