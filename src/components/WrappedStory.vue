<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section ref="root" class="story"
		:style="{ '--hue': `${index * 38}deg` }"
		:data-direction="direction"
		:aria-label="t('wrapped', 'Your {year} in review', { year: stats.year })"
		@click="onClick">
		<AnimatedBackdrop />

		<ol class="story__progress" :aria-label="t('wrapped', 'Slide {current} of {total}', { current: index + 1, total: slides.length })">
			<li v-for="(id, i) in slides"
				:key="id"
				class="story__segment"
				:class="{ 'story__segment--done': i <= index }" />
		</ol>

		<p class="hidden-visually" aria-live="polite">
			{{ t('wrapped', 'Slide {current} of {total}', { current: index + 1, total: slides.length }) }}
		</p>

		<Transition name="slide" mode="out-in">
			<div :key="slide" class="story__slide">
				<template v-if="slide === 'intro'">
					<NcAvatar :user="user.uid"
						:display-name="user.displayName"
						:size="160"
						hide-status
						disable-menu
						disable-tooltip />
					<p class="story__kicker">
						{{ t('wrapped', 'Hey {name}', { name: user.displayName }) }}
					</p>
					<RevealTitle class="story__title" :text="t('wrapped', 'Your {year}, wrapped', { year: stats.year })" />
					<p v-if="stats.activity && !stats.activityComplete && stats.year < currentYear" class="story__caption">
						{{ t('wrapped', 'Part of your activity from {year} has already expired, so some numbers are lower than they were.', { year: stats.year }) }}
					</p>
					<p class="story__hint">
						{{ t('wrapped', 'Tap or press → to start') }}
					</p>
					<p v-if="refreshError" role="alert">
						{{ refreshError }}
					</p>
					<YearPicker :years="stats.years"
						:year="stats.year"
						:disabled="refreshing"
						@select="$emit('year', $event)" />
				</template>

				<template v-else-if="slide === 'days' && activity">
					<p class="story__kicker">
						{{ t('wrapped', 'You showed up on') }}
					</p>
					<BigNumber :value="activity.activeDays" :label="t('wrapped', 'days this year')" />
					<YearHeatmap :year="stats.year"
						:days="activity.days"
						:streak="activity.longestStreak && activity.longestStreak.days > 1 ? activity.longestStreak : null"
						:label="t('wrapped', 'Activity per day')" />
					<p v-if="activity.busiestDay" class="story__caption">
						{{ t('wrapped', 'Your busiest day was {date}, with {count} actions', {
							date: formatDate(activity.busiestDay.date),
							count: activity.busiestDay.count,
						}) }}
					</p>
					<p v-if="activity.longestStreak && activity.longestStreak.days > 1" class="story__caption">
						{{ n('wrapped', 'Longest streak: %n day in a row, {start} to {end}', 'Longest streak: %n days in a row, {start} to {end}', activity.longestStreak.days, {
							start: formatDate(activity.longestStreak.start),
							end: formatDate(activity.longestStreak.end),
						}) }}
					</p>
				</template>

				<template v-else-if="slide === 'files' && activity">
					<div class="story__pair">
						<BigNumber :value="activity.created" :label="t('wrapped', 'files created')" />
						<BigNumber :value="activity.edited" :label="t('wrapped', 'edits saved')" />
					</div>
					<template v-if="activity.topEdited.length > 0">
						<p class="story__caption">
							{{ t('wrapped', 'You kept coming back to') }}
						</p>
						<ol class="story__ranking" role="list">
							<li v-for="(file, i) in activity.topEdited"
								:key="file.fileId"
								:class="{ story__winner: i === 0 }"
								:style="{ animationDelay: `${countdownDelay(i, activity.topEdited.length, 400)}ms` }">
								<a :href="fileUrl(file.fileId)"
									target="_blank"
									rel="noopener noreferrer"
									class="story__ranking-name">{{ file.name }}<span class="hidden-visually"> {{ t('wrapped', '(opens in a new tab)') }}</span></a>
								<span class="story__breakdown">{{ n('wrapped', '%n edit', '%n edits', file.edits) }}</span>
							</li>
						</ol>
					</template>
				</template>

				<template v-else-if="slide === 'rhythm' && activity && activity.peakHour !== null">
					<p class="story__kicker">
						{{ t('wrapped', 'You are') }}
					</p>
					<RevealTitle class="story__title" :text="personaLabel(activity.peakHour)" />
					<ClockDial :values="activity.hours"
						:labels="hourLabels"
						:highlight="activity.peakHour"
						:label="t('wrapped', 'Activity per hour of the day')" />
					<p class="story__caption">
						{{ t('wrapped', 'Most of your work happened around {hour}. Your busiest month was {month}.', {
							hour: hourLabels[activity.peakHour],
							month: monthNames[activity.busiestMonth ?? 0],
						}) }}
					</p>
				</template>

				<template v-else-if="slide === 'types'">
					<BigNumber :value="stats.files.touched" :label="t('wrapped', 'files touched')" />
					<CategoryBars :rows="categoryRows" />
					<p class="story__caption">
						{{ t('wrapped', '{size} added or changed this year, {total} stored in total', {
							size: formatBytes(stats.files.bytes, locale),
							total: formatBytes(stats.files.storageUsed, locale),
						}) }}
					</p>
				</template>

				<template v-else-if="slide === 'sharing'">
					<div class="story__pair">
						<BigNumber :value="stats.sharing.created" :label="t('wrapped', 'shares you created')" />
						<BigNumber :value="stats.sharing.received" :label="t('wrapped', 'shares you received')" />
					</div>
					<p v-if="stats.sharing.links > 0" class="story__caption">
						{{ n('wrapped', 'including %n public link', 'including %n public links', stats.sharing.links) }}
					</p>
					<template v-if="stats.sharing.topRecipients.length > 0">
						<p class="story__caption">
							{{ t('wrapped', 'Shared most with') }}
						</p>
						<ol class="story__people" role="list">
							<li v-for="(person, i) in stats.sharing.topRecipients.slice(0, 3)"
								:key="person.uid"
								:class="{ story__winner: i === 0 }"
								:style="{ animationDelay: `${countdownDelay(i, Math.min(stats.sharing.topRecipients.length, 3), 400)}ms` }">
								<NcAvatar :user="person.uid"
									:display-name="person.displayName"
									:size="64"
									hide-status
									disable-menu />
								<strong>{{ person.displayName }}</strong>
								<span class="story__breakdown">{{ n('wrapped', '%n share', '%n shares', person.shares) }}</span>
							</li>
						</ol>
					</template>
				</template>

				<template v-else-if="slide === 'done' && activity">
					<p class="story__kicker">
						{{ t('wrapped', 'Getting things done') }}
					</p>
					<div class="story__pair">
						<BigNumber v-if="activity.tasksCompleted > 0" :value="activity.tasksCompleted" :label="t('wrapped', 'tasks completed')" />
						<BigNumber v-if="activity.deck && activity.deck.cardsDone > 0" :value="activity.deck.cardsDone" :label="t('wrapped', 'Deck cards done')" />
						<BigNumber v-if="activity.deck && activity.deck.cardsCreated > 0" :value="activity.deck.cardsCreated" :label="t('wrapped', 'Deck cards created')" />
					</div>
					<p v-if="activity.deck?.topBoard" class="story__caption">
						{{ t('wrapped', 'Your busiest board') }}
						<strong class="story__highlight">{{ activity.deck.topBoard }}</strong>
					</p>
				</template>

				<template v-else-if="slide === 'people'">
					<p class="story__kicker">
						{{ t('wrapped', 'The people who made your year') }}
					</p>
					<ol class="story__people" role="list">
						<li v-for="(person, i) in stats.people"
							:key="person.uid"
							:class="{ 'story__person--first story__winner': i === 0 }"
							:style="{ animationDelay: `${countdownDelay(i, stats.people.length)}ms` }">
							<NcAvatar :user="person.uid"
								:display-name="person.displayName"
								:size="i === 0 ? 128 : 80"
								hide-status
								disable-menu />
							<strong>{{ person.displayName }}</strong>
							<span class="story__breakdown">{{ breakdown(person) }}</span>
						</li>
					</ol>
				</template>

				<template v-else-if="slide === 'calls' && stats.calls">
					<BigNumber :value="stats.calls.minutes" :label="t('wrapped', 'minutes in calls')" />
					<p class="story__caption">
						{{ n('wrapped', 'across %n call', 'across %n calls', stats.calls.count) }}
					</p>
					<p v-if="stats.calls.longestMinutes > 0" class="story__caption">
						{{ n('wrapped', 'Your longest call took %n minute', 'Your longest call took %n minutes', stats.calls.longestMinutes) }}
					</p>
				</template>

				<template v-else-if="slide === 'talk' && talk">
					<BigNumber :value="talk.total" :label="t('wrapped', 'messages sent in Talk')" />
					<p class="story__caption">
						{{ n('wrapped', 'across %n conversation', 'across %n conversations', talk.conversations) }}
					</p>
					<p v-if="talk.topConversation" class="story__caption">
						{{ t('wrapped', 'Your favourite place to chat:') }}
						<strong class="story__highlight">{{ talk.topConversation.name }}</strong>
					</p>
					<p v-if="talk.peakHour !== null" class="story__caption">
						{{ t('wrapped', 'Chattiest hour: {hour}', { hour: hourLabels[talk.peakHour] }) }}
					</p>
				</template>

				<template v-else-if="slide === 'calendar' && calendar">
					<BigNumber :value="calendar.total" :label="t('wrapped', 'calendar events')" />
					<ol v-if="calendar.topEvents.length > 0" class="story__ranking" role="list">
						<li v-for="(event, i) in calendar.topEvents"
							:key="event.title"
							:class="{ story__winner: i === 0 }"
							:style="{ animationDelay: `${countdownDelay(i, calendar.topEvents.length)}ms` }">
							<span class="story__ranking-name">{{ event.title }}</span>
							<span class="story__breakdown">{{ n('wrapped', '%n time', '%n times', event.count) }}</span>
						</li>
					</ol>
					<BarChart v-else
						:values="calendar.months"
						:labels="monthLabels"
						:highlight="calendar.busiestMonth"
						:label="t('wrapped', 'Events per month')" />
					<p v-if="calendar.longest" class="story__caption">
						{{ t('wrapped', 'Longest: {title}, {duration}', { title: calendar.longest.title, duration: formatDuration(calendar.longest.minutes, locale) }) }}
					</p>
					<p v-if="calendar.mostAttendees" class="story__caption">
						{{ n('wrapped', 'Biggest: {title}, with %n person', 'Biggest: {title}, with %n people', calendar.mostAttendees.attendees, { title: calendar.mostAttendees.title }) }}
					</p>
					<p v-if="calendar.busiestMonth !== null" class="story__caption">
						{{ t('wrapped', '{month} was your busiest month', { month: monthNames[calendar.busiestMonth] }) }}
					</p>
				</template>

				<template v-else-if="slide === 'photos'">
					<BigNumber :value="stats.photos.total" :label="t('wrapped', 'photos and videos')" />
					<ol class="story__months" role="list">
						<li v-for="(sample, i) in stats.photos.samples"
							:key="sample.fileId"
							:style="{ animationDelay: `${i * 90}ms` }">
							<img :src="previewUrl(sample.fileId)" alt="" loading="lazy">
							<span>{{ monthLabels[sample.month] }}</span>
						</li>
					</ol>
					<p v-if="stats.photos.busiestMonth !== null" class="story__caption">
						{{ t('wrapped', 'Most of them from {month}', { month: monthNames[stats.photos.busiestMonth] }) }}
					</p>
				</template>

				<template v-else-if="slide === 'faces'">
					<p class="story__kicker">
						{{ t('wrapped', 'The faces of your year') }}
					</p>
					<ol class="story__people" role="list">
						<li v-for="(face, i) in stats.faces"
							:key="face.name"
							:class="{ 'story__person--first story__winner': i === 0 }"
							:style="{ animationDelay: `${countdownDelay(i, stats.faces.length)}ms` }">
							<span class="story__face"
								:style="{ backgroundImage: `url('${facePreviewUrl(face.fileId)}')`, ...faceStyle(face) }"
								aria-hidden="true" />
							<strong>{{ face.name }}</strong>
							<span class="story__breakdown">{{ n('wrapped', '%n photo', '%n photos', face.photos) }}</span>
						</li>
					</ol>
				</template>

				<template v-else-if="slide === 'places'">
					<BigNumber v-if="countries.length > 0" :value="countries.length" :label="n('wrapped', 'country in your photos', 'countries in your photos', countries.length)" />
					<BigNumber v-else :value="stats.photos.placeCount" :label="n('wrapped', 'place in your photos', 'places in your photos', stats.photos.placeCount)" />
					<ul v-if="countries.length > 0" class="story__flags">
						<li v-for="(country, i) in countries"
							:key="country.code"
							:style="{ animationDelay: `${300 + i * 90}ms` }">
							<span class="story__flag" aria-hidden="true">{{ flag(country.code) }}</span>
							<span>{{ country.name }}</span>
						</li>
					</ul>
					<p v-if="topPlaces.length > 0" class="story__caption">
						{{ t('wrapped', 'Favourite spots: {places}', { places: topPlaces.join(', ') }) }}
					</p>
				</template>

				<template v-else-if="slide === 'apps'">
					<p class="story__kicker">
						{{ t('wrapped', 'Around your apps') }}
					</p>
					<ul class="story__facts story__apps" role="list">
						<li v-for="(row, i) in appRows"
							:key="row.key"
							:style="{ animationDelay: `${300 + i * 160}ms` }">
							<NcIconSvgWrapper :path="row.icon" :size="32" class="story__tile-icon" />
							<span>{{ row.text }}</span>
						</li>
					</ul>
				</template>

				<template v-else-if="slide === 'github' && stats.github">
					<BigNumber :value="stats.github.contributions" :label="t('wrapped', 'contributions on GitHub')" />
					<p class="story__caption">
						{{ githubBreakdown }}
					</p>
					<YearHeatmap :year="stats.year"
						:days="stats.github.days"
						:label="t('wrapped', 'GitHub contributions per day')" />
					<p v-if="stats.github.topRepos.length > 0" class="story__caption">
						{{ t('wrapped', 'Most commits in {repos}', { repos: stats.github.topRepos.map((repo) => repo.name).join(', ') }) }}
					</p>
				</template>

				<template v-else-if="slide === 'zammad' && stats.zammad">
					<p class="story__kicker">
						{{ t('wrapped', 'On the help desk') }}
					</p>
					<div class="story__pair">
						<BigNumber v-if="stats.zammad.closed > 0" :value="stats.zammad.closed" :label="t('wrapped', 'of your Zammad tickets closed')" />
						<BigNumber v-if="stats.zammad.created > 0" :value="stats.zammad.created" :label="t('wrapped', 'Zammad tickets opened')" />
					</div>
				</template>

				<template v-else-if="slide === 'facts'">
					<p class="story__kicker">
						{{ t('wrapped', 'Did you know?') }}
					</p>
					<ul class="story__facts" role="list">
						<li v-for="(fact, i) in facts"
							:key="fact.id"
							:style="{ animationDelay: `${300 + i * 200}ms` }">
							{{ factText(fact) }}
						</li>
					</ul>
				</template>

				<template v-else-if="slide === 'summary'">
					<ConfettiBurst />
					<RevealTitle class="story__title" :text="t('wrapped', 'That was {year}', { year: stats.year })" />
					<ul class="story__tiles">
						<li v-for="tile in tiles" :key="tile.key">
							<NcIconSvgWrapper :path="tile.icon" :size="28" class="story__tile-icon" />
							<strong>{{ tile.value }}</strong>
							<span>{{ tile.label }}</span>
							<span v-if="tile.change !== null && stats.previous"
								class="story__change"
								:class="{ 'story__change--down': tile.change < 0 }">
								{{ t('wrapped', '{change} vs {year}', { change: formatChange(tile.change, locale), year: stats.previous.year }) }}
							</span>
						</li>
					</ul>
					<p class="story__hint">
						{{ t('wrapped', 'Calculated {date}', { date: formatTimestamp(stats.generatedAt) }) }}
					</p>
					<div class="story__actions">
						<NcButton variant="primary" :disabled="creatingCard" @click="shareCard">
							<template #icon>
								<NcIconSvgWrapper :path="mdiShareVariant" />
							</template>
							{{ t('wrapped', 'Share card') }}
						</NcButton>
						<NcButton variant="secondary" :disabled="refreshing" @click="$emit('refresh')">
							{{ t('wrapped', 'Recalculate') }}
						</NcButton>
					</div>
					<p v-if="shareError" role="alert">
						{{ shareError }}
					</p>
					<p v-if="refreshError" role="alert">
						{{ refreshError }}
					</p>
					<YearPicker :years="stats.years"
						:year="stats.year"
						:disabled="refreshing"
						@select="$emit('year', $event)" />
				</template>
			</div>
		</Transition>

		<div class="story__nav">
			<NcButton variant="secondary"
				:aria-label="t('wrapped', 'Previous slide')"
				@click="go(-1)">
				<template #icon>
					<NcIconSvgWrapper :path="mdiChevronLeft" />
				</template>
			</NcButton>
			<NcButton variant="secondary"
				:aria-label="t('wrapped', 'Next slide')"
				@click="go(1)">
				<template #icon>
					<NcIconSvgWrapper :path="mdiChevronRight" />
				</template>
			</NcButton>
		</div>
	</section>
