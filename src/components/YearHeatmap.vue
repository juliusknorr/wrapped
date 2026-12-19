<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<svg class="heatmap"
		:viewBox="`0 0 ${columns * STEP} ${7 * STEP}`"
		role="img"
		:aria-label="label">
		<rect v-for="cell in cells"
			:key="cell.date"
			:x="cell.column * STEP"
			:y="cell.row * STEP"
			:width="STEP - 3"
			:height="STEP - 3"
			rx="3"
			class="heatmap__cell"
			:style="{ animationDelay: `${cell.column * 18 + cell.row * 30}ms` }"
			:opacity="cell.opacity">
			<title>{{ cell.date }}: {{ cell.count }}</title>
		</rect>
		<rect v-for="(cell, day) in streakCells"
			:key="`streak-${cell.date}`"
			:x="cell.column * STEP - 1"
			:y="cell.row * STEP - 1"
			:width="STEP - 1"
			:height="STEP - 1"
			rx="4"
			class="heatmap__streak"
			:style="{ animationDelay: `${traceDelay(day, streakCells.length)}ms` }" />
	</svg>
</template>

<script setup lang="ts">
import { traceDelay } from '../visuals.ts'

const props = defineProps<{
	year: number
	days: Record<string, number>
	label: string
	/** Traced in a highlight once the year has filled in */
	streak?: { start: string, end: string } | null
}>()

const STEP = 15
const max = Math.max(1, ...Object.values(props.days))
const firstWeekday = (new Date(Date.UTC(props.year, 0, 1)).getUTCDay() + 6) % 7
const length = new Date(Date.UTC(props.year, 1, 29)).getUTCMonth() === 1 ? 366 : 365

const cells = Array.from({ length }, (_, i) => {
	const date = new Date(Date.UTC(props.year, 0, 1 + i)).toISOString().slice(0, 10)
	const count = props.days[date] ?? 0
	return {
		date,
		count,
		column: Math.floor((i + firstWeekday) / 7),
		row: (i + firstWeekday) % 7,
		// Square root so a few very busy days don't wash out the rest
		opacity: count === 0 ? 0.12 : 0.3 + 0.7 * Math.sqrt(count / max),
	}
})
const columns = cells[cells.length - 1].column + 1
const streak = props.streak
const streakCells = streak ? cells.filter(cell => cell.date >= streak.start && cell.date <= streak.end) : []
</script>

<style scoped>
.heatmap {
	width: min(100%, 860px);
	fill: currentColor;
}

/* Fills in as a wave from January to December */
.heatmap__cell {
	transform-box: fill-box;
	transform-origin: center;
	animation: appear 500ms cubic-bezier(0.2, 0.8, 0.2, 1.3) both;
}

@keyframes appear {
	from { transform: scale(0); }
}

.heatmap__streak {
	fill: currentColor;
	fill-opacity: 0.3;
	stroke: currentColor;
	stroke-width: 2;
	transform-box: fill-box;
	transform-origin: center;
	animation: trace 450ms cubic-bezier(0.2, 0.8, 0.2, 1.4) both;
}

@keyframes trace {
	from {
		opacity: 0;
		transform: scale(1.8);
	}
}

@media (prefers-reduced-motion: reduce) {
	.heatmap__cell,
	.heatmap__streak { animation: none; }
}
</style>
