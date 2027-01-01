// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mockLayout } from '@/src/testing/layout'
import { watchCodeField, WATCH_DEBOUNCE_MS, type CodeFieldWatch } from './code-field-watch'

const CODE = '<form id="f"><label>Authentication code <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6"></label><button>Verify</button></form>'
let watch: CodeFieldWatch | undefined

/** Real timers: happy-dom delivers mutation records on its own timer, which fake timers would hold back. */
const settle = () => new Promise((resolve) => setTimeout(resolve, WATCH_DEBOUNCE_MS + 60))

beforeEach(() => {
	document.body.innerHTML = ''
	mockLayout()
})
afterEach(() => {
	watch?.stop()
	watch = undefined
})

describe('a one-time-code field that appears without a page load', () => {
	it('is reported once when it is added to the page', async () => {
		const appeared = vi.fn()
		watch = watchCodeField(appeared)
		document.body.insertAdjacentHTML('beforeend', CODE)
		await settle()
		expect(appeared).toHaveBeenCalledTimes(1)
		document.getElementById('f')!.insertAdjacentHTML('beforeend', '<span>hint</span>')
		await settle()
		expect(appeared).toHaveBeenCalledTimes(1)
	})

	it('is reported when a hidden code step is shown', async () => {
		document.body.innerHTML = `<div id="step" hidden>${CODE}</div>`
		const appeared = vi.fn()
		watch = watchCodeField(appeared)
		await settle()
		expect(appeared).not.toHaveBeenCalled()
		document.getElementById('step')!.removeAttribute('hidden')
		await settle()
		expect(appeared).toHaveBeenCalledTimes(1)
	})

	it('is not reported when it was there from the start, since the page load covers that', async () => {
		document.body.innerHTML = CODE
		const appeared = vi.fn()
		watch = watchCodeField(appeared)
		document.body.insertAdjacentHTML('beforeend', '<p>later</p>')
		await settle()
		expect(appeared).not.toHaveBeenCalled()
	})

	it('is not reported for a page that only gets other fields', async () => {
		const appeared = vi.fn()
		watch = watchCodeField(appeared)
		document.body.insertAdjacentHTML('beforeend', '<form><input name="q" type="search"></form>')
		await settle()
		expect(appeared).not.toHaveBeenCalled()
	})

	it('reports again when the code step goes away and comes back', async () => {
		const appeared = vi.fn()
		watch = watchCodeField(appeared)
		document.body.insertAdjacentHTML('beforeend', CODE)
		await settle()
		document.getElementById('f')!.remove()
		await settle()
		document.body.insertAdjacentHTML('beforeend', CODE)
		await settle()
		expect(appeared).toHaveBeenCalledTimes(2)
	})

	it('stops reporting once stopped', async () => {
		const appeared = vi.fn()
		watch = watchCodeField(appeared)
		watch.stop()
		document.body.insertAdjacentHTML('beforeend', CODE)
		await settle()
		expect(appeared).not.toHaveBeenCalled()
	})
})
