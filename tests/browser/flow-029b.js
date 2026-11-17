const puppeteer = require('puppeteer-core');
(async () => {
  const b = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', args: ['--no-sandbox'] });
  const errs = [];
  const login = async (base) => {
    const p = await b.newPage(); await p.setViewport({ width: 1440, height: 1100 });
    p.on('pageerror', e => errs.push(base + ' ' + e.message));
    p.on('console', m => { if (m.type() === 'error' && !/favicon|404|NAME_NOT|TUNNEL/.test(m.text())) errs.push('console ' + m.text()); });
    await p.setCookie({ name: 'force_rtl', value: '1', domain: 'localhost' });
    await p.goto(base + '/wp-login.php', { waitUntil: 'networkidle0' });
    await p.type('#user_login', 'admin'); await p.type('#user_pass', 'password123');
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('#wp-submit')]);
    return p;
  };
  const sleep = (ms) => new Promise(r => setTimeout(r, ms));
  // Key pages on the shop
  let p = await login('http://localhost:8072');
  await p.goto('http://localhost:8072/wp-admin/admin.php?page=paydarpress#/profile', { waitUntil: 'networkidle0' }); await sleep(2500);
  const fs = await p.evaluateHandle(() => [...document.querySelectorAll('fieldset.pp-repeater')].find(f => /صفحات کلیدی/.test(f.querySelector('legend')?.textContent || '')));
  if (!fs.asElement()) { console.log('no key pages fieldset; legends:', await p.$$eval('legend', l => l.map(x => x.textContent).join(' | '))); }
  else {
    console.log('cands:', await p.evaluate(f => [...f.querySelectorAll('.pp-keypage-cand')].map(c => c.innerText.replace(/\s+/g, ' ')).slice(0, 2).join(' || '), fs));
    await p.evaluate(f => { const b = [...f.querySelectorAll('.pp-keypage-cand button')].find(x => /بله/.test(x.textContent)); b && b.click(); }, fs); await sleep(500);
    console.log('items:', await p.evaluate(f => [...f.querySelectorAll('.pp-repeater__item')].map(c => c.innerText.replace(/\s+/g, ' ').slice(0, 260)).join(' || '), fs));
    await (await fs.asElement()).screenshot({ path: 'shots/p029-keypages.png' });
  }
  await p.close();
  // Tasks and changes on site69
  p = await login('http://localhost:8069');
  await p.goto('http://localhost:8069/wp-admin/admin.php?page=paydarpress#/tasks', { waitUntil: 'networkidle0' }); await sleep(2000);
  console.log('task details:', await p.$$eval('.pp-task__details', e => e.slice(0, 2).map(x => x.innerText.replace(/\s+/g, ' ')).join(' || ')));
  console.log('view links:', await p.$$eval('.pp-task__view', e => e.slice(0, 4).map(x => x.textContent).join(' | ')));
  await p.screenshot({ path: 'shots/p029-tasks.png', clip: { x: 0, y: 0, width: 1440, height: 1100 } });
  await p.goto('http://localhost:8069/wp-admin/admin.php?page=paydarpress#/changes', { waitUntil: 'networkidle0' }); await sleep(2000);
  console.log('changes summary:', await p.$eval('.pp-changes__summary', e => e.innerText).catch(() => 'none'));
  console.log('changes rows:', await p.$$eval('.pp-changes tbody tr', e => e.slice(0, 2).map(x => x.innerText.replace(/\s+/g, ' ').slice(0, 300)).join(' || ')));
  await p.screenshot({ path: 'shots/p029-changes.png', clip: { x: 0, y: 0, width: 1440, height: 1000 } });
  console.log(errs.length ? errs.join('\n') : 'no JS errors');
  await b.close();
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
