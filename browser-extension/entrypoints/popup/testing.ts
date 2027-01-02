import { act, getConfig } from '@testing-library/react'
import { vi } from 'vitest'
import type { Browser } from 'wxt/browser'
import { AUTOFILL_FEATURES, clampTimeout, DEFAULT_SETTINGS, type AccountSettings } from '@/src/accounts/settings'
import { defaultOptions, HISTORY_LIMIT, type GeneratorHistoryEntry, type GeneratorOptions, type GeneratorPolicy } from '@/src/generator/options'
import type {
	AccountSettingsSnapshot, AccountSummary, DecryptField, DefaultManagerState, DecryptedItem, EditableItem, GlobalSettings, ItemMeta, PopupState, PopupTab, Result, SendCreateInput, SendRow, TypeMeta, VaultSnapshotReply,
} from '@/src/messages'

export function account(overrides: Partial<AccountSummary> = {}): AccountSummary {
	return {
		id: 'a1',
		serverUrl: 'https://cloud.example.org',
		host: 'cloud.example.org',
		uid: 'alice',
		displayName: 'Alice Doe',
		avatarDataUrl: null,
		status: 'locked',
		active: true,
		pin: false,
		pinAfterRestart: false,
		passkeyUnlock: false,
		serverOutdated: false,
		...overrides,
	}
}

export function popupState(overrides: Partial<PopupState> = {}): PopupState {
	const active = overrides.active === undefined ? account() : overrides.active
	return {
		screen: 'unlock',
		accounts: active ? [active] : [],
		active,
		notice: null,
		canAddAccount: true,
		lastTab: 'vault',
		...overrides,
	}
}

export const ok = (state: PopupState = popupState()): Result => ({ ok: true, state })

/** A dispatch spy that answers every message with `result`. */
export function dispatchReturning(result: Result = ok()) {
	return vi.fn(async () => result)
}

export function itemMeta(overrides: Partial<ItemMeta> = {}): ItemMeta {
	return {
		id: 'i1', name: 'GitHub', url: 'https://github.com', typeId: 't-login', folderId: null, hasLogin: true, blocked: false,
		createdAt: '2026-01-05T10:00:00Z', updatedAt: '2026-03-02T10:00:00Z', expiresAt: null,
		useOnly: false, readOnly: false, accessExpiresAt: null, ...overrides,
	}
}

export const types: TypeMeta[] = [
	['login', 'Login'], ['api_key', 'API key'], ['note', 'Note'], ['totp', 'TOTP'], ['card', 'Card'], ['identity', 'Identity'], ['passkey', 'Passkey'],
].map(([name, label]) => ({ id: `t-${name}`, name: name!, label: label! }))

export type UnlockedSnapshot = Extract<VaultSnapshotReply, { state: 'unlocked' }>

export function snapshotReply(overrides: Partial<UnlockedSnapshot> = {}): UnlockedSnapshot {
	return {
		state: 'unlocked',
		items: [itemMeta()],
		folders: [],
		types,
		suggestionIds: [],
		formIds: [],
		sync: { syncing: false, syncedAt: new Date().toISOString(), offline: false, lastError: null },
		webAppUrl: 'https://cloud.example.org/index.php/apps/keepiq/',
		defaultSecretType: null,
		folderNoticeDismissed: false,
		...overrides,
	}
}

interface FakeBackground {
	state?: PopupState
	/** A function is read per request, so a test can change the vault after a write. */
	snapshot?: VaultSnapshotReply | (() => VaultSnapshotReply)
	/** Replies by kind, for the write requests; a function gets the message. */
	replies?: Record<string, unknown>
	/** `item.fetch` replies by id. */
	items?: Record<string, EditableItem>
	/** Decrypted fields per item id; an id missing here decrypts to nothing. */
	decrypted?: Record<string, DecryptedItem>
	decryptError?: 'locked' | 'blocked' | 'use_only' | 'decrypt_failed'
	lastTab?: PopupTab
	tabUrl?: string
	/** Kinds the background fails on, which reaches the popup as no reply. */
	unanswered?: string[]
	/** Over the defaults. */
	settings?: Partial<GlobalSettings>
	/** The generator's stored state; options and history change with the requests. */
	generator?: { options?: GeneratorOptions; policy?: GeneratorPolicy | null; accountEmail?: string | null; history?: GeneratorHistoryEntry[] }
	/** The server's sends; create and delete change them. */
	send?: { sends?: SendRow[]; passwordProtection?: boolean }
	/** The active account's settings; `set` and the PIN requests change them. */
	accountSettings?: Partial<Omit<AccountSettingsSnapshot, 'values'>> & { values?: Partial<AccountSettings> }
	/** The browser's own password manager as the background reads it; `enable` and `disable` change it. */
	defaultManager?: DefaultManagerState
}

