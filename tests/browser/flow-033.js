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
  let bytes = 0; const files = [];
  p.on('response', async (r) => { const u = r.url(); if (/paydarpress\/assets\/build\/.*\.js/.test(u)) { files.push(u.split('/').pop().split('?')[0]); try { bytes += (await r.buffer()).length; } catch (e) {} } });
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress#/tasks', { waitUntil: 'networkidle0' }); await sleep(1500);
  console.log('first load:', files.join(','), Math.round(bytes / 1024) + 'KB');
  const routes = await p.evaluate(() => [...document.querySelectorAll('a[href^="#/"]')].map(a => a.getAttribute('href').split('?')[0]));
  const all = [...new Set(['#/', '#/welcome', '#/inventory', '#/audit', '#/orphans', '#/images', '#/refresh', '#/taxonomies', '#/visibility', '#/wizard', '#/profile', '#/export', '#/activity', '#/links', '#/topics', '#/changes', '#/redirects', '#/clusters', '#/support', '#/license', '#/progress', '#/broken', '#/decisions', '#/notfound', '#/tasks', '#/auto', '#/cm-import', '#/gsc', '#/settings', ...routes])];
  const bad = [];
  for (const r of all) {
    await p.evaluate((h) => { window.location.hash = h; }, r); await sleep(1200);
    const t = await p.$eval('.pp-page__title', e => e.textContent.trim()).catch(() => '');
    if (!t) bad.push(r);
  }
  console.log('routes:', all.length, 'no title:', bad.join(' ') || 'none', 'chunks:', [...new Set(files)].length, Math.round(bytes / 1024) + 'KB total');
  console.log(errs.length ? errs.join('\n') : 'no JS errors');
  await b.close();
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
