# SPDX-License-Identifier: EUPL-1.2
# SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
"""
Write a synthetic Passwork 7 test vault as Passwork-shaped JSON, then read it
back with passwork-python's own client.

Every ciphertext is made by passwork-python's own crypto module (crypto.py,
utils.py), so the fixtures follow Passwork's key chain as its reference client
implements it. The read-back runs passwork-python's PassworkClient over the
written files with its HTTP layer replaced by a file lookup: set_master_password,
get_vault_password, get_item and decrypt_and_save_item_attachment, unchanged.
Keepiq's JS reader must then open the same files to the same values. That
cross-implementation check is the point: neither side tests itself.

Usage:
    python3 generate-synthetic.py --passwork-python <path to a passwork-python clone>
    python3 generate-synthetic.py --passwork-python <path> --verify-only

Needs `cryptography` and `pbkdf2` (passwork-python's own requirements).
"""

import argparse
import base64
import hashlib
import json
import sys
import tempfile
from pathlib import Path
from unittest.mock import patch

MASTER_PASSWORD = 'pw-synthetic-master-2026'
# Passwork's default PBKDF2 settings (crypto.get_master_key).
ITERATIONS = 300000
KEY_BYTES = 64
SALT = 'SyntheticSaltForKeepiqTests2026x'

OUT = Path(__file__).resolve().parent / 'synthetic'

VAULT_INFRA = '6a0000000000000000000001'
VAULT_LEGACY = '6a0000000000000000000002'
FOLDER_MAIL = '6b0000000000000000000001'
FOLDER_RELAYS = '6b0000000000000000000002'
FOLDER_OLD = '6b0000000000000000000003'

# The test vault, in plaintext. Synthetic data only.
VAULTS = [
    {'id': VAULT_INFRA, 'name': 'Infra', 'legacyKey': False},
    {'id': VAULT_LEGACY, 'name': 'Legacy', 'legacyKey': True},
]
FOLDERS = [
    {'id': FOLDER_MAIL, 'vaultId': VAULT_INFRA, 'parentId': None, 'name': 'Mail'},
    {'id': FOLDER_RELAYS, 'vaultId': VAULT_INFRA, 'parentId': FOLDER_MAIL, 'name': 'Relays'},
    {'id': FOLDER_OLD, 'vaultId': VAULT_LEGACY, 'parentId': None, 'name': 'Old kit'},
]
ITEMS = [
    {
        'id': '6c0000000000000000000001',
        'vaultId': VAULT_INFRA,
        'folderId': FOLDER_RELAYS,
        'name': 'SMTP relay',
        'login': 'relay@example.test',
        'url': 'smtp://mail.example.test',
        'urls': ['smtp://mail.example.test', 'smtps://backup.example.test'],
        'description': 'Primary outbound relay.',
        'tags': ['mail', 'infra'],
        'password': 'T3st!pass',
        'customs': [
            {'name': 'API secret', 'type': 'password', 'value': 'sk-test-0123456789'},
            {'name': 'Port', 'type': 'text', 'value': '587'},
        ],
        # Every byte value once, so the attachment hash covers bytes above 0x7f.
        'attachments': [
            {'id': '6d0000000000000000000001', 'name': 'relay-cert.der', 'bytes': bytes(range(256))},
        ],
    },
    {
        'id': '6c0000000000000000000002',
        'vaultId': VAULT_INFRA,
        'folderId': None,
        'name': 'GitHub admin',
        'login': 'admin@example.test',
        'url': 'https://github.com',
        'urls': ['https://github.com'],
        'description': '',
        'tags': ['code'],
        'password': 'gh-Adm1n-pass',
        'customs': [
            {'name': 'One-time code', 'type': 'totp', 'value': 'JBSWY3DPEHPK3PXP'},
        ],
        'attachments': [
            {
                'id': '6d0000000000000000000002',
                'name': 'recovery-codes.txt',
                'bytes': 'a1b2-c3d4\ne5f6-g7h8\nnaïve-ü\n'.encode('utf-8'),
            },
        ],
    },
    {
        'id': '6c0000000000000000000003',
        'vaultId': VAULT_INFRA,
        'folderId': FOLDER_MAIL,
        'name': 'Broken attachment',
        'login': 'broken@example.test',
        'url': '',
        'urls': [],
        'description': 'Its attachment hash does not match.',
        'tags': [],
        'password': 'br0ken-pass',
        'customs': [],
        'attachments': [
            {'id': '6d0000000000000000000003', 'name': 'tampered.txt', 'bytes': b'original bytes', 'breakHash': True},
        ],
    },
    {
        'id': '6c0000000000000000000004',
        'vaultId': VAULT_INFRA,
        'folderId': None,
        'name': 'pw-canary-7f3a',
        'login': 'canary@example.test',
        'url': 'https://canary.example.test',
        'urls': ['https://canary.example.test'],
        'description': '',
        'tags': [],
        'password': 'canary-pass-7f3a',
        'customs': [],
        'attachments': [],
    },
    {
        'id': '6c0000000000000000000005',
        'vaultId': VAULT_LEGACY,
        'folderId': FOLDER_OLD,
        'name': 'Legacy router',
        'login': 'root',
        'url': 'http://192.0.2.1',
        'urls': ['http://192.0.2.1'],
        'description': 'Vault key wrapped with RSA PKCS#1 v1.5.',
        'tags': ['network'],
        'password': 'L3gacy-r0uter',
        'customs': [],
        'attachments': [],
    },
]


