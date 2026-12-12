// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
//
// Writes handover-webcrypto-vector.json: a payload sealed by WebCrypto the way
// the staff browser seals a handover item, for HandoverSealerTest.
// Usage: node tests/fixtures/generate-handover-vector.mjs > tests/fixtures/handover-webcrypto-vector.json
const { webcrypto: c } = await import('node:crypto')
const key = await c.subtle.generateKey({ name: 'AES-GCM', length: 256 }, true, ['encrypt'])
const raw = new Uint8Array(await c.subtle.exportKey('raw', key))
const iv = c.getRandomValues(new Uint8Array(12))
const itemId = '6f1c2a54-8a3e-4d2b-9c71-2f0b8d6e4a10'
const client = '0b7e1f42-5c9d-4e8a-a3b6-71d2c4f9e805'
const aad = new TextEncoder().encode(`keepiq-handover-v1|${itemId}|${client}`)
const payload = JSON.stringify({ fields: [{ label: 'API-sleutel', value: 'kq_test_9f8e7d6c5b4a' }, { label: 'Basis-URL', value: 'https://zuiddrecht.conduction.cloud/api' }] })
const ct = new Uint8Array(await c.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: aad }, key, new TextEncoder().encode(payload)))
const b = (u) => Buffer.from(u).toString('base64')
console.log(JSON.stringify({ itemId, client, key: b(raw), nonce: b(iv), ciphertext: b(ct) }, null, 2))
