# Design
- `ExampleSetLoaderInterface` is the seam; `ExampleSetLoader` looks the OpenRegister catalogue and installer up by class name and refuses with a clear message when the app is not enabled. When OpenRegister exposes its HTTP path, only this class changes.
- Loads run under one exclusive lock, `keepiq/setup/example-set`, so two clicks cannot run two installs.
- Declining is an answer: it sets `example_set_decided`, so the wizard stops asking.
- Generated passwords are returned once in the action response and never stored.
- The set only writes app config; the demo vault is minted by the `SeedDemoVaults` repair step on the next `occ maintenance:repair`.
