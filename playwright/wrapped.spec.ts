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
	for (let i = 0; i < 20 && !(await summary.isVisible()); i++) {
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

// Before the year picker test: its refresh recomputes the stats the demo stand-ins filled in
test('connected GitHub and Zammad accounts get their slides', async ({ page }) => {
	await page.goto('apps/wrapped/')
	await expect(page.getByRole('heading', { name: `Your ${YEAR}, wrapped` })).toBeVisible()
	const github = page.getByText('contributions on GitHub')
	const zammad = page.getByText('On the help desk')
	const summary = page.getByRole('heading', { name: `That was ${YEAR}` })
	const seen = { github: false, zammad: false }
	for (let i = 0; i < 25 && !(await summary.isVisible()); i++) {
		for (const [key, locator] of [['github', github], ['zammad', zammad]] as const) {
			if (await locator.isVisible()) {
				seen[key] = true
				if (key === 'github') {
					await expect(page.getByText('Most commits in')).toBeVisible()
					// Counted in the totals, never named
					await expect(page.getByText('acme/internal')).toHaveCount(0)
				}
				if (process.env.SHOTS) {
					await page.waitForTimeout(1500)
					await page.screenshot({ path: `${process.env.SHOTS}/${key}.png` })
				}
			}
		}
		await page.keyboard.press('ArrowRight')
		await page.waitForTimeout(400)
	}
	test.skip(!seen.github && !seen.zammad, 'needs connected integrations (demo fake_integrations.php)')
	expect(seen).toEqual({ github: true, zammad: true })
})

test('the year picker switches years and stays usable during a refresh', async ({ page }) => {
	await page.goto('apps/wrapped/')
	await expect(page.getByRole('heading', { name: `Your ${YEAR}, wrapped` })).toBeVisible()
	const picker = page.getByRole('navigation', { name: 'Pick a year' })
	test.skip(!(await picker.isVisible()), 'needs a user whose first login is before this year (demo seed_lastyear.php)')

	// The notification links to its year, which still matters in January
	await page.goto(`apps/wrapped/?year=${YEAR - 1}`)
	await expect(page.getByRole('heading', { name: `Your ${YEAR - 1}, wrapped` })).toBeVisible({ timeout: 30_000 })
	await page.goto('apps/wrapped/')
	await expect(page.getByRole('heading', { name: `Your ${YEAR}, wrapped` })).toBeVisible()

	const summary = page.getByRole('heading', { name: `That was ${YEAR}` })
	for (let i = 0; i < 20 && !(await summary.isVisible()); i++) {
		await page.keyboard.press('ArrowRight')
		await page.waitForTimeout(400)
	}
	// A slow refresh must not let another year be picked meanwhile
	await page.route('**/api/stats/*/refresh', async (route) => {
		await new Promise((resolve) => setTimeout(resolve, 2000))
		await route.continue()
	})
	await page.getByRole('button', { name: 'Recalculate' }).click()
	await expect(picker.getByRole('button', { name: String(YEAR - 1) })).toBeDisabled()
	await expect(picker.getByRole('button', { name: String(YEAR - 1) })).toBeEnabled({ timeout: 30_000 })

	await picker.getByRole('button', { name: String(YEAR - 1) }).click()
	await expect(page.getByRole('heading', { name: `Your ${YEAR - 1}, wrapped` })).toBeVisible({ timeout: 30_000 })
	await expect(page.getByRole('navigation', { name: 'Pick a year' }).getByRole('button', { name: String(YEAR - 1) })).toBeFocused()
})

test('the summary card downloads as a PNG when sharing fails', async ({ page }) => {
	await page.goto('apps/wrapped/')
	const summary = page.getByRole('heading', { name: `That was ${YEAR}` })
	await expect(page.getByRole('heading', { name: `Your ${YEAR}, wrapped` })).toBeVisible()
	for (let i = 0; i < 20 && !(await summary.isVisible()); i++) {
		await page.keyboard.press('ArrowRight')
		await page.waitForTimeout(400)
	}
	// A share sheet that refuses, as Safari does once the click is too long ago
	await page.evaluate(() => {
		Object.defineProperty(navigator, 'canShare', { value: () => true })
		Object.defineProperty(navigator, 'share', { value: () => Promise.reject(new DOMException('gesture expired', 'NotAllowedError')) })
	})
	const download = page.waitForEvent('download')
	await page.getByRole('button', { name: 'Share card' }).click()
	const file = await download
	expect(file.suggestedFilename()).toBe(`wrapped-${YEAR}.png`)
	const bytes = await (await file.createReadStream()).toArray()
	const png = Buffer.concat(bytes)
	expect(png.subarray(1, 4).toString()).toBe('PNG')
	expect(png.readUInt32BE(16)).toBe(1080)
	expect(png.readUInt32BE(20)).toBe(1350)
	if (process.env.CARD_OUT) {
		await file.saveAs(process.env.CARD_OUT)
	}
})

test('named faces and the other apps get their own slides', async ({ page }) => {
	await page.goto('apps/wrapped/')
	await expect(page.getByRole('heading', { name: `Your ${YEAR}, wrapped` })).toBeVisible()
	const faces = page.getByText('The faces of your year')
	const apps = page.getByText('Around your apps')
	const summary = page.getByRole('heading', { name: `That was ${YEAR}` })
	const seen = { faces: false, apps: false }
	for (let i = 0; i < 25 && !(await summary.isVisible()); i++) {
		if (await faces.isVisible()) {
			seen.faces = true
			const crops = page.locator('.story__face')
			await expect(crops.first()).toHaveCSS('background-image', /core\/preview/)
			if (process.env.SHOTS) {
				await page.waitForTimeout(1200)
				await page.screenshot({ path: `${process.env.SHOTS}/faces.png` })
			}
		}
		if (await apps.isVisible()) {
			seen.apps = true
			await expect(page.locator('.story__apps li')).not.toHaveCount(0)
			if (process.env.SHOTS) {
				await page.waitForTimeout(1500)
				await page.screenshot({ path: `${process.env.SHOTS}/apps.png` })
			}
		}
		await page.keyboard.press('ArrowRight')
		await page.waitForTimeout(400)
	}
	test.skip(!seen.faces && !seen.apps, 'needs Recognize faces or app data (demo seed_apps.php)')
	expect(seen).toEqual({ faces: true, apps: true })
})

test('slides roll numbers, trace the streak, count down and run a clock', async ({ page }) => {
	await page.route(`**/api/stats/${YEAR}`, async (route) => {
		const response = await route.fetch()
		const stats = await response.json()
		stats.activity.activeDays = 1240
		stats.activity.longestStreak = { days: 5, start: `${YEAR}-03-02`, end: `${YEAR}-03-06` }
		stats.activity.topEdited = ['a', 'b', 'c', 'd', 'e'].map((name, i) => ({ fileId: i + 1, name: `${name}.md`, edits: 10 - i }))
		await route.fulfill({ response, json: stats })
	})
	await page.goto('apps/wrapped/')
	await expect(page.getByRole('heading', { name: `Your ${YEAR}, wrapped` })).toBeVisible()
	const story = page.locator('.story')

	await page.keyboard.press('ArrowRight')
	const days = page.locator('.big-number').first()
	await expect(days).toContainText('1,240')
	// Each digit reel lands on its digit: one full turn plus the digit
	await expect(days.locator('.big-number__reel').first()).toHaveAttribute('style', /translateY\(-11em\)/)
	await expect(page.locator('.heatmap__streak')).toHaveCount(5)

	await page.keyboard.press('ArrowRight')
	const ranking = page.locator('.story__ranking li')
	await expect(ranking).toHaveCount(5)
	const delays = await ranking.evaluateAll(items => items.map(item => parseInt((item as HTMLElement).style.animationDelay)))
	expect(delays).toEqual([...delays].sort((a, b) => b - a))
	await expect(ranking.first()).toHaveClass(/story__winner/)

	await page.keyboard.press('ArrowRight')
	await expect(page.locator('.clock__hand')).toBeVisible()

	await page.keyboard.press('ArrowLeft')
	await expect(story).toHaveAttribute('data-direction', 'back')
	await page.keyboard.press('ArrowRight')
	await expect(story).toHaveAttribute('data-direction', 'forward')

	// Digits keep their order in right-to-left languages
	await page.keyboard.press('ArrowLeft')
	await page.keyboard.press('ArrowLeft')
	await page.evaluate(() => document.body.setAttribute('dir', 'rtl'))
	const reels = page.locator('.big-number').first().locator('.big-number__cell')
	await expect(reels).toHaveCount(5)
	const lefts = await reels.evaluateAll(cells => cells.map(cell => cell.getBoundingClientRect().left))
	expect(lefts).toEqual([...lefts].sort((a, b) => a - b))
})
