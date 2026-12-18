/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export interface Timeline {
	total: number
	activeDays: number
	days: Record<string, number>
	months: number[]
	weekdays: number[]
	hours: number[]
	busiestDay: { date: string, count: number } | null
	busiestMonth: number | null
	peakHour: number | null
}

export interface Person {
	uid: string
	displayName: string
	shares: number
}

export interface Stats {
	year: number
	generatedAt: number
	timezone: string
	activity: (Timeline & {
		created: number
		edited: number
		deleted: number
		topEdited: { name: string, edits: number, fileId: number }[]
		tasksCompleted: number
		deck: { cardsCreated: number, cardsDone: number, topBoard: string | null } | null
	}) | null
	calls: {
		count: number
		minutes: number
		longestMinutes: number
		people: Record<string, number>
	} | null
	people: (Person & { calls: number, messages: number })[]
	files: {
		touched: number
		bytes: number
		storageUsed: number
		categories: Record<string, { files: number, bytes: number }>
	}
	sharing: {
		created: number
		links: number
		received: number
		topRecipients: Person[]
		topSharers: Person[]
	}
	talk: (Timeline & {
		conversations: number
		topConversation: { name: string, messages: number } | null
	}) | null
	calendar: Timeline & {
		topEvents: { title: string, count: number }[]
		longest: { title: string, minutes: number } | null
		mostAttendees: { title: string, attendees: number } | null
	}
	photos: Timeline & {
		samples: { month: number, fileId: number }[]
		countries: Record<string, number>
		placeCount: number
		topPlaces: Record<string, number>
	}
}

export type SlideId = 'intro' | 'days' | 'files' | 'rhythm' | 'types' | 'done' | 'sharing' | 'people' | 'talk' | 'calls' | 'calendar' | 'photos' | 'places' | 'summary'

/**
 * The slides worth showing: a slide is skipped when its app is off or it has
 * nothing to tell, so a quiet year still gets a story without empty pages.
 */
export function buildSlides(stats: Stats): SlideId[] {
	const { activity, calls, files, sharing, talk, calendar, photos, people } = stats
	const deck = activity?.deck
	const slides: [SlideId, boolean][] = [
		['intro', true],
		['days', (activity?.activeDays ?? 0) > 0],
		['files', (activity?.created ?? 0) + (activity?.edited ?? 0) > 0],
		['rhythm', (activity?.total ?? 0) > 0],
		['types', files.touched > 0],
		['done', (activity?.tasksCompleted ?? 0) + (deck?.cardsCreated ?? 0) + (deck?.cardsDone ?? 0) > 0],
		['sharing', sharing.created + sharing.received > 0],
		['people', people.length > 0],
		['talk', (talk?.total ?? 0) > 0],
		['calls', (calls?.count ?? 0) > 0],
		['calendar', (calendar?.total ?? 0) > 0],
		['photos', photos.total > 0],
		['places', photos.placeCount > 0],
		['summary', true],
	]
	return slides.filter(([, show]) => show).map(([id]) => id)
}

export type Persona = 'early-bird' | 'daytime' | 'evening' | 'night-owl'

export function persona(hour: number): Persona {
	if (hour >= 5 && hour < 9) {
		return 'early-bird'
	}
	if (hour >= 9 && hour < 18) {
		return 'daytime'
	}
	if (hour >= 18 && hour < 22) {
		return 'evening'
	}
	return 'night-owl'
}

const UNITS = ['byte', 'kilobyte', 'megabyte', 'gigabyte', 'terabyte'] as const

export function formatBytes(bytes: number, locale?: string): string {
	let value = bytes
	let unit = 0
	while (value >= 1000 && unit < UNITS.length - 1) {
		value /= 1000
		unit++
	}
	return new Intl.NumberFormat(locale, {
		style: 'unit',
		unit: UNITS[unit],
		unitDisplay: 'short',
		maximumFractionDigits: unit === 0 ? 0 : 1,
	}).format(value)
}

/** Event length in its largest whole unit: 5 days, 3 hours or 45 minutes */
export function formatDuration(minutes: number, locale?: string): string {
	const [value, unit] = minutes >= 1440 && minutes % 1440 === 0
		? [minutes / 1440, 'day']
		: minutes >= 60 ? [Math.round(minutes / 6) / 10, 'hour'] : [minutes, 'minute']
	return new Intl.NumberFormat(locale, { style: 'unit', unit, unitDisplay: 'long', maximumFractionDigits: 1 }).format(value)
}

/** Two-letter country code to its flag emoji, made of regional indicator symbols */
export function flag(countryCode: string): string {
	return [...countryCode.toUpperCase()].map((c) => String.fromCodePoint(0x1F1E6 + c.charCodeAt(0) - 65)).join('')
}