def load_upstream(path):
    sys.path.insert(0, str(Path(path).resolve()))
    from passwork_client import crypto, utils  # noqa: E402
    from passwork_client import PassworkClient  # noqa: E402
    return crypto, utils, PassworkClient


def write_json(rel, data):
    target = OUT / rel
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_text(json.dumps(data, indent=2, ensure_ascii=False) + '\n')


def generate(crypto, utils):
    from cryptography.hazmat.primitives import serialization
    from cryptography.hazmat.primitives.asymmetric import padding as padding_rsa

    master = crypto.get_master_key(
        {'salt': SALT, 'iterations': ITERATIONS, 'bytes': KEY_BYTES, 'digest': 'sha256'},
        MASTER_PASSWORD,
    )
    master_key = master['hashedString']
    write_json('master-key-options.json', {'masterKeyOptions': master['masterKeyOptions']})

    # Passwork's recorded user keys (passwork-python tests/mock_data) hold a
    # PKCS#1 `RSA PRIVATE KEY`; generate_rsa_keys writes PKCS#8. Both are
    # written, PKCS#1 as the main fixture.
    user = crypto.generate_rsa_keys()
    private = serialization.load_pem_private_key(user['private'].encode(), password=None)
    pkcs1 = private.private_bytes(
        serialization.Encoding.PEM,
        serialization.PrivateFormat.TraditionalOpenSSL,
        serialization.NoEncryption(),
    ).decode()
    for name, pem in (('users-keys.json', pkcs1), ('users-keys-pkcs8.json', user['private'])):
        write_json(name, {
            'id': '690000000000000000000001',
            'keys': {'public': user['public'], 'privateEncrypted': crypto.encrypt_aes(pem.encode(), master_key, True)},
        })
    public_key = serialization.load_pem_public_key(user['public'].encode())

    vault_keys = {}
    vault_rows = []
    for vault in VAULTS:
        key = crypto.generate_key()
        vault_keys[vault['id']] = key
        if vault['legacyKey']:
            wrapped = public_key.encrypt(key.encode(), padding_rsa.PKCS1v15())
        else:
            wrapped = crypto.rsa_encrypt(key, user['public'])
        salt = crypto.generate_salt()
        row = {
            'id': vault['id'],
            'name': vault['name'],
            'typeId': '685cfa5a3d0ba75d2f041972',
            'permissions': ['directory:read'],
            'masterKeyEncrypted': base64.b64encode(wrapped).decode(),
            'masterKeyHash': crypto.get_hash(f'{key}{salt}'),
            'salt': salt,
            'isVisible': True,
        }
        vault_rows.append(row)
        write_json(f"vaults/{vault['id']}.json", row)
    write_json('vaults.json', vault_rows)
    write_json('folders.json', FOLDERS)

    expected = {
        'masterPassword': MASTER_PASSWORD,
        'masterKey': master_key,
        'vaultKeys': vault_keys,
        'items': {},
    }
    item_rows = []
    for item in ITEMS:
        vault_key = vault_keys[item['vaultId']]
        item_key = crypto.generate_key()
        attachments = []
        expected_attachments = []
        for att in item['attachments']:
            enc = utils.encrypt_item_attachment(att['bytes'], item_key)
            good_hash = enc['hash']
            if att.get('breakHash'):
                enc['hash'] = hashlib.sha256(b'not the attachment').hexdigest()
            attachments.append({'id': att['id'], 'name': att['name'], **enc})
            expected_attachments.append({
                'id': att['id'],
                'name': att['name'],
                'base64': base64.b64encode(att['bytes']).decode(),
                'hashMatches': not att.get('breakHash', False),
                'hash': good_hash,
            })
        row = {
            'id': item['id'],
            'vaultId': item['vaultId'],
            'folderId': item['folderId'],
            'passwordEncrypted': crypto.encrypt_aes(item['password'], item_key),
            'keyEncrypted': crypto.encrypt_aes(item_key, vault_key),
            'customs': utils.encrypt_item_customs([dict(c) for c in item['customs']], item_key),
            'attachments': [{'id': a['id'], 'encryptedKey': a['encryptedKey'], 'name': a['name']} for a in attachments],
            'name': item['name'],
            'login': item['login'],
            'url': item['url'],
            'urls': item['urls'],
            'description': item['description'],
            'tags': item['tags'],
            'fieldsOrder': None,
            'isDeleted': False,
            'color': 0,
            'isFavorite': False,
            'vaultMasterKeyEncrypted': next(v['masterKeyEncrypted'] for v in vault_rows if v['id'] == item['vaultId']),
        }
        item_rows.append(row)
        write_json(f"items/{item['id']}.json", row)
        for att in attachments:
            write_json(f"attachments/{item['id']}/{att['id']}.json", att)
        expected['items'][item['id']] = {
            'name': item['name'],
            'password': item['password'],
            'itemKey': item_key,
            'customs': item['customs'],
            'attachments': expected_attachments,
        }

    write_json('items-search.json', {'items': item_rows})
    write_json('batch.json', {'responses': [{'statusCode': 200, 'body': row} for row in item_rows]})
    write_json('expected.json', expected)


