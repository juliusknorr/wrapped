/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { onMounted, ref } from 'vue'

const DURATION = 1200

/**
 * Counts from 0 up to the target once mounted, easing out. Shows the final
 * value right away when the user asked for reduced motion.
 */
export function useCountUp(target: number) {
	const value = ref(0)
	onMounted(() => {
		if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
			value.value = target
			return
		}
		const start = performance.now()
		const step = (now: number) => {
			const progress = Math.min((now - start) / DURATION, 1)
			value.value = Math.round(target * (1 - (1 - progress) ** 3))
			if (progress < 1) {
				requestAnimationFrame(step)
			}
		}
		requestAnimationFrame(step)
	})
	return value
}
