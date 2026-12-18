<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="big-number">
		<span class="big-number__value" aria-hidden="true">{{ format(shown) }}</span>
		<span class="hidden-visually">{{ format(value) }}</span>
		<span class="big-number__label">{{ label }}</span>
	</div>
</template>

<script setup lang="ts">
import { getCanonicalLocale } from '@nextcloud/l10n'
import { useCountUp } from '../useCountUp.ts'

const props = defineProps<{ value: number, label: string }>()
const shown = useCountUp(props.value)
const formatter = new Intl.NumberFormat(getCanonicalLocale())
const format = (n: number) => formatter.format(n)
</script>

<style scoped>
.big-number {
	display: flex;
	flex-direction: column;
	align-items: center;
}

.big-number__value {
	font-size: clamp(4rem, 13vw, 9rem);
	font-weight: 800;
	line-height: 1;
	letter-spacing: -0.04em;
	font-variant-numeric: tabular-nums;
}

.big-number__label {
	font-size: 1.25rem;
	opacity: 0.85;
}
</style>
