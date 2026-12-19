/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { clockPoint, COUNTDOWN_GAP, countdownDelay, HEATMAP_FILLED, odometerDigits, titleWords, traceDelay, WINNER_PAUSE } from './visuals.ts'

describe('odometerDigits', () => {
	it('rolls digits and keeps separators of any locale in place', () => {
		expect(odometerDigits('1.240')).toEqual([
			{ char: '1', digit: 1 },
			{ char: '.', digit: null },
			{ char: '2', digit: 2 },
			{ char: '4', digit: 4 },
			{ char: '0', digit: 0 },
		])
		// French and Polish group with a narrow no-break space
		expect(odometerDigits('12\u202f000').map(part => part.digit)).toEqual([1, 2, null, 0, 0, 0])
	})
})

describe('titleWords', () => {
	it('keeps the spaces so the title reads the same', () => {
		const parts = titleWords('Your 2026, wrapped')
		expect(parts).toEqual(['Your', ' ', '2026,', ' ', 'wrapped'])
		expect(parts.join('')).toBe('Your 2026, wrapped')
	})
})

describe('countdownDelay', () => {
	it('reveals the last place first and the winner last, after a pause', () => {
		const delays = [0, 1, 2, 3, 4].map(rank => countdownDelay(rank, 5))
		expect(delays[4]).toBe(300)
		expect(delays[3] - delays[4]).toBe(COUNTDOWN_GAP)
		expect(delays[0] - delays[1]).toBe(COUNTDOWN_GAP + WINNER_PAUSE)
		expect([...delays].sort((a, b) => b - a)).toEqual(delays)
	})

	it('shows a single entry right away', () => {
		expect(countdownDelay(0, 1)).toBe(300)
	})
})

describe('traceDelay', () => {
	it('starts after the heatmap filled in and walks day by day', () => {
		expect(traceDelay(0, 5)).toBe(HEATMAP_FILLED)
		expect(traceDelay(1, 5)).toBe(HEATMAP_FILLED + 40)
	})

	it('keeps long streaks short', () => {
		expect(traceDelay(199, 200)).toBeLessThan(HEATMAP_FILLED + 1200)
	})
})

describe('clockPoint', () => {
	it('puts midnight at the top and runs clockwise', () => {
		expect(clockPoint(0, 10)).toEqual({ x: 0, y: -10 })
		expect(clockPoint(6, 10)).toEqual({ x: 10, y: 0 })
		expect(clockPoint(12, 10)).toEqual({ x: 0, y: 10 })
		expect(clockPoint(18, 10)).toEqual({ x: -10, y: 0 })
	})
})