</template>

<script setup lang="ts">
import { getCurrentUser } from '@nextcloud/auth'
import { getCanonicalLocale, n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { countdownDelay } from '../visuals.ts'
import { buildSlides, faceStyle, flag, slideAt, formatBytes, formatChange, formatDuration, funFacts, persona, type FunFact, type Stats, type TileKey, yearChange } from '../slides.ts'
import { mdiBookmarkOutline, mdiBookOpenPageVariantOutline, mdiCalendar, mdiCalendarCheck, mdiCheckCircle, mdiChefHat, mdiEarth, mdiEmailFastOutline, mdiImage, mdiMessageText, mdiNoteTextOutline, mdiPencil, mdiPhone, mdiShareVariant } from '@mdi/js'
import { renderCard } from '../card.ts'
import AnimatedBackdrop from './AnimatedBackdrop.vue'
import BarChart from './BarChart.vue'
import ClockDial from './ClockDial.vue'
import RevealTitle from './RevealTitle.vue'
import BigNumber from './BigNumber.vue'
import CategoryBars from './CategoryBars.vue'
import ConfettiBurst from './ConfettiBurst.vue'
import YearHeatmap from './YearHeatmap.vue'
import YearPicker from './YearPicker.vue'

const props = defineProps<{ stats: Stats, refreshing: boolean, refreshError: string, focusPicker?: boolean }>()
defineEmits<{ refresh: [], year: [year: number] }>()

// Material Design Icons paths, inlined instead of adding an icon package for two arrows
const mdiChevronLeft = 'M15.41,16.58L10.83,12L15.41,7.41L14,6L8,12L14,18L15.41,16.58Z'
const mdiChevronRight = 'M8.59,16.58L13.17,12L8.59,7.41L10,6L16,12L10,18L8.59,16.58Z'

const currentUser = getCurrentUser()
const user = { uid: currentUser?.uid ?? '', displayName: currentUser?.displayName ?? currentUser?.uid ?? '' }
const locale = getCanonicalLocale()
const slides = computed(() => buildSlides(props.stats))
const index = ref(0)
// A refresh can drop a slide (a disconnected account, a deleted file): stay on the last one instead of a blank page
watch(() => slides.value.length, (length) => {
	index.value = Math.min(index.value, length - 1)
})
const slide = computed(() => slideAt(slides.value, index.value))
const activity = computed(() => props.stats.activity)
const talk = computed(() => props.stats.talk)
const calendar = computed(() => props.stats.calendar)
const currentYear = new Date().getFullYear()
const facts = computed(() => funFacts(props.stats))
const weekdayNames = Array.from({ length: 7 }, (_, d) => new Intl.DateTimeFormat(locale, { weekday: 'long', timeZone: 'UTC' }).format(Date.UTC(2024, 0, 1 + d)))

function factText(fact: FunFact): string {
	switch (fact.id) {
	case 'share-of-year':
		return t('wrapped', 'You showed up on {percent}% of all days this year.', { percent: fact.percent })
	case 'movies':
		return n('wrapped', 'You spent %n hour in calls, that is {movies} movies back to back.', 'You spent %n hours in calls, that is {movies} movies back to back.', fact.hours, { movies: fact.movies })
	case 'weekday':
		return t('wrapped', 'Your most productive day of the week: {weekday}.', { weekday: weekdayNames[fact.weekday] })
	}
}


const months = (month: 'short' | 'long') => Array.from({ length: 12 }, (_, m) => new Intl.DateTimeFormat(locale, { month, timeZone: 'UTC' }).format(Date.UTC(2000, m, 1)))
const monthLabels = months('short')
const monthNames = months('long')
const hourLabels = Array.from({ length: 24 }, (_, h) => new Intl.DateTimeFormat(locale, { hour: 'numeric', timeZone: 'UTC' }).format(Date.UTC(2000, 0, 1, h)))
const formatDate = (date: string) => new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'long', timeZone: 'UTC' }).format(new Date(`${date}T00:00:00Z`))
const formatTimestamp = (seconds: number) => new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(seconds * 1000)
const fileUrl = (fileId: number) => generateUrl('/f/{fileId}', { fileId })
const previewUrl = (fileId: number) => `${generateUrl('/core/preview')}?${new URLSearchParams({ fileId: String(fileId), x: '256', y: '256', a: '0' })}`

