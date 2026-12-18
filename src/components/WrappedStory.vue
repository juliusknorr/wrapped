<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="story"
		:style="{ '--hue': `${index * 38}deg` }"
		:aria-label="t('wrapped', 'Your {year} in review', { year: stats.year })"
		@click="onClick">
		<div class="story__backdrop" aria-hidden="true">
			<span class="story__blob story__blob--one" />
			<span class="story__blob story__blob--two" />
		</div>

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
					<h2 class="story__title">
						{{ t('wrapped', 'Your {year}, wrapped', { year: stats.year }) }}
					</h2>
					<p class="story__hint">
						{{ t('wrapped', 'Tap or press → to start') }}
					</p>
				</template>

				<template v-else-if="slide === 'days' && activity">
					<p class="story__kicker">
						{{ t('wrapped', 'You showed up on') }}
					</p>
					<BigNumber :value="activity.activeDays" :label="t('wrapped', 'days this year')" />
					<YearHeatmap :year="stats.year"
						:days="activity.days"
						:label="t('wrapped', 'Activity per day')" />
					<p v-if="activity.busiestDay" class="story__caption">
						{{ t('wrapped', 'Your busiest day was {date}, with {count} actions', {
							date: formatDate(activity.busiestDay.date),
							count: activity.busiestDay.count,
						}) }}
					</p>
				</template>

				<template v-else-if="slide === 'files' && activity">
					<div class="story__pair">
						<BigNumber :value="activity.created" :label="t('wrapped', 'files created')" />
						<BigNumber :value="activity.edited" :label="t('wrapped', 'edits saved')" />
					</div>
					<p v-if="activity.mostEdited" class="story__caption">
						{{ t('wrapped', 'You kept coming back to') }}
						<strong class="story__highlight">{{ activity.mostEdited.name }}</strong>
						{{ n('wrapped', '%n edit', '%n edits', activity.mostEdited.edits) }}
					</p>
				</template>

				<template v-else-if="slide === 'rhythm' && activity && activity.peakHour !== null">
					<p class="story__kicker">
						{{ t('wrapped', 'You are') }}
					</p>
					<h2 class="story__title">
						{{ personaLabel(activity.peakHour) }}
					</h2>
					<BarChart :values="activity.hours"
						:labels="hourLabels"
						:highlight="activity.peakHour"
						:label-every="3"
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
					<template v-if="stats.sharing.topRecipients.length > 0">
						<p class="story__caption">
							{{ t('wrapped', 'You shared most with') }}
						</p>
						<ul class="story__people">
							<li v-for="person in stats.sharing.topRecipients" :key="person.uid">
								<NcAvatar :user="person.uid"
									:display-name="person.displayName"
									:size="72"
									hide-status
									disable-menu />
								<span>{{ person.displayName }}</span>
							</li>
						</ul>
					</template>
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
					<BarChart :values="calendar.months"
						:labels="monthLabels"
						:highlight="calendar.busiestMonth"
						:label="t('wrapped', 'Events per month')" />
					<p v-if="calendar.busiestMonth !== null" class="story__caption">
						{{ t('wrapped', '{month} was your busiest month', { month: monthNames[calendar.busiestMonth] }) }}
					</p>
				</template>

				<template v-else-if="slide === 'photos'">
					<BigNumber :value="stats.photos.total" :label="t('wrapped', 'photos and videos')" />
					<div class="story__collage">
						<img v-for="(fileId, i) in stats.photos.samples"
							:key="fileId"
							:src="previewUrl(fileId)"
							:style="{ animationDelay: `${i * 90}ms` }"
							alt=""
							loading="lazy">
					</div>
					<p v-if="stats.photos.busiestMonth !== null" class="story__caption">
						{{ t('wrapped', 'Most of them from {month}', { month: monthNames[stats.photos.busiestMonth] }) }}
					</p>
				</template>

				<template v-else-if="slide === 'summary'">
					<h2 class="story__title">
						{{ t('wrapped', 'That was {year}', { year: stats.year }) }}
					</h2>
					<ul class="story__tiles">
						<li v-for="tile in tiles" :key="tile.label">
							<strong>{{ tile.value }}</strong>
							<span>{{ tile.label }}</span>
						</li>
					</ul>
					<p class="story__hint">
						{{ t('wrapped', 'Calculated {date}', { date: formatTimestamp(stats.generatedAt) }) }}
					</p>
					<NcButton variant="secondary" :disabled="refreshing" @click="$emit('refresh')">
						{{ t('wrapped', 'Recalculate') }}
					</NcButton>
					<p v-if="refreshError" role="alert">
						{{ refreshError }}
					</p>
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
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { buildSlides, formatBytes, persona, type Stats } from '../slides.ts'
import BarChart from './BarChart.vue'
import BigNumber from './BigNumber.vue'
import CategoryBars from './CategoryBars.vue'
import YearHeatmap from './YearHeatmap.vue'

