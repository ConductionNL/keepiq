// @vitest-environment happy-dom
import { cleanup, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it } from 'vitest'
import { account } from '../testing'
import { UnlockNotices } from './UnlockNotices'

afterEach(cleanup)

describe('UnlockNotices', () => {
	it('says nothing for a current server without a notice', () => {
		render(<UnlockNotices account={account()} notice={null} />)
		expect(screen.queryByRole('alert')).toBeNull()
		expect(screen.queryByRole('status')).toBeNull()
	})

	it('names a server that is too old', () => {
		render(<UnlockNotices account={account({ serverOutdated: true })} notice={null} />)
		expect(screen.getByRole('alert').textContent).toContain('cloud.example.org')
	})

	it('shows the background notice as a status', () => {
		render(<UnlockNotices account={account()} notice="key_changed" />)
		expect(screen.getByRole('status').textContent).toContain('Keepiq')
	})
})
