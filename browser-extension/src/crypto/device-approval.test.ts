import { describe, expect, it } from 'vitest'
import { approvalKey, DEVICE_APPROVAL_INFO, openUnlockKey } from './device-approval'
import { deriveSharedSecret, seal } from './hpke'

const hex = (s: string) => Uint8Array.from(s.match(/../g) ?? [], (b) => parseInt(b, 16))
const toHex = (b: Uint8Array) => Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('')

// RFC 9180 §A.1.1, DHKEM(X25519, HKDF-SHA256).
const A1 = {
	skEm: '52c4a758a802cd8b936eceea314432798d5baf2d7e9235dc084ab1b9cfa2f736',
	pkRm: '3948cfe0ad1ddb695d780e59077195da6c56506b027329794ab02bca80815c4d',
	enc: '37fda3567bdbd628e88668c3c8d7e97d1d1253b6d4ea6d44c150f741f1bf4431',
	sharedSecret: 'fe0e18c9f024ce43799ae393c7e8fe8fce9d218875e8227b0187c04e7d2ea1fc',
}

describe('HPKE', () => {
	it('derives the RFC 9180 A.1 shared secret', async () => {
		const pkcs8 = new Uint8Array([...hex('302e020100300506032b656e04220420'), ...hex(A1.skEm)])
		const skEm = await crypto.subtle.importKey('pkcs8', pkcs8, { name: 'X25519' }, false, ['deriveBits'])
		const pkR = await crypto.subtle.importKey('raw', hex(A1.pkRm), { name: 'X25519' }, true, [])
		const dh = new Uint8Array(await crypto.subtle.deriveBits({ name: 'X25519', public: pkR }, skEm, 256))
		expect(toHex(await deriveSharedSecret(dh, { enc: hex(A1.enc), pkRraw: hex(A1.pkRm) }))).toBe(A1.sharedSecret)
	})
})

// The web app's sealing side: the extension must open what it seals.
type SealUnlockKey = (raw: Uint8Array, publicKey: string, requestId: string) => Promise<string>
const webApp = new URL('../../../src/crypto/deviceApproval.js', import.meta.url).href
const sealUnlockKey: SealUnlockKey = async (...args) => ((await import(/* @vite-ignore */ webApp)) as { sealUnlockKey: SealUnlockKey }).sealUnlockKey(...args)

describe('device approval', () => {
	const unlockKey = crypto.getRandomValues(new Uint8Array(32))

	it('opens the unlock key the web app sealed to the request key', async () => {
		const key = await approvalKey()
		const sealed = await sealUnlockKey(unlockKey, key.publicKeyBase64, 'req-1')
		expect(await openUnlockKey(sealed, { key, requestId: 'req-1' })).toEqual(unlockKey)
	})

	it('keeps the private key out of reach', async () => {
		const key = await approvalKey()
		expect(key.privateKey.extractable).toBe(false)
	})

	it('refuses a sealed key bound to another request', async () => {
		const key = await approvalKey()
		const sealed = await sealUnlockKey(unlockKey, key.publicKeyBase64, 'req-1')
		await expect(openUnlockKey(sealed, { key, requestId: 'req-2' })).rejects.toThrow()
	})

	it('refuses a key sealed to another device', async () => {
		const mine = await approvalKey()
		const other = await approvalKey()
		const sealed = await sealUnlockKey(unlockKey, other.publicKeyBase64, 'req-1')
		await expect(openUnlockKey(sealed, { key: mine, requestId: 'req-1' })).rejects.toThrow()
	})

	it('refuses a key sealed for another purpose', async () => {
		const key = await approvalKey()
		const enc = new TextEncoder()
		const { enc: e, ciphertext } = await seal({ pkRraw: key.publicKeyRaw, info: enc.encode(`${DEVICE_APPROVAL_INFO}-other`), aad: enc.encode('req-1'), plaintext: unlockKey })
		const toB64 = (b: Uint8Array) => btoa(String.fromCharCode(...b))
		const sealed = btoa(JSON.stringify({ enc: toB64(e), ciphertext: toB64(ciphertext) }))
		await expect(openUnlockKey(sealed, { key, requestId: 'req-1' })).rejects.toThrow()
	})
})
