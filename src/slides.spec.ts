/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { cardLayout } from './card.ts'
import { buildSlides, daysSoFar, faceStyle, slideAt, yearChange, flag, formatBytes, formatChange, formatDuration, funFacts, percentChange, persona, type Stats, type Timeline } from './slides.ts'

const empty: Timeline = {
	total: 0,
	activeDays: 0,
	days: {},
	months: Array(12).fill(0),
	weekdays: Array(7).fill(0),
	hours: Array(24).fill(0),
	busiestDay: null,
	longestStreak: null,
	busiestMonth: null,
	peakHour: null,
}

function stats(overrides: Partial<Stats> = {}): Stats {
	return {
		year: 2026,
		generatedAt: 0,
		timezone: 'UTC',
		years: [2026],
		activityComplete: true,
		previous: null,
		activity: null,
		calls: null,
		people: [],
		files: { touched: 0, bytes: 0, storageUsed: 0, categories: {} },
		sharing: { created: 0, links: 0, received: 0, topRecipients: [], topSharers: [] },
		talk: null,
		calendar: { ...empty, topEvents: [], longest: null, mostAttendees: null },
		photos: { ...empty, samples: [], countries: {}, placeCount: 0, topPlaces: {} },
		apps: { notes: null, mail: null, collectives: null, cookbook: null, bookmarks: null },
		faces: [],
		github: null,
		zammad: null,
		...overrides,
	}
}

describe('buildSlides', () => {
	it('shows only intro and summary for an empty year', () => {
		expect(buildSlides(stats())).toEqual(['intro', 'summary'])
	})

	it('adds a slide for each source with data, in story order', () => {
		const active = { ...empty, total: 3, activeDays: 2 }
		expect(buildSlides(stats({
			activity: { ...active, created: 1, edited: 2, deleted: 0, topEdited: [], tasksCompleted: 0, deck: null },
			sharing: { created: 0, links: 0, received: 1, topRecipients: [], topSharers: [] },
			talk: { ...active, conversations: 1, topConversation: null },
			photos: { ...active, samples: [{ month: 0, fileId: 1 }], countries: {}, placeCount: 0, topPlaces: {} },
		}))).toEqual(['intro', 'days', 'files', 'rhythm', 'sharing', 'talk', 'photos', 'summary'])
	})

	it('adds the new sources only when they have data', () => {
		const active = { ...empty, total: 3, activeDays: 2 }
		expect(buildSlides(stats({
			activity: { ...active, created: 0, edited: 0, deleted: 0, topEdited: [], tasksCompleted: 2, deck: null },
			calls: { count: 1, minutes: 30, longestMinutes: 30, people: { bob: 1 } },
			people: [{ uid: 'bob', displayName: 'Bob', shares: 0, calls: 1, messages: 0 }],
			photos: { ...active, samples: [{ month: 0, fileId: 1 }], countries: {}, placeCount: 1, topPlaces: { Lisbon: 1 } },
		}))).toEqual(['intro', 'days', 'rhythm', 'done', 'people', 'calls', 'photos', 'places', 'summary'])
	})

	it('adds faces after photos and one apps slide when any app has data', () => {
		expect(buildSlides(stats({
			faces: [{ name: 'Alex', photos: 3, fileId: 1, x: 0, y: 0, width: 0.2, height: 0.2 }],
			apps: { notes: null, mail: null, collectives: null, cookbook: null, bookmarks: { added: 1, topDomain: null } },
		}))).toEqual(['intro', 'faces', 'apps', 'summary'])
	})

	it('adds GitHub and Zammad after the other apps when they are connected', () => {
		expect(buildSlides(stats({
			apps: { notes: { edited: 1, total: 1 }, mail: null, collectives: null, cookbook: null, bookmarks: null },
			github: { contributions: 3, commits: 3, pullRequests: 0, reviews: 0, issues: 0, topRepos: [], days: {} },
			zammad: { closed: 2, created: 0 },
		}))).toEqual(['intro', 'apps', 'github', 'zammad', 'summary'])
	})

	it('skips the files slide when there was activity but no file changes', () => {
		const slides = buildSlides(stats({
			activity: { ...empty, total: 1, activeDays: 1, created: 0, edited: 0, deleted: 1, topEdited: [], tasksCompleted: 0, deck: null },
		}))
		expect(slides).toContain('days')
		expect(slides).not.toContain('files')
	})
})

describe('persona', () => {
	it.each([[5, 'early-bird'], [8, 'early-bird'], [9, 'daytime'], [17, 'daytime'], [18, 'evening'], [21, 'evening'], [22, 'night-owl'], [0, 'night-owl'], [4, 'night-owl']])('hour %i is %s', (hour, expected) => {
		expect(persona(hour)).toBe(expected)
	})
})

describe('formatBytes', () => {
	it('picks a readable unit', () => {
		expect(formatBytes(512, 'en')).toBe('512 byte')
		expect(formatBytes(1_500_000, 'en')).toBe('1.5 MB')
		expect(formatBytes(42_000_000_000, 'en')).toBe('42 GB')
	})
})

