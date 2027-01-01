/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The maskable app icon keeps its glyph inside the safe zone, so an
 * adaptive-icon mask (circle, squircle) never clips it. The safe zone is the
 * circle of 40% of the icon's side around its centre (W3C Web App Manifest).
 *
 * @spec openspec/specs/mobile-pwa/spec.md#scenario-maskable-icon-is-not-clipped
 */

import * as fs from 'fs'
import * as path from 'path'
import { describe, expect, it } from 'vitest'

const IMG = path.resolve(__dirname, '../../img')
const svg = fs.readFileSync(path.join(IMG, 'pwa-icon-maskable.svg'), 'utf8')

/** The side of the icon, from its viewBox. */
const side = Number(/viewBox="0 0 (\d+) \1"/.exec(svg)?.[1])

/** The glyph group's box in icon units: translate, then the 24-unit glyph scaled. */
function glyphBox() {
	const transform =
		/<g transform="translate\(([\d.]+),([\d.]+)\) scale\(([\d.]+)\)"/.exec(svg)
	expect(
		transform,
		'the glyph group carries a translate and a scale',
	).not.toBeNull()
	const [x, y, scale] = transform.slice(1).map(Number)
	return { x, y, size: 24 * scale }
}

/** PNG width and height from the IHDR chunk. */
function pngSize(name) {
	const bytes = fs.readFileSync(path.join(IMG, name))
	return [bytes.readUInt32BE(16), bytes.readUInt32BE(20)]
}

describe('maskable app icon', () => {
	it('is a full-bleed square, so a mask never shows a gap', () => {
		expect(side).toBeGreaterThan(0)
		expect(svg).toMatch(
			new RegExp(
				`<rect width="${side}" height="${side}" fill="#[0-9A-Fa-f]{6}"/>`,
			),
		)
	})

	it('keeps every corner of the glyph box inside the safe-zone circle', () => {
		const { x, y, size } = glyphBox()
		const centre = side / 2
		const radius = side * 0.4
		for (const [cx, cy] of [
			[x, y],
			[x + size, y],
			[x, y + size],
			[x + size, y + size],
		]) {
			expect(Math.hypot(cx - centre, cy - centre)).toBeLessThanOrEqual(radius)
		}
	})

	it('centres the glyph on the icon', () => {
		const { x, y, size } = glyphBox()
		expect(x + size / 2).toBeCloseTo(side / 2, 0)
		expect(y + size / 2).toBeCloseTo(side / 2, 0)
	})

	it('ships its raster copies at 192 and 512 pixels', () => {
		expect(pngSize('pwa-icon-maskable-192.png')).toEqual([192, 192])
		expect(pngSize('pwa-icon-maskable-512.png')).toEqual([512, 512])
	})
})
