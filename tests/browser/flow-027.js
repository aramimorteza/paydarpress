const puppeteer = require('puppeteer-core');
const base = process.env.BASE || 'http://localhost:8069';
const tag = process.env.TAG || 'p027';
(async () => {
  const b = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', args: ['--no-sandbox'] });
  const p = await b.newPage(); p.setDefaultNavigationTimeout(120000); await p.setViewport({ width: 1440, height: 1000 });
  const errs = []; p.on('pageerror', e => errs.push('pageerror ' + e.message));
  p.on('console', m => { if (m.type() === 'error' && !/favicon|404|NAME_NOT|TUNNEL/.test(m.text())) errs.push('console ' + m.text()); });
  await p.setCookie({ name: 'force_rtl', value: '1', domain: 'localhost' });
  await p.goto(base + '/wp-login.php', { waitUntil: 'networkidle0' });
  await p.type('#user_login', 'admin'); await p.type('#user_pass', 'password123');
  await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('#wp-submit')]);
  const sleep = (ms) => new Promise(r => setTimeout(r, ms));
  const cardBtn = (i, re) => p.evaluateHandle((i, re) => [...document.querySelectorAll('.pp-decision')[i].querySelectorAll('button')].find(x => new RegExp(re).test(x.textContent.trim())), i, re);
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress#/tasks', { waitUntil: 'networkidle0' }); await sleep(1500);
  const taskLink = await p.evaluate(() => { const a = [...document.querySelectorAll('a')].find(x => /decisions\?term=/.test(x.getAttribute('href') || '')); return a ? a.getAttribute('href') : ''; });
  console.log('task link:', taskLink || 'none');
  const badge = await p.evaluate(() => { const a = [...document.querySelectorAll('a')].find(x => /تصمیم دسته/.test(x.textContent)); return a ? a.innerText.replace(/\s+/g, ' ') : 'none'; });
  console.log('menu:', badge);
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress' + (taskLink.startsWith('#') ? taskLink : '#/decisions'), { waitUntil: 'networkidle0' }); await p.waitForSelector('.pp-page__title'); await sleep(2000);
  console.log('title:', await p.$eval('.pp-page__title', e => e.textContent));
  console.log('target first:', await p.$$eval('.pp-decision', e => e[0] && e[0].classList.contains('is-target')));
  console.log('cards:', await p.$$eval('.pp-decision', e => e.length));
  console.log('card0:', await p.$eval('.pp-decision', e => e.innerText.replace(/\s+/g, ' ').slice(0, 400)));
  await p.screenshot({ path: `shots/${tag}-cards.png` });
  // later on card 0
  await (await cardBtn(0, '^بعداً$')).asElement().click(); await sleep(1500);
  console.log('later:', await p.$eval('.pp-decision', e => e.innerText.replace(/\s+/g, ' ').slice(0, 160)));
  // keep on card 1
  await (await cardBtn(1, '^نگه دار')).asElement().click(); await sleep(2000);
  console.log('keep:', await p.$$eval('.pp-decision', e => e[1].innerText.replace(/\s+/g, ' ').slice(0, 200)));
  console.log('keep AI button:', await p.$$eval('.pp-decision', e => [...e[1].querySelectorAll('button')].map(x => x.textContent.trim()).join(' | ')));
  // merge via picker on card 2
  await (await cardBtn(2, '^ادغام در…$')).asElement().click(); await sleep(400);
  const inp = await p.$$('.pp-decision .pp-picker input'); await inp[0].type('مه'); await sleep(1500);
  const opts = await p.$$eval('.pp-picker__list button', e => e.map(x => x.textContent));
  console.log('picker:', opts.slice(0, 4).join(' | ') || 'none');
  if (opts.length) { await (await p.$('.pp-picker__list button')).click(); await sleep(2000); console.log('merge:', await p.$$eval('.pp-decision', e => e[2].innerText.replace(/\s+/g, ' ').slice(0, 200))); }
  // bulk later on page after reload
  await p.reload({ waitUntil: 'networkidle0' }); await sleep(2000);
  const before = await p.$eval('.pp-classify__options select', s => s.options[0].text);
  const boxes = await p.$$('.pp-decision__head input[type=checkbox]'); await boxes[0].click(); await boxes[1].click(); await sleep(300);
  await (await p.evaluateHandle(() => [...document.querySelectorAll('.pp-card button')].find(x => x.textContent.trim() === 'بعداً' && !x.closest('.pp-decision')))).asElement().click(); await sleep(2000);
  console.log('bulk:', before, '→', await p.$eval('.pp-classify__options select', s => s.options[0].text), '|', await p.$eval('.components-notice', e => e.innerText).catch(() => ''));
  await p.screenshot({ path: `shots/${tag}-after.png`, fullPage: false });
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress#/taxonomies', { waitUntil: 'networkidle0' }); await sleep(1500);
  console.log('tax link:', await p.evaluate(() => !!document.querySelector('a[href="#/decisions"]')));
  console.log(errs.length ? errs.join('\n') : 'no JS errors');
  await b.close();
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
