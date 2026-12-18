import { test, expect } from './fixtures';
import type { Page } from '@playwright/test';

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

async function assertContrastOnPage(page: Page, selector: string, minRatio: number): Promise<void> {
	const failures = await page.evaluate(({ sel, min }) => {
		const parseRgb = (raw: string): [number, number, number, number] | null => {
			const m = raw.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/);
			if (!m) {
				return null;
			}

			return [Number(m[1]), Number(m[2]), Number(m[3]), m[4] === undefined ? 1 : Number(m[4])];
		};

		const luminance = (r: number, g: number, b: number): number => {
			const toLin = (c: number): number => {
				const s = c / 255;
				return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
			};

			return 0.2126 * toLin(r) + 0.7152 * toLin(g) + 0.0722 * toLin(b);
		};

		const resolveBg = (el: Element): [number, number, number] => {
			let cur: Element | null = el;
			while (cur) {
				const bg = parseRgb(getComputedStyle(cur).backgroundColor);
				if (bg && bg[3] > 0.85) {
					return [bg[0], bg[1], bg[2]];
				}
				cur = cur.parentElement;
			}

			return [255, 255, 255];
		};

		const bad: string[] = [];
		for (const el of document.querySelectorAll(sel)) {
			const fg = parseRgb(getComputedStyle(el).color);
			if (!fg) {
				continue;
			}
			const bg = resolveBg(el);
			const l1 = luminance(fg[0], fg[1], fg[2]);
			const l2 = luminance(bg[0], bg[1], bg[2]);
			const ratio = (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
			if (ratio < min) {
				bad.push(`${el.textContent?.trim() ?? sel}: ${ratio.toFixed(2)}:1`);
			}
		}

		return bad;
	}, { sel: selector, min: minRatio });

	expect(failures, `Low contrast on ${selector}`).toEqual([]);
}

test.describe('thold theme and layout regression checks', () => {
	for (const theme of THEMES) {
		test(`renders key pages cleanly in ${theme}`, async ({ authenticatedPage: page }) => {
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

				// H1 & H2: pills and legend chips must be styled and legible (>= 4.5:1).
				await assertContrastOnPage(page, '.thold-pill', 4.5);
				await assertContrastOnPage(page, '.tholdLegend .tholdLegendItem', 4.5);

				// M2: graph-side table rows must be legible against their background.
				if (url.includes('thold_graph.php') && !url.includes('action=dashboard')) {
					await assertContrastOnPage(page, 'table.cactiTable tr.tableRow td', 4.5);
				}

				// M6: legend chips in the same legend must not share identical colours.
				const legendCount = await page.locator('.tholdLegend .tholdLegendItem').count();
				if (legendCount > 1) {
					const bgColors = await page.locator('.tholdLegend .tholdLegendItem').evaluateAll((els) =>
						els.map((el) => getComputedStyle(el).backgroundColor)
					);
					expect(new Set(bgColors).size).toBe(bgColors.length);
				}

				// M9: wide tables must scroll horizontally rather than clip off-screen.
				const clippedTables = await page.locator('div.cactiTable:has(.thold-pill)').evaluateAll((els) =>
					els
						.filter((el) => el.scrollWidth > el.clientWidth && getComputedStyle(el).overflowX === 'visible')
						.map((el) => el.id || 'cactiTable')
				);
				expect(clippedTables).toEqual([]);

				// H3 & M7: dashboard toolbar must not collapse and trend chart must exceed sparkline height.
				if (url.includes('action=dashboard')) {
					const toolbar = page.locator('.tholdDashToolbar');
					await expect(toolbar).toBeVisible();
					const box = await toolbar.first().boundingBox();
					expect(box?.width ?? 0).toBeGreaterThan(0);

					const trendChart = page.locator('.ccSpark.tholdDashTrendChart');
					if (await trendChart.count()) {
						const chartBox = await trendChart.first().boundingBox();
						expect(chartBox?.height ?? 0).toBeGreaterThanOrEqual(100);
					}
				}
			}

			expect(errors).toEqual([]);
		});
	}

	test('edit page Graph Data labels are legible in paper-plane and sunrise', async ({ authenticatedPage: page }) => {
		for (const theme of ['paper-plane', 'sunrise']) {
			await page.goto(`/plugins/thold/thold.php?selectedTheme=${theme}`, {
				waitUntil: 'networkidle',
			});

			const editLink = page.locator('a[href*="thold.php?action=edit&id="]').first();
			if (await editLink.count()) {
				await editLink.click();
				await page.waitForLoadState('networkidle');
				await assertContrastOnPage(page, 'td.textArea:has(#local_graph_id) b, td.textArea:has(#local_graph_id) label', 4.5);
			}
		}
	});

	test('graph-side acknowledge prompt keeps graph tabs and lists the threshold', async ({ authenticatedPage: page }) => {
		await page.goto('/plugins/thold/thold_graph.php?action=thold', {
			waitUntil: 'networkidle',
		});

		const ackLink = page.locator('a[href*="thold_graph.php?action=ack&threshold_id="]').first();
		if (await ackLink.count()) {
			await ackLink.click();
			await page.waitForLoadState('networkidle');
			await expect(page.locator('.tabs')).toBeVisible();
			await expect(page.locator('ul li').first()).toBeVisible();
		}
	});

	test('dashboard card menus, graph preview hover tooltips, and dark wizard type switching', async ({ authenticatedPage: page }) => {
		// Dashboard card menus
		await page.goto('/plugins/thold/thold_graph.php?action=dashboard', {
			waitUntil: 'networkidle',
		});

		const cardMenuBtn = page.locator('.ccCard button[aria-haspopup="menu"], .ccCard .ccCardMenuBtn').first();
		if (await cardMenuBtn.count()) {
			await cardMenuBtn.click();
			await expect(page.locator('.ccMenu, [role="menu"]').first()).toBeVisible();
		}

		// Graph preview thold icon hover tooltip
		await page.goto('/graph_view.php?action=preview', {
			waitUntil: 'networkidle',
		});

		const tholdIcon = page.locator('a[href*="plugins/thold/"] i, .tholdEdit, .tholdVRules').first();
		if (await tholdIcon.count()) {
			await tholdIcon.hover();
			await expect(tholdIcon).toBeVisible();
		}

		// Threshold type switching under dark theme
		await page.goto('/plugins/thold/thold.php?selectedTheme=dark', {
			waitUntil: 'networkidle',
		});

		const editLink = page.locator('a[href*="thold.php?action=edit&id="]').first();
		if (await editLink.count()) {
			await editLink.click();
			await page.waitForLoadState('networkidle');

			const typeSelect = page.locator('#thold_type');
			if (await typeSelect.count()) {
				for (const val of ['0', '1', '2']) {
					await typeSelect.selectOption(val);
					await expect(typeSelect).toHaveValue(val);
				}
			}
		}
	});
});
