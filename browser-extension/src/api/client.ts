import { toBase64 } from '@/src/crypto/base64'
import type { NextcloudUser, SuiteRow } from './types'

export class ApiError extends Error {
	/** `code`: the body's machine-readable reason, e.g. a vault policy's, when the server sends one. `body`: the parsed answer, as a share-save's `incomplete` lists. */
	constructor(readonly status: number, message: string, readonly code?: string, readonly body?: unknown) {
		super(message)
	}

	/** Keepiq's OCS routes refuse with 428 (`OcsRefusalMiddleware`), since Nextcloud turns their 403 into a 200; both mean the same. */
	get refused(): boolean {
		return this.status === 403 || this.status === 428
	}
}
export class SessionRevoked extends Error {
	constructor() {
		super('Session revoked')
	}
}
export class VaultWriteLocked extends ApiError {}
export class KeepiqNotInstalled extends ApiError {}
export class NotNextcloud extends Error {}
export class Offline extends Error {}

/** What the client needs of an account. No `id` means it is not stored yet (add verification). */
export interface ClientAccount {
	id?: string
	serverUrl: string
	uid: string
	/** What the user typed; Nextcloud ties an app password to it, and it may differ from the uid. */
	loginName: string
	appPassword: string | null
}

let onUnauthorized: (accountId: string) => Promise<void> = async () => {}

/** The account store registers its purge here, so a 401 anywhere logs the account out. */
export function setUnauthorizedHandler(handler: (accountId: string) => Promise<void>): void {
	onUnauthorized = handler
}

export type Client = ReturnType<typeof createClient>

/** The header the pickup carries the request secret in, as the server reads it. */
export const REQUEST_SECRET_HEADER = 'X-Keepiq-Request-Secret'

export interface DeviceApprovalRequest {
	publicKey: string
	deviceLabel: string
}

export interface DeviceApprovalCreated {
	id: string
	requestSecret: string
	expiresAt?: string
}

export interface DeviceApprovalState {
	status: string
	sealedUnlockKey?: string
}

type KeepiqCall = <T>(method: string, path: string, body?: unknown, headers?: Record<string, string>) => Promise<T>

/** The device-approval routes (new-device-approval); the pickup carries the request secret in a header, never in the URL. */
function deviceApprovalCalls(keepiq: KeepiqCall) {
	return {
		/** Ask for a device approval with this request's one-time public key. */
		async requestDeviceApproval(request: DeviceApprovalRequest): Promise<DeviceApprovalCreated> {
			const created = await keepiq<Partial<DeviceApprovalCreated>>('POST', '/api/v1/device-approvals', { ...request, clientKind: 'extension' })
			if (typeof created?.id !== 'string' || typeof created.requestSecret !== 'string') throw new ApiError(200, 'Unexpected device approval response')
			return created as DeviceApprovalCreated
		},

		/** The request's state; an approved one carries the sealed unlock key, once. */
		async fetchDeviceApproval(id: string, requestSecret: string): Promise<DeviceApprovalState> {
			const state = await keepiq<Partial<DeviceApprovalState>>('GET', `/api/v1/device-approvals/${encodeURIComponent(id)}`, undefined, { [REQUEST_SECRET_HEADER]: requestSecret })
			return { status: typeof state?.status === 'string' ? state.status : 'pending', sealedUnlockKey: typeof state?.sealedUnlockKey === 'string' ? state.sealedUnlockKey : undefined }
		},
	}
}

interface SendInit { method?: string; body?: unknown; accept?: string; headers?: Record<string, string> }

function requestHeaders({ loginName, appPassword }: { loginName: string; appPassword: string }, init: SendInit): Record<string, string> {
	return {
		// btoa only takes Latin-1, and uids and app passwords may not be.
		Authorization: `Basic ${toBase64(new TextEncoder().encode(`${loginName}:${appPassword}`))}`,
		'OCS-APIRequest': 'true',
		Accept: init.accept ?? 'application/json',
		...(init.body === undefined ? {} : { 'Content-Type': 'application/json' }),
		...init.headers,
	}
}