// Keeps the photo's shape, so the face box maps onto it (see faceStyle)
const facePreviewUrl = (fileId: number) => `${generateUrl('/core/preview')}?${new URLSearchParams({ fileId: String(fileId), x: '512', y: '512', a: '1' })}`

/** One line per app that had something this year */
const appRows = computed(() => {
	const { notes, mail, collectives, cookbook, bookmarks } = props.stats.apps
	const rows: { key: string, icon: string, text: string }[] = []
	if (notes) {
		rows.push({ key: 'notes', icon: mdiNoteTextOutline, text: n('wrapped', '%n note written or edited', '%n notes written or edited', notes.edited) })
	}
	if (mail) {
		const sent = n('wrapped', '%n mail sent', '%n mails sent', mail.sent)
		const names = mail.topRecipients.map((recipient) => recipient.name).join(', ')
		rows.push({ key: 'mail', icon: mdiEmailFastOutline, text: names ? t('wrapped', '{sent}, mostly to {names}', { sent, names }) : sent })
	}
	if (collectives) {
		const pages = n('wrapped', '%n page shaped in Collectives', '%n pages shaped in Collectives', collectives.pages)
		rows.push({ key: 'collectives', icon: mdiBookOpenPageVariantOutline, text: collectives.topCollective ? t('wrapped', '{pages}, most in {collective}', { pages, collective: collectives.topCollective }) : pages })
	}
	if (cookbook) {
		rows.push({ key: 'cookbook', icon: mdiChefHat, text: n('wrapped', '%n recipe saved', '%n recipes saved', cookbook.saved) })
	}
	if (bookmarks) {
		const added = n('wrapped', '%n bookmark added', '%n bookmarks added', bookmarks.added)
		rows.push({ key: 'bookmarks', icon: mdiBookmarkOutline, text: bookmarks.topDomain ? t('wrapped', '{added}, most from {domain}', { added, domain: bookmarks.topDomain }) : added })
	}
	return rows
})

