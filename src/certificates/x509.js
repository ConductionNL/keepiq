/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Minimal client-side X.509 parser (certificate-lifecycle §5.2).
 *
 * Stored certificate secrets are ciphertext to the server (ADR-003) —
 * only the owner's browser, after unlocking, can read the PEM. This
 * module extracts the NON-SECRET display fields (subject, issuer,
 * serial, validity, fingerprint) from a decrypted PEM entirely
 * client-side, so they can be submitted as inventory metadata. It never
 * touches private-key material and parses only the certificate
 * structure it needs — no external ASN.1 library.
 *
 * @spec openspec/specs/certificate-lifecycle/spec.md#requirement-metadata-parsing-split-by-pem-readability
 */

import { decodeOid } from '../crypto/oid.js'
import { decodePem } from '../crypto/pem.js'

/** Common DN attribute OIDs → short labels. */
const DN_OIDS = {
	'2.5.4.3': 'CN',
	'2.5.4.6': 'C',
	'2.5.4.7': 'L',
	'2.5.4.8': 'ST',
	'2.5.4.10': 'O',
	'2.5.4.11': 'OU',
	'1.2.840.113549.1.9.1': 'emailAddress',
}

/**
 * Decode a PEM certificate body to DER bytes.
 *
 * @param {string} pem The PEM text.
 * @return {Uint8Array|null} DER bytes, or null when no certificate block exists.
 */
function pemToDer(pem) {
	const match =
		/-----BEGIN CERTIFICATE-----([\s\S]+?)-----END CERTIFICATE-----/.exec(
			pem || '',
		)
	if (!match) {
		return null
	}
	try {
		const b64 = match[1].replace(/[^A-Za-z0-9+/=]/g, '')
		const raw = atob(b64)
		const bytes = new Uint8Array(raw.length)
		for (let i = 0; i < raw.length; i++) {
			bytes[i] = raw.charCodeAt(i)
		}
		return bytes
	} catch (e) {
		return null
	}
}

/**
 * Decode a certificate for a trust decision: unlike the display parser,
 * which reads the first certificate of a bundle, the text must be exactly
 * one certificate block, so the key used later is the one checked here.
 *
 * @param {string} pem The PEM text.
 * @return {Uint8Array|null} DER bytes, or null for anything else.
 */
function strictPemToDer(pem) {
	try {
		return decodePem(pem, ['CERTIFICATE']).der
	} catch {
		return null
	}
}

/**
 * Read one DER TLV at an offset.
 *
 * @param {Uint8Array} bytes The DER buffer.
 * @param {number} offset Start offset.
 * @return {{tag: number, start: number, end: number, headerEnd: number}} TLV bounds
 *   (start/end delimit the VALUE bytes).
 */
function readTlv(bytes, offset) {
	const tag = bytes[offset]
	let cursor = offset + 1
	let length = bytes[cursor]
	cursor += 1
	if (length & 0x80) {
		const lengthBytes = length & 0x7f
		length = 0
		for (let i = 0; i < lengthBytes; i++) {
			length = length * 256 + bytes[cursor]
			cursor += 1
		}
	}
	return { tag, start: cursor, end: cursor + length, headerEnd: cursor }
}

/**
 * List the child TLVs of a constructed TLV.
 *
 * @param {Uint8Array} bytes The DER buffer.
 * @param {{start: number, end: number}} tlv The parent TLV.
 * @return {Array<{tag: number, start: number, end: number}>} Children in order.
 */
function children(bytes, tlv) {
	const out = []
	let cursor = tlv.start
	while (cursor < tlv.end) {
		const child = readTlv(bytes, cursor)
		out.push(child)
		cursor = child.end
	}
	return out
}

/**
 * Decode a printable/UTF8 string TLV.
 *
 * @param {Uint8Array} bytes The DER buffer.
 * @param {{start: number, end: number}} tlv The string TLV.
 * @return {string} The decoded text.
 */
function decodeString(bytes, tlv) {
	return new TextDecoder().decode(bytes.subarray(tlv.start, tlv.end))
}

/**
 * Render an X.501 Name (RDNSequence) as a readable DN string.
 *
 * @param {Uint8Array} bytes The DER buffer.
 * @param {{start: number, end: number}} nameTlv The Name TLV.
 * @return {string} e.g. "CN=example.org, O=Example".
 */
