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
	longestStreak: { days: number, start: string, end: string } | null
	busiestMonth: number | null
	peakHour: number | null
}

export interface Person {
	uid: string
	displayName: string
	shares: number
}

/** A named face in Recognize, its box relative to the photo */
export interface Face {
	name: string
	photos: number
	fileId: number
	x: number
	y: number
	width: number
	height: number
}

export type TileKey = 'activeDays' | 'edited' | 'shares' | 'messages' | 'callMinutes' | 'done' | 'countries' | 'events' | 'photos'

export interface Stats {
	year: number
	generatedAt: number
	timezone: string
	years: number[]
	activityComplete: boolean
	previous: { year: number, tiles: Record<TileKey, number | null> } | null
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
	apps: {
		notes: { edited: number, total: number } | null
		mail: { sent: number, topRecipients: { name: string, mails: number }[] } | null
		collectives: { pages: number, collectives: number, topCollective: string | null } | null
		cookbook: { saved: number, total: number } | null
		bookmarks: { added: number, topDomain: string | null } | null
	}
	faces: Face[]
	github: {
		contributions: number
		commits: number
		pullRequests: number
		reviews: number
		issues: number
		topRepos: { name: string, commits: number }[]
		days: Record<string, number>
	} | null
	zammad: { closed: number, created: number } | null
}

export type SlideId = 'intro' | 'days' | 'files' | 'rhythm' | 'types' | 'done' | 'sharing' | 'people' | 'talk' | 'calls' | 'calendar' | 'photos' | 'faces' | 'places' | 'apps' | 'github' | 'zammad' | 'facts' | 'summary'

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
		['faces', stats.faces.length > 0],
		['places', photos.placeCount > 0],
		['apps', Object.values(stats.apps).some(Boolean)],
		['github', stats.github !== null],
		['zammad', stats.zammad !== null],
		['facts', funFacts(stats).length > 0],
		['summary', true],
	]
	return slides.filter(([, show]) => show).map(([id]) => id)
}

export type FunFact =
	| { id: 'share-of-year', percent: number }
	| { id: 'movies', hours: number, movies: number }
	| { id: 'weekday', weekday: number }

/** Days of the year that have passed, so the running year is not measured against all 365 */
export function daysSoFar(year: number, now = new Date()): number {
	const end = year < now.getFullYear() ? new Date(year + 1, 0, 1) : now
	return Math.max(1, Math.ceil((end.getTime() - new Date(year, 0, 1).getTime()) / 86_400_000))
}

/** Facts worth a smile; each only when its number is big enough to be fun */
export function funFacts(stats: Stats, now = new Date()): FunFact[] {
	const facts: FunFact[] = []
	const { activity, calls } = stats
	if (activity && activity.activeDays > 0) {
		const percent = Math.round(activity.activeDays / daysSoFar(stats.year, now) * 100)
		if (percent >= 10) {
			facts.push({ id: 'share-of-year', percent: Math.min(percent, 100) })
		}
	}
	if (calls && calls.minutes >= 240) {
		facts.push({ id: 'movies', hours: Math.round(calls.minutes / 60), movies: Math.round(calls.minutes / 120) })
	}
	if (activity && activity.total >= 20) {
		facts.push({ id: 'weekday', weekday: activity.weekdays.indexOf(Math.max(...activity.weekdays)) })
	}
	return facts
}

/** Whole percent change against last year, null when there is nothing to compare with */
export function percentChange(value: number, previous: number | null | undefined): number | null {
	if (previous === null || previous === undefined || previous <= 0) {
		return null
	}
	// || 0 turns a rounded -0 into 0
	return Math.round((value - previous) / previous * 100) || 0
}

/**
 * Change against last year. The running year is projected to a full year from its pace so far,
 * and not compared at all in its first 90 days, when there is too little to go on.
 */
export function yearChange(value: number, previous: number | null | undefined, year: number, now = new Date()): number | null {
	if (year < now.getFullYear()) {
		return percentChange(value, previous)
	}
	const days = daysSoFar(year, now)
	return days < 90 ? null : percentChange(value * daysSoFar(year, new Date(year + 1, 0, 1)) / days, previous)
}

/** "+23%" for a change, "4×" once it grew threefold or more, where percentages stop meaning much */
export function formatChange(change: number, locale?: string): string {
	if (change >= 200) {
		return `${new Intl.NumberFormat(locale, { maximumFractionDigits: 1 }).format(change / 100 + 1)}×`
	}
	return new Intl.NumberFormat(locale, { style: 'percent', signDisplay: 'exceptZero' }).format(change / 100)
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

/** The slide to show; a refresh can leave the index past a shortened list, which must not show a blank page */
export function slideAt(slides: SlideId[], index: number): SlideId {
	return slides[Math.min(Math.max(index, 0), slides.length - 1)]
}

/** How much room the face gets around it in the round crop */
const FACE_ZOOM = 1.6

/**
 * CSS for a round crop of a face from its preview: the face box fills 1/FACE_ZOOM of the
 * circle on each axis, centred where the photo allows. Works without knowing the photo's size.
 */
export function faceStyle(face: Pick<Face, 'x' | 'y' | 'width' | 'height'>): { backgroundSize: string, backgroundPosition: string } {
	const axis = (start: number, size: number) => {
		const scale = 1 / (size * FACE_ZOOM)
		if (scale <= 1) {
			return { size: 100, position: 50 }
		}
		const centred = ((start + size / 2) * scale - 0.5) / (scale - 1)
		return { size: scale * 100, position: Math.min(Math.max(centred, 0), 1) * 100 }
	}
	const x = axis(face.x, face.width)
	const y = axis(face.y, face.height)
	const pct = (value: number) => `${Math.round(value * 100) / 100}%`
	return { backgroundSize: `${pct(x.size)} ${pct(y.size)}`, backgroundPosition: `${pct(x.position)} ${pct(y.position)}` }
}
