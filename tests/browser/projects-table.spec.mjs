import {test, expect} from '@playwright/test';
import {readFileSync} from 'node:fs';

test.use({channel: 'chrome'});

test('projects table starts with readable names and shows no id or count column', async ({page}) => {
    const view = readFileSync('resources/views/admin/projects/index.blade.php', 'utf8');
    const table = view.match(/<table class="table" id="projectsTable">[\s\S]*?<\/table>/)[0];
    const script = view.slice(view.indexOf('function loadAjaxList()'), view.indexOf('</script>', view.indexOf('function loadAjaxList()')))
        .replace(/\{\{ route\('admin\.projects\.ajax'\) \}\}/, 'http://projects.test/ajax');
    const names = ['360 PropGuide', 'Eros Sampoornam', 'DOON BUILDER FLOOR', 'Amrapali Heartbeat'];
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('http://projects.test/**', route => route.request().url().includes('/ajax')
        ? route.fulfill({json: {draw: 1, iTotalRecords: 4, iTotalDisplayRecords: 4, aaData: names.map(name => ({
            name, email: '', phone: '', address: '', enable: '<span class="badge bg-success">Active</span>', created_at: '02 Jan 2027', action: '<button>Edit</button>',
        }))}})
        : route.fulfill({contentType: 'text/html', body: `<div class="table-responsive">${table}</div>`}));
    await page.setViewportSize({width: 1540, height: 700});
    await page.goto('http://projects.test/');
    for (const file of ['libraries/css/bootstrap.min.css', 'libraries/css/dataTables.bootstrap5.min.css', 'css/admin.css', 'css/theme.css', 'css/table.css']) {
        await page.addStyleTag({path: `public/admin/${file}`});
    }
    for (const file of ['jquery-3.7.1.min.js', 'jquery.dataTables.min.js', 'dataTables.bootstrap5.min.js', 'dataTables.buttons.min.js', 'buttons.bootstrap5.min.js', 'buttons.html5.min.js', 'buttons.print.min.js', 'buttons.colVis.min.js']) {
        await page.addScriptTag({path: `public/admin/libraries/js/${file}`});
    }
    await page.addScriptTag({content: script + '\nloadAjaxList();'});

    await expect(page.locator('#projectsTable tbody tr')).toHaveCount(4);
    await expect(page.locator('#projectsTable thead th')).toHaveText(['Project Name', 'Email', 'Phone', 'Address', 'Status', 'Created Date', 'Actions']);
    for (const row of await page.locator('#projectsTable tbody tr').all()) {
        const name = await row.locator('td').nth(0).locator('span').boundingBox();
        const next = await row.locator('td').nth(1).boundingBox();
        expect(name.x + name.width).toBeLessThanOrEqual(next.x);
        expect(name.height).toBeLessThan(30);
    }
    if (process.env.SHOT) await page.screenshot({path: process.env.SHOT});
    expect(errors).toEqual([]);
});
