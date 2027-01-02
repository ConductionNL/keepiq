import type { AccountSummary, NoticeCode } from '@/src/messages'
import { errorText, noticeText } from '../errors'
import { Banner, ErrorBanner } from './ErrorBanner'

/** What the unlock screen says before anything is typed: a Keepiq server that is too old, and the background's notice. */
export function UnlockNotices({ account, notice }: { account: AccountSummary; notice: NoticeCode | null }) {
	return (
		<>
			{account.serverOutdated && <ErrorBanner>{errorText('keepiq_outdated', account.host)}</ErrorBanner>}
			{notice && <Banner tone="warning" role="status">{noticeText(notice)}</Banner>}
		</>
	)
}
