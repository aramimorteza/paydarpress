# Browser flows (Puppeteer)

Run against a test site with PaydarPress installed (admin / password123, see `bin/qa/setup-site.sh`):

```bash
cd tests/browser && npm install puppeteer-core axe-core
BASE=http://localhost:8069 node flow-033.js     # every admin page opens without JS errors
BASE=http://localhost:8069 node flow-a11y.js    # WCAG 2.1 AA (axe) on all pages
```

Each flow prints `no JS errors` when it passes. Chrome path: `/usr/bin/google-chrome`.

| Flow | Checks |
| --- | --- |
| 017 | profile and key pages |
| 022 | main pages, all sites |
| 027 | term decision cards |
| 028, 029b | rewrite import, replace/draft choice |
| 030 | task cards, broken links |
| 031 | progress page, improve settings |
| 032 | article and link programs |
| 033 | all 29 routes (code-split chunks) |
| 034 | task card labels, link queue |
| 035 | original-image notice, images, GSC freshness, changes |
| a11y | axe WCAG 2.1 AA |