function decodeName(bytes, nameTlv) {
	return children(bytes, nameTlv)
		.flatMap((rdnSet) => children(bytes, rdnSet))
		.map((atv) => attributeText(bytes, atv))
		.filter((part) => part !== null)
		.join(', ')
}

/**
 * One AttributeTypeAndValue as `TYPE=value`, or null when it lacks either half.
 *
 * @param {Uint8Array} bytes The DER buffer.
 * @param {{start: number, end: number}} atv The AttributeTypeAndValue TLV.
 * @return {string|null}
 */
function attributeText(bytes, atv) {
	const [oidTlv, valueTlv] = children(bytes, atv)
	if (!oidTlv || !valueTlv) {
		return null
	}
	const oid = decodeOid(bytes, oidTlv)
	return `${DN_OIDS[oid] || oid}=${decodeString(bytes, valueTlv)}`
}

/**
 * Decode an ASN.1 Time (UTCTime or GeneralizedTime) to ISO-8601.
 *
 * @param {Uint8Array} bytes The DER buffer.
 * @param {{tag: number, start: number, end: number}} tlv The Time TLV.
 * @return {string|null} ISO timestamp, or null.
 */
function decodeTime(bytes, tlv) {
	const text = decodeString(bytes, tlv)
	let iso = null
	if (tlv.tag === 0x17 && /^\d{12}Z?$/.test(text.replace('Z', '') + '')) {
		// UTCTime YYMMDDHHMMSSZ — RFC 5280: YY < 50 → 20YY, else 19YY.
		const yy = parseInt(text.slice(0, 2), 10)
		const century = yy < 50 ? '20' : '19'
		iso = `${century}${text.slice(0, 2)}-${text.slice(2, 4)}-${text.slice(4, 6)}T${text.slice(6, 8)}:${text.slice(8, 10)}:${text.slice(10, 12)}Z`
	} else if (tlv.tag === 0x18) {
		// GeneralizedTime YYYYMMDDHHMMSSZ.
		iso = `${text.slice(0, 4)}-${text.slice(4, 6)}-${text.slice(6, 8)}T${text.slice(8, 10)}:${text.slice(10, 12)}:${text.slice(12, 14)}Z`
	}
	if (iso === null || isNaN(new Date(iso).getTime())) {
		return null
	}
	return iso
}

/**
 * Render an INTEGER TLV as uppercase hex.
 *
 * @param {Uint8Array} bytes The DER buffer.
 * @param {{start: number, end: number}} tlv The INTEGER TLV.
 * @return {string} Hex serial without leading zero byte.
 */
function decodeSerialHex(bytes, tlv) {
	let hex = ''
	for (let i = tlv.start; i < tlv.end; i++) {
		hex += bytes[i].toString(16).padStart(2, '0')
	}
	return hex.replace(/^00/, '').toUpperCase()
}

/**
 * The TLVs of the display fields of a certificate:
 * Certificate ::= SEQUENCE { tbsCertificate, signatureAlgorithm, signature },
 * and in the TBS an optional [0] EXPLICIT version, then serial, signature,
 * issuer, validity and subject.
 *
 * @param {Uint8Array} der The certificate (DER).
 * @return {{serial: object, issuer: object, subject: object, notBefore: object, notAfter: object}}
 */
function displayTlvsOf(der) {
	const [tbs] = children(der, readTlv(der, 0))
	const tbsChildren = children(der, tbs)
	const index = tbsChildren[0] && tbsChildren[0].tag === 0xa0 ? 1 : 0
	const [notBefore, notAfter] = children(der, tbsChildren[index + 3])
	return {
		serial: tbsChildren[index],
		issuer: tbsChildren[index + 2],
		subject: tbsChildren[index + 4],
		notBefore,
		notAfter,
	}
}

/**
 * Parse the non-secret display fields of a PEM certificate.
 *
 * @param {string} pem The decrypted PEM text (never sent anywhere by this module).
 * @return {Promise<object|null>} {subject, issuer, serial, fingerprintSha256,
 *   notBefore, notAfter} or null when the input is not a certificate.
 */
export async function parseCertificatePem(pem) {
	const der = pemToDer(pem)
	if (!der) {
		return null
	}
	try {
		const tlvs = displayTlvsOf(der)
		const fingerprint = await sha256Hex(der)
		return {
			subject: decodeName(der, tlvs.subject),
			issuer: decodeName(der, tlvs.issuer),
			serial: decodeSerialHex(der, tlvs.serial),
			fingerprintSha256: `sha256:${fingerprint}`,
			notBefore: decodeTime(der, tlvs.notBefore),
			notAfter: decodeTime(der, tlvs.notAfter),
		}
	} catch (e) {
		return null
	}
}