export function accountSettingsSnapshot(overrides: FakeBackground['accountSettings'] = {}): AccountSettingsSnapshot {
	const values = { ...DEFAULT_SETTINGS, ...overrides.values }
	const maxIdleMinutes = overrides.maxIdleMinutes ?? null
	return {
		accountId: 'a1', effectiveTimeout: clampTimeout(values.vaultTimeout, maxIdleMinutes), exportDisabled: false, pin: false, autofillFeatures: [...AUTOFILL_FEATURES], shortcut: null,
		serverUrl: 'https://cloud.example.org', webAppUrl: 'https://cloud.example.org/index.php/apps/keepiq/', keepiqVersion: '0.3.12',
		...overrides, maxIdleMinutes, values,
	}
}

export function sendRow(overrides: Partial<SendRow> = {}): SendRow {
	return {
		id: 's1', token: 'a'.repeat(64), payloadType: 'text', hasPassword: false, maxViews: 5, viewCount: 3, remainingViews: 2,
		expiresAt: '2099-01-01T12:00:00Z', createdAt: '2026-10-22T09:30:00Z', ...overrides,
	}
}

const sendBase = 'https://cloud.example.org/index.php/apps/keepiq/public/send/'

/** A popup request as the fake background reads it. */
type FakeMessage = {
	kind: string; id?: string; ids?: string[]; fields?: DecryptField[]; patch?: Partial<GlobalSettings>
	options?: GeneratorOptions; entry?: Omit<GeneratorHistoryEntry, 'createdAt'>; input?: SendCreateInput
}

type FakeAnswers = Record<string, (message: FakeMessage) => unknown>

