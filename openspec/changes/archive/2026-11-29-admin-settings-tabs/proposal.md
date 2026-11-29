# Proposal: admin-settings-tabs

## Why

ADR-004 Settings (amended 29 Nov 2026, hydra change `admin-settings-tabs`, row 16) makes every fleet admin page one `CnAdminSettingsShell` with tabs: board look, underline strip, the open tab in the address fragment, lazy tabs, the version card first. Keepiq's page drew its five delegable admin areas (admin-scoped-roles) as five separate mounts on one page, 27 sections under each other, with the shell around General only.

## What changes

- One shell with a tab per area the viewer holds, in page order: `general` General, `policies` Policies, `applications` Applications and machine access, `people` People and offboarding, `audit` Audit and compliance. A tab's label is its area's name on Nextcloud's "Administration privileges" page, and the tab id is the area key (the fragment: `/settings/admin/keepiq#audit`).
- The five areas stay five `IDelegatedSettings` classes (rule 6 of the amended ADR): Nextcloud still renders the admin template once per held area, and the bundle now mounts once, on the first held area's element, with every held area as a tab. A delegated admin sees only their areas' tabs; one held area draws no tab strip.
- The version card belongs to General (admin-scoped-roles D3): it shows on the first tab only when the viewer holds General.
- The shell gets `look="board"`, `tabs`, `tabsVariant="underline"`, `tabInFragment` and `lazyTabs`. `@conduction/nextcloud-vue` is raised to `^2.259.0`, the first release with `tabInFragment`.
- A link to a section (`#section-breach-check`, `#section-siem`, as `lib/Settings/connections.json` declares) is rewritten to its area's tab before the shell reads the address, and the page scrolls to the section.

## Not in this change

- The pixel pass against boards KqBeheerAlgemeen, KqBeheerApplicaties, KqBeheerMensen and KqBeheerAudit, and the board amendment with the tab strip (design-system). The hydra row asks to drop their buildiq square; design-system#1232 already removed the square from the shared `NcBeheerKop`.
- The live Playwright run of the new spec, axe, and the settings-floor speed check: the spec is written and runs in the nightly.