/**
 * The DER bytes of the SubjectPublicKeyInfo of a certificate.
 *
 * @param {Uint8Array} der The certificate DER.
 * @return {Uint8Array}
 */
function spkiOf(der) {
	const certificate = readTlv(der, 0)
	const tbsHeaderStart = certificate.start
	const tbs = readTlv(der, tbsHeaderStart)
	const fields = tbsFields(der, tbs)
	// The SPKI is the seventh field with an explicit version, else the sixth.
	const spki = fields[fields[0]?.tag === 0xa0 ? 6 : 5]
	if (!spki || spki.tag !== 0x30 || spki.end > tbs.end) {
		throw new Error('No SubjectPublicKeyInfo in the certificate')
	}
	return der.slice(spki.headerStart, spki.end)
}

/**
 * The fields of a TBSCertificate, each with the start of its header.
 *
 * @param {Uint8Array} der The certificate DER.
 * @param {{start: number, end: number}} tbs The TBSCertificate TLV.
 * @return {Array<{tag: number, start: number, end: number, headerStart: number}>}
 */
function tbsFields(der, tbs) {
	const fields = []
	let cursor = tbs.start
	while (cursor < tbs.end) {
		const field = readTlv(der, cursor)
		fields.push({ ...field, headerStart: cursor })
		cursor = field.end
	}
	return fields
}

/**
 * Whether the certificate `der` carries a valid RSA (PKCS #1 v1.5, SHA-256)
 * signature by the key of `issuerDer`. Checks the signature only, not dates
 * or extensions: enough to tell that the instance CA issued a certificate
 * (crypto-organisation-account-recovery D5).
 *
 * @param {Uint8Array} der The certificate to check.
 * @param {Uint8Array} issuerDer The issuer certificate.
 * @return {Promise<boolean>}
 */
async function issuedBy(der, issuerDer) {
	try {
		const certificate = readTlv(der, 0)
		const [tbs, , signature] = children(der, certificate)
		const tbsHeaderStart = certificate.start
		const tbsBytes = der.slice(tbsHeaderStart, tbs.end)
		// BIT STRING: the first value byte is the count of unused bits.
		const signatureBytes = der.slice(signature.start + 1, signature.end)
		const key = await crypto.subtle.importKey(
			'spki',
			spkiOf(issuerDer),
			{ name: 'RSASSA-PKCS1-v1_5', hash: 'SHA-256' },
			false,
			['verify'],
		)
		return await crypto.subtle.verify(
			'RSASSA-PKCS1-v1_5',
			key,
			signatureBytes,
			tbsBytes,
		)
	} catch {
		return false
	}
}

/**
 * Check that a certificate chains through `chain` (issuer first, root last)
 * to a root that signed itself, and read its fingerprint and public key from
 * the same bytes, so the caller encrypts to exactly the key that was checked.
 * The fingerprint is the value the server shows as
 * RecoveryKeyService::fingerprint().
 *
 * @param {string} certificatePem The leaf certificate.
 * @param {Array<string>} chain The issuer certificates, nearest first.
 * @return {Promise<{fingerprint: string, spki: Uint8Array}|null>} The leaf's
 *   SHA-256 (hex) and SubjectPublicKeyInfo (DER), or null when it does not chain.
 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-users-enrol-by-wrapping-their-own-key-to-the-recovery-certificate
 */
export async function verifiedCertificate(certificatePem, chain) {
	const der = strictPemToDer(certificatePem)
	if (der === null || !Array.isArray(chain) || chain.length === 0) {
		return null
	}
	let current = der
	for (const issuerPem of chain) {
		const issuer = strictPemToDer(issuerPem)
		if (issuer === null || !(await issuedBy(current, issuer))) {
			return null
		}
		current = issuer
	}
	if (!(await issuedBy(current, current))) {
		return null
	}
	try {
		return { fingerprint: await sha256Hex(der), spki: spkiOf(der) }
	} catch {
		return null
	}
}

/**
 * @param {Uint8Array} der DER bytes.
 * @return {Promise<string>} Lowercase hex SHA-256.
 */
async function sha256Hex(der) {
	const digest = await crypto.subtle.digest('SHA-256', der)
	return Array.from(new Uint8Array(digest))
		.map((b) => b.toString(16).padStart(2, '0'))
		.join('')
}
