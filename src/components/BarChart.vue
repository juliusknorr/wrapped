<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<svg class="bar-chart"
		:viewBox="`0 0 ${values.length * STEP} ${HEIGHT + 24}`"
		role="img"
		:aria-label="label">
		<g v-for="(value, i) in values" :key="i">
			<title>{{ labels[i] }}: {{ value }}</title>
			<rect class="bar-chart__bar"
				:style="{ animationDelay: `${i * 40}ms` }"
				:x="i * STEP + 3"
				:y="HEIGHT - barHeight(value)"
				:width="STEP - 6"
				:height="barHeight(value)"
				rx="4"
				:opacity="i === highlight ? 1 : 0.45" />
			<text v-if="showLabel(i)"
				:x="i * STEP + STEP / 2"
				:y="HEIGHT + 18"
				text-anchor="middle">{{ labels[i] }}</text>
		</g>
	</svg>
</template>

<script setup lang="ts">
const props = defineProps<{
	values: number[]
	labels: string[]
	highlight: number | null
	label: string
	/** Show every nth label, for dense charts like 24 hours */
	labelEvery?: number
}>()

const STEP = 40
const HEIGHT = 180
const max = Math.max(1, ...props.values)
const barHeight = (value: number) => Math.max(4, (value / max) * HEIGHT)
const showLabel = (i: number) => i % (props.labelEvery ?? 1) === 0
</script>

<style scoped>
.bar-chart {
	width: min(100%, 640px);
	fill: currentColor;
	font-size: 14px;
}

.bar-chart__bar {
	transform-box: fill-box;
	transform-origin: bottom;
	animation: grow 700ms cubic-bezier(0.2, 0.8, 0.2, 1) both;
}

@keyframes grow {
	from { transform: scaleY(0); }
}

@media (prefers-reduced-motion: reduce) {
	.bar-chart__bar { animation: none; }
}
</style>
