<!--
  - SPDX-FileCopyrightText: 2026 Julius Knorr
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent app-name="wrapped">
		<NcAppContent>
			<WrappedStory v-if="stats"
				:key="stats.year"
				:stats="stats"
				:refreshing="loading"
				:refresh-error="refreshError"
				:focus-picker="switched"
				@refresh="load(year, true)"
				@year="pick" />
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

// The notification links to its year, so it still opens the right story in January
const year = ref(Number(new URLSearchParams(location.search).get('year')) || new Date().getFullYear())
const stats = ref<Stats | null>(null)
const error = ref('')
const loading = ref(false)
const refreshError = ref('')
const switched = ref(false)
let latest = 0

/** Only the newest request may change what is shown, so a slow reply cannot bring back another year */
async function load(target: number, refresh: boolean) {
	const request = ++latest
	loading.value = true
	refreshError.value = ''
	try {
		const url = generateUrl('/apps/wrapped/api/stats/{year}' + (refresh ? '/refresh' : ''), { year: target })
		const response = refresh ? await axios.post(url) : await axios.get(url)
		if (request === latest) {
			year.value = target
			stats.value = response.data
		}
	} catch (e) {
		if (request !== latest) {
			return
		}
		if (refresh) {
			refreshError.value = t('wrapped', 'Recalculating failed, try again later.')
		} else if (stats.value) {
			refreshError.value = t('wrapped', 'Loading {year} failed, try again later.', { year: target })
		} else {
			error.value = (e as Error).message
		}
	} finally {
		if (request === latest) {
			loading.value = false
		}
	}
}

function pick(target: number) {
	switched.value = true
	load(target, false)
}

onMounted(() => load(year.value, false))

</script>