describe('flag', () => {
	it('turns a country code into its flag emoji', () => {
		expect(flag('pt')).toBe('🇵🇹')
		expect(flag('DE')).toBe('🇩🇪')
	})
})

describe('formatDuration', () => {
	it('uses days for whole days, then hours, then minutes', () => {
		expect(formatDuration(5 * 1440, 'en')).toBe('5 days')
		expect(formatDuration(1440 + 60, 'en')).toBe('25 hours')
		expect(formatDuration(90, 'en')).toBe('1.5 hours')
		expect(formatDuration(45, 'en')).toBe('45 minutes')
	})
})

describe('funFacts', () => {
	const now = new Date(2026, 11, 31, 12)
	const activity = (activeDays: number, total: number, weekdays = Array(7).fill(0)) => ({ ...empty, activeDays, total, weekdays, created: 0, edited: 0, deleted: 0, topEdited: [], tasksCompleted: 0, deck: null })

	it('shares facts only when their numbers are big enough', () => {
		expect(funFacts(stats({ activity: activity(30, 19), calls: { count: 2, minutes: 239, longestMinutes: 120, people: {} } }), now)).toEqual([])
	})

	it('turns activity and calls into facts', () => {
		const weekdays = [1, 2, 9, 3, 1, 0, 4]
		expect(funFacts(stats({ activity: activity(183, 40, weekdays), calls: { count: 20, minutes: 1620, longestMinutes: 90, people: {} } }), now)).toEqual([
			{ id: 'share-of-year', percent: 50 },
			{ id: 'movies', hours: 27, movies: 14 },
			{ id: 'weekday', weekday: 2 },
		])
	})

	it('measures the running year against the days so far', () => {
		expect(daysSoFar(2026, new Date(2026, 0, 31, 12))).toBe(31)
		expect(daysSoFar(2024, now)).toBe(366)
		expect(funFacts(stats({ activity: activity(10, 10) }), new Date(2026, 0, 31, 12))).toEqual([{ id: 'share-of-year', percent: 32 }])
	})
})

describe('percentChange', () => {
	it('compares with last year when there is something to compare', () => {
		expect(percentChange(123, 100)).toBe(23)
		expect(percentChange(50, 100)).toBe(-50)
		expect(percentChange(5, 0)).toBeNull()
		expect(percentChange(5, null)).toBeNull()
	})
})

describe('formatChange', () => {
	it('uses percent for modest changes and a multiplier for big jumps', () => {
		expect(formatChange(23, 'en')).toBe('+23%')
		expect(formatChange(-50, 'en')).toBe('-50%')
		expect(formatChange(0, 'en')).toBe('0%')
		expect(formatChange(199, 'en')).toBe('+199%')
		expect(formatChange(6300, 'en')).toBe('64×')
		expect(formatChange(250, 'en')).toBe('3.5×')
	})
})

describe('yearChange', () => {
	it('compares past years as they are', () => {
		expect(yearChange(120, 100, 2025, new Date(2026, 5, 1))).toBe(20)
	})

	it('projects the running year from its pace and waits for enough of it', () => {
		// 2 July 2026 is day 183 of 365: half a year of 50 projects to 100
		expect(yearChange(50, 100, 2026, new Date(2026, 6, 2, 12))).toBe(0)
		expect(yearChange(50, 100, 2026, new Date(2026, 2, 1))).toBeNull()
	})
})

describe('cardLayout', () => {
	it('fills two columns and centres a last odd tile inside the card', () => {
		const boxes = cardLayout(5)
		expect(boxes).toHaveLength(5)
		expect(boxes[0].y).toBe(boxes[1].y)
		expect(boxes[0].x).toBeLessThan(boxes[1].x)
		expect(boxes[4].x + boxes[4].width / 2).toBe(540)
		for (const box of cardLayout(9)) {
			expect(box.x).toBeGreaterThanOrEqual(80)
			expect(box.x + box.width).toBeLessThanOrEqual(1000)
			expect(box.y + box.height).toBeLessThanOrEqual(1350 - 140)
		}
	})
})

describe('faceStyle', () => {
	it('centres a face in the middle of the photo', () => {
		expect(faceStyle({ x: 0.45, y: 0.45, width: 0.1, height: 0.1 })).toEqual({ backgroundSize: '625% 625%', backgroundPosition: '50% 50%' })
	})

	it('keeps the crop inside the photo for a face at the edge', () => {
		expect(faceStyle({ x: 0, y: 0.9, width: 0.1, height: 0.1 })).toEqual({ backgroundSize: '625% 625%', backgroundPosition: '0% 100%' })
	})

	it('shows the whole photo when the face nearly fills it', () => {
		expect(faceStyle({ x: 0.1, y: 0.1, width: 0.8, height: 0.8 })).toEqual({ backgroundSize: '100% 100%', backgroundPosition: '50% 50%' })
	})
})

describe('slideAt', () => {
	it('stays on the last slide when a refresh left fewer slides', () => {
		expect(slideAt(['intro', 'github', 'summary'], 2)).toBe('summary')
		expect(slideAt(['intro', 'summary'], 2)).toBe('summary')
	})
})
