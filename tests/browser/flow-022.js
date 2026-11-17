const puppeteer = require('puppeteer-core');
const base = process.env.BASE || 'http://localhost:8069';
const routes = process.argv.slice(2);
(async () => {
  const b = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', args: ['--no-sandbox'] });
  const p = await b.newPage(); p.setDefaultNavigationTimeout(120000); await p.setViewport({ width: 1440, height: 1000 });
  const errs = []; p.on('pageerror', e => errs.push('pageerror ' + e.message));
  await p.goto(base + '/wp-login.php', { waitUntil: 'networkidle0' });
  await p.type('#user_login', 'admin'); await p.type('#user_pass', 'password123');
  await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('#wp-submit')]);
  const sleep = (ms) => new Promise(r => setTimeout(r, ms));
  const hits = [];
  for (const r of routes) {
    await p.goto(base + '/wp-admin/admin.php?page=paydarpress#' + r, { waitUntil: 'networkidle0' }); await sleep(900);
    const t = await p.evaluate(() => document.body.innerText);
    if (/ContentMaster|خروجی پایدارپرس/.test(t)) hits.push(r);
  }
  // AI dialog on topics.
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress#/topics', { waitUntil: 'networkidle0' }); await sleep(900);
  const ai = await p.$('.pp-ai-button'); await ai.click(); await p.waitForSelector('.pp-ai-modal'); await sleep(2500);
  const m = await p.$eval('.pp-ai-modal', e => e.innerText);
  console.log('dialog sections:', (m.match(/ساخت خودکار با اتصال API|یا دستی: با ChatGPT|با ChatGPT، Claude یا Gemini|روش ۲|فرمان/g) || []).join(' | '));
  const prompt = await p.evaluate(async () => { const r = await window.wp.apiFetch({ path: '/paydarpress/v1/prompt', method: 'POST', data: { task: 'article', args: { query: 'x' } } }); return r.prompt; });
  console.log('prompt mentions name:', /ContentMaster/.test(prompt));
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress#/gsc', { waitUntil: 'networkidle0' }); await sleep(1000);
  console.log('gsc notice:', await p.evaluate(() => (document.querySelector('.components-notice') || {}).innerText || 'none'));
  await p.goto(base + '/wp-admin/index.php', { waitUntil: 'domcontentloaded' }); await sleep(2000);
  console.log('widget reminder:', await p.evaluate(() => /روز از آخرین ورود/.test(document.body.innerText)));
  await p.goto(base + '/wp-admin/admin.php?page=paydarpress#/tasks', { waitUntil: 'networkidle0' }); await sleep(1000);
  console.log('task:', await p.evaluate(() => [...document.querySelectorAll('.pp-task strong')].map(x => x.textContent).filter(t => /سرچ کنسول/.test(t)).join(' | ') || 'none'));
  console.log('pages with name:', hits.length ? hits.join(', ') : 'none');
  console.log(errs.length ? errs.join('\n') : 'no JS errors');
  await b.close();
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