const githubBreakdown = computed(() => {
	const github = props.stats.github
	return github === null
		? ''
		: [
				github.commits > 0 ? n('wrapped', '%n commit', '%n commits', github.commits) : '',
				github.pullRequests > 0 ? n('wrapped', '%n pull request', '%n pull requests', github.pullRequests) : '',
				github.reviews > 0 ? n('wrapped', '%n review', '%n reviews', github.reviews) : '',
				github.issues > 0 ? n('wrapped', '%n issue', '%n issues', github.issues) : '',
			].filter(Boolean).join(' · ')
})

const regionNames = new Intl.DisplayNames(locale, { type: 'region' })
const countries = computed(() => Object.keys(props.stats.photos.countries)
	.map((code) => ({ code, name: regionNames.of(code.toUpperCase()) ?? code })))
const topPlaces = computed(() => Object.keys(props.stats.photos.topPlaces).slice(0, 3))

function breakdown(person: Stats['people'][number]): string {
	return [
		person.shares > 0 ? n('wrapped', '%n share', '%n shares', person.shares) : '',
		person.calls > 0 ? n('wrapped', '%n call', '%n calls', person.calls) : '',
		person.messages > 0 ? n('wrapped', '%n message', '%n messages', person.messages) : '',
	].filter(Boolean).join(' · ')
}

