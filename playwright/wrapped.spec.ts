/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '@playwright/test'

declare const OC: { generateUrl: (path: string) => string, requestToken: string }

const USER = process.env.NEXTCLOUD_USER ?? 'admin'
const PASSWORD = process.env.NEXTCLOUD_PASSWORD ?? 'admin'
const YEAR = new Date().getFullYear()

test.beforeEach(async ({ page }) => {
	await page.goto('login')
	await page.locator('#user').fill(USER)
	await page.locator('#password').fill(PASSWORD)
	await page.locator('button[type="submit"]').click()
	await page.waitForURL(/apps|dashboard|files/)
	// The first-run wizard modal swallows clicks meant for the app
	await page.evaluate(() => fetch(OC.generateUrl('/apps/firstrunwizard/wizard'), {
		method: 'DELETE',
		headers: { requesttoken: OC.requestToken },
	}))
})

test('the story opens and can be stepped through to the summary', async ({ page }) => {
	const errors: string[] = []
	page.on('pageerror', (error) => errors.push(`uncaught: ${error.message}`))
	page.on('response', (response) => {
		if (response.status() >= 400 && response.url().includes('wrapped')) {
			errors.push(`${response.status()} ${response.url()}`)
		}
	})

	await page.goto('apps/wrapped/')
	await expect(page.getByRole('heading', { name: `Your ${YEAR}, wrapped` })).toBeVisible()

	const summary = page.getByRole('heading', { name: `That was ${YEAR}` })
	for (let i = 0; i < 10 && !(await summary.isVisible()); i++) {
		await page.keyboard.press('ArrowRight')
		await page.waitForTimeout(400)
	}
	await expect(summary).toBeVisible()

	// Next stays focusable on the last slide instead of dropping focus to the page
	await page.getByRole('button', { name: 'Next slide' }).click()
	await expect(page.getByRole('button', { name: 'Next slide' })).toBeFocused()
	await expect(summary).toBeVisible()
	await expect(page.getByRole('button', { name: 'Recalculate' })).toBeVisible()

	await page.getByRole('button', { name: 'Previous slide' }).click()
	await expect(page.getByRole('heading', { name: `That was ${YEAR}` })).toBeHidden()

	expect(errors).toEqual([])
})
