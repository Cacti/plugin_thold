import { test as base, expect, type Page } from '@playwright/test';

export const test = base.extend<{ authenticatedPage: Page }>({
	authenticatedPage: async ({ page }, use) => {
		const user = process.env.CACTI_USER ?? 'admin';
		const pass = process.env.CACTI_PASS ?? 'admin';

		await page.goto('/plugins/thold/thold_graph.php?action=thold', {
			waitUntil: 'domcontentloaded',
		});

		if (page.url().includes('auth_login.php')) {
			await page.locator('input[name="login_username"]').fill(user);
			await page.locator('input[name="login_password"]').fill(pass);
			await page.locator('button[type="submit"], input[type="submit"]').first().click();
			await page.waitForLoadState('networkidle');
			expect(page.url()).not.toContain('auth_login.php');
		}

		await use(page);
	},
});

export { expect };
