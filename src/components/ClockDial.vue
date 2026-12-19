<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<svg class="clock" viewBox="-148 -148 296 296" role="img" :aria-label="label">
		<circle :r="INNER - 6" class="clock__face" />
		<g v-for="(value, hour) in values" :key="hour" :transform="`rotate(${hour * 15})`">
			<title>{{ labels[hour] }}: {{ value }}</title>
			<rect class="clock__bar"
				:class="{ 'clock__bar--peak': hour === highlight }"
				:style="{ animationDelay: `${hour * 30}ms` }"
				x="-4"
				:y="-(INNER + barLength(value))"
				width="8"
				:height="barLength(value)"
				rx="4" />
		</g>
		<text v-for="hour in [0, 6, 12, 18]"
			:key="hour"
			v-bind="clockPoint(hour, OUTER + 16)"
			class="clock__label"
			text-anchor="middle"
			dominant-baseline="middle">{{ labels[hour] }}</text>
		<line v-if="highlight !== null"
			class="clock__hand"
			:style="{ '--angle': `${highlight * 15}deg` }"
			x1="0"
			y1="0"
			x2="0"
			:y2="-(INNER - 14)" />
		<circle r="5" class="clock__pin" />
	</svg>
</template>

<script setup lang="ts">
import { clockPoint } from '../visuals.ts'

const props = defineProps<{
	values: number[]
	labels: string[]
	highlight: number | null
	label: string
}>()

const INNER = 44
const OUTER = 100
const max = Math.max(1, ...props.values)
const barLength = (value: number) => Math.max(4, (value / max) * (OUTER - INNER))
</script>

<style scoped>
.clock {
	width: min(100%, 300px, 36vh);
	fill: currentColor;
	stroke: currentColor;
}

.clock__face {
	fill: rgb(255 255 255 / 8%);
	stroke: none;
}

.clock__bar {
	stroke: none;
	opacity: 0.45;
	transform-box: fill-box;
	transform-origin: bottom;
	animation: grow 700ms cubic-bezier(0.2, 0.8, 0.2, 1) both;
}

.clock__bar--peak {
	opacity: 1;
}

.clock__label {
	stroke: none;
	font-size: 13px;
	opacity: 0.8;
}

/* Sweeps from midnight to the busiest hour once the bars are in */
.clock__hand {
	stroke-width: 4;
	stroke-linecap: round;
	transform: rotate(var(--angle));
	animation: sweep 1400ms 700ms cubic-bezier(0.3, 0.7, 0.2, 1.1) both;
}

.clock__pin {
	stroke: none;
}

@keyframes grow {
	from { transform: scaleY(0); }
}

@keyframes sweep {
	from { transform: rotate(0deg); }
}

@media (prefers-reduced-motion: reduce) {
	.clock__bar,
	.clock__hand {
		animation: none;
	}
}
</style>
