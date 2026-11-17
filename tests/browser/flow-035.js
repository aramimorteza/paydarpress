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
  await p.goto(base + '/wp-admin/index.php', { waitUntil: 'networkidle0' });
  const notice = await p.evaluate(() => { const n = [...document.querySelectorAll('.notice')].find(x => /فایل اصلی PNG/.test(x.innerText)); return n ? n.innerText.slice(0, 80) : 'none'; });
  console.log('notice:', notice);
  if (notice !== 'none') {
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.evaluate(() => [...document.querySelectorAll('.notice a')].find(a => a.textContent.trim() === 'متوجه شدم').click())]);
    console.log('after dismiss:', await p.evaluate(() => [...document.querySelectorAll('.notice')].some(x => /فایل اصلی PNG/.test(x.innerText))));
  }
  for (const r of ['#/images', '#/gsc', '#/changes', '#/settings?tab=images']) {
    await p.goto(base + '/wp-admin/admin.php?page=paydarpress' + r, { waitUntil: 'networkidle0' }); await sleep(2000);
    console.log(r, await p.evaluate(() => document.querySelector('.pp-page__content').innerText.replace(/\s+/g, ' ').slice(0, 220)));
  }
  console.log(errs.length ? errs.join('\n') : 'no JS errors');
  await b.close();
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
