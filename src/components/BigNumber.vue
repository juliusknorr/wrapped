<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="big-number">
		<span class="big-number__value" aria-hidden="true">
			<span v-for="(part, i) in parts" :key="i" class="big-number__cell">
				<template v-if="part.digit === null">{{ part.char }}</template>
				<span v-else
					class="big-number__reel"
					:style="{
						transform: rolled ? `translateY(-${10 + part.digit}em)` : 'none',
						transitionDuration: `${900 + i * 150}ms`,
					}">
					<span v-for="d in 20" :key="d">{{ (d - 1) % 10 }}</span>
				</span>
			</span>
		</span>
		<span class="hidden-visually">{{ formatted }}</span>
		<span class="big-number__label">{{ label }}</span>
	</div>
</template>

<script setup lang="ts">
import { getCanonicalLocale } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import { odometerDigits } from '../visuals.ts'

const props = defineProps<{ value: number, label: string }>()

const formatted = new Intl.NumberFormat(getCanonicalLocale()).format(props.value)
const parts = odometerDigits(formatted)

// Reels start at 0 and roll once painted, through one full turn to their digit
const rolled = ref(false)
onMounted(() => requestAnimationFrame(() => requestAnimationFrame(() => {
	rolled.value = true
})))
</script>

<style scoped>
.big-number {
	display: flex;
	flex-direction: column;
	align-items: center;
}

.big-number__value {
	display: flex;
	font-size: clamp(4rem, 13vw, 9rem);
	font-weight: 800;
	line-height: 1;
	letter-spacing: -0.04em;
	font-variant-numeric: tabular-nums;
	/* One box per character: keep digits in order in right-to-left languages */
	direction: ltr;
}

.big-number__cell {
	display: inline-block;
	height: 1em;
	overflow: hidden;
	white-space: pre;
}

.big-number__reel {
	display: flex;
	flex-direction: column;
	transition-property: transform;
	transition-timing-function: cubic-bezier(0.15, 0.85, 0.25, 1);
}

.big-number__reel > span {
	height: 1em;
}

.big-number__label {
	font-size: 1.25rem;
	opacity: 0.85;
}

@media (prefers-reduced-motion: reduce) {
	.big-number__reel {
		transition: none;
	}
}
</style>
