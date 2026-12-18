/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { buildSlides, formatBytes, persona, type Stats, type Timeline } from './slides.ts'

const empty: Timeline = {
	total: 0,
	activeDays: 0,
	days: {},
	months: Array(12).fill(0),
	weekdays: Array(7).fill(0),
	hours: Array(24).fill(0),
	busiestDay: null,
	busiestMonth: null,
	peakHour: null,
}

function stats(overrides: Partial<Stats> = {}): Stats {
	return {
		year: 2026,
		generatedAt: 0,
		timezone: 'UTC',
		activity: null,
		files: { touched: 0, bytes: 0, storageUsed: 0, categories: {} },
		sharing: { created: 0, links: 0, received: 0, topRecipients: [], topSharers: [] },
		talk: null,
		calendar: empty,
		photos: { ...empty, samples: [] },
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
			activity: { ...active, created: 1, edited: 2, deleted: 0, mostEdited: null },
			sharing: { created: 0, links: 0, received: 1, topRecipients: [], topSharers: [] },
			talk: { ...active, conversations: 1, topConversation: null },
			photos: { ...active, samples: [1] },
		}))).toEqual(['intro', 'days', 'files', 'rhythm', 'sharing', 'talk', 'photos', 'summary'])
	})

	it('skips the files slide when there was activity but no file changes', () => {
		const slides = buildSlides(stats({
			activity: { ...empty, total: 1, activeDays: 1, created: 0, edited: 0, deleted: 1, mostEdited: null },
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
