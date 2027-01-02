import { createClient } from '@/src/api/client'
import { getAccount } from '@/src/accounts/store'
import { toBase64 } from '@/src/crypto/base64'
import { approvalKey, openUnlockKey, type ApprovalKey } from '@/src/crypto/device-approval'
import { Failure } from '@/src/failure'
import { unlock } from './unlock'

/**
 * Unlock a locked account by approving it from the unlocked web app (new-device-approval). The one-time key pair and
 * the request secret live in this map only, so a worker that sleeps forgets the request and the user asks again.
 */
interface OpenRequest {
	id: string
	secret: string
	key: ApprovalKey
}

const open = new Map<string, OpenRequest>()

export type ApprovalStatus = 'pending' | 'unlocked' | 'denied' | 'expired' | 'none'

/** Start a request for the account; a new one replaces any earlier one. */
export async function requestApproval(accountId: string, deviceLabel: string): Promise<{ id: string; publicKey: string }> {
	const account = await getAccount(accountId)
	if (!account) throw new Failure('unknown', 'Unknown account')
	const key = await approvalKey()
	const created = await createClient(account).requestDeviceApproval({ publicKey: key.publicKeyBase64, deviceLabel })
	open.set(accountId, { id: created.id, secret: created.requestSecret, key })
	return { id: created.id, publicKey: key.publicKeyBase64 }
}

/** Poll the account's request once; an approval opens the sealed key and unlocks the account with it. */
export async function pollApproval(accountId: string): Promise<ApprovalStatus> {
	const request = open.get(accountId)
	const account = request ? await getAccount(accountId) : undefined
	if (!request || !account) return 'none'
	const state = await createClient(account).fetchDeviceApproval(request.id, request.secret)
	if (state.status === 'pending') return 'pending'
	// Any answer but pending ends the request: the server hands the sealed key out once.
	open.delete(accountId)
	if (state.status !== 'approved' || !state.sealedUnlockKey) return state.status === 'denied' ? 'denied' : 'expired'
	const raw = await openUnlockKey(state.sealedUnlockKey, request.key, request.id)
	try {
		await unlock(accountId, { type: 'unlockKey', unlockKey: toBase64(raw) })
	} finally {
		raw.fill(0)
	}
	return 'unlocked'
}

/** Drop the account's request, as on cancel or lock. */
export function forgetApproval(accountId: string): void {
	open.delete(accountId)
}
