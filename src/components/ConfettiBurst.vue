<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="confetti" aria-hidden="true">
		<span v-for="(piece, i) in pieces"
			:key="i"
			class="confetti__piece"
			:style="piece" />
	</div>
</template>

<script setup lang="ts">
const colors = ['#fff', 'var(--color-primary-element-light)', '#ffd166', '#ff7ab6', '#5ee7df']
const pieces = Array.from({ length: 36 }, (_, i) => {
	const angle = (i / 36) * Math.PI * 2
	const distance = 30 + (i * 17) % 25
	return {
		background: colors[i % colors.length],
		'--x': `${Math.cos(angle) * distance}vw`,
		'--y': `${Math.sin(angle) * distance * 0.6 - 10}vh`,
		'--spin': `${(i % 2 ? 1 : -1) * (360 + i * 20)}deg`,
		animationDelay: `${(i % 6) * 40}ms`,
	}
})
</script>

<style scoped>
.confetti {
	position: absolute;
	inset: 0;
	display: grid;
	place-items: center;
	pointer-events: none;
}

.confetti__piece {
	grid-area: 1 / 1;
	width: 10px;
	height: 16px;
	border-radius: 2px;
	opacity: 0;
	animation: burst 2200ms cubic-bezier(0.1, 0.7, 0.3, 1) both;
}

@keyframes burst {
	0% {
		opacity: 1;
		transform: translate(0, 0) rotate(0);
	}

	70% {
		opacity: 1;
	}

	100% {
		opacity: 0;
		transform: translate(var(--x), calc(var(--y) + 20vh)) rotate(var(--spin));
	}
}

@media (prefers-reduced-motion: reduce) {
	.confetti {
		display: none;
	}
}
</style>