def verify(crypto, utils, PassworkClient):
    """Read the fixtures back with passwork-python's own client and decrypt functions."""
    def read(rel):
        return json.loads((OUT / rel).read_text())

    def fake_call(method, endpoint, payload=None, headers=None):
        if method == 'GET' and endpoint == '/api/v1/users/master-key/options':
            return read('master-key-options.json')
        if method == 'GET' and endpoint == '/api/v1/users/keys':
            return read('users-keys.json')
        parts = endpoint.strip('/').split('/')
        if method == 'GET' and parts[:3] == ['api', 'v1', 'vaults'] and len(parts) == 4:
            return read(f'vaults/{parts[3]}.json')
        if method == 'GET' and parts[:3] == ['api', 'v1', 'items'] and len(parts) == 4:
            return read(f'items/{parts[3]}.json')
        if method == 'GET' and parts[:3] == ['api', 'v1', 'items'] and len(parts) == 6:
            return read(f'attachments/{parts[3]}/{parts[5]}.json')
        raise AssertionError(f'unexpected call {method} {endpoint}')

    expected = read('expected.json')
    client = PassworkClient('https://passwork.invalid')
    checks = 0
    with patch.object(PassworkClient, 'call', side_effect=fake_call):
        # MasterKeyManager.set_master_password: PBKDF2 (pbkdf2 module), then
        # decrypt_aes over privateEncrypted. A wrong key raises here.
        client.set_master_password(MASTER_PASSWORD)
        assert client.master_key == expected['masterKey'], 'master key differs'
        assert client.master_key_hash == hashlib.sha256(expected['masterKey'].encode()).hexdigest()
        checks += 2

        for vault_id, key in expected['vaultKeys'].items():
            assert client.get_vault_password(client.get_vault(vault_id)) == key, f'vault {vault_id}'
            checks += 1

        for item_id, want in expected['items'].items():
            item = client.get_item(item_id)
            assert item['name'] == want['name']
            assert item['password'] == want['password'], f'password of {want["name"]}'
            got_customs = [{'name': c['name'], 'type': c['type'], 'value': c['value']} for c in item.get('customs') or []]
            assert got_customs == want['customs'], f'customs of {want["name"]}'
            checks += 3
            key = utils.get_encryption_key(item['vaultMasterKeyEncrypted'], item['keyEncrypted'], client.user_private_key)
            assert key == want['itemKey']
            checks += 1
            for att in want['attachments']:
                data = client.get_item_attachment(item_id, att['id'])
                with tempfile.TemporaryDirectory() as tmp:
                    if att['hashMatches']:
                        utils.decrypt_and_save_item_attachment(data, key, tmp)
                        got = (Path(tmp) / att['name']).read_bytes()
                        assert got == base64.b64decode(att['base64']), f'attachment {att["name"]}'
                    else:
                        try:
                            utils.decrypt_and_save_item_attachment(data, key, tmp)
                        except Exception as err:  # noqa: BLE001
                            assert 'hashes are not equal' in str(err)
                        else:
                            raise AssertionError(f'broken attachment {att["name"]} passed its hash check')
                checks += 1

        pkcs8 = PassworkClient('https://passwork.invalid')
        with patch.object(PassworkClient, 'call', side_effect=lambda method, endpoint, *a, **k: read('users-keys-pkcs8.json')):
            pkcs8.set_master_key(expected['masterKey'])
        assert pkcs8.user_private_key.startswith('-----BEGIN PRIVATE KEY-----')
        assert client.user_private_key.startswith('-----BEGIN RSA PRIVATE KEY-----')
        for vault_id, key in expected['vaultKeys'].items():
            assert pkcs8.get_vault_password(read(f'vaults/{vault_id}.json')) == key, f'vault {vault_id} via PKCS#8'
            checks += 1

        wrong = PassworkClient('https://passwork.invalid')
        try:
            wrong.set_master_password('not-the-master-password')
        except Exception:  # noqa: BLE001
            checks += 1
        else:
            raise AssertionError('a wrong master password opened the private key')

    print(f'passwork-python read back the synthetic vault: {checks} checks passed')


def main():
    parser = argparse.ArgumentParser(description=__doc__.split('\n\n')[0])
    parser.add_argument('--passwork-python', required=True, help='path to a passwork-python clone')
    parser.add_argument('--verify-only', action='store_true', help='skip generation, only read back')
    args = parser.parse_args()
    crypto, utils, PassworkClient = load_upstream(args.passwork_python)
    if not args.verify_only:
        generate(crypto, utils)
    verify(crypto, utils, PassworkClient)


if __name__ == '__main__':
    main()
