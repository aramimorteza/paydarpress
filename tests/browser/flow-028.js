const puppeteer = require('puppeteer-core');
const base = process.env.BASE || 'http://localhost:8069';
const tag = process.env.TAG || 'p028';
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
  const btn = (t) => p.evaluateHandle((t) => [...document.querySelectorAll('button, a.components-button')].find(x => x.textContent.trim().includes(t)), t);
  const go = async (r) => { await p.goto(base + '/wp-admin/admin.php?page=paydarpress#' + r, { waitUntil: 'networkidle0' }); await p.waitForSelector('.pp-page__title'); await sleep(1500); };
  await go('/tasks');
  console.log('banner:', await p.$eval('.pp-setup-banner', e => e.innerText.replace(/\s+/g, ' ')).catch(() => 'none'));
  console.log('nav:', await p.evaluate(() => [...document.querySelectorAll('.pp-nav a, .pp-sidebar a')].map(a => a.textContent.trim()).filter(Boolean).join(' | ')));
  await go('/welcome');
  console.log('setup:', await p.$eval('.pp-setup__head', e => e.innerText.replace(/\s+/g, ' ')));
  console.log('steps:', await p.$$eval('.pp-setup__step', e => e.map(x => x.querySelector('.pp-setup__title').innerText.replace(/\s+/g, ' ')).join(' || ')));
  console.log('open:', await p.$eval('.pp-setup__step.is-open .pp-setup__title', e => e.innerText.replace(/\s+/g, ' ')));
  // open the AI step
  await p.evaluate(() => [...document.querySelectorAll('.pp-setup__title')].find(x => /روش تولید/.test(x.innerText)).click()); await sleep(1500);
  console.log('gateways:', await p.$$eval('.pp-gateways button', e => e.map(x => x.textContent.trim() + (x.classList.contains('is-primary') ? '*' : '')).join(' | ')));
  await (await btn('AvalAI')).asElement().click(); await sleep(300);
  console.log('after avalai:', await p.$eval('.pp-ai-conn input[dir=ltr]', e => e.value), '|', await p.$eval('.pp-ai-conn .pp-help-text:nth-of-type(2), .pp-setup__body .pp-help-text', e => e.innerText.slice(0, 140)).catch(() => ''));
  await p.screenshot({ path: `shots/${tag}-setup.png` });
  // the step for GSC: skip
  await p.evaluate(() => [...document.querySelectorAll('.pp-setup__title')].find(x => /سرچ کنسول/.test(x.innerText)).click()); await sleep(800);
  const skip = await btn('بعداً'); if (skip.asElement()) { await skip.asElement().click(); await sleep(1500); }
  console.log('after gsc:', await p.$eval('.pp-setup__head', e => e.innerText.replace(/\s+/g, ' ')));
  await go('/support');
  console.log('support:', await p.$$eval('.pp-card__title', e => e.map(x => x.textContent).join(' | ')));
  console.log('soon:', await p.$$eval('.pp-support__links .pp-badge', e => e.length), 'links:', await p.$$eval('.pp-support__links a', e => e.map(a => a.textContent).join(', ')));
  await p.evaluate(() => document.querySelector('.pp-faq button').click()); await sleep(300);
  console.log('faq open:', await p.$eval('.pp-faq li.is-open p', e => e.innerText.slice(0, 60)));
  await p.waitForFunction(() => document.querySelector('.pp-support__report') && document.querySelector('.pp-support__report').value.length > 50, { timeout: 15000 });
  const rep = await p.$eval('.pp-support__report', e => e.value);
  console.log('report lines:', rep.split('\n').length, 'domain:', /دامنه/.test(rep), 'email:', /@/.test(rep), 'key:', /sk-test/.test(rep));
  await p.screenshot({ path: `shots/${tag}-support.png`, fullPage: true });
  await go('/license');
  console.log('license:', await p.$eval('.pp-card', e => e.innerText.replace(/\s+/g, ' ').slice(0, 220)));
  const inp = await p.$('.pp-card input[type=password]');
  if (inp) {
    await inp.type('PP-VALID-1234'); await (await btn('فعال‌سازی')).asElement().click(); await sleep(2500);
    console.log('activated:', await p.$eval('.components-notice', e => e.innerText).catch(() => ''), '|', await p.$eval('.pp-card__title .pp-badge', e => e.textContent));
    await (await btn('بررسی به‌روزرسانی')).asElement().click(); await sleep(2500);
    console.log('update:', await p.$$eval('.pp-card', e => e[1].innerText.replace(/\s+/g, ' ').slice(0, 200)));
    await p.screenshot({ path: `shots/${tag}-license.png`, fullPage: true });
  }
  console.log(errs.length ? errs.join('\n') : 'no JS errors');
  await b.close();
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