function personaLabel(hour: number): string {
	return {
		'early-bird': t('wrapped', 'an early bird'),
		daytime: t('wrapped', 'a daytime hero'),
		evening: t('wrapped', 'an evening regular'),
		'night-owl': t('wrapped', 'a night owl'),
	}[persona(hour)]
}

const categoryLabels: Record<string, string> = {
	documents: t('wrapped', 'Documents'),
	spreadsheets: t('wrapped', 'Spreadsheets'),
	presentations: t('wrapped', 'Presentations'),
	images: t('wrapped', 'Images'),
	videos: t('wrapped', 'Videos'),
	audio: t('wrapped', 'Audio'),
	other: t('wrapped', 'Other'),
}
const categoryRows = computed(() => Object.entries(props.stats.files.categories)
	.filter(([, category]) => category.files > 0)
	.sort(([, a], [, b]) => b.files - a.files)
	.map(([key, category]) => ({ label: categoryLabels[key] ?? key, files: category.files })))

const tiles = computed(() => {
	const number = new Intl.NumberFormat(locale)
	const { activity, sharing, talk, calendar, photos, previous } = props.stats
	const rows: [TileKey, number | undefined, string][] = [
		['activeDays', activity?.activeDays, t('wrapped', 'active days')],
		['edited', activity?.edited, t('wrapped', 'edits saved')],
		['shares', sharing.created, t('wrapped', 'shares')],
		['messages', talk?.total, t('wrapped', 'messages')],
		['callMinutes', props.stats.calls?.minutes, t('wrapped', 'minutes in calls')],
		['done', (activity?.tasksCompleted ?? 0) + (activity?.deck?.cardsDone ?? 0), t('wrapped', 'things done')],
		['countries', countries.value.length, t('wrapped', 'countries')],
		['events', calendar?.total, t('wrapped', 'events')],
		['photos', photos.total, t('wrapped', 'photos')],
	]
	return rows
		.filter((row): row is [TileKey, number, string] => typeof row[1] === 'number' && row[1] > 0)
		.map(([key, value, label]) => ({ key, icon: tileIcons[key], value: number.format(value), label, change: yearChange(value, previous?.tiles[key], props.stats.year) }))
})

