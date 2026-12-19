/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export type OdometerPart = { char: string, digit: number | null }

/** Splits a formatted number into reels for its digits and fixed separators */
export function odometerDigits(formatted: string): OdometerPart[] {
	return [...formatted].map(char => ({ char, digit: /[0-9]/.test(char) ? Number(char) : null }))
}

/** Splits a title into words and the spaces between them, so words can animate one by one */
export function titleWords(text: string): string[] {
	return text.split(/(\s+)/).filter(part => part !== '')
}

export const COUNTDOWN_GAP = 450
export const WINNER_PAUSE = 600

/** Ranked lists reveal from the last place up to the first, with a pause before the winner */
export function countdownDelay(rank: number, length: number, base = 300): number {
	const step = length - 1 - rank
	return base + step * COUNTDOWN_GAP + (rank === 0 && length > 1 ? WINNER_PAUSE : 0)
}

/** When the heatmap wave has filled in (last cell delay plus its 500 ms animation) */
export const HEATMAP_FILLED = 1700
const TRACE_TOTAL = 1200
const TRACE_STEP = 40

/** The streak traces day by day after the heatmap filled in, never taking longer than TRACE_TOTAL */
export function traceDelay(day: number, length: number): number {
	return HEATMAP_FILLED + day * Math.min(TRACE_STEP, TRACE_TOTAL / Math.max(length, 1))
}

/** A point on a 24-hour dial: midnight at the top, noon at the bottom, clockwise */
export function clockPoint(hour: number, radius: number): { x: number, y: number } {
	const angle = (hour / 24) * 2 * Math.PI
	// `|| 0` turns -0 into 0
	const round = (n: number) => Math.round(n * 100) / 100 || 0
	return { x: round(radius * Math.sin(angle)), y: round(-radius * Math.cos(angle)) }
}
