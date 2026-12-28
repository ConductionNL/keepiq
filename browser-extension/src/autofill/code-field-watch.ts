/**
 * Tells the background when a one-time-code field shows up on a page that is already loaded (spec
 * `extension-totp-autofill`, "One-time code fill on the step after the login"): a single-page app swaps the code
 * step in without a navigation, so `tabs.onUpdated` never reports it. The message carries nothing: the background
 * takes tab, frame and URL from the sender and decides, from its own pending intent, whether any code is computed.
 */
import { findCodeGroups } from './fields'
import { composedAncestors } from './visibility'

/** Mutations of one burst are looked at once. */
export const WATCH_DEBOUNCE_MS = 150

/** This element, as an ancestor or the field itself, hides what it holds. */
const hides = (element: Element, own: boolean): boolean => {
	if (element.hasAttribute('hidden')) return true
	const style = getComputedStyle(element)
	return style.display === 'none' || (own && style.visibility === 'hidden')
}

/** The field takes up room on the page: no ancestor hides it, and its own style does not. */
const isShown = (field: Element): boolean => ![...composedAncestors(field)].some((element) => hides(element, element === field))

/** A visible code group is on the page now. */
const codeFieldShown = (): boolean => findCodeGroups(document).some((group) => group.some(isShown))

export interface CodeFieldWatch {
	stop(): void
}

/** Calls `onAppeared` each time the page goes from no visible code field to one; a field already there is not reported. */
export function watchCodeField(onAppeared: () => void): CodeFieldWatch {
	let shown = codeFieldShown()
	let timer: ReturnType<typeof setTimeout> | undefined
	const look = () => {
		timer = undefined
		const now = codeFieldShown()
		if (now && !shown) onAppeared()
		shown = now
	}
	const observer = new MutationObserver(() => {
		timer ??= setTimeout(look, WATCH_DEBOUNCE_MS)
	})
	observer.observe(document, { childList: true, subtree: true, attributes: true, attributeFilter: ['hidden', 'style', 'class', 'type', 'autocomplete', 'name', 'id'] })
	return {
		stop() {
			observer.disconnect()
			if (timer !== undefined) clearTimeout(timer)
		},
	}
}