const tileIcons: Record<TileKey, string> = {
	activeDays: mdiCalendarCheck,
	edited: mdiPencil,
	shares: mdiShareVariant,
	messages: mdiMessageText,
	callMinutes: mdiPhone,
	done: mdiCheckCircle,
	countries: mdiEarth,
	events: mdiCalendar,
	photos: mdiImage,
}

const creatingCard = ref(false)
const shareError = ref('')

/** The system share sheet where the browser shares files, a download otherwise or when sharing fails */
async function shareCard() {
	creatingCard.value = true
	shareError.value = ''
	try {
		const title = t('wrapped', 'My {year}, wrapped', { year: props.stats.year })
		const blob = await renderCard({
			kicker: user.displayName,
			title,
			tiles: tiles.value.map(({ icon, value, label }) => ({ icon, value, label })),
			footer: t('wrapped', 'Nextcloud Wrapped'),
		})
		const file = new File([blob], `wrapped-${props.stats.year}.png`, { type: 'image/png' })
		if (navigator.canShare?.({ files: [file] })) {
			try {
				await navigator.share({ files: [file], title })
				return
			} catch (e) {
				if ((e as Error).name === 'AbortError') {
					return
				}
			}
		}
		const url = URL.createObjectURL(file)
		Object.assign(document.createElement('a'), { href: url, download: file.name }).click()
		setTimeout(() => URL.revokeObjectURL(url), 1000)
	} catch {
		shareError.value = t('wrapped', 'The card could not be created.')
	} finally {
		creatingCard.value = false
	}
}