/** Answers each message kind the way the background would; returns the spy to inspect what was sent. */
export function fakeBackground(options: FakeBackground = {}) {
	const state = options.state ?? popupState({ screen: 'unlocked', active: account({ status: 'unlocked' }), lastTab: options.lastTab ?? 'vault' })
	let settings: GlobalSettings = { theme: 'system', compactMode: false, showAnimations: true, quickCopy: true, showBadgeCounter: true, websiteAccessDismissed: false, ...options.settings }
	let generatorOptions = options.generator?.options ?? defaultOptions()
	let history = options.generator?.history ?? []
	let sends = options.send?.sends ?? []
	let accountSettings = accountSettingsSnapshot(options.accountSettings)
	let defaultManager = options.defaultManager ?? 'off'
	let created = 0
	const snapshot = () => (typeof options.snapshot === 'function' ? options.snapshot() : options.snapshot) ?? snapshotReply()
	const settingsAnswers = (): FakeAnswers => ({
		'settings.get': () => settings,
		'settings.set': (message) => (settings = { ...settings, ...message.patch }),
		'account.settings.get': () => accountSettings,
		'account.settings.set': (message) => {
			const values = { ...accountSettings.values, ...message.patch as Partial<AccountSettings> }
			return (accountSettings = { ...accountSettings, values, effectiveTimeout: clampTimeout(values.vaultTimeout, accountSettings.maxIdleMinutes) })
		},
		'pin.set': () => (accountSettings = { ...accountSettings, pin: true }, { ok: true }),
		'pin.remove': () => (accountSettings = { ...accountSettings, pin: false }, null),
		'defaultManager.get': () => defaultManager,
		'defaultManager.enable': () => defaultManager === 'off' ? (defaultManager = 'on') : defaultManager,
		'defaultManager.disable': () => (defaultManager = 'off'),
	})
	const vaultAnswers = (): FakeAnswers => ({
		// The background reads the default type from the account's settings.
		'vault.snapshot': () => {
			const current = snapshot()
			const defaultItemType = accountSettings.values.defaultItemType
			return current.state === 'unlocked' && current.defaultSecretType === null && defaultItemType !== 'login' ? { ...current, defaultSecretType: defaultItemType } : current
		},
		'vault.sync': () => (snapshot() as UnlockedSnapshot).sync ?? snapshotReply().sync,
		'item.fetch': (message) => {
			const item = options.items?.[message.id!]
			return item ? { ok: true, value: item } : { ok: false, error: { code: 'not_found' } }
		},
		'item.create': () => ({ ok: true, value: { id: 'new' } }),
		// A save that reached everyone carries no `shareSave`.
		'item.update': (message) => ({ ok: true, value: { id: message.id } }),
		'item.editable': () => ({ ok: true, value: { editable: true } }),
		'item.delete': () => ({ ok: true, value: null }),
		'folder.rename': () => ({ ok: true, value: null }),
		'folder.delete': () => ({ ok: true, value: null }),
		'folder.create': () => ({ ok: true, value: { id: 'f-new' } }),
		'folder.children': () => ({ ok: true, value: { directSecretCount: 0, subfolders: [] } }),
		'folder.dismissNotice': () => null,
		'item.decrypt': (message) => {
			if (options.decryptError) return { ok: false, error: options.decryptError }
			const items = Object.fromEntries(message.ids!.map((id) => [id, Object.fromEntries(
				message.fields!.flatMap((field) => options.decrypted?.[id]?.[field] === undefined ? [] : [[field, options.decrypted[id][field]]]),
			)]))
			return { ok: true, items }
		},
		'item.passkeys': () => ({ ok: true, passkeys: [] }),
		'fill.request': () => ({ filled: 'both', code: false }),
	})
	const generatorAnswers = (): FakeAnswers => ({
		'generator.context': () => ({ options: generatorOptions, policy: options.generator?.policy ?? null, accountEmail: options.generator?.accountEmail === undefined ? 'alice@example.org' : options.generator.accountEmail }),
		'generator.saveOptions': (message) => (generatorOptions = message.options!),
		'generator.history.list': () => history,
		'generator.history.add': (message) => (history = [{ ...message.entry!, createdAt: new Date().toISOString() }, ...history].slice(0, HISTORY_LIMIT)),
		'generator.history.clear': () => (history = [], null),
	})
	const sendAnswers = (): FakeAnswers => ({
		'send.list': () => ({ ok: true, value: { sends, passwordProtection: options.send?.passwordProtection ?? true } }),
		'send.create': (message) => {
			const input = message.input!
			const id = `s-new-${++created}`
			const token = String(created).padStart(64, '0')
			const row = sendRow({
				id, token, payloadType: input.payloadType, hasPassword: input.password !== undefined, maxViews: input.maxViews, viewCount: 0, remainingViews: input.maxViews,
				expiresAt: new Date(Date.now() + input.ttlSeconds * 1000).toISOString(), createdAt: new Date().toISOString(),
				...(input.password !== undefined && { link: `${sendBase}${token}` }),
			})
			sends = [row, ...sends]
			return { ok: true, value: { row, link: input.password === undefined ? `${sendBase}${token}#k=key${created}` : `${sendBase}${token}` } }
		},
		'send.delete': (message) => (sends = sends.filter((row) => row.id !== message.id), { ok: true, value: null }),
	})
	const popupAnswers = (): FakeAnswers => ({
		'popup.lastTab.set': () => null,
		'popup.popout': () => null,
		'popup.intent': () => null,
		'clipboard.copied': () => null,
	})
	const answers: FakeAnswers = { ...settingsAnswers(), ...vaultAnswers(), ...generatorAnswers(), ...sendAnswers(), ...popupAnswers() }
	const reply = vi.fn(async (message: FakeMessage): Promise<unknown> => {
		if (options.unanswered?.includes(message.kind)) return undefined
		const canned = options.replies && Object.hasOwn(options.replies, message.kind) ? options.replies[message.kind] : undefined
		if (canned !== undefined) return typeof canned === 'function' ? canned(message) : canned
		const answer = Object.hasOwn(answers, message.kind) ? answers[message.kind] : undefined
		return answer ? answer(message) : { ok: true, state }
	})
	vi.spyOn(browser.runtime, 'sendMessage').mockImplementation(reply as never)
	vi.spyOn(browser.tabs, 'query').mockResolvedValue([{ id: 7, windowId: 3, url: options.tabUrl ?? 'https://github.com/login' }] as never)
	vi.spyOn(browser.runtime, 'getManifest').mockReturnValue({ version: '0.0.1' } as never)
	return reply
}

