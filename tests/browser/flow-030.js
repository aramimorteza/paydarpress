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
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress#/tasks', { waitUntil: 'networkidle0' }); await sleep(2500);
  console.log('cards:', await p.$$eval('.pp-task', e => e.length), 'heights:', await p.$$eval('.pp-task', e => e.slice(0, 4).map(x => Math.round(x.getBoundingClientRect().height)).join(',')));
  console.log('broken card:', await p.$$eval('.pp-task', e => (e.find(x => x.querySelector('.pp-broken-list')) || { innerText: 'none' }).innerText.replace(/\s+/g, ' ').slice(0, 300)));
  console.log('title icon:', await p.$eval('.pp-page__icon', e => e.className).catch(() => 'none'));
  await p.screenshot({ path: 'shots/p0291-tasks.png' });
  const fix = await p.evaluateHandle(() => { const c = [...document.querySelectorAll('.pp-task')].find(x => x.querySelector('.pp-broken__actions button')); return c && c.querySelector('.pp-broken__actions button'); });
  if (fix.asElement()) { await fix.asElement().click(); await sleep(2500); console.log('after fix:', await p.$eval('.pp-broken.is-done, .pp-broken .pp-missing', e => e.innerText.replace(/\s+/g, ' ').slice(0, 200)).catch(() => 'no result')); }
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress#/broken', { waitUntil: 'networkidle0' }); await sleep(2000);
  console.log('broken page:', await p.$$eval('.pp-card__title, .pp-broken__head strong', e => e.map(x => x.textContent.trim()).join(' | ')));
  await p.screenshot({ path: 'shots/p0291-broken.png', fullPage: true });
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress#/settings?tab=links', { waitUntil: 'networkidle0' }); await sleep(1500);
  console.log('settings links:', await p.evaluate(() => document.querySelector('.pp-page__content').innerText.replace(/\s+/g, ' ').slice(0, 250)));
  console.log(errs.length ? errs.join('\n') : 'no JS errors');
  await b.close();
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