const direction = ref<'forward' | 'back'>('forward')

function go(step: number) {
	direction.value = step < 0 ? 'back' : 'forward'
	index.value = Math.min(Math.max(index.value + step, 0), slides.value.length - 1)
}

/** Story-style navigation: the left third goes back, the rest goes forward */
function onClick(event: MouseEvent) {
	if ((event.target as HTMLElement).closest('button, a')) {
		return
	}
	const box = (event.currentTarget as HTMLElement).getBoundingClientRect()
	go(event.clientX - box.left < box.width / 3 ? -1 : 1)
}

function onKey(event: KeyboardEvent) {
	if ((event.target as HTMLElement).closest('input, textarea, select, [contenteditable]')) {
		return
	}
	if (event.key === 'ArrowRight') {
		go(1)
	} else if (event.key === 'ArrowLeft') {
		go(-1)
	}
}
const root = ref<HTMLElement | null>(null)
onMounted(() => {
	window.addEventListener('keydown', onKey)
	// After picking a year the old story is gone, keep keyboard users on the picker
	if (props.focusPicker) {
		root.value?.querySelector<HTMLElement>('[aria-current="true"]')?.focus()
	}
})
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<style scoped>
.story {
	position: relative;
	display: flex;
	flex-direction: column;
	height: 100%;
	min-height: 560px;
	overflow: hidden;
	color: #fff;
	cursor: pointer;
	user-select: none;
	isolation: isolate;
}

.story__progress {
	display: flex;
	margin: 0;
	list-style: none;
	gap: 6px;
	padding: 16px 24px 0;
}

.story__segment {
	flex: 1;
	height: 4px;
	border-radius: 2px;
	background: rgb(255 255 255 / 30%);
	transition: background 300ms;
}

.story__segment--done {
	background: #fff;
}

.story__slide {
	flex: 1;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	gap: 24px;
	padding: 24px;
	text-align: center;
}

.story__title {
	margin: 0;
	font-size: clamp(2.5rem, 7vw, 5rem);
	font-weight: 800;
	line-height: 1.05;
	letter-spacing: -0.03em;
	color: inherit;
}

.story__kicker {
	font-size: 1.5rem;
	opacity: 0.85;
}

.story__caption {
	max-width: 36em;
	font-size: 1.25rem;
}

.story__highlight {
	display: block;
	font-size: 2rem;
	overflow-wrap: anywhere;
}

.story__hint {
	opacity: 0.7;
}

.story__pair {
	display: flex;
	flex-wrap: wrap;
	justify-content: center;
	gap: 48px;
}

.story__people {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	justify-content: center;
	gap: 32px;
	margin: 0;
	list-style: none;
}

.story__people li,
.story__flags li {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 6px;
	animation: pop 600ms cubic-bezier(0.2, 0.8, 0.2, 1.3) both;
}

.story__person--first {
	order: -1;
	font-size: 1.2em;
}

.story__breakdown {
	font-size: 0.9rem;
	opacity: 0.8;
}

.story__flags {
	display: flex;
	flex-wrap: wrap;
	justify-content: center;
	gap: 20px;
	max-width: 720px;
	margin: 0;
	list-style: none;
}

.story__flag {
	font-size: 3.5rem;
	line-height: 1;
}

.story__months {
	display: grid;
	grid-template-columns: repeat(6, min(120px, 12vh, 13vw));
	gap: 12px 8px;
	margin: 0;
	list-style: none;
}

.story__months li {
	display: flex;
	flex-direction: column;
	gap: 4px;
	font-size: 0.9rem;
	animation: pop 500ms cubic-bezier(0.2, 0.8, 0.2, 1.2) both;
}

.story__months img {
	width: 100%;
	aspect-ratio: 1;
	object-fit: cover;
	border-radius: 12px;
	box-shadow: 0 8px 24px rgb(0 0 0 / 35%);
}

.story__ranking {
	display: flex;
	flex-direction: column;
	gap: 10px;
	margin: 0;
	list-style: none;
	counter-reset: rank;
}

.story__ranking li {
	display: flex;
	align-items: baseline;
	justify-content: center;
	gap: 12px;
	counter-increment: rank;
	animation: pop 600ms cubic-bezier(0.2, 0.8, 0.2, 1.3) both;
}