/** Its `typeName` is what `types` calls its type, unless given. */
export function editableItem(overrides: Partial<EditableItem> = {}): EditableItem {
	const typeId = overrides.typeId ?? 't-login'
	return {
		id: 'i1', typeId, typeName: types.find((type) => type.id === typeId)?.name, name: 'GitHub', url: 'https://github.com', folderId: null, key: 'hunter2', login: 'alice',
		additionalFields: {}, updatedAt: '2026-03-02T10:00:00Z', totpSaved: false, ...overrides,
	}
}

/** The messages of one kind sent so far. */
export const sentOf = (spy: ReturnType<typeof fakeBackground>, kind: string) => spy.mock.calls.map(([message]) => message as Record<string, unknown>).filter((message) => message.kind === kind)

/** How often a mount effect runs: twice in the popup-dev project, as StrictMode mounts, cleans up and mounts again. */
export const mounts = () => (getConfig().reactStrictMode ? 2 : 1)

/** The kinds sent so far, in order. */
export const sentKinds = (spy: ReturnType<typeof fakeBackground>) => spy.mock.calls.map(([message]) => message.kind)

/** Reports every observed row as visible at once, so lazy subtitles load in tests. */
export function everythingVisible() {
	vi.stubGlobal('IntersectionObserver', class {
		constructor(private callback: IntersectionObserverCallback) {}
		observe(target: Element) {
			this.callback([{ target, isIntersecting: true } as IntersectionObserverEntry], this as never)
		}
		unobserve() {}
		disconnect() {}
	})
}

/** A clipboard that records writes, or refuses them. */
export function fakeClipboard(refuse = false) {
	const writeText = vi.fn<(text: string) => Promise<void>>(async () => {
		if (refuse) throw new DOMException('Denied', 'NotAllowedError')
	})
	Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
	return writeText
}

type PermissionListener = (permissions: Browser.permissions.Permissions) => void

/** Host permissions as Safari holds them; `request` grants what `answer` returns, everything asked by default. */
export function fakePermissions(initial: string[]) {
	const granted = new Set(initial)
	const listeners = { onAdded: new Set<PermissionListener>(), onRemoved: new Set<PermissionListener>() }
	let answer = (origins: string[]) => origins
	const contains = vi.spyOn(browser.permissions, 'contains').mockImplementation(async ({ origins = [] }) => origins.every((origin) => granted.has(origin)))
	for (const event of ['onAdded', 'onRemoved'] as const) {
		vi.spyOn(browser.permissions[event], 'addListener').mockImplementation((listener) => void listeners[event].add(listener))
		vi.spyOn(browser.permissions[event], 'removeListener').mockImplementation((listener) => void listeners[event].delete(listener))
	}
	const request = vi.spyOn(browser.permissions, 'request').mockImplementation(async ({ origins = [] }) => {
		const given = answer(origins)
		given.forEach((origin) => granted.add(origin))
		return given.length === origins.length
	})
	return {
		contains,
		request,
		answer: (next: (origins: string[]) => string[]) => (answer = next),
		/** A change made in the browser's settings while the popup is open. */
		change: (event: 'onAdded' | 'onRemoved', origins: string[]) => act(() => {
			origins.forEach((origin) => (event === 'onAdded' ? granted.add(origin) : granted.delete(origin)))
			listeners[event].forEach((listener) => listener({ origins }))
		}),
	}
}