const props = defineProps<{ stats: Stats, refreshing: boolean, refreshError: string }>()
defineEmits<{ refresh: [] }>()

// Material Design Icons paths, inlined instead of adding an icon package for two arrows
const mdiChevronLeft = 'M15.41,16.58L10.83,12L15.41,7.41L14,6L8,12L14,18L15.41,16.58Z'
const mdiChevronRight = 'M8.59,16.58L13.17,12L8.59,7.41L10,6L16,12L10,18L8.59,16.58Z'

const currentUser = getCurrentUser()
const user = { uid: currentUser?.uid ?? '', displayName: currentUser?.displayName ?? currentUser?.uid ?? '' }
const locale = getCanonicalLocale()
const slides = computed(() => buildSlides(props.stats))
const index = ref(0)
const slide = computed(() => slides.value[index.value])
const activity = computed(() => props.stats.activity)
const talk = computed(() => props.stats.talk)
const calendar = computed(() => props.stats.calendar)

const months = (month: 'short' | 'long') => Array.from({ length: 12 }, (_, m) => new Intl.DateTimeFormat(locale, { month, timeZone: 'UTC' }).format(Date.UTC(2000, m, 1)))
const monthLabels = months('short')
const monthNames = months('long')
const hourLabels = Array.from({ length: 24 }, (_, h) => new Intl.DateTimeFormat(locale, { hour: 'numeric', timeZone: 'UTC' }).format(Date.UTC(2000, 0, 1, h)))
const formatDate = (date: string) => new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'long', timeZone: 'UTC' }).format(new Date(`${date}T00:00:00Z`))
const formatTimestamp = (seconds: number) => new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(seconds * 1000)
const previewUrl = (fileId: number) => `${generateUrl('/core/preview')}?${new URLSearchParams({ fileId: String(fileId), x: '256', y: '256', a: '0' })}`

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
	const { activity, sharing, talk, calendar, photos } = props.stats
	return [
		[activity?.activeDays, t('wrapped', 'active days')],
		[activity?.edited, t('wrapped', 'edits saved')],
		[sharing.created, t('wrapped', 'shares')],
		[talk?.total, t('wrapped', 'messages')],
		[calendar?.total, t('wrapped', 'events')],
		[photos.total, t('wrapped', 'photos')],
	]
		.filter((tile): tile is [number, string] => typeof tile[0] === 'number' && tile[0] > 0)
		.map(([value, label]) => ({ value: number.format(value), label }))
})

function go(step: number) {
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
onMounted(() => window.addEventListener('keydown', onKey))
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

.story__backdrop {
	position: absolute;
	inset: 0;
	z-index: -1;
	background: linear-gradient(135deg,
		color-mix(in oklab, var(--color-primary-element) 75%, black),
		color-mix(in oklab, var(--color-primary-element) 35%, black));
	filter: hue-rotate(var(--hue));
	transition: filter 600ms ease;
}

.story__blob {
	position: absolute;
	width: 60vmax;
	height: 60vmax;
	border-radius: 50%;
	background: var(--color-primary-element);
	filter: blur(80px);
	opacity: 0.45;
	animation: drift 18s ease-in-out infinite alternate;
}

.story__blob--one {
	top: -30vmax;
	left: -20vmax;
}

.story__blob--two {
	right: -25vmax;
	bottom: -35vmax;
	background: color-mix(in oklab, var(--color-primary-element) 50%, white);
	animation-duration: 23s;
}

@keyframes drift {
	to { transform: translate(10vmax, 8vmax) scale(1.15); }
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
	justify-content: center;
	gap: 24px;
}

.story__people li {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 8px;
}

.story__collage {
	display: grid;
	grid-template-columns: repeat(3, min(140px, 13vh));
	gap: 8px;
}

.story__collage img {
	width: 100%;
	aspect-ratio: 1;
	object-fit: cover;
	border-radius: 12px;
	box-shadow: 0 8px 24px rgb(0 0 0 / 35%);
	animation: pop 500ms cubic-bezier(0.2, 0.8, 0.2, 1.2) both;
}

@keyframes pop {
	from {
		opacity: 0;
		transform: scale(0.6) rotate(-6deg);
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

.slide-enter-active,
.slide-leave-active {
	transition: opacity 350ms ease, transform 350ms ease;
}

.slide-enter-from {
	opacity: 0;
	transform: translateY(24px) scale(0.98);
}

.slide-leave-to {
	opacity: 0;
	transform: translateY(-24px);
}

@media (prefers-reduced-motion: reduce) {
	.story__blob,
	.story__collage img {
		animation: none;
	}

	.slide-enter-active,
	.slide-leave-active {
		transition: opacity 150ms;
	}

	.slide-enter-from,
	.slide-leave-to {
		transform: none;
	}
}
</style>