.story__ranking li::before {
	content: counter(rank) / "";
	font-weight: 800;
	opacity: 0.6;
}

.story__ranking-name {
	font-size: 1.6rem;
	font-weight: 700;
	color: inherit;
	overflow-wrap: anywhere;
}

a.story__ranking-name {
	text-decoration: underline;
	text-decoration-thickness: 2px;
	text-underline-offset: 4px;
}

@keyframes pop {
	from {
		opacity: 0;
		transform: scale(0.6) rotate(-6deg);
	}
}

/* Number 1 of a countdown lands bigger, with a short glow */
.story__people li.story__winner,
.story__ranking li.story__winner {
	animation: crown 900ms cubic-bezier(0.2, 0.8, 0.2, 1.4) both;
}

@keyframes crown {
	from {
		opacity: 0;
		transform: scale(1.8);
		filter: blur(8px);
	}
	60% {
		filter: drop-shadow(0 0 24px rgb(255 255 255 / 70%));
	}
}

.story__tiles {
	display: flex;
	flex-wrap: wrap;
	justify-content: center;
	gap: 16px;
	max-width: 760px;
}

.story__tiles li {
	display: flex;
	width: 170px;
	flex-direction: column;
	padding: 20px;
	border-radius: 20px;
	background: rgb(255 255 255 / 14%);
	backdrop-filter: blur(8px);
}

.story__change {
	align-self: flex-start;
	margin-top: 6px;
	padding: 2px 8px;
	border-radius: 999px;
	background: rgb(255 255 255 / 22%);
	font-size: 0.85rem;
	font-weight: 600;
	font-variant-numeric: tabular-nums;
}

.story__change--down {
	background: rgb(0 0 0 / 22%);
}

.story__facts {
	display: flex;
	flex-direction: column;
	gap: 20px;
	max-width: 32em;
	margin: 0;
	list-style: none;
	font-size: clamp(1.25rem, 3vw, 1.75rem);
	font-weight: 600;
}

.story__facts li {
	padding: 20px 24px;
	border-radius: 20px;
	background: rgb(255 255 255 / 14%);
	backdrop-filter: blur(8px);
	animation: pop 600ms cubic-bezier(0.2, 0.8, 0.2, 1.3) both;
}

.story__tile-icon {
	opacity: 0.85;
}

.story__apps li {
	display: flex;
	align-items: center;
	gap: 16px;
	text-align: start;
}

.story__face {
	display: block;
	width: 96px;
	height: 96px;
	border-radius: 50%;
	background-color: rgb(255 255 255 / 14%);
	background-repeat: no-repeat;
	box-shadow: 0 8px 24px rgb(0 0 0 / 35%);
}

.story__person--first .story__face {
	width: 144px;
	height: 144px;
}

.story__actions {
	display: flex;
	flex-wrap: wrap;
	justify-content: center;
	gap: 12px;
}

.story__tiles strong {
	font-size: 2.75rem;
	font-weight: 800;
	font-variant-numeric: tabular-nums;
}

.story__nav {
	display: flex;
	justify-content: space-between;
	padding: 0 24px 24px;
}

.story__slide > * {
	animation: rise 800ms cubic-bezier(0.2, 0.8, 0.2, 1) both;
}

.story__slide > :nth-child(2) { animation-delay: 120ms; }
.story__slide > :nth-child(3) { animation-delay: 240ms; }
.story__slide > :nth-child(4) { animation-delay: 360ms; }
.story__slide > :nth-child(5) { animation-delay: 480ms; }
.story__slide > :nth-child(6) { animation-delay: 600ms; }

@keyframes rise {
	from {
		opacity: 0;
		transform: translateY(28px);
	}
}

.slide-enter-active,
.slide-leave-active {
	transition: opacity 350ms ease, transform 350ms ease;
}

.slide-enter-from {
	opacity: 0;
	transform: translateX(48px) scale(0.98);
}

.slide-leave-to {
	opacity: 0;
	transform: translateX(-48px) scale(0.98);
}

.story[data-direction='back'] .slide-enter-from {
	transform: translateX(-48px) scale(0.98);
}

.story[data-direction='back'] .slide-leave-to {
	transform: translateX(48px) scale(0.98);
}

@media (prefers-reduced-motion: reduce) {
	.story__slide > *,
	.story__people li,
	.story__flags li,
	.story__ranking li,
	.story__facts li,
	.story__months li,
	.story__people li.story__winner,
	.story__ranking li.story__winner {
		animation: none;
	}

	.slide-enter-active,
	.slide-leave-active {
		transition: opacity 150ms;
	}

	.slide-enter-from,
	.slide-leave-to,
	.story[data-direction='back'] .slide-enter-from,
	.story[data-direction='back'] .slide-leave-to {
		transform: none;
	}
}
</style>
