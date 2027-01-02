import { beforeEach, describe, expect, it, vi } from 'vitest'

const client = { requestDeviceApproval: vi.fn(), fetchDeviceApproval: vi.fn() }
const unlock = vi.fn(async () => {})
vi.mock('@/src/api/client', () => ({ createClient: () => client }))
vi.mock('@/src/accounts/store', () => ({ getAccount: async (id: string) => (id === 'a1' ? { id: 'a1' } : undefined) }))
vi.mock('./unlock', () => ({ unlock: (...args: unknown[]) => unlock(...(args as [])) }))

const { forgetApproval, pollApproval, requestApproval } = await import('./device-approval')
const webApp = new URL('../../../src/crypto/deviceApproval.js', import.meta.url).href
const { sealUnlockKey } = (await import(/* @vite-ignore */ webApp)) as { sealUnlockKey: (raw: Uint8Array, pk: string, id: string) => Promise<string> }

const unlockKey = Uint8Array.from({ length: 32 }, (_, i) => i)

beforeEach(() => {
	vi.clearAllMocks()
	forgetApproval('a1')
	client.requestDeviceApproval.mockResolvedValue({ id: 'r1', requestSecret: 's1' })
})

describe('unlocking through device approval', () => {
	it('sends the one-time public key and polls with the request secret', async () => {
		const { publicKey } = await requestApproval('a1', 'Firefox')
		expect(client.requestDeviceApproval).toHaveBeenCalledWith({ publicKey, deviceLabel: 'Firefox' })
		client.fetchDeviceApproval.mockResolvedValue({ status: 'pending' })
		expect(await pollApproval('a1')).toBe('pending')
		expect(client.fetchDeviceApproval).toHaveBeenCalledWith('r1', 's1')
		expect(unlock).not.toHaveBeenCalled()
	})

	it('unlocks the account with the key the web app sealed to the request', async () => {
		const { publicKey } = await requestApproval('a1', 'Firefox')
		client.fetchDeviceApproval.mockResolvedValue({ status: 'approved', sealedUnlockKey: await sealUnlockKey(unlockKey, publicKey, 'r1') })
		expect(await pollApproval('a1')).toBe('unlocked')
		expect(unlock).toHaveBeenCalledWith('a1', { type: 'unlockKey', unlockKey: btoa(String.fromCharCode(...unlockKey)) })
		// The request is spent: the next poll has nothing to ask.
		expect(await pollApproval('a1')).toBe('none')
	})

	it('ends the request on a denial without unlocking', async () => {
		await requestApproval('a1', 'Firefox')
		client.fetchDeviceApproval.mockResolvedValue({ status: 'denied' })
		expect(await pollApproval('a1')).toBe('denied')
		expect(unlock).not.toHaveBeenCalled()
		expect(await pollApproval('a1')).toBe('none')
	})

	it('does not unlock with a key sealed to another request', async () => {
		const { publicKey } = await requestApproval('a1', 'Firefox')
		client.fetchDeviceApproval.mockResolvedValue({ status: 'approved', sealedUnlockKey: await sealUnlockKey(unlockKey, publicKey, 'r2') })
		await expect(pollApproval('a1')).rejects.toThrow()
		expect(unlock).not.toHaveBeenCalled()
	})

	it('has nothing to poll without a request', async () => {
		expect(await pollApproval('a1')).toBe('none')
		expect(client.fetchDeviceApproval).not.toHaveBeenCalled()
	})
})
