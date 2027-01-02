# Tasks

- [x] 1. `PersonalActivity`: declare as type:index with entitySource:"endpoint", sourceConfig.url=/apps/keepiq/api/v1/audit/me, columns event/object/time.
- [x] 2. `ApplicationRegister`: declare as type:index with entitySource:"endpoint" (/api/v1/applications), status badges via cell renderer, Add action opening the registration dialog.
- [x] 3. Delete the components and CSS that are no longer used, and update or remove their specs (PersonalActivityView done; ApplicationRegisterView follows task 2).
- [ ] 4. Spec delta and tests (PersonalActivity done, including its two e2e specs; the visual baseline `personal-activity-view.png` needs a fresh screenshot run on a live stack).
