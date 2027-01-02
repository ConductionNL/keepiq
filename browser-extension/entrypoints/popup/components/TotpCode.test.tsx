// @vitest-environment happy-dom
import { act, cleanup, render, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fakeClipboard } from '../testing'
import { generateCode } from '@/src/totp/totp'
import { TotpCode } from './TotpCode'

vi.mock('@/src/totp/totp', async (original) => ({
	...(await original<typeof import('@/src/totp/totp')>()),
	generateCode: vi.fn(),
}))

/** RFC 6238's SHA-1 key; at 59 s its six-digit code is `287082`. */
const SEED = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'

beforeEach(async () => {
	const real = await vi.importActual<typeof import('@/src/totp/totp')>('@/src/totp/totp')
	vi.mocked(generateCode).mockImplementation(real.generateCode)
	fakeClipboard()
	vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'] })
	vi.setSystemTime(59_000)
})
afterEach(() => {
	cleanup()
	vi.useRealTimers()
})

describe('TotpCode', () => {
	/** @spec openspec/specs/extension-totp-autofill/spec.md#scenario-popup-shows-the-code-and-countdown */
	it('shows the current six-digit code with a countdown and never the seed', async () => {
		const { container } = render(<TotpCode seed={SEED} />)
		await act(async () => {
			await vi.advanceTimersByTimeAsync(0)
		})
		// The code comes from WebCrypto, which resolves outside the fake timers: wait for it.
		await waitFor(() => expect(container.querySelector('.totp')!.textContent).toBe('287 082'))
		expect(screen.getByRole('timer').getAttribute('aria-label')).toBe('Changes in 1 second')
		expect(container.innerHTML).not.toContain(SEED)
	})

	/** @spec openspec/specs/extension-totp-autofill/spec.md#scenario-popup-shows-the-code-and-countdown */
	it('moves to the next code when the window ends', async () => {
		const { container } = render(<TotpCode seed={SEED} />)
		await act(async () => {
			await vi.advanceTimersByTimeAsync(1000)
		})
		await waitFor(() => {
			const text = container.querySelector('.totp')!.textContent
			expect(text).not.toBe('287 082')
			expect(text).toMatch(/^\d{3} \d{3}$/)
		})
	})

	/** @spec openspec/specs/extension-totp-autofill/spec.md#scenario-popup-shows-the-code-and-countdown */
	it('keeps the new code when the previous window answers late', async () => {
		const resolvers: Array<(code: string) => void> = []
		vi.mocked(generateCode).mockImplementation(() => new Promise<string>((resolve) => resolvers.push(resolve)))
		const { container } = render(<TotpCode seed={SEED} />)
		await act(async () => {
			await vi.advanceTimersByTimeAsync(1000)
		})
		expect(resolvers.length).toBeGreaterThan(1)
		await act(async () => {
			resolvers[resolvers.length - 1]!('111111')
			resolvers[0]!('222222')
		})
		expect(container.querySelector('.totp')!.textContent).toBe('111 111')
	})

	/** @spec openspec/specs/extension-totp-autofill/spec.md#scenario-locking-discards-all-totp-state */
	it('leaves no countdown timer running and no code on screen once the view is removed', async () => {
		const { container, unmount } = render(<TotpCode seed={SEED} />)
		await act(async () => {
			await vi.advanceTimersByTimeAsync(0)
		})
		expect(vi.getTimerCount()).toBe(1)
		unmount()
		expect(vi.getTimerCount()).toBe(0)
		expect(container.innerHTML).toBe('')
	})

	it('names an invalid seed and starts no timer', () => {
		render(<TotpCode seed="not-a-seed" />)
		expect(screen.getByText('Invalid authenticator key')).toBeTruthy()
		expect(vi.getTimerCount()).toBe(0)
	})
})
