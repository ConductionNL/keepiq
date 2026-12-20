// @vitest-environment happy-dom
import { cleanup, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { DecryptedItem, FolderMeta, ItemMeta, PasskeysReply, ShareSaveNote } from '@/src/messages'
import { DEFAULT_SHELL, ShellContext } from '../shell-context'
import { setLocale } from '@/src/testing/i18n'
import { fakeBackground, fakeClipboard, itemMeta, mounts, sentKinds, sentOf, types } from '../testing'
import { ItemDetail } from './ItemDetail'

// Shell's footer bar, where the detail portals Edit and Delete.
let footer: HTMLElement
beforeEach(() => {
	footer = document.body.appendChild(document.createElement('div'))
})
afterEach(() => {
	cleanup()
	footer.remove()
})

const folders: FolderMeta[] = [{ id: 'w', name: 'Work', parentId: null }, { id: 'c', name: 'Clients', parentId: 'w' }]

function renderDetail(item: ItemMeta, decrypted?: DecryptedItem, decryptError?: 'locked' | 'use_only', offline = false, editable?: unknown, passkeys?: PasskeysReply) {
	const sent = fakeBackground({
		decrypted: decrypted && { [item.id]: decrypted }, decryptError,
		replies: { ...(editable !== undefined && { 'item.editable': editable }), ...(passkeys && { 'item.passkeys': passkeys }) },
	})
	const refreshState = vi.fn()
	const launch = vi.fn()
	const items = { add: vi.fn(), edit: vi.fn(), clone: vi.fn(), move: vi.fn(), remove: vi.fn(), send: vi.fn() }
	const view = render(
		<ShellContext.Provider value={{ ...DEFAULT_SHELL, refreshState, launch, footer, items, offline }}>
			<ItemDetail item={item} type={types.find((t) => t.id === item.typeId)} folders={folders} webAppUrl="https://cloud.example.org/index.php/apps/keepiq/" />
		</ShellContext.Provider>,
	)
	return { sent, refreshState, launch, items, view }
}

const section = (title: string) => screen.getByRole('heading', { name: title }).closest('section')!

describe('header', () => {
	it('shows name, type and folder path before anything decrypts', () => {
		renderDetail(itemMeta({ folderId: 'c' }))
		expect(screen.getByRole('heading', { name: 'GitHub' })).toBeTruthy()
		expect(screen.getByText('Login · Work / Clients')).toBeTruthy()
	})

	it('says No folder', () => {
		renderDetail(itemMeta())
		expect(screen.getByText('Login · No folder')).toBeTruthy()
	})
})

describe('share-save note', () => {
	const renderWith = (shareSave?: ShareSaveNote) => {
		fakeBackground()
		render(
			<ShellContext.Provider value={{ ...DEFAULT_SHELL, footer }}>
				<ItemDetail item={itemMeta()} type={types[0]} folders={folders} webAppUrl="https://cloud.example.org/index.php/apps/keepiq/" shareSave={shareSave} />
			</ShellContext.Provider>,
		)
	}

	it('shows the note under the header', () => {
		renderWith({ ownerOnly: true })
		expect(document.querySelector('.banner--warning')?.textContent).toBe('Saved. Recipients at partner organisations get this change when the owner next saves it.')
	})

	it('shows none without one', () => {
		renderWith()
		expect(document.querySelector('.banner--warning')).toBeNull()
	})
})

describe('login credentials', () => {
	it('shows the username and a masked password that reveals in monospace', async () => {
		const { sent } = renderDetail(itemMeta(), { login: 'alice', key: 'hunter2' })
		await screen.findByRole('heading', { name: 'Login credentials' })
		expect(sent).toHaveBeenCalledWith({ kind: 'item.decrypt', ids: ['i1'], fields: ['login', 'key', 'additionalFields', 'totp'], passive: false })
		const credentials = section('Login credentials')
		expect(within(credentials).getByText('alice')).toBeTruthy()
		expect(within(credentials).queryByText('hunter2')).toBeNull()
		await userEvent.setup().click(within(credentials).getByRole('button', { name: 'Show password' }))
		expect(within(credentials).getByText('hunter2').className).toContain('field-row__value--mono')
		expect(within(credentials).getByRole('button', { name: 'Hide password' })).toBeTruthy()
	})

	it('names the value after the type when there is no username', async () => {
		renderDetail(itemMeta({ typeId: 't-api_key', hasLogin: false }), { key: 'sk_live' })
		const credentials = await screen.findByRole('heading', { name: 'Login credentials' }).then((h) => h.closest('section')!)
		expect(within(credentials).queryByText('Username')).toBeNull()
		expect(within(credentials).getByText('API key')).toBeTruthy()
		expect(within(credentials).getByRole('button', { name: 'Show API key' })).toBeTruthy()
	})
	it('decrypts again when a sync changed the open item', async () => {
		const { sent, view } = renderDetail(itemMeta(), { login: 'alice', key: 'old' })
		await screen.findByRole('heading', { name: 'Login credentials' })
		const decrypts = () => sentKinds(sent).filter((kind) => kind === 'item.decrypt').length
		expect(decrypts()).toBe(mounts())
		view.rerender(
			<ShellContext.Provider value={{ ...DEFAULT_SHELL, footer }}>
				<ItemDetail item={itemMeta({ updatedAt: '2026-04-01T00:00:00Z' })} type={types[0]} folders={folders} webAppUrl="https://cloud.example.org/index.php/apps/keepiq/" />
			</ShellContext.Provider>,
		)
		// The new version mounts a fresh `Decrypted`.
		await vi.waitFor(() => expect(decrypts()).toBe(2 * mounts()))
		// Not the user's doing, so it does not reset the vault timeout.
		expect(sentOf(sent, 'item.decrypt').at(-1)).toMatchObject({ passive: true })
		await vi.waitFor(() => expect(sentOf(sent, 'item.passkeys').at(-1)).toMatchObject({ id: 'i1', passive: true }))
	})
})

describe('TOTP', () => {
	it('shows a grouped code with a countdown', async () => {
		renderDetail(itemMeta({ typeId: 't-totp', hasLogin: false }), { key: 'otpauth://totp/Example:alice?secret=GEZDGNBVGY3TQOJQ&digits=6&period=30' })
		await vi.waitFor(() => expect(document.querySelector('.totp')!.textContent).toMatch(/^\d{3} \d{3}$/))
		expect(screen.getByRole('timer').getAttribute('aria-label')).toMatch(/^Changes in \d+ seconds?$/)
		expect(screen.queryByRole('heading', { name: 'Login credentials' })).toBeNull()
	})

	it('shows a login’s own code under its credentials, never the seed', async () => {
		const { view } = renderDetail(itemMeta(), { login: 'alice', key: 'hunter2', totp: 'JBSWY3DPEHPK3PXP' })
		await vi.waitFor(() => expect(within(section('Login credentials')).getByText(/^\d{3} \d{3}$/)).toBeTruthy())
		expect(within(section('Login credentials')).getByRole('button', { name: 'Copy verification code' })).toBeTruthy()
		expect(view.container.innerHTML).not.toContain('JBSWY3DPEHPK3PXP')
	})

	it('shows no code row for a login without a code', async () => {
		renderDetail(itemMeta(), { login: 'alice', key: 'hunter2' })
		await screen.findByText('alice')
		expect(document.querySelector('.totp')).toBeNull()
	})

	it('shows no code for an invalid seed', async () => {
		renderDetail(itemMeta({ typeId: 't-totp', hasLogin: false }), { key: 'not-a-seed' })
		expect(await screen.findByText('Invalid authenticator key')).toBeTruthy()
		expect(screen.queryByRole('button', { name: 'Copy verification code' })).toBeNull()
	})
})

describe('additional fields and notes', () => {
	it('shows a login in Work with its pin masked until Show, and its notes', async () => {
		renderDetail(itemMeta({ folderId: 'w' }), { key: 'pw', additionalFields: JSON.stringify({ pin: '4321', Notes: 'Call the desk first' }) })
		expect(screen.getByText('Login · Work')).toBeTruthy()
		const fields = await screen.findByRole('heading', { name: 'Additional fields' }).then((h) => h.closest('section')!)
		expect(within(fields).getByText('pin')).toBeTruthy()
		expect(within(fields).queryByText('4321')).toBeNull()
		await userEvent.click(within(fields).getByRole('button', { name: /^Show pin$/i }))
		expect(within(fields).getByText('4321')).toBeTruthy()
		expect(within(section('Notes')).getByText('Call the desk first')).toBeTruthy()
	})

	it('masks every field and routes notes to Notes', async () => {
		renderDetail(itemMeta(), { key: 'pw', additionalFields: JSON.stringify({ 'Recovery code': 'r-1', PIN: '1234', Notes: 'line one\nline two' }) })
		const fields = await screen.findByRole('heading', { name: 'Additional fields' }).then((h) => h.closest('section')!)
		expect(within(fields).getByText('Recovery code')).toBeTruthy()
		expect(within(fields).getByText('PIN')).toBeTruthy()
		expect(within(fields).queryByText('r-1')).toBeNull()
		expect(within(fields).getAllByRole('button', { name: /^Show / })).toHaveLength(2)
		expect(within(section('Notes')).getByText(/line one/).textContent).toBe('line one\nline two')
	})

	it.each([['CR', 'a\rb\rc'], ['CRLF', 'a\r\nb\r\nc']])('shows %s notes and a note\'s text on their own lines', async (_, text) => {
		renderDetail(itemMeta({ typeId: 't-note', hasLogin: false, url: null }), { key: text, additionalFields: JSON.stringify({ Notes: text }) })
		await screen.findByRole('heading', { name: 'Notes' })
		expect([...section('Notes').querySelectorAll('.notes')].map((note) => note.textContent)).toEqual(['a\nb\nc', 'a\nb\nc'])
	})

	it('shows a hidden field masked and, on Show, as its value rather than its JSON (Keepiq vault-custom-fields)', async () => {
		renderDetail(itemMeta(), { key: 'pw', additionalFields: JSON.stringify({ 'Recovery code': { value: 'r-1', kind: 'hidden' }, tenant: 'acme' }) })
		const fields = await screen.findByRole('heading', { name: 'Additional fields' }).then((h) => h.closest('section')!)
		expect(within(fields).queryByText('r-1')).toBeNull()
		expect(fields.textContent).not.toContain('"kind"')
		await userEvent.click(within(fields).getByRole('button', { name: /^Show recovery code$/i }))
		expect(within(fields).getByText('r-1')).toBeTruthy()
		expect(fields.textContent).not.toContain('{')
	})

	it('shows a field someone named @schema under the name the web app gives it', async () => {
		renderDetail(itemMeta(), { key: 'pw', additionalFields: JSON.stringify({ pin: '1234', '@schema': 'my value' }) })
		const fields = await screen.findByRole('heading', { name: 'Additional fields' }).then((h) => h.closest('section')!)
		expect(within(fields).getByText('@schema (imported)')).toBeTruthy()
		expect(within(fields).getAllByRole('button', { name: /^Show / })).toHaveLength(2)
	})

	it('does not show a schema map as a field', async () => {
		renderDetail(itemMeta(), { key: 'pw', additionalFields: JSON.stringify({ pin: '1234', '@schema': { pin: { type: 'string' } } }) })
		const fields = await screen.findByRole('heading', { name: 'Additional fields' }).then((h) => h.closest('section')!)
		expect(fields.textContent).not.toContain('@schema')
		expect(within(fields).getAllByRole('button', { name: /^Show / })).toHaveLength(1)
	})

	it('says when the fields do not parse', async () => {
		renderDetail(itemMeta(), { key: 'pw', additionalFields: '[1,2]' })
		expect(await screen.findByText('Could not read additional fields')).toBeTruthy()
	})

	it('shows a note’s text and no credentials', async () => {
		renderDetail(itemMeta({ typeId: 't-note', hasLogin: false, url: null }), { key: 'a\nb\nc' })
		expect((await screen.findByText(/^a/)).textContent).toBe('a\nb\nc')
		expect(screen.queryByRole('heading', { name: 'Login credentials' })).toBeNull()
		expect(screen.queryByRole('heading', { name: 'Website' })).toBeNull()
	})
})

describe('website', () => {
	it('launches the url in a new tab', async () => {
		const { launch } = renderDetail(itemMeta({ url: 'https://example.com' }), { key: 'pw' })
		await userEvent.setup().click(await screen.findByRole('button', { name: 'Launch GitHub' }))
		expect(launch).toHaveBeenCalledWith('https://example.com/')
	})
})

describe('card and identity', () => {
	it('masks the number to its last four with the brand, and CVV and PIN', async () => {
		renderDetail(itemMeta({ typeId: 't-card', hasLogin: false, url: null }), { key: JSON.stringify({ number: '4111 1111 1111 1111', expiry: '08/29', cvv: '123', pin: '0000', cardholder: 'Alice Doe' }) })
		const card = await screen.findByRole('heading', { name: 'Card details' }).then((h) => h.closest('section')!)
		expect(within(card).getByText('•••• •••• •••• 1111')).toBeTruthy()
		expect(within(card).getByText('Number · Visa')).toBeTruthy()
		expect(within(card).getByText('Alice Doe')).toBeTruthy()
		expect(within(card).getByText('08/29')).toBeTruthy()
		expect(within(card).queryByText('123')).toBeNull()
		expect(within(card).queryByText('0000')).toBeNull()
	})

	it('groups an American Express number 4-6-5, masked and revealed', async () => {
		const user = userEvent.setup()
		renderDetail(itemMeta({ typeId: 't-card', hasLogin: false, url: null }), { key: JSON.stringify({ number: '378282246310005' }) })
		const card = await screen.findByRole('heading', { name: 'Card details' }).then((h) => h.closest('section')!)
		expect(within(card).getByText('Number · American Express')).toBeTruthy()
		expect(within(card).getByText('•••• •••••• •0005')).toBeTruthy()
		await user.click(within(card).getByRole('button', { name: /^Show/ }))
		expect(within(card).getByText('3782 822463 10005')).toBeTruthy()
	})

	it('shows identity fields plainly and masks the BSN', async () => {
		renderDetail(itemMeta({ typeId: 't-identity', hasLogin: false, url: null }), { key: JSON.stringify({ firstName: 'Alice', lastName: 'Doe', address: 'Main 1', phone: '0612345678', email: 'a@x.nl', bsn: '123456782' }) })
		const identity = await screen.findByRole('heading', { name: 'Identity' }).then((h) => h.closest('section')!)
		for (const value of ['Alice', 'Doe', 'Main 1', '0612345678', 'a@x.nl']) expect(within(identity).getByText(value)).toBeTruthy()
		expect(within(identity).queryByText('123456782')).toBeNull()
		expect(within(identity).getByRole('button', { name: 'Show BSN' })).toBeTruthy()
	})

	it.each([
		['card', 'multi-line text', 'Card details', 'card', 'legacy\ncard text'],
		['card', 'JSON after a space', 'Card details', 'card', ' {"number":"4111"}'],
		['identity', 'a JSON array', 'Identity', 'identity', '["Alice"]'],
	])('shows a key of type %s that is %s, which holds no members, as one masked secret, as the edit form does', async (name, _, title, label, key) => {
		// After userEvent's own clipboard, which it would replace this with.
		const user = userEvent.setup()
		const copied = fakeClipboard()
		renderDetail(itemMeta({ typeId: `t-${name}`, hasLogin: false, url: null }), { key })
		const shown = await screen.findByRole('heading', { name: title }).then((h) => h.closest('section')!)
		expect(shown.textContent).not.toContain(key)
		await user.click(within(shown).getByRole('button', { name: `Show ${label}` }))
		expect(within(shown).getByText(key, { normalizer: (value) => value }).className).toContain('field-row__value--mono')
		await user.click(within(shown).getByRole('button', { name: `Copy ${label}` }))
		expect(copied).toHaveBeenCalledWith(key)
		expect(screen.queryByText('Could not read this item')).toBeNull()
	})

	it('shows nothing of a use-only card, not even a key that holds no members', async () => {
		const { view } = renderDetail(itemMeta({ typeId: 't-card', useOnly: true, url: null }), { login: 'bob' })
		expect(await screen.findByText('bob')).toBeTruthy()
		expect(screen.queryByRole('heading', { name: 'Card details' })).toBeNull()
		expect(view.container.querySelectorAll('button[aria-label^="Show"]')).toHaveLength(0)
	})

	it.each([
		['card', 'text', 'Card details', 'legacy card text'],
		['card', 'members', 'Card details', '{"number":"4111111111111111"}'],
		['identity', 'text', 'Identity', 'legacy identity text'],
	])('never shows the key of a use-only %s, holding %s, should one arrive', async (name, _, title, key) => {
		const { view } = renderDetail(itemMeta({ typeId: `t-${name}`, useOnly: true, url: null }), { login: 'bob', key })
		expect(await screen.findByText('bob')).toBeTruthy()
		expect(screen.queryByRole('heading', { name: title })).toBeNull()
		expect(view.container.querySelectorAll('button[aria-label^="Show"]')).toHaveLength(0)
		expect(view.container.textContent).not.toMatch(/legacy|4111/)
	})
})

describe('username', () => {
	it.each([['totp'], ['card'], ['identity'], ['note']])('shows the username of a %s item with its website, as the edit form does', async (name) => {
		const keys: Record<string, string> = { totp: 'JBSWY3DPEHPK3PXP', card: '{"number":"4111"}', identity: '{"firstName":"Alice"}', note: 'Wifi' }
		renderDetail(itemMeta({ typeId: `t-${name}` }), { login: 'alice@example.com', key: keys[name] })
		const autofill = await screen.findByRole('heading', { name: 'Autofill options' }).then((h) => h.closest('section')!)
		expect(within(autofill).getByText('Username')).toBeTruthy()
		expect(within(autofill).getByText('alice@example.com')).toBeTruthy()
		expect(within(autofill).getByText('https://github.com')).toBeTruthy()
		expect(screen.queryByRole('heading', { name: 'Login credentials' })).toBeNull()
	})

	it('keeps the Website title without one', async () => {
		renderDetail(itemMeta({ typeId: 't-card', hasLogin: false }), { key: '{"number":"4111"}' })
		expect(await screen.findByRole('heading', { name: 'Website' })).toBeTruthy()
		expect(screen.queryByText('Username')).toBeNull()
	})

	it('never shows one for a passkey', async () => {
		renderDetail(itemMeta({ typeId: 't-passkey', url: null }), { login: 'alice@example.com', key: JSON.stringify({ rpId: 'example.com', userName: 'pk-user' }) })
		expect(await screen.findByText('example.com')).toBeTruthy()
		expect(screen.queryByText('alice@example.com')).toBeNull()
	})
})

describe('passkey', () => {
	it('shows who, where and when, the note that a login’s passkeys sign in, and never the private key', async () => {
		const { view, sent } = renderDetail(itemMeta({ typeId: 't-passkey', hasLogin: false, url: null }), {
			key: JSON.stringify({ credentialId: 'c', rpId: 'example.com', rpName: 'Example', userName: 'alice', privateKey: 'PRIVATE-KEY-MATERIAL', createdAt: '2026-01-05T10:00:00Z' }),
		})
		expect(await screen.findByText('Example (example.com)')).toBeTruthy()
		expect(screen.getByText('alice')).toBeTruthy()
		expect(within(section('Passkey')).getByText('Created')).toBeTruthy()
		expect(screen.getByText('Keepiq signs in with passkeys saved on a login, not with this item')).toBeTruthy()
		expect(view.container.innerHTML).not.toContain('PRIVATE-KEY-MATERIAL')
		expect(view.container.querySelectorAll('button[aria-label*="Copy"], button[aria-label^="Show"]')).toHaveLength(0)
		// Not a login, so its key is not looked for in a `passkeys` field.
		expect(sentOf(sent, 'item.passkeys')).toHaveLength(0)
	})

	it('shows the note in Dutch', async () => {
		setLocale('nl')
		renderDetail(itemMeta({ typeId: 't-passkey', hasLogin: false, url: null }), { key: JSON.stringify({ rpId: 'example.com', userName: 'alice' }) })
		expect(await screen.findByText('Keepiq logt in met passkeys die op een login zijn opgeslagen, niet met dit item')).toBeTruthy()
	})

	it('says when the passkey does not parse', async () => {
		renderDetail(itemMeta({ typeId: 't-passkey', hasLogin: false, url: null }), { key: '{' })
		expect(await screen.findByText('Could not read this passkey')).toBeTruthy()
	})
})

describe('a login’s passkeys', () => {
	const two: PasskeysReply = {
		ok: true,
		passkeys: [
			{ rpId: 'example.com', rpName: 'Example', userName: 'alice', createdAt: '2026-01-05T10:00:00Z' },
			{ rpId: 'example.org', rpName: '', userName: 'alice.org', createdAt: null },
		],
	}

	it('lists each by relying party, user name and date, under the credentials', async () => {
		const { sent } = renderDetail(itemMeta(), { login: 'alice', key: 'hunter2' }, undefined, false, undefined, two)
		const passkeys = await screen.findByRole('heading', { name: 'Passkeys' }).then((h) => h.closest('section')!)
		expect(sentOf(sent, 'item.passkeys')[0]).toEqual({ kind: 'item.passkeys', id: 'i1', passive: false })
		const rows = within(passkeys).getAllByRole('listitem')
		expect(rows.map((row) => row.textContent)).toEqual([
			`Example (example.com)alice · Created ${new Date('2026-01-05T10:00:00Z').toLocaleDateString('en')}`,
			'example.orgalice.org',
		])
		// Nothing in it copies or reveals.
		expect(within(passkeys).queryAllByRole('button')).toHaveLength(0)
		const headings = screen.getAllByRole('heading', { level: 2 }).map((h) => h.textContent)
		expect(headings.indexOf('Passkeys')).toBe(headings.indexOf('Login credentials') + 1)
	})

	it('words the date in Dutch', async () => {
		setLocale('nl')
		renderDetail(itemMeta(), { login: 'alice' }, undefined, false, undefined, two)
		expect(await screen.findByText(/^alice · Aangemaakt op /)).toBeTruthy()
	})

	it('renders what the page named the relying party and user as text', async () => {
		const { view } = renderDetail(itemMeta(), { login: 'alice' }, undefined, false, undefined, {
			ok: true, passkeys: [{ rpId: 'example.com', rpName: '<img src=x onerror=alert(1)>', userName: '<b>bob</b>', createdAt: null }],
		})
		expect(await screen.findByText('<img src=x onerror=alert(1)> (example.com)')).toBeTruthy()
		expect(screen.getByText('<b>bob</b>')).toBeTruthy()
		expect(view.container.querySelector('img, b')).toBeNull()
	})

	it('lists them for a use-only copy too', async () => {
		renderDetail(itemMeta({ useOnly: true }), { login: 'bob' }, undefined, false, undefined, two)
		const passkeys = await screen.findByRole('heading', { name: 'Passkeys' }).then((h) => h.closest('section')!)
		expect(within(passkeys).getAllByRole('listitem')).toHaveLength(2)
		expect(screen.getByText('Its owner doesn\'t let you view or copy this.')).toBeTruthy()
	})

	it('says which entry does not parse and lists the rest', async () => {
		renderDetail(itemMeta(), { login: 'alice' }, undefined, false, undefined, { ok: true, passkeys: [null, two.passkeys[0]!] })
		const passkeys = await screen.findByRole('heading', { name: 'Passkeys' }).then((h) => h.closest('section')!)
		expect(within(passkeys).getAllByRole('listitem').map((row) => row.textContent)).toEqual([
			'Could not read this passkey',
			expect.stringMatching(/^Example \(example\.com\)alice/),
		])
	})

	it('says once when the field does not read', async () => {
		renderDetail(itemMeta(), { login: 'alice' }, undefined, false, undefined, { ok: false, error: 'unreadable' })
		const passkeys = await screen.findByRole('heading', { name: 'Passkeys' }).then((h) => h.closest('section')!)
		expect(within(passkeys).getAllByText('Could not read this passkey')).toHaveLength(1)
	})

	it.each<[string, PasskeysReply]>([
		['no passkeys', { ok: true, passkeys: [] }],
		['a locked vault', { ok: false, error: 'locked' }],
		['a row the cache no longer holds', { ok: false, error: 'not_found' }],
	])('shows no section for %s', async (_, reply) => {
		renderDetail(itemMeta(), { login: 'alice', key: 'pw' }, undefined, false, undefined, reply)
		await screen.findByRole('heading', { name: 'Login credentials' })
		await new Promise((resolve) => setTimeout(resolve, 0))
		expect(screen.queryByRole('heading', { name: 'Passkeys' })).toBeNull()
	})

	it('shows only the three values, whatever else a reply held', async () => {
		const extra = { ...two.passkeys[0]!, privateKey: 'PRIVATE-KEY-MATERIAL', credentialId: 'CREDENTIAL-ID', userHandle: 'USER-HANDLE' }
		const { view } = renderDetail(itemMeta(), { login: 'alice' }, undefined, false, undefined, { ok: true, passkeys: [extra] })
		await screen.findByRole('heading', { name: 'Passkeys' })
		expect(view.container.innerHTML).not.toMatch(/PRIVATE-KEY-MATERIAL|CREDENTIAL-ID|USER-HANDLE/)
	})

	it('has the popup look again when the vault locked meanwhile', async () => {
		const sent = fakeBackground({ decrypted: { i1: { login: 'alice' } }, replies: { 'item.passkeys': { ok: false, error: 'locked' } } })
		const refreshState = vi.fn()
		render(
			<ShellContext.Provider value={{ ...DEFAULT_SHELL, refreshState, footer }}>
				<ItemDetail item={itemMeta()} type={types[0]} folders={folders} webAppUrl="https://cloud.example.org/index.php/apps/keepiq/" />
			</ShellContext.Provider>,
		)
		await vi.waitFor(() => expect(refreshState).toHaveBeenCalled())
		expect(sentOf(sent, 'item.passkeys')).toHaveLength(mounts())
	})

	it.each([['note'], ['card'], ['totp']])('never asks for a %s item', async (name) => {
		const { sent } = renderDetail(itemMeta({ typeId: `t-${name}`, hasLogin: false, url: null }), { key: 'x' })
		await vi.waitFor(() => expect(sentOf(sent, 'item.decrypt')).toHaveLength(mounts()))
		expect(sentOf(sent, 'item.passkeys')).toHaveLength(0)
	})

	it('never asks for a blocked login', () => {
		const { sent } = renderDetail(itemMeta({ blocked: true, hasLogin: false }))
		expect(sentOf(sent, 'item.passkeys')).toHaveLength(0)
	})
})

describe('blocked item', () => {
	it('shows the reason and the web app, and never asks to decrypt', () => {
		const { sent } = renderDetail(itemMeta({ blocked: true, hasLogin: false, blockedReason: 'suite_revoked', migrationError: 'Key migration failed' }))
		expect(screen.getByText(/Its encryption key was revoked/)).toBeTruthy()
		expect(screen.getByText(/Key migration failed/)).toBeTruthy()
		expect(screen.getByRole('link', { name: 'Open the Keepiq web app' })).toBeTruthy()
		expect(screen.queryByRole('heading', { name: 'Login credentials' })).toBeNull()
		expect(sentKinds(sent)).not.toContain('item.decrypt')
	})

	it('says it is blocked when the cached row has no reason', () => {
		renderDetail(itemMeta({ blocked: true, hasLogin: false }))
		expect(screen.getByText(/This item is blocked\./)).toBeTruthy()
		expect(screen.getByRole('link', { name: 'Open the Keepiq web app' })).toBeTruthy()
	})

	it('offers no edit and says why, while Delete stays', () => {
		renderDetail(itemMeta({ blocked: true, hasLogin: false }))
		const edit = within(footer).getByRole('button', { name: 'Edit' })
		expect(edit.getAttribute('aria-disabled')).toBe('true')
		expect(edit.title).toBe('This item is blocked.')
		expect(within(footer).getByRole('button', { name: 'Delete' }).getAttribute('aria-disabled')).toBeNull()
	})
})

describe('use-only copy', () => {
	it('asks for the login only and shows no value, reveal or copy beyond it', async () => {
		const { sent, view } = renderDetail(itemMeta({ useOnly: true }), { login: 'bob', key: 'hunter2', additionalFields: JSON.stringify({ PIN: '1234' }) })
		const credentials = await screen.findByRole('heading', { name: 'Login credentials' }).then((h) => h.closest('section')!)
		expect(sent).toHaveBeenCalledWith({ kind: 'item.decrypt', ids: ['i1'], fields: ['login', 'totp'], passive: false })
		expect(within(credentials).getByText('bob')).toBeTruthy()
		expect(within(credentials).getByText("Its owner doesn't let you view or copy this.")).toBeTruthy()
		expect(within(credentials).queryByText('Password')).toBeNull()
		expect(screen.queryAllByRole('button', { name: /^Show / })).toEqual([])
		expect(screen.queryAllByRole('button', { name: /^Copy / }).map((b) => b.getAttribute('aria-label'))).toEqual(['Copy username', 'Copy website'])
		expect(screen.queryByRole('heading', { name: 'Additional fields' })).toBeNull()
		expect(view.container.innerHTML).not.toMatch(/hunter2|1234/)
	})

	it('shows no code or payload, whatever its type', async () => {
		for (const typeId of ['t-totp', 't-card', 't-note']) {
			renderDetail(itemMeta({ typeId, hasLogin: false, useOnly: true }), { key: 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ' })
			expect(await screen.findByText("Its owner doesn't let you view or copy this.")).toBeTruthy()
			expect(document.querySelector('.totp')).toBeNull()
			expect(document.body.innerHTML).not.toContain('GEZDGNBVGY3TQOJQ')
			cleanup()
		}
	})

	it('shows a use-only login’s code, as Keepiq allows, and never its seed', async () => {
		const { view } = renderDetail(itemMeta({ useOnly: true }), { login: 'bob', totp: 'JBSWY3DPEHPK3PXP' })
		await vi.waitFor(() => expect(within(section('Login credentials')).getByText(/^\d{3} \d{3}$/)).toBeTruthy())
		expect(view.container.innerHTML).not.toContain('JBSWY3DPEHPK3PXP')
	})

	it('says so when the background refuses a copy that became use-only', async () => {
		renderDetail(itemMeta(), undefined, 'use_only')
		expect((await screen.findByRole('alert')).textContent).toBe("Its owner doesn't let you view or copy this.")
	})
})

describe('metadata and actions', () => {
	it('shows created, updated and expires', () => {
		renderDetail(itemMeta({ expiresAt: '2027-01-01T00:00:00Z' }))
		const history = section('Item history')
		expect(within(history).getByText('Created')).toBeTruthy()
		expect(within(history).getByText(new Date('2026-01-05T10:00:00Z').toLocaleString())).toBeTruthy()
		expect(within(history).getByText(new Date('2026-03-02T10:00:00Z').toLocaleString())).toBeTruthy()
		expect(within(history).getByText('Expires')).toBeTruthy()
	})

	it('has Edit, Delete, Clone and Move in the footer', async () => {
		const item = itemMeta()
		const { items } = renderDetail(item)
		const user = userEvent.setup()
		await user.click(within(footer).getByRole('button', { name: 'Edit' }))
		expect(items.edit).toHaveBeenCalledWith('i1')
		await user.click(within(footer).getByRole('button', { name: 'Delete' }))
		expect(items.remove).toHaveBeenCalledWith(item)
		await user.click(within(footer).getByRole('button', { name: 'More, GitHub' }))
		await user.click(screen.getByRole('menuitem', { name: 'Clone' }))
		expect(items.clone).toHaveBeenCalledWith('i1')
		await user.click(within(footer).getByRole('button', { name: 'More, GitHub' }))
		await user.click(screen.getByRole('menuitem', { name: 'Move to folder' }))
		expect(items.move).toHaveBeenCalledWith(item)
		await user.click(within(footer).getByRole('button', { name: 'More, GitHub' }))
		await user.click(screen.getByRole('menuitem', { name: 'Send' }))
		expect(items.send).toHaveBeenCalledWith(item)
	})

	it('holds back Send on a share whose access ends, and says why', async () => {
		const { items } = renderDetail(itemMeta({ accessExpiresAt: '2026-12-01T12:00:00Z' }))
		const user = userEvent.setup()
		await user.click(within(footer).getByRole('button', { name: 'More, GitHub' }))
		const send = screen.getByRole('menuitem', { name: 'Send' })
		expect(send.title).toBe(`Your access ends ${new Date('2026-12-01T12:00:00Z').toLocaleDateString('en')}, so it cannot be sent`)
		await user.click(send)
		expect(items.send).not.toHaveBeenCalled()
	})

	it('holds back Send while offline, and says why', async () => {
		const { items } = renderDetail(itemMeta(), undefined, undefined, true)
		const user = userEvent.setup()
		await user.click(within(footer).getByRole('button', { name: 'More, GitHub' }))
		const send = screen.getByRole('menuitem', { name: 'Send' })
		expect(send.title).toBe('Sends need a connection to your Keepiq server')
		await user.click(send)
		expect(items.send).not.toHaveBeenCalled()
	})

	it.each([
		['en', 'Edit', 'More, GitHub', 'Delete'],
		['nl', 'Bewerken', 'Meer, GitHub', 'Verwijderen'],
	] as const)('in %s, puts Edit first and Delete last, as a named icon button', (locale, edit, more, remove) => {
		setLocale(locale)
		renderDetail(itemMeta())
		const buttons = within(footer).getAllByRole('button')
		expect(buttons.map((b) => b.getAttribute('aria-label') ?? b.textContent)).toEqual([edit, more, remove])
		expect(buttons[0]!.className).toBe('btn btn--primary')
		const trash = within(footer).getByRole('button', { name: remove })
		expect(trash).toBe(buttons.at(-1))
		expect(trash.className).toBe('icon-btn icon-btn--danger')
		expect(trash.title).toBe(remove)
		expect(trash.textContent).toBe('')
		expect(trash.querySelector('svg')).toBeTruthy()
	})

	it('holds back the writes while offline, and says why', async () => {
		const { items } = renderDetail(itemMeta(), undefined, undefined, true)
		const user = userEvent.setup()
		// The icon button keeps its name; the reason takes its tooltip.
		const remove = within(footer).getByRole('button', { name: 'Delete' })
		expect(remove.getAttribute('aria-disabled')).toBe('true')
		expect(remove.title).toBe('You are offline. Changes need a connection to Keepiq.')
		await user.click(remove)
		expect(items.remove).not.toHaveBeenCalled()
		await user.click(within(footer).getByRole('button', { name: 'More, GitHub' }))
		for (const name of ['Clone', 'Move to folder']) expect(screen.getByRole('menuitem', { name }).getAttribute('aria-disabled')).toBe('true')
		// Edit reads the item first, which tells whether the server is back.
		expect(within(footer).getByRole('button', { name: 'Edit' }).getAttribute('aria-disabled')).toBeNull()
	})

	it('offers no change to a use-only copy', async () => {
		const { items } = renderDetail(itemMeta({ useOnly: true }), { login: 'bob' })
		expect(await screen.findByText("Its owner doesn't let you view or copy this.")).toBeTruthy()
		const edit = within(footer).getByRole('button', { name: 'Edit' })
		expect(edit.title).toBe('Shared with you for signing in only')
		const user = userEvent.setup()
		await user.click(edit)
		expect(items.edit).not.toHaveBeenCalled()
		await user.click(within(footer).getByRole('button', { name: 'More, GitHub' }))
		for (const name of ['Clone', 'Move to folder']) expect(screen.getByRole('menuitem', { name }).title).toBe('Shared with you for signing in only')
	})

	it('lets a read-only copy only be moved, and an expiring one not be cloned', async () => {
		renderDetail(itemMeta({ readOnly: true }))
		expect(within(footer).getByRole('button', { name: 'Edit' }).title).toBe('Shared from another organisation, so it can only be moved')
		const user = userEvent.setup()
		await user.click(within(footer).getByRole('button', { name: 'More, GitHub' }))
		expect(screen.getByRole('menuitem', { name: 'Move to folder' }).getAttribute('aria-disabled')).toBeNull()
		cleanup()
		renderDetail(itemMeta({ accessExpiresAt: '2026-12-01T00:00:00Z' }))
		expect(within(footer).getByRole('button', { name: 'Edit' }).getAttribute('aria-disabled')).toBeNull()
		await user.click(within(footer).getByRole('button', { name: 'More, GitHub' }))
		expect(screen.getByRole('menuitem', { name: 'Clone' }).title).toMatch(/^Your access ends .*2026, so it cannot be cloned$/)
	})

	it.each([
		['en', 'Shared with you to view only. Ask its owner for edit rights to change it.'],
		['nl', 'Met je gedeeld om alleen te bekijken. Vraag de eigenaar om bewerkrechten om het te wijzigen.'],
	] as const)('in %s, offers no edit of a view-only copy and says why, while Clone and Move stay', async (locale, reason) => {
		setLocale(locale)
		const { sent, items } = renderDetail(itemMeta(), undefined, undefined, false, { ok: true, value: { editable: false } })
		const edit = within(footer).getByRole('button', { name: locale === 'en' ? 'Edit' : 'Bewerken' })
		await vi.waitFor(() => expect(edit.getAttribute('aria-disabled')).toBe('true'))
		expect(sentOf(sent, 'item.editable')).toEqual(Array(mounts()).fill({ kind: 'item.editable', accountId: 'a1', id: 'i1' }))
		expect(edit.title).toBe(reason)
		const user = userEvent.setup()
		await user.click(edit)
		expect(items.edit).not.toHaveBeenCalled()
		await user.click(within(footer).getByRole('button', { name: locale === 'en' ? 'More, GitHub' : 'Meer, GitHub' }))
		for (const menuitem of screen.getAllByRole('menuitem')) expect(menuitem.getAttribute('aria-disabled')).toBeNull()
	})

	it.each([
		['before the answer arrives', () => new Promise(() => {})],
		['when the request fails', { ok: false, error: { code: 'server_error' } }],
		['when the background does not answer', () => undefined],
	])('keeps Edit available %s', async (_, editable) => {
		const { sent, items } = renderDetail(itemMeta(), undefined, undefined, false, editable)
		await vi.waitFor(() => expect(sentKinds(sent)).toContain('item.editable'))
		await new Promise((resolve) => setTimeout(resolve, 0))
		const edit = within(footer).getByRole('button', { name: 'Edit' })
		expect(edit.getAttribute('aria-disabled')).toBeNull()
		await userEvent.setup().click(edit)
		expect(items.edit).toHaveBeenCalledWith('i1')
	})

	it.each([
		['a use-only', { useOnly: true }],
		['a read-only', { readOnly: true }],
	])('does not ask whether %s copy is editable', async (_, restriction) => {
		const { sent } = renderDetail(itemMeta(restriction), { login: 'bob' }, undefined, false, { ok: true, value: { editable: false } })
		await vi.waitFor(() => expect(sentKinds(sent)).toContain('item.decrypt'))
		expect(sentKinds(sent)).not.toContain('item.editable')
	})

	it('cannot clone a passkey', async () => {
		renderDetail(itemMeta({ typeId: 't-passkey' }))
		await userEvent.setup().click(within(footer).getByRole('button', { name: 'More, GitHub' }))
		expect(screen.getByRole('menuitem', { name: 'Clone' }).title).toBe('Passkeys cannot be cloned')
	})

	it('returns to the background state when the vault locked meanwhile', async () => {
		const { refreshState } = renderDetail(itemMeta(), undefined, 'locked')
		await vi.waitFor(() => expect(refreshState).toHaveBeenCalled())
		expect(screen.getByRole('alert').textContent).toBe('Could not decrypt this item')
	})
})

describe('Fill', () => {
	const tab = { id: 7, windowId: 1, url: 'https://github.com/login', host: 'github.com' }

	function renderFillable(fillTab: typeof tab | undefined, fillReply: unknown = { filled: 'both', code: false }) {
		const sent = fakeBackground({ replies: { 'fill.request': fillReply } })
		const toast = vi.fn()
		render(
			<ShellContext.Provider value={{ ...DEFAULT_SHELL, footer, toast }}>
				<ItemDetail item={itemMeta()} type={types[0]} folders={folders} webAppUrl="https://cloud.example.org/index.php/apps/keepiq/" fillTab={fillTab} />
			</ShellContext.Provider>,
		)
		return { sent, toast }
	}

	it('fills the tab the item matches, after Edit, and closes the popup', async () => {
		const close = vi.spyOn(window, 'close').mockImplementation(() => {})
		const { sent } = renderFillable(tab)
		const buttons = within(footer).getAllByRole('button')
		expect(buttons.map((b) => b.getAttribute('aria-label') ?? b.textContent)).toEqual(['Edit', 'Fill', 'More, GitHub', 'Delete'])
		await userEvent.setup().click(within(footer).getByRole('button', { name: 'Fill' }))
		expect(sentOf(sent, 'fill.request')).toEqual([{ kind: 'fill.request', itemId: 'i1', tabId: 7 }])
		await vi.waitFor(() => expect(close).toHaveBeenCalled())
	})

	// A browser moves focus off a button that becomes disabled, to `<body>`, which the dialog would then return to.
	it('keeps Fill enabled while the fill is in flight', async () => {
		vi.spyOn(window, 'close').mockImplementation(() => {})
		let answer: (reply: unknown) => void = () => {}
		renderFillable(tab, () => new Promise((resolve) => (answer = resolve)))
		const fill = within(footer).getByRole('button', { name: 'Fill' }) as HTMLButtonElement
		await userEvent.setup().click(fill)
		expect(fill.disabled).toBe(false)
		expect(fill.getAttribute('aria-busy')).not.toBe('true')
		answer({ filled: 'none', code: false })
	})

	it('returns focus to Fill when the insecure question is cancelled', async () => {
		renderFillable(tab, { filled: 'none', code: false, needsInsecureConfirm: true })
		const fill = within(footer).getByRole('button', { name: 'Fill' })
		expect(fill.className).toBe('btn btn--secondary')
		const user = userEvent.setup()
		await user.click(fill)
		await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Cancel' }))
		expect(screen.queryByRole('dialog')).toBeNull()
		expect(document.activeElement).toBe(fill)
	})

	it('is not offered when the item does not match the tab', () => {
		renderFillable(undefined)
		expect(within(footer).queryByRole('button', { name: 'Fill' })).toBeNull()
	})

	it('stays open and says so when nothing could be filled', async () => {
		const close = vi.spyOn(window, 'close').mockImplementation(() => {})
		const { toast } = renderFillable(tab, { filled: 'none', code: false })
		await userEvent.setup().click(within(footer).getByRole('button', { name: 'Fill' }))
		await vi.waitFor(() => expect(toast).toHaveBeenCalledWith('Unable to autofill on this page. Copy and paste instead.'))
		expect(close).not.toHaveBeenCalled()
	})

	it('closes after a second-step page took only the code', async () => {
		const close = vi.spyOn(window, 'close').mockImplementation(() => {})
		const { toast } = renderFillable(tab, { filled: 'none', code: true })
		await userEvent.setup().click(within(footer).getByRole('button', { name: 'Fill' }))
		await vi.waitFor(() => expect(close).toHaveBeenCalled())
		expect(toast).not.toHaveBeenCalled()
	})

	it('asks before filling an insecure page', async () => {
		const close = vi.spyOn(window, 'close').mockImplementation(() => {})
		const { sent } = renderFillable(tab, { filled: 'none', code: false, needsInsecureConfirm: true })
		await userEvent.setup().click(within(footer).getByRole('button', { name: 'Fill' }))
		expect(await screen.findByRole('dialog', { name: 'Do you still wish to fill this login?' })).toBeTruthy()
		expect(sentOf(sent, 'fill.request')).toHaveLength(1)
		expect(close).not.toHaveBeenCalled()
	})
})
