<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent app-name="wrapped">
		<NcAppContent>
			<WrappedStory v-if="stats"
				:stats="stats"
				:refreshing="loading"
				:refresh-error="refreshError"
				@refresh="load(true)" />
			<NcEmptyContent v-else-if="error"
				:name="t('wrapped', 'Your year could not be loaded')"
				:description="error" />
			<NcEmptyContent v-else
				:name="t('wrapped', 'Wrapping up your year…')"
				:description="t('wrapped', 'The first time takes a moment.')">
				<template #icon>
					<NcLoadingIcon :size="64" />
				</template>
			</NcEmptyContent>
		</NcAppContent>
	</NcContent>
</template>

<script setup lang="ts">
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { onMounted, ref } from 'vue'
import type { Stats } from './slides.ts'
import WrappedStory from './components/WrappedStory.vue'

const year = new Date().getFullYear()
const stats = ref<Stats | null>(null)
const error = ref('')
const loading = ref(false)
const refreshError = ref('')

async function load(refresh: boolean) {
	loading.value = true
	refreshError.value = ''
	try {
		const url = generateUrl('/apps/wrapped/api/stats/{year}' + (refresh ? '/refresh' : ''), { year })
		const response = refresh ? await axios.post(url) : await axios.get(url)
		stats.value = response.data
	} catch (e) {
		if (refresh) {
			refreshError.value = t('wrapped', 'Recalculating failed, try again later.')
		} else {
			error.value = (e as Error).message
		}
	} finally {
		loading.value = false
	}
}

onMounted(() => load(false))
</script>
