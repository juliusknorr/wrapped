<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<h2 class="reveal-title">
		<span class="hidden-visually">{{ text }}</span>
		<span aria-hidden="true">
			<template v-for="(part, i) in titleWords(text)" :key="i">
				<span v-if="part.trim()"
					class="reveal-title__word"
					:style="{ animationDelay: `${200 + i * 70}ms` }">{{ part }}</span>
				<template v-else>{{ part }}</template>
			</template>
		</span>
	</h2>
</template>

<script setup lang="ts">
import { titleWords } from '../visuals.ts'

defineProps<{ text: string }>()
</script>

<style scoped>
.reveal-title__word {
	display: inline-block;
	animation: word 650ms cubic-bezier(0.2, 0.8, 0.2, 1.2) both;
}

@keyframes word {
	from {
		opacity: 0;
		transform: translateY(0.5em) rotate(4deg);
		filter: blur(6px);
	}
}

@media (prefers-reduced-motion: reduce) {
	.reveal-title__word {
		animation: none;
	}
}
</style>
