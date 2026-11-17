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
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress#/progress?section=articles', { waitUntil: 'networkidle0' }); await sleep(3000);
  console.log('scrolled:', await p.evaluate(() => Math.round(document.getElementById('articles').getBoundingClientRect().top)));
  console.log('articles:', await p.$eval('#articles', e => e.innerText.replace(/\s+/g, ' ').slice(0, 600)));
  await p.screenshot({ path: 'shots/p0293-articles.png', fullPage: true });
  const mergeBtn = await p.evaluateHandle(() => [...document.querySelectorAll('#articles button')].find(b => b.textContent.trim() === 'ادغام در مقاله ماندنی'));
  if (mergeBtn.asElement()) { await mergeBtn.asElement().click(); await sleep(800); console.log('merge modal:', await p.$eval('.pp-modal', e => e.innerText.replace(/\s+/g, ' ').slice(0, 250))); await p.keyboard.press('Escape'); await sleep(500); }
  const before = await p.$$eval('#articles .pp-compete li', e => e.length);
  const apart = await p.evaluateHandle(() => [...document.querySelectorAll('#articles button')].find(b => b.textContent.trim() === 'هر دو بمانند'));
  if (apart.asElement()) { await apart.asElement().click(); await sleep(2500); console.log('apart:', before, '->', await p.$$eval('#articles .pp-compete li', e => e.length)); }
  console.log('links:', await p.$eval('#links', e => e.innerText.replace(/\s+/g, ' ').slice(0, 500)));
  const disc = await p.evaluateHandle(() => [...document.querySelectorAll('#links button')].find(b => b.textContent.trim() === 'کشف لینک تازه'));
  if (disc.asElement()) { await disc.asElement().click(); await sleep(4000); console.log('discover:', await p.$eval('#links .components-notice', e => e.innerText.replace(/\s+/g, ' ')).catch(() => 'no notice')); }
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress#/tasks', { waitUntil: 'networkidle0' }); await sleep(2500);
  console.log('tasks:', await p.$$eval('.pp-task', e => e.map(x => x.innerText.split('\n')[0]).filter(t => /رقابت|کشف|بازنویسی/.test(t)).join(' | ')));
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress#/settings?tab=improve', { waitUntil: 'networkidle0' }); await sleep(1500);
  console.log('setting:', await p.evaluate(() => /هدف لینک ورودی هر مقاله/.test(document.body.innerText) && /پیش‌فرض: ۳/.test(document.body.innerText)));
  console.log(errs.length ? errs.join('\n') : 'no JS errors');
  await b.close();
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
