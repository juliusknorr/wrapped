<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<nav v-if="years.length > 1" class="year-picker" :aria-label="t('wrapped', 'Pick a year')">
		<NcButton v-for="option in years"
			:key="option"
			:variant="option === year ? 'primary' : 'tertiary'"
			:aria-current="option === year ? 'true' : undefined"
			:disabled="disabled"
			size="small"
			@click="option !== year && $emit('select', option)">
			{{ option }}
		</NcButton>
	</nav>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'

defineProps<{ years: number[], year: number, disabled?: boolean }>()
defineEmits<{ select: [year: number] }>()
</script>

<style scoped>
.year-picker {
	display: flex;
	flex-wrap: wrap;
	justify-content: center;
	gap: 4px;
}

.year-picker :deep(.button-vue--tertiary) {
	color: inherit;
}
</style>
