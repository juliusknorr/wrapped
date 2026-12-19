<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="backdrop" aria-hidden="true">
		<div class="backdrop__aurora">
			<span class="backdrop__blob backdrop__blob--one" />
			<span class="backdrop__blob backdrop__blob--two" />
			<span class="backdrop__blob backdrop__blob--three" />
		</div>
		<span v-for="(particle, i) in particles"
			:key="i"
			class="backdrop__particle"
			:style="particle" />
	</div>
</template>

<script setup lang="ts">
// Fixed pseudo-random layout so the particles don't jump when the component re-renders
const particles = Array.from({ length: 14 }, (_, i) => {
	const seed = (i * 7919) % 100
	return {
		left: `${(i * 37 + seed) % 100}%`,
		width: `${4 + (seed % 5) * 2}px`,
		height: `${4 + (seed % 5) * 2}px`,
		animationDuration: `${55 + (seed % 7) * 9}s`,
		animationDelay: `-${(i * 13) % 60}s`,
	}
})
</script>

<style scoped>
.backdrop {
	position: absolute;
	inset: 0;
	z-index: -1;
	overflow: hidden;
	background: linear-gradient(135deg,
		color-mix(in oklab, var(--color-primary-element) 75%, black),
		color-mix(in oklab, var(--color-primary-element) 35%, black));
	filter: hue-rotate(var(--hue));
	transition: filter 1200ms ease;
}

.backdrop__aurora {
	position: absolute;
	inset: 0;
	animation: shimmer 70s ease-in-out infinite alternate;
}

/* Radial gradients instead of blur filters: the same soft glow, far cheaper to move */
.backdrop__blob {
	position: absolute;
	width: 70vmax;
	height: 70vmax;
	border-radius: 50%;
	background: radial-gradient(circle, color-mix(in oklab, var(--color-primary-element) 70%, white) 0%, transparent 65%);
	opacity: 0.5;
	will-change: transform;
}

.backdrop__blob--one {
	top: -35vmax;
	left: -25vmax;
	animation: drift-one 48s ease-in-out infinite alternate;
}

.backdrop__blob--two {
	right: -30vmax;
	bottom: -40vmax;
	background: radial-gradient(circle, color-mix(in oklab, var(--color-primary-element) 40%, #ff7ab6) 0%, transparent 65%);
	opacity: 0.35;
	animation: drift-two 66s ease-in-out infinite alternate;
}

.backdrop__blob--three {
	top: 20%;
	left: 30%;
	width: 50vmax;
	height: 50vmax;
	background: radial-gradient(circle, color-mix(in oklab, var(--color-primary-element) 50%, #5ee7df) 0%, transparent 65%);
	opacity: 0.25;
	animation: drift-three 88s ease-in-out infinite alternate;
}

.backdrop__particle {
	position: absolute;
	bottom: -20px;
	border-radius: 50%;
	background: rgb(255 255 255 / 35%);
	animation-name: rise;
	animation-timing-function: linear;
	animation-iteration-count: infinite;
}

@keyframes shimmer {
	to { filter: hue-rotate(35deg); }
}

@keyframes drift-one {
	to { transform: translate(18vmax, 12vmax) scale(1.2); }
}

@keyframes drift-two {
	to { transform: translate(-16vmax, -14vmax) scale(1.15); }
}

@keyframes drift-three {
	to { transform: translate(-12vmax, 10vmax) scale(0.85); }
}

@keyframes rise {
	from {
		transform: translate(0, 0);
		opacity: 0;
	}

	15%,
	85% {
		opacity: 1;
	}

	to {
		transform: translate(6vw, -110vh);
		opacity: 0;
	}
}

@media (prefers-reduced-motion: reduce) {
	.backdrop__aurora,
	.backdrop__blob,
	.backdrop__particle {
		animation: none;
	}

	.backdrop {
		transition: none;
	}

	.backdrop__particle {
		display: none;
	}

	.backdrop__blob {
		will-change: auto;
	}
}
</style>
