# Delta: admin-settings

## ADDED Requirements

### Requirement: The admin page holds a tab per area the viewer holds

The Keepiq admin page MUST be one `CnAdminSettingsShell` with the board look and an underline tab strip that holds one tab per admin area the viewer holds, in page order: General, Policies, Applications and machine access, People and offboarding, Audit and compliance. The tab id MUST be the area key, and the open tab MUST be the address fragment (`#<area>`). Only the open tab MUST be mounted. Each area MUST stay its own delegable settings class, so a delegated admin sees only the tabs of the areas they hold; a viewer who holds one area MUST see no tab strip. The version card MUST show only to a viewer who holds General. A link to a section MUST open the tab of the area that holds it.

#### Scenario: A fragment opens its area tab
- GIVEN an administrator who holds every area
- WHEN they open /settings/admin/keepiq#policies
- THEN the Policies tab MUST be open with the policy sections
- AND the sections of the other areas MUST NOT be mounted
- AND choosing Audit and compliance MUST change the address to #audit

#### Scenario: A link to a section opens its area tab
- GIVEN the address /settings/admin/keepiq#section-siem
- WHEN the page loads
- THEN the address MUST read /settings/admin/keepiq#audit
- AND the Audit and compliance tab MUST be open and the page MUST scroll to the SIEM section

#### Scenario: A delegated admin sees only their areas
- GIVEN a group delegated the Policies and Audit and compliance areas
- WHEN a member opens /settings/admin/keepiq
- THEN the tab strip MUST hold Policies and Audit and compliance only
- AND the page MUST show no version card
