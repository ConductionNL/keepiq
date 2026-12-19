<template>
	<!-- The secret detail as a right-hand sidebar over the vault list
	     (Proton Pass / Passwork style). Mounted through
	     CnAppRoot's #sidebar slot — the NcContent level is the only place
	     NcAppSidebar slides in correctly (ADR-017). The open/closed state
	     lives in the route (src/utils/detailRoute.js); closing emits up so
	     the shell drops the `:id` segment. The `.secret-detail__*` classes
	     are a documented e2e contract shared with the old detail page.

	     Deliberately NO tabs (per review): everything the
	     old detail page showed scrolls in ONE pane, Proton-style — the
	     action row sits with the title in the header, the input data
	     renders as grouped rows (icon, muted label, prominent value), and
	     editing stays a dialog. -->
	<!-- `--own-close`: while the action row is up, the sidebar's native X
	     is hidden and closing lives in the "…" menu (per review) — the
	     row itself takes the corner. Loading and error states keep the
	     native X (the row is not rendered there), and Esc always closes. -->
	<NcAppSidebar
		class="secret-detail"
		:class="{ 'secret-detail--own-close': secret && !error }"
		data-testid="secret-detail-sidebar"
		:name="sidebarName"
		:subname="typeLabel"
		:loading="loading"
		:empty="Boolean(error)"
		@close="$emit('close')">
		<!-- Action row lives in the HEADER's description slot so it sits
		     with the title (Proton pattern): Edit keeps its label and opens
		     the edit DIALOG; Share is icon-only but keeps its accessible
		     name via ariaLabel + title (WCAG 4.1.2); Move + Delete fold
		     into a trailing "…" menu with a distinct accessible name so it
		     can never collide with the list page's "Actions" overflow menu
		     in role-based queries. -->
		<template #description>
			<!-- Proton's vault tag (2026-09-03, per Remko): the one place
			     you look at a single secret names the vault it lives in,
			     with the vault's own icon and color. -->
			<VaultIndicator
				v-if="secret && !error && vault"
				class="secret-detail__vault"
				variant="tag"
				:vault="vault"
				data-testid="secret-detail-vault" />
			<div
				v-if="secret && !error && offlineReadOnly"
				class="secret-detail__offline-note"
				data-testid="secret-detail-offline-note">
				<template v-if="offlineEditable">
					{{
						t(
							'keepiq',
							'Offline. Edits, moves and deletes stay on this device and sync when you are back online. Sharing and attachments need a connection.',
						)
					}}
				</template>
				<template v-else>
					{{
						t(
							'keepiq',
							'Read-only while offline. Reconnect to edit, move, share, or delete.',
						)
					}}
				</template>
			</div>
			<p
				v-if="secret && !error && secret.pendingSync"
				class="secret-detail__pending"
				data-testid="secret-detail-pending">
				{{ t('keepiq', 'Not synced yet') }}
			</p>
			<!-- Rendered offline too (write actions hidden then): with the
			     native X hidden, the "…" menu is the pointer path to Close. -->
			<div v-if="secret && !error" class="secret-detail__actions">
				<NcButton
					v-if="
						(!offlineReadOnly || offlineEditable)
						&& !useOnly
						&& !federatedReadOnly
						&& !viewOnlyCopy
					"
					variant="primary"
					data-testid="secret-detail-edit"
					@click="openEdit">
					<template #icon>
						<Pencil :size="20" />
					</template>
					{{ t('keepiq', 'Edit') }}
				</NcButton>
				<!-- The holder's star (vault-favourites-tags-and-last-used). -->
				<NcButton
					v-if="!offlineReadOnly && secret"
					variant="tertiary"
					:pressed="isFavourite"
					:ariaLabel="
						isFavourite
							? t('keepiq', 'Remove from favourites')
							: t('keepiq', 'Add to favourites')
					"
					:title="
						isFavourite
							? t('keepiq', 'Remove from favourites')
							: t('keepiq', 'Add to favourites')
					"
					data-testid="secret-detail-star"
					@click="toggleFavourite">
					<template #icon>
						<Star v-if="isFavourite" :size="20" />
						<StarOutline v-else :size="20" />
					</template>
				</NcButton>
				<NcButton
					v-if="!useOnly && !federatedReadOnly"
					variant="secondary"
					:disabled="offlineReadOnly"
					:ariaLabel="t('keepiq', 'Share')"
					:title="
						offlineReadOnly
							? t('keepiq', 'Sharing needs a connection')
							: t('keepiq', 'Share')
					"
					data-testid="secret-detail-share"
					@click="openShare">
					<template #icon>
						<ShareVariant :size="20" />
					</template>
				</NcButton>
				<NcActions
					:ariaLabel="t('keepiq', 'Secret actions')"
					:forceMenu="true"
					data-testid="secret-detail-more">
					<!-- A read-only copy from another organisation may still be
					     filed in a folder and deleted (sharing-federated-recipients
					     3.5 and 4.4); deleting it declines the share. -->
					<template v-if="!offlineReadOnly || offlineEditable">
						<NcActionButton
							:closeAfterClick="true"
							data-testid="secret-detail-move"
							@click="openMove">
							<template #icon>
								<FolderMove :size="20" />
							</template>
							{{ t('keepiq', 'Move') }}
						</NcActionButton>
						<!-- vault-item-clone-preview-and-print: a prefilled create of a
						     new secret; never for a passkey item or a use-only copy. -->
						<NcActionButton
							v-if="canClone"
							:closeAfterClick="true"
							data-testid="secret-detail-clone"
							@click="openClone">
							<template #icon>
								<ContentDuplicate :size="20" />
							</template>
							{{ t('keepiq', 'Clone') }}
						</NcActionButton>
						<NcActionButton
							v-if="!offlineReadOnly && !federatedReadOnly"
							:closeAfterClick="true"
							data-testid="secret-detail-archive"
							@click="toggleArchive">
							<template #icon>
								<ArchiveArrowUpOutline
									v-if="isArchived"
									:size="20" />
								<ArchiveOutline v-else :size="20" />
							</template>
							{{
								isArchived
									? t('keepiq', 'Unarchive')
									: t('keepiq', 'Archive')
							}}
						</NcActionButton>
						<NcActionButton
							:closeAfterClick="true"
							data-testid="secret-detail-delete"
							@click="openDelete">
							<template #icon>
								<Delete :size="20" />
							</template>
							{{ t('keepiq', 'Delete secret') }}
						</NcActionButton>
						<NcActionSeparator />
					</template>
					<!-- vault-item-clone-preview-and-print D3: a login the user may
					     reveal; works offline too, as it reads only the decrypted
					     detail. Both ask for the master password first. -->
					<template v-if="canPrintOrShowQr">
						<NcActionButton
							:closeAfterClick="true"
							data-testid="secret-detail-print"
							@click="openPrint">
							<template #icon>
								<Printer :size="20" />
							</template>
							{{ t('keepiq', 'Print') }}
						</NcActionButton>
						<NcActionButton
							:closeAfterClick="true"
							data-testid="secret-detail-qr"
							@click="openQr">
							<template #icon>
								<Qrcode :size="20" />
							</template>
							{{ t('keepiq', 'Show as QR code') }}
						</NcActionButton>
						<NcActionSeparator />
					</template>
					<NcActionButton
						:closeAfterClick="true"
						data-testid="secret-detail-close"
						@click="$emit('close')">
						<template #icon>
							<Close :size="20" />
						</template>
						{{ t('keepiq', 'Close') }}
					</NcActionButton>
				</NcActions>
			</div>
		</template>

		<NcEmptyContent
			v-if="error"
			:name="t('keepiq', 'Cannot open secret')"
			:description="error">
			<template #icon>
				<Lock />
			</template>
		</NcEmptyContent>

		<!-- A privileged login outside an approved window: the detail panel
		     offers to ask the owner for access (capability-requirements-from-
		     the-matrix 3.1). -->
		<div
			v-if="error && privilegedRefused"
			class="secret-detail__box"
			data-testid="secret-detail-privileged-refused">
			<PrivilegedAccessPanel :secretId="secretId" />
		</div>

		<div v-if="!error && secret" class="secret-detail__card">
			<!-- Use-only copy (sharing-use-only-and-expiring-shares D3): the
			     value is never shown or copied here, only filled by the
			     extension. -->
			<NcNoteCard
				v-if="useOnly"
				type="info"
				data-testid="secret-detail-use-only">
				{{
					t(
						'keepiq',
						'You can sign in with this login through the Keepiq browser extension. Its owner chose not to let you view or copy it.',
					)
				}}
			</NcNoteCard>
			<!-- A copy from another organisation (sharing-federated-recipients
			     task 3.4): readable, never changed or passed on. -->
			<NcNoteCard
				v-if="federatedReadOnly"
				type="info"
				data-testid="secret-detail-federated">
				{{
					t(
						'keepiq',
						'{sender} shared this from another organisation. You can read it, but not change or share it.',
						{ sender: secret.federatedSource || t('keepiq', 'Someone') },
					)
				}}
			</NcNoteCard>
			<!-- A copy without a write grade: its holder files, stars and
			     archives it, but its value changes only through a writer.
			     A use-only copy has its own note above. -->
			<NcNoteCard
				v-if="viewOnlyCopy && !useOnly"
				type="info"
				data-testid="secret-detail-view-only">
				{{
					t(
						'keepiq',
						'Shared with you to view only. Ask its owner for edit rights to change it.',
					)
				}}
			</NcNoteCard>
			<p
				v-if="accessEndsOn"
				class="secret-detail__team-badge"
				data-testid="secret-detail-access-ends">
				{{
					t('keepiq', 'Your access ends on {date}', { date: accessEndsOn })
				}}
			</p>
			<!-- Write-grade badge (folder-permission-grades §4.3): the
			     member knows an edit propagates to the whole team. -->
			<p
				v-if="teamWritable"
				class="secret-detail__team-badge"
				data-testid="team-writable-badge">
				{{ t('keepiq', 'Editable: changes sync to the whole team') }}
			</p>

			<!--
			  Placed above the value, not below it: the point is that the
			  user reads this BEFORE they copy the password and carry on as
			  if it were still good. Not dismissible — it clears when the
			  value is actually replaced, which is what clears the flag
			  server-side.
			-->
			<NcNoteCard
				v-if="secret.possiblyCompromisedAt"
				type="error"
				data-testid="secret-detail-possibly-compromised">
				<p>
					{{
						t(
							'keepiq',
							'This value was in the vault when the encryption key was declared compromised, so it must be assumed exposed.',
						)
					}}
				</p>
				<p v-if="!(secret.totp || secret.passkeys)">
					{{
						t(
							'keepiq',
							'Change it at its source, then save the new value here. Saving a new value clears this warning.',
						)
					}}
				</p>
				<p v-else>
					{{
						t(
							'keepiq',
							'This login also holds a one-time code or passkeys, which were exposed too. Replace each of them, and remove the old passkeys instead of only adding new ones. The warning clears once all of them are replaced.',
						)
					}}
				</p>
			</NcNoteCard>

			<!-- Input data (Proton-style grouped rows): the credential
			     fields share one box, each row = icon + muted label +
			     prominent value with its copy/reveal affordance. A parsed
			     identity renders its own SECTIONS below instead, so the box
			     is suppressed when it would be empty. -->
			<div
				v-if="!isIdentity || !identityPayload || secret.login"
				class="secret-detail__box">
				<div v-if="secret.login" class="secret-detail__row">
					<span class="secret-detail__row-icon">
						<Account :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<span class="secret-detail__row-label">{{
							loginLabel
						}}</span>
						<div class="secret-detail__row-value">
							{{ secret.login }}
						</div>
					</div>
					<span class="secret-detail__row-trailing">
						<CopyButton
							:guard="revealGuard"
							:value="secret.login"
							:label="t('keepiq', 'Copy login')" />
					</span>
				</div>

				<!-- The raw key renders ONLY for scalar types: for card /
				     identity / passkey / totp the decrypted key IS the
				     structured payload their own rows below present — Proton
				     shows no raw blob either. PasswordField labels itself, so
				     no row label (it doubled the word before). -->
				<div v-if="showKeyRow" class="secret-detail__row">
					<span class="secret-detail__row-icon">
						<NoteTextOutline v-if="isNote" :size="20" />
						<KeyVariant v-else :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<div class="secret-detail__row-value">
							<PasswordField
								:key="secretLoadToken"
								:label="keyLabel"
								:useOnly="useOnly"
								:multiline="valueField?.kind === 'multiline'"
								:alwaysShown="valueShownAtOnce"
								:guard="revealGuard"
								:resolve="resolveKey" />
						</div>
					</div>
				</div>

				<!-- The type's own fields, such as a certificate's private key
				     or a database's host, sit with the value they belong to.
				     They are stored in the additional fields, but only the
				     members a person added show under "Additional fields". -->
				<template v-if="!useOnly">
					<div
						v-for="member in typeMembers"
						:key="member.field.label"
						class="secret-detail__row"
						data-testid="secret-detail-type-field">
						<span class="secret-detail__row-icon">
							<KeyVariant v-if="member.masked" :size="20" />
							<FormatListBulleted v-else :size="20" />
						</span>
						<div class="secret-detail__row-main">
							<!-- A public multi-line field, such as an SSH public
							     key, keeps its lines but is not masked. -->
							<div
								v-if="member.masked || member.field.public"
								class="secret-detail__row-value">
								<PasswordField
									:key="`${secretLoadToken}-${member.field.label}`"
									:label="member.label"
									:multiline="member.field.kind === 'multiline'"
									:alwaysShown="member.field.public === true"
									:guard="revealGuard"
									:resolve="memberResolver(member.value)" />
							</div>
							<template v-else>
								<span class="secret-detail__row-label">{{
									member.label
								}}</span>
								<div class="secret-detail__row-value">
									{{ member.value }}
								</div>
							</template>
						</div>
					</div>
				</template>

				<div
					v-if="isTotp"
					class="secret-detail__row secret-detail__row--block">
					<span class="secret-detail__row-icon">
						<ClockOutline :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<span class="secret-detail__row-label">{{
							t('keepiq', 'One-time code')
						}}</span>
						<div class="secret-detail__row-value">
							<TotpDisplay
								:seed="secret.key || ''"
								:guard="revealGuard"
								data-testid="secret-detail-totp" />
						</div>
					</div>
				</div>

				<div
					v-if="isPasskey && !useOnly"
					class="secret-detail__row secret-detail__row--block">
					<span class="secret-detail__row-icon">
						<Fingerprint :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<span class="secret-detail__row-label">{{
							t('keepiq', 'Passkey')
						}}</span>
						<div class="secret-detail__row-value">
							<PasskeyDisplay
								:credentialJson="secret.key || ''"
								data-testid="secret-detail-passkey" />
						</div>
					</div>
				</div>

				<!-- Payment card as first-class rows (card-identity-items §4,
				     Proton layout): each field its own row — icon, muted
				     label, value; number/CVV/PIN masked with an eye toggle
				     and copy at the row end. Absent fields render no row. -->
				<template v-if="isCard && cardPayload && !useOnly">
					<div
						v-if="cardPayload.cardholder"
						class="secret-detail__row"
						data-testid="secret-detail-card">
						<span class="secret-detail__row-icon">
							<Account :size="20" />
						</span>
						<div class="secret-detail__row-main">
							<span class="secret-detail__row-label">{{
								t('keepiq', 'Cardholder')
							}}</span>
							<div class="secret-detail__row-value">
								{{ cardPayload.cardholder }}
							</div>
						</div>
					</div>

					<div v-if="cardPayload.number" class="secret-detail__row">
						<span class="secret-detail__row-icon">
							<CreditCardOutline :size="20" />
						</span>
						<div class="secret-detail__row-main">
							<span class="secret-detail__row-label">{{
								cardNumberLabel
							}}</span>
							<div
								class="secret-detail__row-value secret-detail__row-value--mono"
								data-testid="card-number-value">
								{{
									cardRevealed.number
										? cardNumberFormatted
										: cardNumberMasked
								}}
							</div>
						</div>
						<span class="secret-detail__row-trailing">
							<NcButton
								variant="tertiary"
								:ariaLabel="
									cardRevealed.number
										? t('keepiq', 'Hide')
										: t('keepiq', 'Show')
								"
								:title="
									cardRevealed.number
										? t('keepiq', 'Hide')
										: t('keepiq', 'Show')
								"
								data-testid="card-reveal-number"
								@click="toggleCardField('number')">
								<template #icon>
									<EyeOffOutline
										v-if="cardRevealed.number"
										:size="20" />
									<EyeOutline v-else :size="20" />
								</template>
							</NcButton>
							<CopyButton
								:guard="revealGuard"
								:value="cardPayload.number"
								:label="t('keepiq', 'Copy number')" />
						</span>
					</div>

					<div v-if="cardPayload.expiry" class="secret-detail__row">
						<span class="secret-detail__row-icon">
							<CalendarMonthOutline :size="20" />
						</span>
						<div class="secret-detail__row-main">
							<span class="secret-detail__row-label">{{
								t('keepiq', 'Expiry')
							}}</span>
							<div class="secret-detail__row-value">
								{{ cardPayload.expiry }}
							</div>
						</div>
					</div>

					<div v-if="cardPayload.cvv" class="secret-detail__row">
						<span class="secret-detail__row-icon">
							<ShieldOutline :size="20" />
						</span>
						<div class="secret-detail__row-main">
							<span class="secret-detail__row-label">{{
								t('keepiq', 'CVV')
							}}</span>
							<div
								class="secret-detail__row-value secret-detail__row-value--mono"
								data-testid="card-cvv-value">
								{{ cardRevealed.cvv ? cardPayload.cvv : '•••' }}
							</div>
						</div>
						<span class="secret-detail__row-trailing">
							<NcButton
								variant="tertiary"
								:ariaLabel="
									cardRevealed.cvv
										? t('keepiq', 'Hide')
										: t('keepiq', 'Show')
								"
								:title="
									cardRevealed.cvv
										? t('keepiq', 'Hide')
										: t('keepiq', 'Show')
								"
								data-testid="card-reveal-cvv"
								@click="toggleCardField('cvv')">
								<template #icon>
									<EyeOffOutline
										v-if="cardRevealed.cvv"
										:size="20" />
									<EyeOutline v-else :size="20" />
								</template>
							</NcButton>
							<CopyButton
								:guard="revealGuard"
								:value="cardPayload.cvv"
								:label="t('keepiq', 'Copy CVV')" />
						</span>
					</div>

					<div v-if="cardPayload.pin" class="secret-detail__row">
						<span class="secret-detail__row-icon">
							<Dialpad :size="20" />
						</span>
						<div class="secret-detail__row-main">
							<span class="secret-detail__row-label">{{
								t('keepiq', 'PIN')
							}}</span>
							<div
								class="secret-detail__row-value secret-detail__row-value--mono"
								data-testid="card-pin-value">
								{{ cardRevealed.pin ? cardPayload.pin : '••••' }}
							</div>
						</div>
						<span class="secret-detail__row-trailing">
							<NcButton
								variant="tertiary"
								:ariaLabel="
									cardRevealed.pin
										? t('keepiq', 'Hide')
										: t('keepiq', 'Show')
								"
								:title="
									cardRevealed.pin
										? t('keepiq', 'Hide')
										: t('keepiq', 'Show')
								"
								data-testid="card-reveal-pin"
								@click="toggleCardField('pin')">
								<template #icon>
									<EyeOffOutline
										v-if="cardRevealed.pin"
										:size="20" />
									<EyeOutline v-else :size="20" />
								</template>
							</NcButton>
							<CopyButton
								:guard="revealGuard"
								:value="cardPayload.pin"
								:label="t('keepiq', 'Copy PIN')" />
						</span>
					</div>
				</template>
			</div>

			<!-- Identity as Proton-style SECTIONS (card-identity-items §4):
			     plain headings outside the boxes, icon-less label-over-value
			     rows, the BSN masked with a trailing eye + copy. Absent
			     fields render no row; empty sections render no box. -->
			<template v-if="isIdentity && identityPayload && !useOnly">
				<template
					v-if="
						identityFullName
						|| identityPayload.email
						|| identityPayload.phone
					">
					<h3 class="secret-detail__section-heading">
						{{ t('keepiq', 'Personal details') }}
					</h3>
					<div
						class="secret-detail__box"
						data-testid="secret-detail-identity">
						<div v-if="identityFullName" class="secret-detail__row">
							<div class="secret-detail__row-main">
								<span class="secret-detail__row-label">{{
									t('keepiq', 'Name')
								}}</span>
								<div
									class="secret-detail__row-value"
									data-testid="identity-name">
									{{ identityFullName }}
								</div>
							</div>
						</div>
						<div v-if="identityPayload.email" class="secret-detail__row">
							<div class="secret-detail__row-main">
								<span class="secret-detail__row-label">{{
									t('keepiq', 'Email')
								}}</span>
								<div class="secret-detail__row-value">
									{{ identityPayload.email }}
								</div>
							</div>
						</div>
						<div v-if="identityPayload.phone" class="secret-detail__row">
							<div class="secret-detail__row-main">
								<span class="secret-detail__row-label">{{
									t('keepiq', 'Phone')
								}}</span>
								<div class="secret-detail__row-value">
									{{ identityPayload.phone }}
								</div>
							</div>
						</div>
					</div>
				</template>

				<template v-if="identityPayload.address">
					<h3 class="secret-detail__section-heading">
						{{ t('keepiq', 'Address details') }}
					</h3>
					<div class="secret-detail__box">
						<div class="secret-detail__row">
							<div class="secret-detail__row-main">
								<span class="secret-detail__row-label">{{
									t('keepiq', 'Address')
								}}</span>
								<div class="secret-detail__row-value">
									{{ identityPayload.address }}
								</div>
							</div>
						</div>
					</div>
				</template>

				<template v-if="identityPayload.bsn">
					<h3 class="secret-detail__section-heading">
						{{ t('keepiq', 'Contact details') }}
					</h3>
					<div class="secret-detail__box">
						<div class="secret-detail__row">
							<div class="secret-detail__row-main">
								<span class="secret-detail__row-label">{{
									t('keepiq', 'BSN')
								}}</span>
								<div
									class="secret-detail__row-value secret-detail__row-value--mono"
									data-testid="identity-bsn-value">
									{{
										bsnRevealed
											? identityPayload.bsn
											: '•••••••••'
									}}
								</div>
							</div>
							<span class="secret-detail__row-trailing">
								<NcButton
									variant="tertiary"
									:ariaLabel="
										bsnRevealed
											? t('keepiq', 'Hide')
											: t('keepiq', 'Show')
									"
									:title="
										bsnRevealed
											? t('keepiq', 'Hide')
											: t('keepiq', 'Show')
									"
									data-testid="identity-reveal-bsn"
									@click="toggleBsn">
									<template #icon>
										<EyeOffOutline
											v-if="bsnRevealed"
											:size="20" />
										<EyeOutline v-else :size="20" />
									</template>
								</NcButton>
								<CopyButton
									:guard="revealGuard"
									:value="identityPayload.bsn"
									:label="t('keepiq', 'Copy BSN')" />
							</span>
						</div>
					</div>
				</template>
			</template>

			<div v-if="secret.url" class="secret-detail__box">
				<img
					v-if="previewSrc"
					:src="previewSrc"
					:alt="t('keepiq', 'Preview of {site}', { site: secret.url })"
					class="secret-detail__preview"
					referrerpolicy="no-referrer"
					loading="lazy"
					data-testid="secret-detail-preview" />
				<div class="secret-detail__row secret-detail__row--block">
					<span class="secret-detail__row-icon">
						<Web :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<span class="secret-detail__row-label">{{
							t('keepiq', 'URL')
						}}</span>
						<div class="secret-detail__row-value">
							<!-- Only a web or mail address is a link: another
							     scheme, such as javascript:, shows as text. -->
							<a
								v-if="urlHref"
								:href="urlHref"
								target="_blank"
								rel="noopener noreferrer">
								{{ secret.url }}
							</a>
							<span v-else>{{ secret.url }}</span>
						</div>
						<a
							v-if="changePasswordHref"
							:href="changePasswordHref"
							target="_blank"
							rel="noopener noreferrer"
							class="secret-detail__change-password"
							data-testid="secret-detail-change-password">
							{{ t('keepiq', 'Change password') }}
						</a>
					</div>
				</div>
				<div
					v-if="extraUrls.length > 0"
					class="secret-detail__row secret-detail__row--block"
					data-testid="secret-detail-extra-urls">
					<span class="secret-detail__row-icon">
						<Web :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<span class="secret-detail__row-label">{{
							t('keepiq', 'More website addresses')
						}}</span>
						<ul class="secret-detail__row-value secret-detail__url-list">
							<li v-for="extra in extraUrls" :key="extra.url">
								<a
									v-if="extra.href"
									:href="extra.href"
									target="_blank"
									rel="noopener noreferrer">
									{{ extra.url }}
								</a>
								<span v-else>{{ extra.url }}</span>
							</li>
						</ul>
					</div>
				</div>
			</div>

			<!-- The secret's own one-time code and passkeys, in a box of their
			     own so they show whatever the type (an identity hides the
			     box above). The seed and the private keys are never
			     rendered, so these rows show on a use-only copy too: its
			     holder may use the code. -->
			<div
				v-if="fieldTotp || fieldPasskeyCount > 0"
				class="secret-detail__box">
				<div
					v-if="fieldTotp"
					class="secret-detail__row secret-detail__row--block">
					<span class="secret-detail__row-icon">
						<ClockOutline :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<span class="secret-detail__row-label">{{
							t('keepiq', 'One-time code')
						}}</span>
						<div class="secret-detail__row-value">
							<TotpDisplay
								:seed="fieldTotp"
								:guard="revealGuard"
								data-testid="secret-detail-login-totp" />
						</div>
					</div>
				</div>

				<div
					v-if="fieldPasskeyCount > 0"
					class="secret-detail__row secret-detail__row--block">
					<span class="secret-detail__row-icon">
						<Fingerprint :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<span class="secret-detail__row-label">{{
							t('keepiq', 'Passkeys')
						}}</span>
						<div class="secret-detail__row-value">
							<PasskeyList
								ref="passkeyList"
								:passkeysJson="fieldPasskeysJson"
								:canDelete="canChangeValue"
								:busy="passkeySaving"
								data-testid="secret-detail-login-passkeys"
								@delete="onDeletePasskey" />
						</div>
					</div>
				</div>
			</div>

			<!-- The SSH key's public half and its derived fingerprint, from
			     the encrypted additional fields (vault-ssh-key-item). The
			     private key is the key row above. -->
			<div
				v-if="sshPublicKey && !useOnly"
				class="secret-detail__box"
				data-testid="secret-detail-ssh">
				<div class="secret-detail__row">
					<span class="secret-detail__row-icon">
						<KeyVariant :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<span class="secret-detail__row-label">{{
							t('keepiq', 'Public key')
						}}</span>
						<div
							class="secret-detail__row-value secret-detail__row-value--mono"
							data-testid="secret-detail-ssh-public-key">
							{{ sshPublicKey }}
						</div>
					</div>
					<span class="secret-detail__row-trailing">
						<CopyButton
							:guard="revealGuard"
							:value="sshPublicKey"
							:label="t('keepiq', 'Copy public key')"
							data-testid="secret-detail-ssh-copy-public-key" />
					</span>
				</div>
				<div v-if="sshFingerprint" class="secret-detail__row">
					<span class="secret-detail__row-icon">
						<Fingerprint :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<span class="secret-detail__row-label">{{
							t('keepiq', 'Fingerprint')
						}}</span>
						<div
							class="secret-detail__row-value secret-detail__row-value--mono"
							data-testid="secret-detail-ssh-fingerprint">
							{{ sshFingerprint }}
						</div>
					</div>
					<span class="secret-detail__row-trailing">
						<CopyButton
							:guard="revealGuard"
							:value="sshFingerprint"
							:label="t('keepiq', 'Copy fingerprint')" />
					</span>
				</div>
			</div>

			<div v-if="ownMembers.length > 0 && !useOnly" class="secret-detail__box">
				<div class="secret-detail__row secret-detail__row--block">
					<span class="secret-detail__row-icon">
						<FormatListBulleted :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<span class="secret-detail__row-label">{{
							t('keepiq', 'Additional fields')
						}}</span>
						<div class="secret-detail__row-value">
							<dl class="secret-detail__extra">
								<div
									v-for="member in ownMembers"
									:key="`${secretLoadToken}-${member.name}`"
									class="secret-detail__extra-item">
									<dt>
										{{ member.name }}
									</dt>
									<dd>
										<SchemaValueView
											:value="member.value"
											:schema="member.schema"
											:label="member.name"
											:guard="revealGuard" />
									</dd>
								</div>
							</dl>
						</div>
					</div>
				</div>
			</div>

			<!-- Attachments stay VISIBLE (never behind a disclosure): every
			     researched manager shows attached files inline whenever they
			     exist — see SIDEBAR-UX-RESEARCH.md. Proton's position: after
			     the field boxes, before the metadata box. -->
			<div class="secret-detail__box">
				<div class="secret-detail__row">
					<span class="secret-detail__row-icon">
						<Paperclip :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<span class="secret-detail__row-label">{{
							t('keepiq', 'Attachments')
						}}</span>
						<div class="secret-detail__row-value">
							<AttachmentPanel
								:secretId="secretId"
								:canManage="isOwner && !offlineReadOnly" />
						</div>
					</div>
				</div>
			</div>

			<!-- Metadata (Proton's "last modified / created" block). Only
			     rows the payload actually carries render. -->
			<div
				v-if="updatedDate || createdDate"
				class="secret-detail__box secret-detail__box--meta">
				<div v-if="updatedDate" class="secret-detail__row">
					<span class="secret-detail__row-icon">
						<Pencil :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<span class="secret-detail__row-label">{{
							t('keepiq', 'Last modified')
						}}</span>
						<div class="secret-detail__row-value">
							<NcDateTime :timestamp="updatedDate" />
						</div>
					</div>
				</div>
				<div v-if="createdDate" class="secret-detail__row">
					<span class="secret-detail__row-icon">
						<Flash :size="20" />
					</span>
					<div class="secret-detail__row-main">
						<span class="secret-detail__row-label">{{
							t('keepiq', 'Created')
						}}</span>
						<div class="secret-detail__row-value">
							<NcDateTime :timestamp="createdDate" />
						</div>
					</div>
				</div>
			</div>

			<!-- Everything below the input data folds away (per review):
			     most users only need the fields above, Proton-style. Native
			     <details> keeps the disclosure keyboard- and SR-accessible
			     for free; content stays in the DOM (vitest .exists() and
			     deep links into panels keep working), it is just hidden
			     until opened. -->
			<details class="secret-detail__accordion">
				<summary
					class="secret-detail__accordion-summary"
					data-testid="secret-detail-more-info">
					<ChevronDown
						:size="20"
						class="secret-detail__accordion-chevron" />
					{{ t('keepiq', 'More information') }}
				</summary>

				<!-- Information only in here (per review + research):
				     sharing state, requests, activity — never files or
				     actions. -->
				<!--
			  Sharing — §12.6 integration. Renders the RecipientList,
			  ShareRequestForm (recipient role), and DelegationManager
			  stand-alone primitives the §12.x build cycle shipped.
			  Visibility derives from the current user's role on the source,
			  from the write-context (managesSharing):
			    - owner            → ShareList + DelegationManager;
			    - delegate         → ShareList (of the source), no delegating;
			    - recipient        → ShareRequestForm (request that the
			                          owner share with a third party);
			    - unknown          → a note with a retry (none offline);
			    - no source        → a note without a retry.
			-->
				<!-- The same grouped rows as "Advanced": one box, each part an
				     icon + muted label with its content beneath. -->
				<div
					v-if="canSeeSharing || isOwner"
					class="secret-detail__box secret-detail__more">
					<section
						v-if="canSeeSharing"
						class="secret-detail__row secret-detail__row--block"
						data-testid="secret-detail-sharing">
						<span class="secret-detail__row-icon">
							<ShareVariant :size="20" />
						</span>
						<div class="secret-detail__row-main">
							<!-- Takes focus when a retry removes Try again. -->
							<h3
								ref="sharingHeading"
								class="secret-detail__row-label"
								tabindex="-1"
								data-testid="secret-detail-sharing-heading">
								{{ t('keepiq', 'Sharing') }}
							</h3>
							<div class="secret-detail__row-value">
								<!-- The role or source is unknown: say so, never guess; ask again when that can help. -->
								<div
									v-if="sharingUnavailable"
									ref="sharingNote"
									class="secret-detail__sharing-unavailable">
									<!-- Re-inserted on every retry, so even a repeated
									     outcome is announced. -->
									<p
										role="status"
										data-testid="secret-detail-sharing-unavailable">
										<span :key="writeContextAttempt">{{
											sharingUnavailableText
										}}</span>
									</p>
									<!-- aria-disabled, not disabled: a disabled button
									     loses focus while the retry runs. -->
									<NcButton
										v-if="sharingRetryable"
										variant="tertiary"
										:aria-disabled="writeContextRetrying"
										data-testid="secret-detail-sharing-retry"
										@click="retryWriteContext">
										{{ t('keepiq', 'Try again') }}
									</NcButton>
								</div>

								<!-- A delegate's copy lists the source's shares. -->
								<ShareList
									v-if="managesSharing === true"
									:secretId="sharingSourceId"
									:canRevoke="true"
									data-testid="secret-detail-share-list" />

								<GroupShareList
									v-if="managesSharing === true"
									:secretId="secretId"
									:sourceSecretId="sharingSourceId"
									data-testid="secret-detail-group-share-list" />

								<!-- "Delen": what became of each link share (keepiq-share-sender). -->
								<NcButton
									v-if="
										managesSharing === true && !offlineReadOnly
									"
									variant="secondary"
									data-testid="secret-detail-share-link"
									@click="openShareLink">
									{{ t('keepiq', 'Share via link with a client') }}
								</NcButton>
								<LinkShareStatusPanel
									v-if="managesSharing === true"
									ref="linkShareStatus"
									:secretId="secretId"
									data-testid="secret-detail-link-share-status" />

								<!-- Only the source's owner delegates. -->
								<DelegationManager
									v-if="
										managesSharing === true
										&& sharingSourceId === secretId
									"
									:secretId="secretId"
									:canReclaim="true"
									data-testid="secret-detail-delegation-manager"
									@reclaimed="onReclaimed" />

								<!--
								  A recipient asks the owner to share the secret
								  with someone else (user-sharing, share request).
								  The form opens from this button; without it the
								  form was mounted closed and nobody could reach it.
								-->
								<template
									v-if="
										managesSharing === false && sharingSourceId
									">
									<NcButton
										v-if="!shareRequestOpen"
										data-testid="secret-detail-share-request-open"
										@click="openShareRequest">
										{{
											t('keepiq', 'Ask the owner to share it')
										}}
									</NcButton>
									<p
										v-if="
											shareRequestSentTo && !shareRequestOpen
										"
										class="secret-detail__share-request-sent"
										data-testid="secret-detail-share-request-sent">
										{{
											t(
												'keepiq',
												'Request sent. The owner decides whether {user} gets the secret.',
												{ user: shareRequestSentTo },
											)
										}}
									</p>
									<ShareRequestForm
										:open="shareRequestOpen"
										:secretId="sharingSourceId"
										data-testid="secret-detail-share-request"
										@submitted="onShareRequestSent"
										@close="shareRequestOpen = false" />
								</template>

								<!--
							  Vault-admin takeover (user-sharing spec.md § Ownership
							  Delegation). Only offered to a vault admin looking at
							  somebody else's secret, usually through their own copy, so
							  it names the source — the owner has ShareList and
							  DelegationManager above instead. The server re-checks group
							  membership AND that the admin already holds a share, so this
							  condition decides what to SHOW, never what is allowed.
							-->
								<AdminHandoverPanel
									v-if="
										managesSharing === false && sharingSourceId
									"
									:secretId="sharingSourceId"
									data-testid="secret-detail-admin-handover" />
							</div>
						</div>
					</section>

					<!--
			  Requests section — implement-secret-requests §8.4. Owners see
			  a paginated list of pending/fulfilled/locked SecretRequests +
			  a "Request fill-in" button that opens SecretRequestCreateDialog
			  for write-without-read filling.
			-->
					<section
						v-if="isOwner"
						class="secret-detail__row secret-detail__row--block"
						data-testid="secret-detail-requests">
						<span class="secret-detail__row-icon">
							<MessageQuestionOutline :size="20" />
						</span>
						<div class="secret-detail__row-main">
							<h3 class="secret-detail__row-label">
								{{ t('keepiq', 'Requests') }}
							</h3>
							<div class="secret-detail__row-value">
								<!-- Not for a payment card, identity, authenticator key or
								     passkey: asking someone for those through a fill link is
								     what fraud looks like, and the server refuses it. Their
								     request history still shows. -->
								<div
									v-if="
										!viewOnlyCopy
										&& isRequestableTypeName(typeName)
									"
									class="secret-detail__requests-actions">
									<!-- This action always targets THIS Secret, so the label
								     says which of the two things it does. Asking for a
								     credential you do not have yet starts from the vault,
								     not from inside a Secret. -->
									<NcButton
										variant="secondary"
										data-testid="secret-detail-request-create"
										@click="openRequestCreate">
										{{
											secretHasValue
												? t('keepiq', 'Ask for new values')
												: t(
														'keepiq',
														'Ask someone to fill this in',
													)
										}}
									</NcButton>
								</div>

								<SecretRequestList
									:secretId="secretId"
									data-testid="secret-detail-request-list" />

								<SecretRequestCreateDialog
									v-if="requestDialogOpen"
									:open="requestDialogOpen"
									:secret="secret"
									:isReRequest="secretHasValue"
									data-testid="secret-detail-request-dialog"
									@update:open="requestDialogOpen = $event"
									@created="onRequestCreated" />
							</div>
						</div>
					</section>

					<!--
				  Activity — add-secret-audit-trail §5.2. The audit trail
				  for this secret, owner-scoped, newest first. The row labels
				  it, so the tab drops its own heading.
				-->
					<section
						v-if="isOwner"
						class="secret-detail__row secret-detail__row--block">
						<span class="secret-detail__row-icon">
							<TimelineClockOutline :size="20" />
						</span>
						<div class="secret-detail__row-main">
							<h3 class="secret-detail__row-label">
								{{ t('keepiq', 'Activity') }}
							</h3>
							<div class="secret-detail__row-value">
								<SecretActivityTab
									:secretId="secretId"
									:hideHeading="true"
									data-testid="secret-detail-activity" />
							</div>
						</div>
					</section>
				</div>
			</details>

			<details v-if="isOwner" class="secret-detail__accordion">
				<summary
					class="secret-detail__accordion-summary"
					data-testid="secret-detail-advanced">
					<ChevronDown
						:size="20"
						class="secret-detail__accordion-chevron" />
					{{ t('keepiq', 'Advanced') }}
				</summary>

				<div class="secret-detail__box">
					<div class="secret-detail__row secret-detail__row--block">
						<span class="secret-detail__row-icon">
							<History :size="20" />
						</span>
						<div class="secret-detail__row-main">
							<span class="secret-detail__row-label">{{
								t('keepiq', 'Version history')
							}}</span>
							<div class="secret-detail__row-value">
								<VersionHistoryPanel
									v-if="!useOnly"
									:secretId="secretId"
									:canManage="managesVersions"
									@restored="load" />
							</div>
						</div>
					</div>

					<div class="secret-detail__row secret-detail__row--block">
						<span class="secret-detail__row-icon">
							<Autorenew :size="20" />
						</span>
						<div class="secret-detail__row-main">
							<span class="secret-detail__row-label">{{
								t('keepiq', 'Rotation & expiry')
							}}</span>
							<div class="secret-detail__row-value">
								<RotationPanel
									:secretId="secretId"
									:canManage="isOwner" />
							</div>
						</div>
					</div>

					<div class="secret-detail__row secret-detail__row--block">
						<span class="secret-detail__row-icon">
							<BeehiveOutline :size="20" />
						</span>
						<div class="secret-detail__row-main">
							<span class="secret-detail__row-label">{{
								t('keepiq', 'Honey tripwire')
							}}</span>
							<div class="secret-detail__row-value">
								<HoneyPanel :secretId="secretId" />
							</div>
						</div>
					</div>

					<div class="secret-detail__row secret-detail__row--block">
						<span class="secret-detail__row-icon">
							<ShieldOutline :size="20" />
						</span>
						<div class="secret-detail__row-main">
							<span class="secret-detail__row-label">{{
								t('keepiq', 'Privileged access')
							}}</span>
							<div class="secret-detail__row-value">
								<PrivilegedAccessPanel :secretId="secretId" />
							</div>
						</div>
					</div>
				</div>
			</details>
		</div>
	</NcAppSidebar>
</template>

<script>
import { showError } from '@nextcloud/dialogs'
import {
	NcActionButton,
	NcActions,
	NcActionSeparator,
	NcAppSidebar,
	NcButton,
	NcDateTime,
	NcEmptyContent,
	NcNoteCard,
} from '@nextcloud/vue'
import Account from 'vue-material-design-icons/Account.vue'
import ArchiveArrowUpOutline from 'vue-material-design-icons/ArchiveArrowUpOutline.vue'
import ArchiveOutline from 'vue-material-design-icons/ArchiveOutline.vue'
import Autorenew from 'vue-material-design-icons/Autorenew.vue'
import BeehiveOutline from 'vue-material-design-icons/BeehiveOutline.vue'
import CalendarMonthOutline from 'vue-material-design-icons/CalendarMonthOutline.vue'
import ChevronDown from 'vue-material-design-icons/ChevronDown.vue'
import ClockOutline from 'vue-material-design-icons/ClockOutline.vue'
import Close from 'vue-material-design-icons/Close.vue'
import ContentDuplicate from 'vue-material-design-icons/ContentDuplicate.vue'
import CreditCardOutline from 'vue-material-design-icons/CreditCardOutline.vue'
import Delete from 'vue-material-design-icons/Delete.vue'
import Dialpad from 'vue-material-design-icons/Dialpad.vue'
import EyeOffOutline from 'vue-material-design-icons/EyeOffOutline.vue'
import EyeOutline from 'vue-material-design-icons/EyeOutline.vue'
import Fingerprint from 'vue-material-design-icons/Fingerprint.vue'
import Flash from 'vue-material-design-icons/Flash.vue'
import FolderMove from 'vue-material-design-icons/FolderMove.vue'
import FormatListBulleted from 'vue-material-design-icons/FormatListBulleted.vue'
import History from 'vue-material-design-icons/History.vue'
import KeyVariant from 'vue-material-design-icons/KeyVariant.vue'
import Lock from 'vue-material-design-icons/Lock.vue'
import MessageQuestionOutline from 'vue-material-design-icons/MessageQuestionOutline.vue'
import NoteTextOutline from 'vue-material-design-icons/NoteTextOutline.vue'
import Paperclip from 'vue-material-design-icons/Paperclip.vue'
import Pencil from 'vue-material-design-icons/Pencil.vue'
import Printer from 'vue-material-design-icons/Printer.vue'
import Qrcode from 'vue-material-design-icons/Qrcode.vue'
import ShareVariant from 'vue-material-design-icons/ShareVariant.vue'
import ShieldOutline from 'vue-material-design-icons/ShieldOutline.vue'
import Star from 'vue-material-design-icons/Star.vue'
import StarOutline from 'vue-material-design-icons/StarOutline.vue'
import TimelineClockOutline from 'vue-material-design-icons/TimelineClockOutline.vue'
import Web from 'vue-material-design-icons/Web.vue'
import SecretRequestCreateDialog from '../dialogs/SecretRequestCreateDialog.vue'
import AttachmentPanel from './AttachmentPanel.vue'
import CopyButton from './CopyButton.vue'
import HoneyPanel from './HoneyPanel.vue'
import PasskeyDisplay from './PasskeyDisplay.vue'
import PasskeyList from './PasskeyList.vue'
import PasswordField from './PasswordField.vue'
import PrivilegedAccessPanel from './PrivilegedAccessPanel.vue'
import RotationPanel from './RotationPanel.vue'
import SchemaValueView from './SchemaValueView.vue'
import SecretActivityTab from './SecretActivityTab.vue'
import SecretRequestList from './secretRequest/SecretRequestList.vue'
import AdminHandoverPanel from './share/AdminHandoverPanel.vue'
import DelegationManager from './share/DelegationManager.vue'
import GroupShareList from './share/GroupShareList.vue'
import LinkShareStatusPanel from './share/LinkShareStatusPanel.vue'
import ShareList from './share/ShareList.vue'
import ShareRequestForm from './share/ShareRequestForm.vue'
import TotpDisplay from './TotpDisplay.vue'
import VaultIndicator from './VaultIndicator.vue'
import VersionHistoryPanel from './VersionHistoryPanel.vue'
import {
	cardBrandInfo,
	formatCardNumber,
	maskCardNumber,
	parsePayload,
} from '../cardIdentity/cardIdentity.js'
import { needsReprompt, useReprompt } from '../composables/useReprompt.js'
import { passkeyEntries } from '../passkey/loginPasskeys.js'
import { pausedPartnersText, shareSaveErrorText } from '../services/shareSave.js'
import {
	SSH_FINGERPRINT_MEMBER,
	SSH_KEY_TYPE_NAME,
	SSH_PUBLIC_KEY_MEMBER,
} from '../ssh/sshKey.js'
import { useAttachmentStore } from '../store/modules/attachment.js'
import { useFolderStore } from '../store/modules/folder.js'
import { useOfflineStore } from '../store/modules/offline.js'
import { useSecretStore } from '../store/modules/secret.js'
import { useSecretTypeStore } from '../store/modules/secretType.js'
import { extraUrlLinks } from '../utils/additionalUrls.js'
import {
	holdsPrivateKey,
	loginLabelOf,
	typeFieldsOf,
	valueFieldOf,
} from '../utils/builtinTypeFields.js'
import { isViewOnlyCopy } from '../utils/copyGrade.js'
import {
	fieldsOf,
	fieldValueOf,
	isHiddenSchema,
	schemasOf,
} from '../utils/fieldSchema.js'
import { isRefusal, refusalCode } from '../utils/refusal.js'
import { linkHref } from '../utils/safeLink.js'
import { isRequestableTypeName, secretTypeLabel } from '../utils/secretTypes.js'
import { isUseOnly } from '../utils/shareRestriction.js'
import {
	changePasswordUrl,
	previewImageUrl,
	previewTemplate,
} from '../utils/siteImages.js'
import { valueFieldsSupported } from '../utils/valueFields.js'
import { rootVaultOf } from '../utils/vaultList.js'

/**
 * The secret detail sidebar. Encrypted fields are
 * decrypted client-side on load (login + additionalFields) while the key
 * stays masked until revealed — the on-demand decryption semantics are
 * unchanged from the old full-page detail this replaces.
 */
export default {
	name: 'SecretDetailSidebar',

	components: {
		NcActionButton,
		NcActions,
		NcActionSeparator,
		NcAppSidebar,
		NcButton,
		NcDateTime,
		NcEmptyContent,
		NcNoteCard,
		Account,
		ArchiveArrowUpOutline,
		ArchiveOutline,
		Autorenew,
		BeehiveOutline,
		CalendarMonthOutline,
		ChevronDown,
		ClockOutline,
		Close,
		Dialpad,
		EyeOffOutline,
		EyeOutline,
		ShieldOutline,
		CreditCardOutline,
		Delete,
		Fingerprint,
		Flash,
		ContentDuplicate,
		Printer,
		Qrcode,
		FolderMove,
		FormatListBulleted,
		History,
		KeyVariant,
		Lock,
		MessageQuestionOutline,
		NoteTextOutline,
		Paperclip,
		Pencil,
		ShareVariant,
		Star,
		StarOutline,
		TimelineClockOutline,
		Web,
		AdminHandoverPanel,
		AttachmentPanel,
		CopyButton,
		DelegationManager,
		HoneyPanel,
		PrivilegedAccessPanel,
		PasskeyDisplay,
		PasskeyList,
		PasswordField,
		RotationPanel,
		SchemaValueView,
		SecretActivityTab,
		SecretRequestCreateDialog,
		SecretRequestList,
		GroupShareList,
		LinkShareStatusPanel,
		ShareList,
		ShareRequestForm,
		TotpDisplay,
		VaultIndicator,
		VersionHistoryPanel,
	},

	inject: {
		/**
		 * Open a registry-registered modal. Provided by CnAppRoot; defaults to a
		 * no-op so the component still mounts in isolation.
		 */
		cnOpenModal: { default: () => () => {} },
	},

	props: {
		/** The id of the secret to show. Route-driven (detailRoute.js). */
		secretId: {
			type: String,
			required: true,
		},
	},

	emits: ['close'],

	data() {
		return {
			secret: null,
			loading: true,
			error: '',
			requestDialogOpen: false,
			/** The share-request form is open (a recipient's copy). */
			shareRequestOpen: false,
			/** Whom the last share request from this view asked for. */
			shareRequestSentTo: '',
			// The server refused this copy of a privileged login outside an
			// approved window (capability-requirements-from-the-matrix 3.1).
			privilegedRefused: false,
			teamWritable: false,
			/** A copy without a write grade: no edit, restore or new request. */
			viewOnlyCopy: false,
			/** The write-context read with the secret on show, or null. */
			writeContext: null,
			/** Why the write-context could not be read: the server's message, or that a retry failed too. */
			writeContextFailure: '',
			/** The secret a write-context retry is reading, or null. */
			writeContextRetryOf: null,
			/** Counts the retries that answered, to re-announce the note. */
			writeContextAttempt: 0,
			/** A passkey delete is being saved. */
			passkeySaving: false,
			/** Per-field reveal state for the card rows (masked by default). */
			cardRevealed: { number: false, cvv: false, pin: false },
			/** Reveal state for the identity's BSN row (masked by default). */
			bsnRevealed: false,
			/**
			 * Bumped by every successful `load()`, and bound to
			 * `<PasswordField :key>` so the field remounts whenever the
			 * loaded secret changes.
			 *
			 * PasswordField decrypts lazily and then CACHES the plaintext
			 * for its own lifetime (`plain` is only resolved while it is
			 * still `null`), and it keeps `revealed` across that lifetime
			 * too. That was harmless while the detail was a full page which
			 * remounted per secret. This sidebar deliberately does NOT
			 * remount — the `secretId` watcher above swaps the secret in
			 * place — so without a key the cache outlives the secret it
			 * belongs to, in two ways that both matter for a vault:
			 *
			 *   • Edit the open secret: `load()` refreshes `this.secret`,
			 *     the field keeps showing the OLD plaintext.
			 *   • Click another row while revealed: the panel shows secret
			 *     B's name with secret A's plaintext, and Copy copies A's.
			 *
			 * Remounting resets `plain` and `revealed` together, so a
			 * changed secret is re-masked until the user asks for it again.
			 */
			secretLoadToken: 0,
		}
	},

	computed: {
		/**
		 * The master password re-prompt every reveal path of this item awaits,
		 * or null when the holder did not flag it (crypto-item-reprompt D2).
		 *
		 * @return {Function|null}
		 * @spec openspec/changes/archive/2026-11-17-crypto-item-reprompt/tasks.md#task-2.2
		 */
		revealGuard() {
			return needsReprompt(this.secret) ? useReprompt(() => this.secret) : null
		},

		/**
		 * The login's extra website addresses, each with a link only when it
		 * is a web address, so a typed `javascript:` never becomes one.
		 *
		 * @return {Array<{url: string, href: string|null}>}
		 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
		 */
		extraUrls() {
			return extraUrlLinks(this.secret?.additionalUrls)
		},

		/**
		 * The site preview image, only when an admin set a preview service:
		 * with no template nothing is requested.
		 *
		 * @return {string|null}
		 * @spec openspec/specs/website-addresses/spec.md#requirement-site-icons-and-previews-are-opt-in-per-instance
		 */
		previewSrc() {
			return previewImageUrl(previewTemplate(), this.secret?.url)
		},

		/**
		 * The site's change-password page, null without a web address.
		 *
		 * @return {string|null}
		 * @spec openspec/specs/website-addresses/spec.md#requirement-open-the-sites-change-password-page
		 */
		changePasswordHref() {
			return changePasswordUrl(this.secret?.url)
		},

		/**
		 * Whether the secret may be cloned: online, its value visible to the
		 * holder (not a use-only copy), and not a passkey item, whose
		 * credential is bound to one item.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/secret-item-actions/spec.md#requirement-clone-a-secret
		 */
		canClone() {
			return (
				Boolean(this.secret)
				&& !this.offlineReadOnly
				&& !this.useOnly
				&& !this.isPasskey
			)
		},

		/**
		 * Whether Print and Show as QR code are offered: a login with a
		 * password, on a copy the user may reveal (not use-only).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/secret-item-actions/spec.md#requirement-print-a-login-or-show-its-password-as-a-qr-code
		 */
		canPrintOrShowQr() {
			if (
				!this.secret
				|| this.useOnly
				|| typeof this.secret.key !== 'string'
				|| this.secret.key === ''
			) {
				return false
			}
			const type = useSecretTypeStore().typesById[this.secret.typeId]
			return Boolean(type) && type.name === 'login'
		},

		/**
		 * Whether the open secret is archived (vault-trash-and-archive).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-archiving-a-secret
		 */
		isArchived() {
			return Boolean(this.secret?.archivedAt)
		},

		/**
		 * Whether the holder starred this secret.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-favourite-items-per-holder
		 */
		isFavourite() {
			return this.secret?.favourite === true
		},

		/**
		 * The sidebar header name: the secret's name once loaded, a generic
		 * placeholder while loading/errored (NcAppSidebar requires a name).
		 *
		 * @return {string}
		 * @spec exclude Header-label fallback — no domain logic.
		 */
		sidebarName() {
			return this.secret?.name || t('keepiq', 'Secret')
		},

		/**
		 * The secret's type label for the header subline, empty while the
		 * type registry has no match.
		 *
		 * @return {string}
		 * @spec openspec/specs/secrets/spec.md#requirement-secret-types
		 */
		typeLabel() {
			if (!this.secret) {
				return ''
			}
			return secretTypeLabel(
				useSecretTypeStore().typesById[this.secret.typeId],
			)
		},

		/**
		 * The VAULT this secret ultimately lives under, for the header's
		 * vault tag (2026-09-03, per Remko — Proton's pattern: the rows in
		 * All secrets stay clean, and the one place you look at a single
		 * secret names its vault, with the vault's own icon and color).
		 * Null while nothing is loaded or the folder tree has no match.
		 *
		 * @return {object|null}
		 * @spec openspec/specs/secrets/spec.md#requirement-folder-management
		 */
		vault() {
			if (!this.secret) {
				return null
			}
			return rootVaultOf(useFolderStore().folders, this.secret.folderId)
		},

		/**
		 * When the secret was last modified, as a Date for NcDateTime — or
		 * null when the payload carries no timestamp (metadata row hidden).
		 *
		 * @return {Date|null}
		 * @spec exclude Payload-field normalization for display — no domain logic.
		 */
		updatedDate() {
			const value = this.secret?.updatedAt ?? this.secret?.updated_at
			return value ? new Date(value) : null
		},

		/**
		 * When the secret was created, as a Date for NcDateTime — or null
		 * when the payload carries no timestamp (metadata row hidden).
		 *
		 * @return {Date|null}
		 * @spec exclude Payload-field normalization for display — no domain logic.
		 */
		createdDate() {
			const value = this.secret?.createdAt ?? this.secret?.created_at
			return value ? new Date(value) : null
		},

		/**
		 * Whether this Secret already holds a value.
		 *
		 * Decides both the label and whether the request is a re-request: asking
		 * for values that exist overwrites them in place, which is exactly what a
		 * re-request is for. An empty placeholder awaiting its first fill is not
		 * an overwrite, so it must not be labelled or treated as one.
		 *
		 * @return {boolean} True when a value is present.
		 *
		 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
		 */
		secretHasValue() {
			return String(this.secret?.key || '') !== ''
		},

		/**
		 * Whether this is a use-only copy: no reveal, copy, edit, share or
		 * version reveal (sharing-use-only-and-expiring-shares D3).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/use-only-shares/spec.md#requirement-keepiqs-clients-never-reveal-a-use-only-value
		 */
		useOnly() {
			return isUseOnly(this.secret)
		},

		/**
		 * The day the holder's access to this copy ends, or '' for none.
		 *
		 * @return {string}
		 * @spec openspec/specs/expiring-shares/spec.md#requirement-shares-and-memberships-can-carry-an-end-date
		 */
		accessEndsOn() {
			const end = this.secret?.accessExpiresAt
			if (!end) {
				return ''
			}
			const date = new Date(end)
			return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString()
		},

		/**
		 * Whether this secret has at least one additional field to show.
		 *
		 * The count matters, not just the presence of an object. `{}` is truthy AND
		 * an object, so a guard testing only those two rendered the "Additional
		 * fields" heading with nothing beneath it. That state only became reachable
		 * when owners could edit members: removing the last one now sends an empty
		 * blob (deliberately, so "none" stays distinguishable from "not loaded"),
		 * and the spec says re-opening the secret must then show NO additional
		 * fields — not an empty section.
		 *
		 * Returns a real boolean rather than the last truthy operand, so callers and
		 * tests get `false` instead of `null` or `undefined`.
		 *
		 * @return {boolean} True when there is at least one member to render.
		 *
		 * @spec openspec/specs/secrets-write-ui/spec.md#requirement-edit-a-secret-from-the-ui
		 */
		hasAdditionalFields() {
			const blob = this.secret?.additionalFields

			return (
				blob !== null
				&& blob !== undefined
				&& typeof blob === 'object'
				&& Object.keys(fieldsOf(blob)).length > 0
			)
		},

		/**
		 * The fields of the secret's type that hold a value, in the type's
		 * order, each with its translated label.
		 *
		 * @return {Array<{field: object, label: string, value: string}>}
		 * @spec openspec/specs/builtin-type-fields/spec.md#requirement-the-detail-sidebar-shows-the-fields-of-the-type
		 */
		typeMembers() {
			if (!this.hasAdditionalFields) {
				return []
			}
			const fields = fieldsOf(this.secret.additionalFields)
			// A schema stored for a type's own field, written through the API
			// or a merge, can hide it too.
			const schemas = schemasOf(this.secret.additionalFields)
			const type = useSecretTypeStore().typesById[this.secret.typeId]
			return typeFieldsOf(type)
				.filter((field) => Object.hasOwn(fields, field.label))
				.map((field) => ({
					field,
					label: field.displayLabel ?? field.label,
					value: fields[field.label],
					masked:
						this.isMaskedField(field)
						|| isHiddenSchema(schemas[field.label]),
				}))
		},

		/**
		 * The members a person added themselves: every additional field the
		 * secret's type does not define, each with its schema.
		 *
		 * @return {Array<{name: string, value: string, schema: object}>}
		 * @spec openspec/specs/builtin-type-fields/spec.md#requirement-the-detail-sidebar-shows-the-fields-of-the-type
		 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-each-schema-has-its-own-input-and-display
		 */
		ownMembers() {
			if (!this.hasAdditionalFields) {
				return []
			}
			const typeNames = new Set(this.typeMembers.map((m) => m.field.label))
			// An SSH key's public key and fingerprint have their own rows.
			if (this.isSshKey) {
				typeNames.add(SSH_PUBLIC_KEY_MEMBER)
				typeNames.add(SSH_FINGERPRINT_MEMBER)
			}
			const schemas = schemasOf(this.secret.additionalFields)
			return Object.entries(fieldsOf(this.secret.additionalFields))
				.filter(([name]) => !typeNames.has(name))
				.map(([name, value]) => ({
					name,
					value:
						value === null || value === undefined ? '' : String(value),
					schema: schemas[name] ?? { type: 'string' },
				}))
		},

		/**
		 * Whether this secret is the `ssh_key` system type.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/vault-ssh-key-item/spec.md#requirement-ssh-key-item-form
		 */
		isSshKey() {
			const type = useSecretTypeStore().typesById[this.secret?.typeId]
			return Boolean(type) && type.name === SSH_KEY_TYPE_NAME
		},

		/**
		 * The SSH key's public key line from the encrypted blob, '' when none.
		 *
		 * @return {string}
		 * @spec openspec/specs/vault-ssh-key-item/spec.md#requirement-ssh-key-item-form
		 */
		sshPublicKey() {
			const blob = this.secret?.additionalFields
			return this.isSshKey && blob && typeof blob === 'object'
				? fieldValueOf(blob[SSH_PUBLIC_KEY_MEMBER])
				: ''
		},

		/**
		 * The SSH key's stored fingerprint, '' when none.
		 *
		 * @return {string}
		 * @spec openspec/specs/vault-ssh-key-item/spec.md#requirement-ssh-key-item-form
		 */
		sshFingerprint() {
			const blob = this.secret?.additionalFields
			return this.sshPublicKey !== ''
				? fieldValueOf(blob[SSH_FINGERPRINT_MEMBER])
				: ''
		},

		/**
		 * Whether this secret is the `note` system type — its decrypted
		 * `key` holds prose, so the row reads "Note" and carries the note
		 * glyph instead of the key glyph.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/secrets/spec.md#requirement-secret-types
		 */
		isNote() {
			if (!this.secret) {
				return false
			}
			const type = useSecretTypeStore().typesById[this.secret.typeId]
			return Boolean(type) && type.name === 'note'
		},

		/**
		 * Whether the raw key row renders: only for SCALAR key types. For
		 * card / identity / passkey / totp the decrypted key IS the
		 * structured payload their dedicated rows present — dumping the
		 * JSON blob above them reads as noise (and no researched manager
		 * shows one, see SIDEBAR-UX-RESEARCH.md).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/card-identity-items/spec.md#requirement-type-specific-presentation-and-masked-reveal
		 */
		showKeyRow() {
			// A use-only copy shows one masked row whatever its type: no
			// structured payload rows, which would reveal the value.
			if (this.useOnly) {
				return !this.isTotp
			}
			// A composite payload that fails to parse (legacy plain string)
			// falls back to the raw key row rather than showing nothing.
			if (this.isCard) {
				return !this.cardPayload
			}
			if (this.isIdentity) {
				return !this.identityPayload
			}
			return !this.isPasskey && !this.isTotp
		},

		/**
		 * The decrypted identity payload for the section rows, or null when
		 * this secret is not an identity (or the payload does not parse).
		 *
		 * @return {object|null}
		 * @spec openspec/specs/card-identity-items/spec.md#requirement-type-specific-presentation-and-masked-reveal
		 */
		identityPayload() {
			if (!this.isIdentity) {
				return null
			}
			return parsePayload(this.secret?.key || '')
		},

		/**
		 * The identity's display name: first + last name, whichever exist.
		 *
		 * @return {string}
		 * @spec openspec/specs/card-identity-items/spec.md#requirement-type-specific-presentation-and-masked-reveal
		 */
		identityFullName() {
			const p = this.identityPayload
			return [p?.firstName, p?.lastName].filter(Boolean).join(' ')
		},

		/**
		 * The revealed card number grouped as its brand prints it, regardless
		 * of how the number was typed in.
		 *
		 * @return {string}
		 * @spec openspec/specs/card-identity-items/spec.md#requirement-type-specific-presentation-and-masked-reveal
		 */
		cardNumberFormatted() {
			return formatCardNumber(this.cardPayload?.number || '')
		},

		/**
		 * The number row's label, with the brand derived from the number.
		 *
		 * @return {string}
		 * @spec openspec/specs/card-identity-items/spec.md#requirement-type-specific-presentation-and-masked-reveal
		 */
		cardNumberLabel() {
			const brand = cardBrandInfo(this.cardPayload?.number || '')
			return brand
				? this.t('keepiq', 'Number · {brand}', { brand: brand.label })
				: this.t('keepiq', 'Number')
		},

		/**
		 * The decrypted card payload for the per-field rows, or null when
		 * this secret is not a card (or the payload does not parse).
		 *
		 * @return {object|null}
		 * @spec openspec/specs/card-identity-items/spec.md#requirement-type-specific-presentation-and-masked-reveal
		 */
		cardPayload() {
			if (!this.isCard) {
				return null
			}
			return parsePayload(this.secret?.key || '')
		},

		/**
		 * The masked card number, Proton-style: first group and last four
		 * digits visible in the brand's grouping, fully dotted when too short.
		 *
		 * @return {string}
		 * @spec openspec/specs/card-identity-items/spec.md#requirement-type-specific-presentation-and-masked-reveal
		 */
		cardNumberMasked() {
			return maskCardNumber(this.cardPayload?.number || '')
		},

		/**
		 * The label for the decrypted key field: the type's own, such as
		 * "Note" or "Certificate", else "Key".
		 *
		 * @return {string}
		 * @spec openspec/specs/secrets/spec.md#requirement-secret-types
		 * @spec openspec/specs/secrets/spec.md#requirement-read-secret
		 * @spec openspec/specs/builtin-type-fields/spec.md#requirement-built-in-types-carry-their-own-fields
		 */
		keyLabel() {
			return this.valueField?.label ?? t('keepiq', 'Key')
		},

		/**
		 * The type's own value field, or null for the generic one.
		 *
		 * @return {{label: string, kind: string, public?: boolean}|null}
		 * @spec openspec/specs/builtin-type-fields/spec.md#requirement-the-detail-sidebar-shows-the-fields-of-the-type
		 */
		valueField() {
			return valueFieldOf(this.typeName)
		},

		/**
		 * Whether the value shows at once: only a public one, such as a
		 * certificate, and not when it holds a private key, which a
		 * certificate saved before it had its own Private key field may do.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/builtin-type-fields/spec.md#requirement-the-detail-sidebar-shows-the-fields-of-the-type
		 */
		valueShownAtOnce() {
			return (
				this.valueField?.public === true
				&& !holdsPrivateKey(this.secret?.key)
			)
		},

		/**
		 * The login row's label: "Username" on a database, else "Login".
		 *
		 * @return {string}
		 * @spec openspec/specs/builtin-type-fields/spec.md#requirement-built-in-types-carry-their-own-fields
		 */
		loginLabel() {
			return loginLabelOf(this.typeName) ?? t('keepiq', 'Login')
		},

		/**
		 * The system name of the secret's type, '' while none is loaded.
		 *
		 * @spec exclude Trivial lookup: resolves the secret's type id to its name.
		 */
		typeName() {
			return useSecretTypeStore().typesById[this.secret?.typeId]?.name ?? ''
		},

		/**
		 * True when this secret is a `totp` type — its decrypted `key` holds an
		 * authenticator seed and the client renders a live one-time code.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/add-totp-secrets/specs/secrets/spec.md#requirement-client-side-totp-code-generation
		 */
		isTotp() {
			if (!this.secret) {
				return false
			}
			const type = useSecretTypeStore().typesById[this.secret.typeId]
			return Boolean(type) && type.name === 'totp'
		},

		/**
		 * The link for the secret's URL: only a web or mail address, so a
		 * `javascript:` or `data:` URL is never a live link.
		 *
		 * @return {string|null} The href, or null to show the URL as text.
		 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-each-schema-has-its-own-input-and-display
		 */
		urlHref() {
			return linkHref(this.secret?.url)
		},

		/**
		 * Whether this secret is a `passkey` credential: the encrypted `key`
		 * holds the canonical CXF-aligned credential JSON and the client
		 * renders the passkey presentation with the private key masked.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/passkey-item-type/specs/passkey-item-type/spec.md#requirement-passkey-listing-filtering-and-site-associated-presentation
		 */
		isPasskey() {
			if (!this.secret) {
				return false
			}
			const type = useSecretTypeStore().typesById[this.secret.typeId]
			return Boolean(type) && type.name === 'passkey'
		},

		/**
		 * Whether this secret is a `card` type — the decrypted `key` holds
		 * a composite payment-card payload rendered with per-field masking
		 * (card-identity-items §4).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/card-identity-items/spec.md#requirement-type-specific-presentation-and-masked-reveal
		 */
		isCard() {
			if (!this.secret) {
				return false
			}
			const type = useSecretTypeStore().typesById[this.secret.typeId]
			return Boolean(type) && type.name === 'card'
		},

		/**
		 * Whether this secret is an `identity` type (card-identity-items §4).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/card-identity-items/spec.md#requirement-type-specific-presentation-and-masked-reveal
		 */
		isIdentity() {
			if (!this.secret) {
				return false
			}
			const type = useSecretTypeStore().typesById[this.secret.typeId]
			return Boolean(type) && type.name === 'identity'
		},

		/**
		 * The current Nextcloud user ID, or null when unauthenticated.
		 *
		 * @return {string|null}
		 * @spec exclude Session-global passthrough — no domain logic.
		 */
		currentUserId() {
			return window.OC?.currentUser ?? null
		},

		/**
		 * True when the current user holds the secret, which includes the
		 * recipient of a received copy; who shares it is managesSharing.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
		 */
		isOwner() {
			if (this.secret === null || this.currentUserId === null) {
				return false
			}
			// `ownerId` is the one canonical owner field: the Secret entity
			// has serialized it since its first version, so every response
			// (offline snapshots included) carries it.
			return this.secret.ownerId === this.currentUserId
		},

		/**
		 * True when the current user may share the secret: its source's owner
		 * or a delegate. They see the recipient lists; only the source's owner
		 * also gets the delegation manager. Anyone else with a known source
		 * gets the share-request form. A received copy is owned by its
		 * recipient, so only the write-context decides: null while it is
		 * unknown, and then neither shows.
		 *
		 * @return {boolean|null}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
		 */
		managesSharing() {
			if (typeof this.writeContext?.effectiveGrade !== 'string') {
				return null
			}
			return this.writeContext.effectiveGrade === 'owner'
		},

		/**
		 * The source the write-context names: the secret itself unless it is
		 * a received copy. Empty when it names none, as a share request or
		 * handover on the copy itself always fails.
		 *
		 * @return {string}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-request-recipient-initiated
		 */
		sharingSourceId() {
			return this.writeContext?.sourceSecretId || ''
		},

		/**
		 * Whether the sharing section has nothing to offer because the role
		 * or the source is unknown; it then says so.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
		 */
		sharingUnavailable() {
			return (
				this.managesSharing === null
				|| (this.managesSharing === false && this.sharingSourceId === '')
			)
		},

		/**
		 * Whether asking for the write-context again can help: it could not
		 * be read, and the vault is online.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-sharing-and-membership-actions-stay-online-only
		 */
		sharingRetryable() {
			return this.managesSharing === null && !this.offlineReadOnly
		},

		/**
		 * Whether a retry is reading the write-context of the secret on show.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
		 */
		writeContextRetrying() {
			return (
				this.writeContextRetryOf !== null
				&& this.writeContextRetryOf === this.secretId
			)
		},

		/**
		 * Why sharing is unavailable: the server's message when it gave one.
		 *
		 * @return {string}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
		 */
		sharingUnavailableText() {
			if (this.offlineReadOnly) {
				return t('keepiq', 'Sharing needs a connection')
			}
			if (this.managesSharing === false) {
				return t('keepiq', 'Sharing is not available for this secret.')
			}
			return (
				this.writeContextFailure
				|| t('keepiq', 'Sharing options could not be loaded.')
			)
		},

		/**
		 * Whether the vault is served from the offline cache (read-only) —
		 * all write actions on the detail are hidden (offline-readonly-cache §4.2).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-sharing-and-membership-actions-stay-online-only
		 */
		offlineReadOnly() {
			return useOfflineStore().readOnly
		},

		/**
		 * Offline with offline edits allowed: edit, move and delete go into
		 * the sync queue; sharing stays online-only.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-sharing-and-membership-actions-stay-online-only
		 */
		offlineEditable() {
			return useOfflineStore().editsQueued
		},

		/**
		 * True when the current user is a non-owner recipient — they
		 * see the share-request form so they can ask the owner to
		 * share with a third party.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
		 */
		isRecipient() {
			return this.secret !== null && this.isOwner === false
		},

		/**
		 * Show the sharing section whenever the role is known (owner
		 * or recipient).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
		 */
		canSeeSharing() {
			return (
				(this.isOwner === true || this.isRecipient === true)
				&& this.federatedReadOnly === false
			)
		},

		/**
		 * Whether this is a read-only copy from another organisation: no
		 * edit, archive or share (sharing-federated-recipients task 3.4);
		 * moving it to a folder and deleting it stay (tasks 3.5 and 4.4).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/federated-sharing/spec.md#requirement-remote-copies-are-read-only
		 */
		federatedReadOnly() {
			return this.secret?.readOnly === true
		},

		/**
		 * Whether the user may compare and restore versions: the owner, unless the secret is a view-only copy or a read-only copy from another organisation.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/federated-sharing/spec.md#requirement-remote-copies-are-read-only
		 * @spec openspec/specs/secret-version-history/spec.md#requirement-list-view-and-restore-versions
		 */
		managesVersions() {
			return this.isOwner && !this.viewOnlyCopy && !this.federatedReadOnly
		},

		/**
		 * The secret's decrypted `totp` field, for the code row only; '' when
		 * it has none. Read whatever the type: only a login can be given one
		 * here, but the server stores it on any secret.
		 *
		 * @return {string}
		 * @spec openspec/specs/login-one-time-codes/spec.md#requirement-the-login-shows-a-live-code
		 */
		fieldTotp() {
			return this.secret?.totp || ''
		},

		/**
		 * The secret's decrypted `passkeys` field, whatever the type; '' when
		 * it has none.
		 *
		 * @return {string}
		 * @spec openspec/specs/login-one-time-codes/spec.md#requirement-a-login-can-carry-its-own-totp-seed
		 */
		fieldPasskeysJson() {
			return this.secret?.passkeys || ''
		},

		/**
		 * How many passkeys the `passkeys` field lists.
		 *
		 * @return {number}
		 * @spec openspec/specs/login-one-time-codes/spec.md#requirement-a-login-can-carry-its-own-totp-seed
		 */
		fieldPasskeyCount() {
			return passkeyEntries(this.fieldPasskeysJson).length
		},

		/**
		 * Whether the holder may change this secret's value from here: the
		 * same rule as the Edit button, and the server stores the login's
		 * value fields.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/login-one-time-codes/spec.md#requirement-a-login-can-carry-its-own-totp-seed
		 */
		canChangeValue() {
			return (
				(!this.offlineReadOnly || this.offlineEditable)
				&& !this.useOnly
				&& !this.federatedReadOnly
				&& !this.viewOnlyCopy
				&& valueFieldsSupported()
			)
		},
	},

	watch: {
		/**
		 * Route-driven reload: clicking another row while the sidebar is
		 * open swaps the `:id` segment without remounting this component,
		 * so the load runs from a watcher rather than `mounted()` alone.
		 *
		 * @spec openspec/specs/secrets/spec.md#requirement-read-secret
		 */
		secretId() {
			// Masked fields never carry reveal state over to another secret.
			this.cardRevealed = { number: false, cvv: false, pin: false }
			this.bsnRevealed = false
			this.load()
		},
	},

	/**
	 * Fetch the type catalogue, then load and decrypt the secret.
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-read-secret
	 */
	async mounted() {
		try {
			await useSecretTypeStore().fetchTypes()
		} catch (e) {
			// A failed catalogue fetch must not strand the sidebar on its
			// spinner — surface the error the same way load() does.
			this.error =
				e?.response?.data?.message || t('keepiq', 'Failed to load secret')
			this.loading = false
			return
		}
		await this.load()
	},

	methods: {
		/**
		 * Open the share-request form on a received copy.
		 *
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-request-recipient-initiated
		 */
		openShareRequest() {
			this.shareRequestSentTo = ''
			this.shareRequestOpen = true
		},

		/**
		 * The share request went out: say so under the button.
		 *
		 * @param {{targetUserId: string}} sent Whom the request asked for.
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-request-recipient-initiated
		 */
		onShareRequestSent(sent) {
			this.shareRequestSentTo = sent?.targetUserId ?? ''
		},

		t,
		isRequestableTypeName,

		/**
		 * Whether a field of the type is shown masked: a hidden or
		 * multi-line field, such as a passphrase or a private key, unless
		 * it is public, as an SSH public key is.
		 *
		 * @param {{kind: string, public?: boolean}} field The field.
		 * @return {boolean} True when the field is masked.
		 * @spec openspec/specs/builtin-type-fields/spec.md#requirement-the-detail-sidebar-shows-the-fields-of-the-type
		 */
		isMaskedField(field) {
			return (
				field.kind === 'hidden'
				|| (field.kind === 'multiline' && field.public !== true)
			)
		},

		/**
		 * The resolver a masked member's field reveals and copies through.
		 * Built here because a template cannot reach `Promise`: Vue only
		 * exposes a fixed list of globals to template expressions.
		 *
		 * @param {string|number|boolean} value The member's decrypted value.
		 * @return {function(): Promise<string>} The resolver.
		 * @spec openspec/specs/builtin-type-fields/spec.md#requirement-the-detail-sidebar-shows-the-fields-of-the-type
		 */
		memberResolver(value) {
			return async () => String(value)
		},

		/**
		 * Load and decrypt the secret.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/secrets/spec.md#requirement-read-secret
		 */
		async load() {
			const id = this.secretId
			this.loading = true
			this.error = ''
			this.privilegedRefused = false
			try {
				// Fetched together and applied together, so the flags below
				// always describe the secret on show and a view-only copy
				// never shows Edit while its write-context is on its way.
				const [secret, answer] = await Promise.all([
					useSecretStore().fetchSecret(id),
					this.fetchWriteContext(id),
				])
				// An answer for a secret the sidebar has left is dropped.
				if (id !== this.secretId) {
					return
				}
				this.secret = secret
				// Retire the previous secret's decrypted plaintext with the
				// secret it came from. See `secretLoadToken` in data().
				this.secretLoadToken += 1
				this.applyWriteContext(answer, id)
			} catch (e) {
				if (id !== this.secretId) {
					return
				}
				if (
					isRefusal(e)
					&& refusalCode(e) === 'privileged_access_required'
				) {
					this.privilegedRefused = true
					this.error = t(
						'keepiq',
						'This login can only be used in a time window its owner approved.',
					)
				} else if (isRefusal(e)) {
					this.error = t(
						'keepiq',
						'This secret is locked because its encryption suite was revoked.',
					)
				} else {
					this.error =
						e?.response?.data?.message
						|| t('keepiq', 'Failed to load secret')
				}
			} finally {
				if (id === this.secretId) {
					this.loading = false
				}
			}
		},

		/**
		 * The write-context of a secret, or a null context when it cannot be
		 * read: the secret then loads without a write grade badge, view-only
		 * state or sharing role. The failure is the server's message when the
		 * copy's row waits for the quarantine scan, else empty.
		 *
		 * @param {string} id The secret.
		 * @return {Promise<{context: object|null, failure: string}>}
		 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-a-write-grade-member-may-update-a-folder-secret-for-all-recipients
		 */
		async fetchWriteContext(id) {
			try {
				const { useShareStore } = await import('../store/modules/share.js')
				return {
					context: await useShareStore().fetchWriteContext(id),
					failure: '',
				}
			} catch (e) {
				const data = e?.response?.data
				return {
					context: null,
					failure:
						data?.error === 'share_scan_pending'
							? data.message || ''
							: '',
				}
			}
		},

		/**
		 * Apply a write-context answer for the secret on show.
		 *
		 * @param {{context: object|null, failure: string}} answer From fetchWriteContext().
		 * @param {string} id The secret it was read for.
		 * @return {void}
		 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-a-write-grade-member-may-update-a-folder-secret-for-all-recipients
		 */
		applyWriteContext({ context, failure }, id) {
			// Write-grade badge (folder-permission-grades §4.3) — a copy the
			// user may team-write shows the sync warning; one without a write
			// grade is view only.
			this.teamWritable =
				['write', 'manage'].includes(context?.effectiveGrade)
				&& context.sourceSecretId !== id
			this.viewOnlyCopy = isViewOnlyCopy(context, id)
			this.writeContext = context ?? null
			this.writeContextFailure = failure
		},

		/**
		 * Read the write-context again after it could not be read. It only
		 * asks again; the sharing role never falls back to `ownerId`. When
		 * the answer removes Try again while it has focus, the Sharing
		 * heading takes it.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
		 */
		async retryWriteContext() {
			if (this.writeContextRetrying) {
				return
			}
			const id = this.secretId
			this.writeContextRetryOf = id
			try {
				const answer = await this.fetchWriteContext(id)
				if (id !== this.secretId) {
					return
				}
				if (answer.context === null && answer.failure === '') {
					answer.failure = t(
						'keepiq',
						'Sharing options still could not be loaded.',
					)
				}
				const hadFocus =
					this.$refs.sharingNote?.contains(document.activeElement) === true
				this.applyWriteContext(answer, id)
				this.writeContextAttempt += 1
				if (hadFocus && !this.sharingRetryable) {
					await this.$nextTick()
					this.$refs.sharingHeading?.focus()
				}
			} finally {
				if (this.writeContextRetryOf === id) {
					this.writeContextRetryOf = null
				}
			}
		},

		/**
		 * Refresh the vault list behind the sidebar after a mutation. The
		 * old full-page detail could leave the list stale (it remounted on
		 * the way back); with the list visible the whole time, an edit or
		 * move must reflect immediately. `fetchSecrets()` with no options
		 * reuses the store's active filters/sort/page.
		 *
		 * @return {void}
		 * @spec openspec/specs/secrets/spec.md#requirement-list-and-pagination
		 */
		refreshList() {
			useSecretStore()
				.fetchSecrets()
				.catch(() => {
					// The mutation itself succeeded — only the list behind the
					// sidebar is stale now, so a toast (not this.error) is the
					// right weight: the detail view is correct.
					showError(
						t(
							'keepiq',
							'Could not refresh the list. It may be out of date',
						),
					)
				})
		},

		/**
		 * Toggle one card field's reveal state (masked by default).
		 *
		 * @param {string} field The field name (number | cvv | pin).
		 * @return {Promise<void>}
		 * @spec openspec/specs/card-identity-items/spec.md#requirement-type-specific-presentation-and-masked-reveal
		 * @spec openspec/changes/archive/2026-11-17-crypto-item-reprompt/tasks.md#task-2.2
		 */
		async toggleCardField(field) {
			if (!this.cardRevealed[field] && !(await this.allowedToReveal())) {
				return
			}
			this.cardRevealed = {
				...this.cardRevealed,
				[field]: !this.cardRevealed[field],
			}
		},

		/**
		 * Show or hide the BSN; showing a flagged item's asks first.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-17-crypto-item-reprompt/tasks.md#task-2.2
		 */
		async toggleBsn() {
			if (!this.bsnRevealed && !(await this.allowedToReveal())) {
				return
			}
			this.bsnRevealed = !this.bsnRevealed
		},

		/**
		 * Whether this item may be revealed now: at once when it is not
		 * flagged, after the master password re-prompt when it is.
		 *
		 * @return {Promise<boolean>}
		 * @spec openspec/changes/archive/2026-11-17-crypto-item-reprompt/tasks.md#task-2.2
		 */
		async allowedToReveal() {
			if (!this.revealGuard) {
				return true
			}
			try {
				await this.revealGuard()
				return true
			} catch {
				return false
			}
		},

		/**
		 * Resolve the decrypted key for the password field.
		 *
		 * @return {Promise<string>}
		 * @spec openspec/specs/secrets/spec.md#requirement-read-secret
		 */
		async resolveKey() {
			return this.secret ? this.secret.key || '' : ''
		},

		/**
		 * Reload the detail, then the list behind it, after a dialog saved.
		 *
		 * @return {void}
		 * @spec openspec/specs/secrets-write-ui/spec.md#requirement-edit-a-secret-from-the-ui
		 */
		reloadWithList() {
			this.load()
			this.refreshList()
		},

		/**
		 * Open the edit dialog for this secret; reload the detail and the
		 * list behind it on success.
		 *
		 * @return {Promise<void>|undefined} Settles once a flagged item's re-prompt was answered.
		 * @spec openspec/specs/secrets-write-ui/spec.md#requirement-edit-a-secret-from-the-ui
		 */
		openEdit() {
			// A flagged item opens its edit form only after the re-prompt;
			// any other opens at once (crypto-item-reprompt D2).
			if (this.revealGuard) {
				return this.allowedToReveal().then((allowed) => {
					if (allowed) {
						this.openEditDialog()
					}
				})
			}
			this.openEditDialog()
			return undefined
		},

		/**
		 * Open the edit dialog itself.
		 *
		 * @return {void}
		 * @spec openspec/specs/secrets-write-ui/spec.md#requirement-edit-a-secret-from-the-ui
		 * @spec openspec/specs/encrypted-attachments/spec.md#requirement-add-attachments-from-the-create-and-edit-secret-dialogs
		 */
		openEditDialog() {
			this.cnOpenModal('secret-edit', {
				secretId: this.secretId,
				onSaved: () => {
					this.reloadWithList()
					// The dialog may have added files; the panel only refetches on a secret switch.
					useAttachmentStore()
						.fetchAttachments(this.secretId)
						.catch(() => {})
				},
			})
		},

		/**
		 * Open the create dialog prefilled from this secret's decrypted fields.
		 * Saving is an ordinary create: a new id, fresh ciphertext, no shares,
		 * attachments, history, passkeys or one-time code.
		 *
		 * A flagged item opens the prefilled form, which holds its value, only
		 * after the master password re-prompt (crypto-item-reprompt D2).
		 *
		 * @return {Promise<void>|undefined} Settles once a flagged item's re-prompt was answered.
		 * @spec openspec/specs/secret-item-actions/spec.md#requirement-clone-a-secret
		 */
		openClone() {
			if (!this.secret) {
				return undefined
			}
			if (this.revealGuard) {
				return this.allowedToReveal().then((allowed) => {
					if (allowed) {
						this.openCloneDialog()
					}
				})
			}
			this.openCloneDialog()
			return undefined
		},

		/**
		 * Open the create dialog prefilled from this secret.
		 *
		 * @return {void}
		 * @spec openspec/specs/secret-item-actions/spec.md#requirement-clone-a-secret
		 */
		openCloneDialog() {
			this.cnOpenModal('secret-create', {
				folderId: this.secret.folderId || null,
				prefill: {
					typeId: this.secret.typeId || null,
					name: this.secret.name || '',
					url: this.secret.url || '',
					login: this.secret.login || '',
					key: this.secret.key || '',
					additionalFields: this.secret.additionalFields ?? null,
				},
				onSaved: () => this.reloadWithList(),
			})
		},

		/**
		 * Open Print for this login. The modal asks for the master password
		 * before it renders the sheet; a flagged item answers its re-prompt first.
		 *
		 * @return {Promise<void>|undefined} Settles once a flagged item's re-prompt was answered.
		 * @spec openspec/specs/secret-item-actions/spec.md#requirement-print-a-login-or-show-its-password-as-a-qr-code
		 */
		openPrint() {
			return this.openRevealModal('secret-print', () => ({
				name: this.secret.name || '',
				url: this.secret.url || '',
				login: this.secret.login || '',
				password: this.secret.key,
			}))
		},

		/**
		 * Open Show as QR code for this login, behind the same check as Print.
		 *
		 * @return {Promise<void>|undefined} Settles once a flagged item's re-prompt was answered.
		 * @spec openspec/specs/secret-item-actions/spec.md#requirement-print-a-login-or-show-its-password-as-a-qr-code
		 */
		openQr() {
			return this.openRevealModal('secret-qr', () => ({
				secretName: this.secret.name || '',
				password: this.secret.key,
			}))
		},

		/**
		 * Open a modal that shows this login's password, after a flagged
		 * item's re-prompt where it has one. Only the fields the modal shows
		 * are handed over; never the one-time code seed or passkeys (D4).
		 *
		 * @param {string} name The registry key.
		 * @param {() => object} props Builds the modal's props.
		 * @return {Promise<void>|undefined} Settles once a flagged item's re-prompt was answered.
		 * @spec openspec/specs/secret-item-actions/spec.md#requirement-print-a-login-or-show-its-password-as-a-qr-code
		 */
		openRevealModal(name, props) {
			if (!this.secret || !this.canPrintOrShowQr) {
				return undefined
			}
			if (this.revealGuard) {
				return this.allowedToReveal().then((allowed) => {
					if (allowed) {
						this.cnOpenModal(name, props())
					}
				})
			}
			this.cnOpenModal(name, props())
			return undefined
		},

		/**
		 * Open the move dialog for this secret; reload the detail and the
		 * list behind it on success (the row may leave the visible folder).
		 *
		 * @return {void}
		 * @spec openspec/specs/secrets/spec.md#requirement-folder-management
		 */
		openMove() {
			this.cnOpenModal('secret-move', {
				subject: 'secret',
				secretId: this.secretId,
				currentFolderId: this.secret ? this.secret.folderId || null : null,
				onSaved: () => this.reloadWithList(),
			})
		},

		/**
		 * Open the share dialog for this secret.
		 *
		 * @return {void}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
		 */
		openShare() {
			this.cnOpenModal('secret-share', {
				secretId: this.secretId,
			})
		},

		/**
		 * Open the share-via-link dialog for a client (keepiq-share-sender);
		 * the Delen panel reloads once a link is sent.
		 *
		 * @return {void}
		 * @spec openspec/specs/link-sharing/spec.md
		 */
		openShareLink() {
			this.cnOpenModal('share-link', {
				secretId: this.secretId,
				secretName: this.secret?.name || '',
				onSaved: () => this.$refs.linkShareStatus?.load?.(),
			})
		},

		/**
		 * Star or unstar the open secret.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-favourite-items-per-holder
		 */
		async toggleFavourite() {
			const favourite = !this.isFavourite
			try {
				await useSecretStore().setFavourite(this.secretId, favourite)
				this.secret = { ...this.secret, favourite }
			} catch {
				showError(t('keepiq', 'Could not change the favourite'))
			}
		},

		/**
		 * Archive the open secret, or bring an archived one back, then close
		 * the sidebar: either way the secret leaves the list being shown.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-archiving-a-secret
		 */
		async toggleArchive() {
			const action = this.isArchived ? 'unarchive' : 'archive'
			try {
				await useSecretStore().changeSecretState(this.secretId, action)
				this.$emit('close')
			} catch {
				showError(
					action === 'archive'
						? t('keepiq', 'Could not archive the secret')
						: t('keepiq', 'Could not unarchive the secret'),
				)
			}
		},

		/**
		 * Open the delete confirmation for this secret; close the sidebar
		 * once the dialog reports the delete went through. The dialog owns
		 * the call and the failure message, so a refused delete leaves the
		 * sidebar open behind it. The store removes the row from the list
		 * state itself, so no list refetch is needed.
		 *
		 * @return {void}
		 * @spec openspec/specs/secrets/spec.md#requirement-delete-secret
		 */
		openDelete() {
			this.cnOpenModal('secret-delete', {
				secretId: this.secretId,
				onDeleted: () => {
					this.$emit('close')
				},
			})
		},

		/**
		 * Save the login's passkeys without the one the user deleted, with
		 * the base versions the edit dialog sends, then reload the detail.
		 *
		 * @param {string} passkeys The remaining passkeys value, '' for none.
		 * @return {Promise<void>}
		 * @spec openspec/specs/login-one-time-codes/spec.md#requirement-a-login-can-carry-its-own-totp-seed
		 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
		 */
		async onDeletePasskey(passkeys) {
			if (!this.canChangeValue || this.passkeySaving) {
				return
			}
			const id = this.secretId
			this.passkeySaving = true
			try {
				const store = useSecretStore()
				// A merge write-back that saved moves both versions, so they
				// are read after it.
				const writeBack = await store.writeBackSettled(id)
				await store.updateSecret(
					id,
					{ passkeys },
					{
						baseUpdatedAt: this.secret.updatedAt,
						sourceBaseUpdatedAt: this.sourceBaseFor(id, writeBack),
					},
				)
				if (id === this.secretId) {
					await this.load()
					await this.$nextTick()
					this.focusAfterPasskeyDelete()
				}
				this.refreshList()
			} catch (e) {
				showError(this.passkeyDeleteErrorText(e))
			} finally {
				this.passkeySaving = false
			}
		},

		/**
		 * The message for a failed passkey delete. A partner the save stopped
		 * for gets its own wording, naming why for each: the shared share-save
		 * text offers to save without them, which only the edit dialog can do.
		 *
		 * @param {Error} e The failure.
		 * @return {string}
		 * @spec openspec/specs/federated-sharing/spec.md#requirement-an-unreachable-partner-stops-the-save-unless-the-user-saves-without-them
		 * @spec openspec/changes/partner-share-temporary-refusals/specs/federated-sharing/spec.md#requirement-an-unreachable-partner-stops-the-save-unless-the-user-saves-without-them
		 */
		passkeyDeleteErrorText(e) {
			if (e?.code === 'partner_unreachable') {
				const reasons = pausedPartnersText(e.partners)
				if (reasons === '') {
					return t(
						'keepiq',
						'A partner organisation this secret is shared with cannot be reached, so the passkey was not deleted. Try again later.',
					)
				}
				// Each sentence escaped its own partners already.
				return t(
					'keepiq',
					'{reasons} The passkey was not deleted. Try again later.',
					{ reasons },
					undefined,
					{ escape: false },
				)
			}
			return (
				shareSaveErrorText(e) || t('keepiq', 'Could not delete the passkey')
			)
		},

		/**
		 * The deleted passkey's row is gone: focus the list when passkeys
		 * remain, else the Edit button, else the detail itself.
		 *
		 * @return {void}
		 * @spec exclude Focus management after a re-render.
		 */
		focusAfterPasskeyDelete() {
			if (this.$refs.passkeyList) {
				this.$refs.passkeyList.focus()
				return
			}
			const edit = this.$el?.querySelector?.(
				'[data-testid="secret-detail-edit"]',
			)
			const target = edit?.matches?.('button')
				? edit
				: edit?.querySelector?.('button')
			if (target) {
				target.focus()
				return
			}
			const card = this.$el?.querySelector?.('.secret-detail__card')
			if (card) {
				card.setAttribute('tabindex', '-1')
				card.focus()
			}
		},

		/**
		 * The source version a change of this copy is based on, as the edit
		 * dialog reads it: the cached one offline, null for an own secret,
		 * else the one a saved write-back wrote or the write-context names.
		 *
		 * @param {string} id The secret.
		 * @param {object|null|undefined} writeBack The settled write-back.
		 * @return {string|null}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
		 */
		sourceBaseFor(id, writeBack) {
			const offline = useOfflineStore()
			if (offline.servedFromCache) {
				const cached = offline.vault?.secrets?.find(
					(secret) => secret.id === id,
				)
				return cached?.sourceUpdatedAt ?? null
			}
			const context = this.writeContext
			if (context?.sourceSecretId === id) {
				return null
			}
			return writeBack?.sourceUpdatedAt ?? context?.sourceUpdatedAt ?? null
		},

		/**
		 * Refresh the secret detail after a delegation reclaim so the
		 * sharing section's caches stay consistent.
		 *
		 * @return {void}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-ownership-delegation
		 */
		onReclaimed() {
			this.load()
		},

		/**
		 * Open the SecretRequestCreateDialog (§8.4 Requests section).
		 *
		 * @return {void}
		 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
		 */
		openRequestCreate() {
			this.requestDialogOpen = true
		},

		/**
		 * A request was created against this Secret.
		 *
		 * This must NOT close the dialog. The dialog has just built the fill link
		 * and is showing it with a Copy button and a Done action; closing here
		 * unmounts it (`v-if`) one tick after `submit()` set `fillUrl`, so the
		 * requester is never shown the URL the whole feature exists to produce.
		 * The list re-fetches itself via the store, so there is nothing else to do
		 * here — the user dismisses the dialog when they have the link.
		 *
		 * @return {void}
		 *
		 * @spec openspec/specs/secret-requests/spec.md#requirement-outstanding-request-indicator
		 */
		onRequestCreated() {
			// Intentionally empty: see the docblock. Kept as the `created` hook so
			// a future refresh has an obvious home.
		},
	},
}
</script>

<style scoped>
/* Wider pane (Proton sits around 560px): NcAppSidebar sizes itself off
   its own --app-sidebar-width custom property, so overriding the token
   is the supported knob. Media-guarded above the library's own 512px
   breakpoint, where its full-width (100vw) mobile rule must keep
   winning untouched. */
@media only screen and (min-width: 513px) {
	.secret-detail {
		--app-sidebar-width: clamp(300px, 35vw, 560px);
	}
}

.secret-detail__card {
	padding: 0 4px;
}

/* Action row ON the title line (Proton): the slot content renders in the
   header's description row, but the header block
   (.app-sidebar-header__desc) is position:relative with its
   padding-inline-end already reserving the close button's column — so
   the row is lifted to the top-right corner, next to the name. */
/* The vault tag sits in flow directly under the name/type sublines
   (Proton pattern) — the actions row beside it is corner-positioned.
   Generous block margins: pressed against the type subline above and the
   content below, the three lines read as one cramped blob (review call). */
.secret-detail__vault {
	margin-block: 6px 14px;
}

.secret-detail__actions {
	display: flex;
	align-items: center;
	gap: 8px;
	position: absolute;
	top: var(--app-sidebar-padding, 10px);
	/* the native X is hidden while this row renders (--own-close), so the
	   row itself takes the corner */
	inset-inline-end: var(--app-sidebar-padding, 10px);
}

/* Closing lives in the "…" menu while the action row is up: hide the
   sidebar's native X there (loading/error states keep it — the row is
   not rendered then, and Esc closes in every state). */
.secret-detail--own-close :deep(.app-sidebar__close) {
	display: none;
}

/* "More information" / "Advanced" disclosures: native details/summary,
   custom chevron (the UA marker is hidden), rotating when open. */
.secret-detail__accordion {
	margin-bottom: 12px;
}

.secret-detail__accordion-summary {
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 10px 4px;
	font-weight: 600;
	cursor: pointer;
	list-style: none;
	border-radius: var(--border-radius, 8px);
}

.secret-detail__accordion-summary::-webkit-details-marker {
	display: none;
}

.secret-detail__accordion-summary:hover,
.secret-detail__accordion-summary:focus-visible {
	background-color: var(--color-background-hover, #f5f5f5);
}

.secret-detail__accordion-chevron {
	transition: transform var(--animation-quick, 100ms);
}

details[open] > summary .secret-detail__accordion-chevron {
	transform: rotate(180deg);
}

/* Vestibular safety (gate-45): no motion for users who asked for none. */
@media (prefers-reduced-motion: reduce) {
	.secret-detail__accordion-chevron {
		transition: none;
	}
}

/* Keep a long secret name from running under the lifted action row. */
.secret-detail :deep(.app-sidebar-header__mainname-container) {
	padding-inline-end: 210px;
}

/* Proton-style grouped rows: one rounded box per field group, each row an
   icon + muted label above a prominent value. */
.secret-detail__box {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
	background-color: var(--color-main-background);
	padding: 2px 14px;
	margin-bottom: 12px;
}

.secret-detail__row {
	display: flex;
	align-items: flex-start;
	gap: 14px;
	padding: 12px 0;
}

.secret-detail__row + .secret-detail__row {
	border-top: 1px solid var(--color-border);
}

.secret-detail__row-icon {
	flex: 0 0 auto;
	margin-top: 2px;
	color: var(--color-text-maxcontrast);
}

.secret-detail__row-main {
	flex: 1 1 auto;
	min-width: 0;
}

.secret-detail__row-label {
	display: block;
	margin-bottom: 2px;
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}

.secret-detail__row-value {
	/* Same wrapping behaviour as the deprecated `word-break: break-word`
	   (stylelint: declaration-property-value-keyword-no-deprecated). */
	overflow-wrap: anywhere;
}

/* Masked card values read as digits: monospace, slightly tracked. */
.secret-detail__row-value--mono {
	font-family: monospace;
	letter-spacing: 0.04em;
}

/* A hidden additional field: the masked value, Show and Copy on one line. */
.secret-detail__extra-hidden {
	display: flex;
	align-items: center;
	gap: 4px;
}

/* Identity section headings: plain text OUTSIDE the boxes (Proton). */
.secret-detail__section-heading {
	margin: 16px 0 8px;
	font-size: 1rem;
	font-weight: 600;
	color: var(--color-main-text);
}

.secret-detail__row-trailing {
	flex: 0 0 auto;
	align-self: center;
}

/* Block rows (type displays, additional fields, attachments, owner
   panels): icon + label form a header LINE and the value spans the full
   box width beneath — Proton's card layout, instead of squeezing a
   whole component into the indented icon column. */
.secret-detail__row--block {
	display: grid;
	grid-template-columns: auto 1fr;
	column-gap: 14px;
	align-items: center;
}

.secret-detail__row--block .secret-detail__row-icon {
	grid-column: 1;
	margin-top: 0;
}

.secret-detail__row--block .secret-detail__row-main {
	display: contents;
}

.secret-detail__row--block .secret-detail__row-label {
	grid-column: 2;
	margin-bottom: 0;
	align-self: center;
}

.secret-detail__row--block .secret-detail__row-value {
	grid-column: 1 / -1;
	margin-top: 8px;
	min-width: 0;
}

/* Additional fields: each a muted label above its value, like the rows.
   Nextcloud's core CSS makes every dt and dd an inline-block with a fixed
   130px right-aligned dt, which shrinks a value to its content; the list
   resets that so each value spans the box. */
.secret-detail__extra {
	margin: 0;
	padding: 0;
}

.secret-detail__extra-item + .secret-detail__extra-item {
	margin-top: 10px;
}

.secret-detail__extra dt,
.secret-detail__extra dd {
	display: block;
	width: auto;
	padding: 0;
	text-align: start;
}

.secret-detail__extra dt {
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}

.secret-detail__extra dd {
	margin: 0;
	overflow-wrap: anywhere;
}

/* Metadata box (Proton): tight rows, no separators. */
.secret-detail__box--meta .secret-detail__row {
	padding: 8px 0;
}

.secret-detail__box--meta .secret-detail__row + .secret-detail__row {
	border-top: none;
}

/* "More information": a row label is a real heading for screen readers,
   so it drops the large top margin and weight Nextcloud's core h3 adds. */
h3.secret-detail__row-label {
	margin-top: 0;
	font-weight: normal;
	line-height: inherit;
}

/* The sharing and request panels each bring their own headings ("Shared
   with", "Delegations", ...) at the core h3/h4 sizes; inside a row they
   read as one size of sub-heading, with even space between panels. */
.secret-detail__more .secret-detail__row-value :deep(h3),
.secret-detail__more .secret-detail__row-value :deep(h4) {
	margin: 0 0 4px;
	font-size: 14px;
	font-weight: 600;
	line-height: 1.4;
	color: var(--color-main-text);
}

.secret-detail__more .secret-detail__row-value > * + * {
	margin-top: 16px;
}

.secret-detail__requests-actions {
	margin-bottom: 12px;
}

.secret-detail__offline-note,
.secret-detail__sharing-unavailable {
	margin-top: 8px;
	color: var(--color-text-maxcontrast);
}

/* Looks like NcButton's disabled state, which would drop focus. */
.secret-detail__sharing-unavailable [aria-disabled='true'] {
	filter: saturate(0.7);
	opacity: 0.5;
	cursor: default;
	pointer-events: none;
}

.secret-detail__team-badge {
	margin: 0 0 8px;
	padding: 2px 10px;
	display: inline-block;
	border-radius: var(--border-radius-pill, 12px);
	font-size: 12px;
	font-weight: 600;
	background-color: var(--color-primary-element-light, #dbe9f5);
	color: var(--color-main-text, #222);
}

.secret-detail__url-list {
	list-style: none;
	margin: 0;
	padding: 0;
}

.secret-detail__preview {
	display: block;
	width: 100%;
	max-height: 160px;
	object-fit: cover;
	border-radius: var(--border-radius-large);
	margin-bottom: 8px;
}

.secret-detail__change-password {
	display: inline-block;
	margin-top: 4px;
	color: var(--color-primary-element);
}
</style>
