import { test, expect } from '@playwright/test';

const THEMES = [
	'classic',
	'dark',
	'deepness',
	'emerald',
	'linklight',
	'midwinter',
	'modern',
	'paper-plane',
	'paw',
	'sunrise',
];

const PAGES = [
	'/plugins/thold/thold.php',
	'/plugins/thold/thold_graph.php?action=thold',
	'/plugins/thold/thold_graph.php?action=hoststat',
	'/plugins/thold/thold_graph.php?action=log',
	'/plugins/thold/thold_graph.php?action=dashboard',
];

test.describe('thold theme and layout smoke', () => {
	for (const theme of THEMES) {
		test(`renders key pages without errors or collapsed toolbars in ${theme}`, async ({ page }) => {
			const errors: string[] = [];

			page.on('pageerror', (err) => errors.push(err.message));
			page.on('response', (res) => {
				if (res.status() >= 400 && res.url().includes('/plugins/thold/')) {
					errors.push(`${res.status()} ${res.url()}`);
				}
			});

			for (const url of PAGES) {
				await page.goto(`${url}${url.includes('?') ? '&' : '?'}selectedTheme=${theme}`, {
					waitUntil: 'networkidle',
				});

				expect(page.url()).not.toContain('auth_login.php');

				if (url.includes('action=dashboard')) {
					const toolbar = page.locator('.tholdDashToolbar');
					await expect(toolbar).toBeVisible();
					const box = await toolbar.first().boundingBox();
					expect(box?.width ?? 0).toBeGreaterThan(0);
				}
			}

			expect(errors).toEqual([]);
		});
	}
});
