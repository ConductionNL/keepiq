# Passwork fixtures

These files feed the Passwork reader tests in `tests/vitest/sync/passwork/`.
None of them hold real company data.

## `synthetic/`: a synthetic test vault

**These fixtures are synthetic.** Nobody recorded them from a Passwork server. Task 1.1 of the `passwork-sync` change asks for real recordings, and those wait on a Passwork test vault. Until then, this vault stands in.

- Test master password: `pw-synthetic-master-2026`
- Master key options: `pbkdf:sha256:300000:64:SyntheticSaltForKeepiqTests2026x`
- `expected.json` holds the plaintext of every item, the master key and the vault keys.

`generate-synthetic.py` writes the vault with passwork-python's own crypto module (`crypto.py`, `utils.py`). It then reads every file back with passwork-python's own client: `set_master_password`, `get_vault_password`, `get_item` and `decrypt_and_save_item_attachment`, with only its HTTP layer swapped for a file lookup. The run fails unless every value matches and a wrong master password fails.

```bash
git clone https://github.com/passwork-europe/passwork-python.git
pip install "cryptography>=42,<47" "pbkdf2>=1.3,<2.0" requests python-dotenv
python3 -I tests/fixtures/passwork/generate-synthetic.py --passwork-python ./passwork-python
# read back only, without writing new ciphertext:
python3 -I tests/fixtures/passwork/generate-synthetic.py --passwork-python ./passwork-python --verify-only
```

Each run makes fresh keys and salts, so the ciphertext changes while the plaintext stays.

The vault holds:

| Item | Vault, folder | What it covers |
|---|---|---|
| `SMTP relay` | Infra, `Mail/Relays` | password `T3st!pass`, a `password` custom, a text custom, tags, notes, a second url, a binary attachment with every byte value |
| `GitHub admin` | Infra, root | a `totp` custom, attachment `recovery-codes.txt` |
| `Broken attachment` | Infra, `Mail` | an attachment whose `hash` does not match |
| `pw-canary-7f3a` | Infra, root | the log canary of REQ-PWS-003 |
| `Legacy router` | Legacy, `Old kit` | a vault key wrapped with RSA PKCS#1 v1.5 |

The user key is PKCS#1 (`RSA PRIVATE KEY`), as in Passwork's own recording. `users-keys-pkcs8.json` holds the same key as PKCS#8.

The JSON shapes of `vaults.json`, `folders.json` and `items-search.json` are a guess. passwork-python never reads those bodies beyond `items` and `id`. The real recordings of task 1.1 replace them.

## `upstream/`: responses Passwork recorded

Copied unchanged from passwork-python's `tests/mock_data/` (MIT, copyright 2025 Passwork, commit `9ebfe43a`). Its tests use master key `/SzdXs1hNVP1H1+8m7AGrcVpbN2AaBV/cEdWYtF7TQwfizY+K1ukUNX6j6rNHvLG0v/wCICkDXSd6yQiD0ou9w==` and assert the plaintext the reader tests check again.