export function createClient(account: ClientAccount) {
	const keepiqBase = `${account.serverUrl}/index.php/apps/keepiq`

	async function send(url: string, init: SendInit = {}): Promise<Response> {
		if (account.appPassword === null) throw new SessionRevoked()
		const headers = requestHeaders({ loginName: account.loginName, appPassword: account.appPassword }, init)
		let response: Response
		try {
			response = await fetch(url, {
				method: init.method ?? 'GET',
				headers,
				body: init.body === undefined ? undefined : JSON.stringify(init.body),
				credentials: 'omit',
			})
		} catch {
			throw new Offline()
		}
		if (response.status === 401) {
			if (account.id) await onUnauthorized(account.id)
			throw new SessionRevoked()
		}
		return response
	}

	async function keepiq<T>(method: string, path: string, body?: unknown, headers?: Record<string, string>): Promise<T> {
		const response = await send(`${keepiqBase}${path}`, { method, body, headers })
		const json: unknown = await response.json().catch(() => undefined)
		if (response.ok) return json as T
		const message = typeof (json as { message?: unknown })?.message === 'string'
			? (json as { message: string }).message
			: response.statusText
		if (response.status === 423) throw new VaultWriteLocked(423, message)
		// Nextcloud answers unknown app routes with an HTML page.
		if (response.status === 404 && json === undefined) throw new KeepiqNotInstalled(404, message)
		// A 428 names its reason as `error`, a 403 as `code`; `forbidden` names none.
		const { error, code } = (json ?? {}) as { error?: unknown; code?: unknown }
		const reason = [error, code].find((value): value is string => typeof value === 'string' && value !== 'forbidden')
		throw new ApiError(response.status, message, reason, json)
	}

	return {
		keepiq, ...deviceApprovalCalls(keepiq),

		async listSuites(): Promise<SuiteRow[]> {
			const rows = await keepiq<unknown>('GET', '/api/v1/suites')
			if (!Array.isArray(rows)) throw new ApiError(200, 'Unexpected suites response')
			return rows as SuiteRow[]
		},

		async fetchIdentity(): Promise<NextcloudUser> {
			const response = await send(`${account.serverUrl}/ocs/v2.php/cloud/user?format=json`)
			const json = await response.json().catch(() => undefined) as { ocs?: { data?: NextcloudUser } } | undefined
			const data = json?.ocs?.data
			// Maintenance mode and crashes are a server answering, not a missing Nextcloud.
			if (response.status >= 500) throw new ApiError(response.status, response.statusText)
			if (!response.ok || typeof data?.id !== 'string') throw new NotNextcloud()
			return data
		},

		/** Keepiq's version from its public health check, which names it in a 503 too; `null` when it names none, as a Keepiq older than the check. */
		async fetchVersion(): Promise<string | null> {
			const response = await send(`${keepiqBase}/api/health`)
			const json: unknown = await response.json().catch(() => undefined)
			const version = (json as { version?: unknown } | undefined)?.version
			if (typeof version === 'string') return version
			// Maintenance or a proxy error says nothing about the version.
			if (response.status >= 500) throw new ApiError(response.status, response.statusText)
			return null
		},

		/** `null` on any failure; callers fall back to initials. */
		async fetchAvatarDataUrl(size = 64): Promise<string | null> {
			try {
				const response = await send(`${account.serverUrl}/index.php/avatar/${encodeURIComponent(account.uid)}/${size}`, { accept: 'image/*' })
				if (!response.ok) return null
				const type = response.headers.get('Content-Type')?.split(';')[0] || 'image/png'
				return `data:${type};base64,${toBase64(new Uint8Array(await response.arrayBuffer()))}`
			} catch (error) {
				if (error instanceof SessionRevoked) throw error
				return null
			}
		},
	}
}
