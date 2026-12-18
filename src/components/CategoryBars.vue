<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<ul class="categories">
		<li v-for="(row, i) in rows" :key="row.label" class="categories__row">
			<span class="categories__label">{{ row.label }}</span>
			<span class="categories__track">
				<span class="categories__bar" :style="{ width: `${row.share * 100}%`, animationDelay: `${i * 80}ms` }" />
			</span>
			<span class="categories__count">{{ row.files }}</span>
		</li>
	</ul>
</template>

<script setup lang="ts">
const props = defineProps<{ rows: { label: string, files: number }[] }>()
const max = Math.max(1, ...props.rows.map((row) => row.files))
const rows = props.rows.map((row) => ({ ...row, share: row.files / max }))
</script>

<style scoped>
.categories {
	display: grid;
	gap: 12px;
	width: min(100%, 560px);
}

.categories__row {
	display: grid;
	grid-template-columns: 9em 1fr 4em;
	align-items: center;
	gap: 12px;
	font-size: 1.1rem;
}

.categories__label {
	text-align: end;
}

.categories__track {
	height: 18px;
	border-radius: 9px;
	background: rgb(255 255 255 / 15%);
	overflow: hidden;
}

.categories__bar {
	display: block;
	height: 100%;
	border-radius: 9px;
	background: currentColor;
	transform-origin: left;
	animation: grow 700ms cubic-bezier(0.2, 0.8, 0.2, 1) both;
}

.categories__count {
	font-variant-numeric: tabular-nums;
}

@keyframes grow {
	from { transform: scaleX(0); }
}

@media (prefers-reduced-motion: reduce) {
	.categories__bar { animation: none; }
}
</style>
