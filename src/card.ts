/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export interface CardTile {
	icon: string
	value: string
	label: string
}

export interface Card {
	kicker: string
	title: string
	tiles: CardTile[]
	footer: string
}

const WIDTH = 1080
const HEIGHT = 1350
const PADDING = 80
const GAP = 32

/** Tile boxes in a 2-column grid below the title, the last one centred when the count is odd */
export function cardLayout(count: number, top = 420): { x: number, y: number, width: number, height: number }[] {
	const width = (WIDTH - 2 * PADDING - GAP) / 2
	const rows = Math.ceil(count / 2)
	const height = Math.min(200, (HEIGHT - top - 140 - (rows - 1) * GAP) / Math.max(rows, 1))
	return Array.from({ length: count }, (_, i) => {
		const row = Math.floor(i / 2)
		const alone = i === count - 1 && count % 2 === 1
		return {
			x: alone ? (WIDTH - width) / 2 : PADDING + (i % 2) * (width + GAP),
			y: top + row * (height + GAP),
			width,
			height,
		}
	})
}

/** The summary as a 4:5 image for posting anywhere, drawn in the browser */
export async function renderCard(card: Card): Promise<Blob> {
	const canvas = document.createElement('canvas')
	canvas.width = WIDTH
	canvas.height = HEIGHT
	const ctx = canvas.getContext('2d')
	if (!ctx) {
		throw new Error('Canvas is not supported')
	}
	await document.fonts.ready
	const font = getComputedStyle(document.body).fontFamily || 'sans-serif'

	const background = ctx.createLinearGradient(0, 0, WIDTH, HEIGHT)
	background.addColorStop(0, '#2a1b6e')
	background.addColorStop(0.55, '#0b4f8a')
	background.addColorStop(1, '#0e6b5c')
	ctx.fillStyle = background
	ctx.fillRect(0, 0, WIDTH, HEIGHT)
	for (const [x, y, r, alpha] of [[180, 220, 420, 0.18], [920, 1150, 480, 0.14]] as const) {
		const glow = ctx.createRadialGradient(x, y, 0, x, y, r)
		glow.addColorStop(0, `rgba(255, 255, 255, ${alpha})`)
		glow.addColorStop(1, 'rgba(255, 255, 255, 0)')
		ctx.fillStyle = glow
		ctx.fillRect(0, 0, WIDTH, HEIGHT)
	}

	ctx.fillStyle = '#fff'
	ctx.textAlign = 'center'
	ctx.textBaseline = 'alphabetic'
	ctx.font = `500 48px ${font}`
	ctx.globalAlpha = 0.85
	ctx.fillText(card.kicker, WIDTH / 2, 210, WIDTH - 2 * PADDING)
	ctx.globalAlpha = 1
	ctx.font = `800 104px ${font}`
	ctx.fillText(card.title, WIDTH / 2, 330, WIDTH - 2 * PADDING)

	ctx.textAlign = 'left'
	cardLayout(card.tiles.length).forEach((box, i) => {
		const tile = card.tiles[i]
		ctx.fillStyle = 'rgba(255, 255, 255, 0.14)'
		ctx.beginPath()
		ctx.roundRect(box.x, box.y, box.width, box.height, 28)
		ctx.fill()

		const iconSize = Math.min(64, box.height * 0.36)
		const iconX = box.x + 32
		const iconY = box.y + (box.height - iconSize) / 2
		ctx.save()
		ctx.translate(iconX, iconY)
		ctx.scale(iconSize / 24, iconSize / 24)
		ctx.fillStyle = 'rgba(255, 255, 255, 0.9)'
		ctx.fill(new Path2D(tile.icon))
		ctx.restore()

		const textX = iconX + iconSize + 28
		const textWidth = box.x + box.width - textX - 24
		ctx.fillStyle = '#fff'
		ctx.font = `800 ${Math.round(box.height * 0.34)}px ${font}`
		ctx.fillText(tile.value, textX, box.y + box.height * 0.52, textWidth)
		ctx.globalAlpha = 0.85
		ctx.font = `500 ${Math.round(box.height * 0.17)}px ${font}`
		ctx.fillText(tile.label, textX, box.y + box.height * 0.78, textWidth)
		ctx.globalAlpha = 1
	})

	ctx.textAlign = 'center'
	ctx.globalAlpha = 0.7
	ctx.font = `600 36px ${font}`
	ctx.fillText(card.footer, WIDTH / 2, HEIGHT - 70, WIDTH - 2 * PADDING)

	return new Promise((resolve, reject) => canvas.toBlob((blob) => blob ? resolve(blob) : reject(new Error('Could not create the image')), 'image/png'))
}
