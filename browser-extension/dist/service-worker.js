var __defProp = Object.defineProperty;
var __export = (target, all) => {
  for (var name in all)
    __defProp(target, name, { get: all[name], enumerable: true });
};

// browser-extension/src/lib/api.js
var api_exports = {};
__export(api_exports, {
  clearConfig: () => clearConfig,
  createSecret: () => createSecret,
  fetchActiveSuite: () => fetchActiveSuite,
  getSecret: () => getSecret,
  loadConfig: () => loadConfig,
  match: () => match,
  pair: () => pair,
  passkeyTypeId: () => passkeyTypeId,
  saveConfig: () => saveConfig,
  typeIdByName: () => typeIdByName,
  unpair: () => unpair,
  updateSecret: () => updateSecret
});
var CONFIG_KEY = "doriath.config";
async function loadConfig() {
  const data = await chrome.storage.local.get(CONFIG_KEY);
  return data[CONFIG_KEY] || null;
}
async function saveConfig(config) {
  await chrome.storage.local.set({ [CONFIG_KEY]: config });
}
async function clearConfig() {
  await chrome.storage.local.remove(CONFIG_KEY);
}
function authHeader(config) {
  return "Basic " + btoa(`${config.user}:${config.appPassword}`);
}
function base(config) {
  return String(config.url).replace(/\/+$/, "");
}
async function request(config, method, path, body) {
  const res = await fetch(base(config) + "/index.php/apps/doriath" + path, {
    method,
    headers: {
      Authorization: authHeader(config),
      "Content-Type": "application/json",
      "OCS-APIRequest": "true",
      Accept: "application/json"
    },
    body: body ? JSON.stringify(body) : void 0
  });
  if (!res.ok) {
    const text = await res.text().catch(() => "");
    const err = new Error(`Doriath ${method} ${path} failed (${res.status})`);
    err.status = res.status;
    err.body = text;
    throw err;
  }
  if (res.status === 204) return null;
  return res.json();
}
function pair(config) {
  return request(config, "POST", "/api/v1/extension/pair");
}
function unpair(config) {
  return request(config, "POST", "/api/v1/extension/unpair");
}
async function fetchActiveSuite(config) {
  const suites = await request(config, "GET", "/api/v1/suites");
  const list = Array.isArray(suites) ? suites : suites.items || [];
  const active = list.find((s) => s.status === "active");
  if (!active) throw new Error("no active encryption suite");
  return active;
}
async function match(config, host) {
  const data = await request(config, "GET", "/api/v1/extension/match?host=" + encodeURIComponent(host));
  return data.items || [];
}
function getSecret(config, id) {
  return request(config, "GET", "/api/v1/secrets/" + encodeURIComponent(id));
}
function createSecret(config, body) {
  return request(config, "POST", "/api/v1/secrets", body);
}
function updateSecret(config, id, body) {
  return request(config, "PUT", "/api/v1/secrets/" + encodeURIComponent(id), body);
}
async function typeIdByName(config, name) {
  const types = await request(config, "GET", "/api/v1/secret-types");
  const list = Array.isArray(types) ? types : types.items || [];
  const match2 = list.find((t) => t.name === name || t.slug === name);
  return match2 ? match2.id : null;
}
function passkeyTypeId(config) {
  return typeIdByName(config, "passkey");
}

// browser-extension/src/lib/vault.js
var vault_exports = {};
__export(vault_exports, {
  activeSuiteId: () => activeSuiteId,
  armIdleLock: () => armIdleLock,
  decryptField: () => decryptField,
  decryptSecret: () => decryptSecret,
  encryptField: () => encryptField,
  isUnlocked: () => isUnlocked,
  lock: () => lock,
  unlock: () => unlock
});

// src/crypto/envelope.js
var ENVELOPE_VERSION = 1;
var SALT_LENGTH = 16;
var IV_LENGTH = 12;
var TAG_LENGTH = 16;
var HEADER_LENGTH = 4 + SALT_LENGTH + IV_LENGTH;
function decodeEnvelope(base64) {
  const raw = Uint8Array.from(atob(base64), (c) => c.charCodeAt(0));
  if (raw.byteLength < HEADER_LENGTH + TAG_LENGTH) {
    throw new Error("Envelope too short");
  }
  const view = new DataView(raw.buffer, raw.byteOffset, raw.byteLength);
  const version = view.getUint32(0, false);
  if (version !== ENVELOPE_VERSION) {
    throw new Error(`Unsupported envelope version: ${version}`);
  }
  const salt = raw.slice(4, 4 + SALT_LENGTH);
  const iv = raw.slice(4 + SALT_LENGTH, 4 + SALT_LENGTH + IV_LENGTH);
  const ciphertextWithTag = raw.slice(HEADER_LENGTH);
  return { version, salt, iv, ciphertextWithTag };
}

// src/crypto/aes.js
var PBKDF2_ITERATIONS = 6e5;
async function deriveAesKey(password, salt) {
  const encoder = new TextEncoder();
  const keyMaterial = await crypto.subtle.importKey(
    "raw",
    encoder.encode(password),
    "PBKDF2",
    false,
    ["deriveKey"]
  );
  return crypto.subtle.deriveKey(
    {
      name: "PBKDF2",
      salt,
      iterations: PBKDF2_ITERATIONS,
      hash: "SHA-256"
    },
    keyMaterial,
    { name: "AES-GCM", length: 256 },
    false,
    ["encrypt", "decrypt"]
  );
}
async function decryptPrivateKey(envelope, password) {
  const { salt, iv, ciphertextWithTag } = decodeEnvelope(envelope);
  const key = await deriveAesKey(password, salt);
  const plaintext = await crypto.subtle.decrypt(
    { name: "AES-GCM", iv },
    key,
    ciphertextWithTag
  );
  return new TextDecoder().decode(plaintext);
}

// src/crypto/rsa.js
var RSA_BLOCK_SIZE = 512;
var RSA_CHUNK_SIZE = 446;
async function importPrivateKey(pem) {
  const pemBody = pem.replace(/-----BEGIN PRIVATE KEY-----/, "").replace(/-----END PRIVATE KEY-----/, "").replace(/-----BEGIN RSA PRIVATE KEY-----/, "").replace(/-----END RSA PRIVATE KEY-----/, "").replace(/\s/g, "");
  const binary = Uint8Array.from(atob(pemBody), (c) => c.charCodeAt(0));
  return crypto.subtle.importKey(
    "pkcs8",
    binary,
    { name: "RSA-OAEP", hash: "SHA-256" },
    false,
    // extractable = false — security critical
    ["decrypt"]
  );
}
function readDerLength(der, offset) {
  const first = der[offset];
  if ((first & 128) === 0) {
    return { length: first, headerEnd: offset + 1 };
  }
  const numBytes = first & 127;
  let length = 0;
  for (let i = 0; i < numBytes; i++) {
    length = length << 8 | der[offset + 1 + i];
  }
  return { length, headerEnd: offset + 1 + numBytes };
}
function extractSpkiFromCertificate(certDer) {
  const SEQUENCE = 48;
  const CONTEXT_0 = 160;
  if (certDer[0] !== SEQUENCE) {
    throw new Error("Not a DER SEQUENCE (certificate expected)");
  }
  const { headerEnd } = readDerLength(certDer, 1);
  if (certDer[headerEnd] !== SEQUENCE) {
    throw new Error("Malformed certificate: tbsCertificate not a SEQUENCE");
  }
  const tbs = readDerLength(certDer, headerEnd + 1);
  let pos = tbs.headerEnd;
  const tbsEnd = tbs.headerEnd + tbs.length;
  const fields = [];
  while (pos < tbsEnd) {
    const tag = certDer[pos];
    const { length, headerEnd: contentStart } = readDerLength(certDer, pos + 1);
    const fieldEnd = contentStart + length;
    fields.push({ tag, start: pos, contentStart, end: fieldEnd });
    pos = fieldEnd;
  }
  const hasVersion = fields.length > 0 && fields[0].tag === CONTEXT_0;
  const spkiIndex = hasVersion ? 6 : 5;
  const spki = fields[spkiIndex];
  if (spki === void 0 || certDer[spki.start] !== SEQUENCE) {
    throw new Error("Could not locate SubjectPublicKeyInfo in certificate");
  }
  return certDer.slice(spki.start, spki.end);
}
async function importPublicKey(pem) {
  const isCertificate = /-----BEGIN CERTIFICATE-----/.test(pem);
  const pemBody = pem.replace(/-----BEGIN PUBLIC KEY-----/, "").replace(/-----END PUBLIC KEY-----/, "").replace(/-----BEGIN CERTIFICATE-----/, "").replace(/-----END CERTIFICATE-----/, "").replace(/\s/g, "");
  let spki = Uint8Array.from(atob(pemBody), (c) => c.charCodeAt(0));
  if (isCertificate === true) {
    spki = extractSpkiFromCertificate(spki);
  }
  return crypto.subtle.importKey(
    "spki",
    spki,
    { name: "RSA-OAEP", hash: "SHA-256" },
    false,
    ["encrypt"]
  );
}
async function rsaEncrypt(plaintext, publicKey2) {
  const encoder = new TextEncoder();
  const data = encoder.encode(plaintext);
  const chunks = [];
  for (let i = 0; i < data.length; i += RSA_CHUNK_SIZE) {
    chunks.push(data.slice(i, i + RSA_CHUNK_SIZE));
  }
  if (chunks.length === 0) {
    chunks.push(new Uint8Array(0));
  }
  const result = new Uint8Array(4 + chunks.length * RSA_BLOCK_SIZE);
  const view = new DataView(result.buffer);
  view.setUint32(0, chunks.length, false);
  for (let i = 0; i < chunks.length; i++) {
    const encrypted = new Uint8Array(
      await crypto.subtle.encrypt(
        { name: "RSA-OAEP" },
        publicKey2,
        chunks[i]
      )
    );
    result.set(encrypted, 4 + i * RSA_BLOCK_SIZE);
  }
  return btoa(String.fromCharCode(...result));
}
async function rsaDecrypt(ciphertext, privateKey) {
  const raw = Uint8Array.from(atob(ciphertext), (c) => c.charCodeAt(0));
  const view = new DataView(raw.buffer, raw.byteOffset, raw.byteLength);
  const chunkCount = view.getUint32(0, false);
  let plaintext = "";
  const decoder = new TextDecoder();
  for (let i = 0; i < chunkCount; i++) {
    const block = raw.slice(4 + i * RSA_BLOCK_SIZE, 4 + (i + 1) * RSA_BLOCK_SIZE);
    const decrypted = await crypto.subtle.decrypt(
      { name: "RSA-OAEP" },
      privateKey,
      block
    );
    plaintext += decoder.decode(decrypted);
  }
  return plaintext;
}

// browser-extension/src/lib/vault.js
var cryptoKey = null;
var publicKey = null;
var suiteId = null;
var idleTimer = null;
function isUnlocked() {
  return cryptoKey !== null;
}
function activeSuiteId() {
  return suiteId;
}
async function unlock(config, masterPassword) {
  const suite = await fetchActiveSuite(config);
  const pem = await decryptPrivateKey(suite.privateKey, masterPassword);
  cryptoKey = await importPrivateKey(pem);
  publicKey = await importPublicKey(suite.certificate);
  suiteId = suite.id;
}
function lock() {
  cryptoKey = null;
  publicKey = null;
  suiteId = null;
  if (idleTimer) {
    clearTimeout(idleTimer);
    idleTimer = null;
  }
}
async function decryptField(ciphertext) {
  if (!cryptoKey) throw new Error("vault is locked");
  if (!ciphertext) return "";
  return rsaDecrypt(ciphertext, cryptoKey);
}
async function decryptSecret(secret) {
  const [login, value] = await Promise.all([
    decryptField(secret.login || ""),
    decryptField(secret.key || "")
  ]);
  return { login, secret: value };
}
async function encryptField(plaintext) {
  if (!publicKey) throw new Error("vault is locked");
  if (!plaintext) return "";
  return rsaEncrypt(plaintext, publicKey);
}
function armIdleLock(idleMs2) {
  if (idleTimer) clearTimeout(idleTimer);
  if (!idleMs2 || idleMs2 <= 0) return;
  idleTimer = setTimeout(() => lock(), idleMs2);
}

// browser-extension/src/lib/match.js
var MULTI_LABEL_SUFFIXES = /* @__PURE__ */ new Set([
  "co.uk",
  "org.uk",
  "gov.uk",
  "ac.uk",
  "co.jp",
  "or.jp",
  "ne.jp",
  "com.au",
  "net.au",
  "org.au",
  "com.br",
  "co.nz",
  "co.za",
  "com.mx",
  "co.in",
  "gov.nl"
  // Dutch government (the primary audience)
]);
function hostOf(input) {
  if (!input) return "";
  const value = String(input).trim();
  try {
    const withScheme = /^[a-z]+:\/\//i.test(value) ? value : "https://" + value;
    return new URL(withScheme).hostname.toLowerCase();
  } catch {
    return "";
  }
}
function registrableDomain(host) {
  const h = hostOf(host);
  if (!h || h.indexOf(".") === -1) return h;
  const parts = h.split(".");
  const lastTwo = parts.slice(-2).join(".");
  const lastThree = parts.slice(-3).join(".");
  if (parts.length >= 3 && MULTI_LABEL_SUFFIXES.has(lastTwo)) {
    return lastThree;
  }
  return lastTwo;
}
function matchScore(secret, targetHost) {
  const target = hostOf(targetHost);
  if (!target) return 0;
  const targetReg = registrableDomain(target);
  const secretHost = hostOf(secret.url);
  if (secretHost) {
    if (secretHost === target) return 100;
    if (registrableDomain(secretHost) === targetReg && targetReg) return 80;
  }
  const name = (secret.name || "").toLowerCase();
  if (targetReg && name.includes(targetReg)) return 40;
  const label = targetReg.split(".")[0];
  if (label && label.length >= 3 && name.includes(label)) return 20;
  return 0;
}
function matchSecrets(secrets, targetHost) {
  return (secrets || []).map((s) => ({ ...s, _score: matchScore(s, targetHost) })).filter((s) => s._score > 0).sort((a, b) => b._score - a._score);
}

// browser-extension/src/passkey/cbor.js
function encodeType(major, value) {
  if (value < 24) return Uint8Array.of(major << 5 | value);
  if (value < 256) return Uint8Array.of(major << 5 | 24, value);
  if (value < 65536) return Uint8Array.of(major << 5 | 25, value >> 8, value & 255);
  return Uint8Array.of(
    major << 5 | 26,
    value >>> 24 & 255,
    value >>> 16 & 255,
    value >>> 8 & 255,
    value & 255
  );
}
function concat(chunks) {
  let len = 0;
  for (const c of chunks) len += c.length;
  const out = new Uint8Array(len);
  let off = 0;
  for (const c of chunks) {
    out.set(c, off);
    off += c.length;
  }
  return out;
}
function cborEncode(value) {
  if (typeof value === "number" && Number.isInteger(value)) {
    return value >= 0 ? encodeType(0, value) : encodeType(1, -value - 1);
  }
  if (value instanceof Uint8Array) {
    return concat([encodeType(2, value.length), value]);
  }
  if (typeof value === "string") {
    const bytes = new TextEncoder().encode(value);
    return concat([encodeType(3, bytes.length), bytes]);
  }
  if (Array.isArray(value)) {
    return concat([encodeType(4, value.length), ...value.map(cborEncode)]);
  }
  if (value instanceof Map) {
    const parts = [encodeType(5, value.size)];
    for (const [k, v] of value.entries()) {
      parts.push(cborEncode(k), cborEncode(v));
    }
    return concat(parts);
  }
  throw new Error("cbor: unsupported value " + typeof value);
}
function rawEcdsaToDer(raw) {
  const half = raw.length / 2;
  const derInt = (bytes) => {
    let i = 0;
    while (i < bytes.length - 1 && bytes[i] === 0) i++;
    let v = bytes.slice(i);
    if (v[0] & 128) {
      const padded = new Uint8Array(v.length + 1);
      padded.set(v, 1);
      v = padded;
    }
    return concat([Uint8Array.of(2, v.length), v]);
  };
  const r = derInt(raw.slice(0, half));
  const s = derInt(raw.slice(half));
  const body = concat([r, s]);
  return concat([Uint8Array.of(48, body.length), body]);
}

// browser-extension/src/passkey/webauthn.js
var ES256 = -7;
var AAGUID = new Uint8Array(16);
function b64urlEncode(bytes) {
  let s = "";
  for (const b of bytes) s += String.fromCharCode(b);
  return btoa(s).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
}
function b64urlDecode(str) {
  const pad = str.length % 4 === 0 ? "" : "=".repeat(4 - str.length % 4);
  const b642 = str.replace(/-/g, "+").replace(/_/g, "/") + pad;
  return Uint8Array.from(atob(b642), (c) => c.charCodeAt(0));
}
function toBytes(value) {
  if (value instanceof Uint8Array) return value;
  if (value instanceof ArrayBuffer) return new Uint8Array(value);
  if (Array.isArray(value)) return Uint8Array.from(value);
  if (typeof value === "string") return b64urlDecode(value);
  return new Uint8Array(0);
}
function concat2(chunks) {
  let len = 0;
  for (const c of chunks) len += c.length;
  const out = new Uint8Array(len);
  let off = 0;
  for (const c of chunks) {
    out.set(c, off);
    off += c.length;
  }
  return out;
}
async function sha256(bytes) {
  return new Uint8Array(await crypto.subtle.digest("SHA-256", bytes));
}
function pemFrom(b642, label) {
  return `-----BEGIN ${label}-----
${b642.match(/.{1,64}/g).join("\n")}
-----END ${label}-----
`;
}
function b64(buf) {
  let s = "";
  for (const b of new Uint8Array(buf)) s += String.fromCharCode(b);
  return btoa(s);
}
function u32be(n) {
  return Uint8Array.of(n >>> 24 & 255, n >>> 16 & 255, n >>> 8 & 255, n & 255);
}
function coseKeyFromRawPoint(raw) {
  const x = raw.slice(1, 33);
  const y = raw.slice(33, 65);
  const m = /* @__PURE__ */ new Map();
  m.set(1, 2);
  m.set(3, ES256);
  m.set(-1, 1);
  m.set(-2, x);
  m.set(-3, y);
  return cborEncode(m);
}
async function buildAuthData(rpId, flags, counter, attestedCredentialData) {
  const rpIdHash = await sha256(new TextEncoder().encode(rpId));
  const parts = [rpIdHash, Uint8Array.of(flags), u32be(counter)];
  if (attestedCredentialData) parts.push(attestedCredentialData);
  return concat2(parts);
}
var FLAG_UP = 1;
var FLAG_UV = 4;
var FLAG_AT = 64;
async function createCredential(options, origin) {
  const rpId = options.rp && options.rp.id || new URL(origin).hostname;
  const params = options.pubKeyCredParams || [];
  if (params.length && !params.some((p) => p.alg === ES256)) {
    throw new Error("unsupported-algorithm");
  }
  const keyPair = await crypto.subtle.generateKey({ name: "ECDSA", namedCurve: "P-256" }, true, ["sign", "verify"]);
  const rawPoint = new Uint8Array(await crypto.subtle.exportKey("raw", keyPair.publicKey));
  const pkcs8 = new Uint8Array(await crypto.subtle.exportKey("pkcs8", keyPair.privateKey));
  const privateKeyPem = pemFrom(b64(pkcs8), "PRIVATE KEY");
  const credentialId = crypto.getRandomValues(new Uint8Array(16));
  const clientData = {
    type: "webauthn.create",
    challenge: b64urlEncode(toBytes(options.challenge)),
    origin,
    crossOrigin: false
  };
  const clientDataJSON = new TextEncoder().encode(JSON.stringify(clientData));
  const cosePub = coseKeyFromRawPoint(rawPoint);
  const attestedCredentialData = concat2([
    AAGUID,
    Uint8Array.of(credentialId.length >> 8 & 255, credentialId.length & 255),
    credentialId,
    cosePub
  ]);
  const authData = await buildAuthData(rpId, FLAG_UP | FLAG_UV | FLAG_AT, 0, attestedCredentialData);
  const attObj = /* @__PURE__ */ new Map();
  attObj.set("fmt", "none");
  attObj.set("attStmt", /* @__PURE__ */ new Map());
  attObj.set("authData", authData);
  const attestationObject = cborEncode(attObj);
  const record = {
    credentialId: b64urlEncode(credentialId),
    rpId,
    rpName: options.rp && options.rp.name || rpId,
    userName: options.user && options.user.name || "",
    userDisplayName: options.user && options.user.displayName || "",
    userHandle: options.user ? b64urlEncode(toBytes(options.user.id)) : "",
    privateKey: privateKeyPem,
    algorithm: ES256,
    counter: 0
  };
  const credential = {
    id: record.credentialId,
    rawId: Array.from(credentialId),
    type: "public-key",
    response: {
      clientDataJSON: Array.from(clientDataJSON),
      attestationObject: Array.from(attestationObject)
    }
  };
  return { record, credential };
}
async function getAssertion(options, origin, stored) {
  const rpId = options.rpId || new URL(origin).hostname;
  const clientData = {
    type: "webauthn.get",
    challenge: b64urlEncode(toBytes(options.challenge)),
    origin,
    crossOrigin: false
  };
  const clientDataJSON = new TextEncoder().encode(JSON.stringify(clientData));
  const clientDataHash = await sha256(clientDataJSON);
  const nextCounter = stored.counter > 0 ? stored.counter + 1 : 0;
  const authData = await buildAuthData(rpId, FLAG_UP | FLAG_UV, nextCounter, null);
  const privateKey = await crypto.subtle.importKey(
    "pkcs8",
    pemToPkcs8(stored.privateKey),
    { name: "ECDSA", namedCurve: "P-256" },
    false,
    ["sign"]
  );
  const signed = new Uint8Array(await crypto.subtle.sign(
    { name: "ECDSA", hash: "SHA-256" },
    privateKey,
    concat2([authData, clientDataHash])
  ));
  const signature = rawEcdsaToDer(signed);
  const credIdBytes = b64urlDecode(stored.credentialId);
  const assertion = {
    id: stored.credentialId,
    rawId: Array.from(credIdBytes),
    type: "public-key",
    response: {
      clientDataJSON: Array.from(clientDataJSON),
      authenticatorData: Array.from(authData),
      signature: Array.from(signature),
      userHandle: stored.userHandle ? Array.from(b64urlDecode(stored.userHandle)) : null
    }
  };
  return { assertion, counter: nextCounter };
}
function pemToPkcs8(pem) {
  const b64body = pem.replace(/-----BEGIN [^-]+-----/, "").replace(/-----END [^-]+-----/, "").replace(/\s+/g, "");
  return Uint8Array.from(atob(b64body), (c) => c.charCodeAt(0));
}

// src/passkey/passkey.js
var REQUIRED_FIELDS = ["credentialId", "rpId", "privateKey"];
function buildPasskeyCredential(input) {
  if (input == null || typeof input !== "object") {
    return null;
  }
  for (const field of REQUIRED_FIELDS) {
    if (typeof input[field] !== "string" || input[field] === "") {
      return null;
    }
  }
  return {
    credentialId: String(input.credentialId),
    rpId: String(input.rpId),
    rpName: input.rpName != null ? String(input.rpName) : "",
    userName: input.userName != null ? String(input.userName) : "",
    userDisplayName: input.userDisplayName != null ? String(input.userDisplayName) : "",
    userHandle: input.userHandle != null ? String(input.userHandle) : "",
    privateKey: String(input.privateKey),
    algorithm: Number.isInteger(input.algorithm) ? input.algorithm : -7,
    counter: Number.isInteger(input.counter) ? input.counter : 0,
    transports: Array.isArray(input.transports) ? input.transports.map(String) : [],
    createdAt: typeof input.createdAt === "string" && input.createdAt !== "" ? input.createdAt : (/* @__PURE__ */ new Date()).toISOString()
  };
}
function serializePasskey(credential) {
  const canonical = buildPasskeyCredential(credential);
  return canonical === null ? null : JSON.stringify(canonical);
}
function parsePasskey(json) {
  if (typeof json !== "string" || json.trim() === "") {
    return null;
  }
  let raw;
  try {
    raw = JSON.parse(json);
  } catch {
    return null;
  }
  return buildPasskeyCredential(raw);
}

// browser-extension/src/passkey/orchestrator.js
function requestConsent(rpId, op) {
  return new Promise((resolve) => {
    const id = Math.floor(performance.now()) + ":" + rpId;
    const url = chrome.runtime.getURL("consent.html") + "?rp=" + encodeURIComponent(rpId) + "&op=" + encodeURIComponent(op) + "&id=" + encodeURIComponent(id);
    let settled = false;
    const listener = (msg) => {
      if (msg && msg.type === "passkey-consent-result" && msg.id === id) {
        settled = true;
        chrome.runtime.onMessage.removeListener(listener);
        resolve(!!msg.allow);
      }
    };
    chrome.runtime.onMessage.addListener(listener);
    chrome.windows.create({ url, type: "popup", width: 380, height: 260 }, (win) => {
      if (chrome.windows && chrome.windows.onRemoved) {
        const onClosed = (closedId) => {
          if (win && closedId === win.id && !settled) {
            chrome.windows.onRemoved.removeListener(onClosed);
            chrome.runtime.onMessage.removeListener(listener);
            resolve(false);
          }
        };
        chrome.windows.onRemoved.addListener(onClosed);
      }
    });
  });
}
function buildPasskeyOrchestrator({ api, vault, loadConfig: loadConfig2 }) {
  async function handleCreate(options, origin) {
    if (!vault.isUnlocked()) throw new Error("locked");
    const rpId = options.rp && options.rp.id || new URL(origin).hostname;
    if (!await requestConsent(rpId, "create")) throw new Error("declined");
    const { record, credential } = await createCredential(options, origin);
    const config = await loadConfig2();
    const typeId = await api.passkeyTypeId(config);
    const encryptedKey = await vault.encryptField(serializePasskey(record));
    await api.createSecret(config, {
      name: record.rpName || rpId,
      url: rpId,
      typeId,
      key: encryptedKey,
      encryptionSuiteId: vault.activeSuiteId()
    });
    return credential;
  }
  async function handleGet(options, origin) {
    if (!vault.isUnlocked()) throw new Error("locked");
    const rpId = options.rpId || new URL(origin).hostname;
    const config = await loadConfig2();
    const rows = await api.match(config, rpId);
    const allow = (options.allowCredentials || []).map((c) => encodeAllowId(c.id));
    let chosen = null;
    for (const row of rows) {
      let record;
      try {
        record = parsePasskey(await vault.decryptField(row.key));
      } catch {
        continue;
      }
      if (!record || record.rpId !== rpId) continue;
      if (allow.length && !allow.includes(record.credentialId)) continue;
      chosen = { row, record };
      break;
    }
    if (!chosen) throw new Error("no-credential");
    if (!await requestConsent(rpId, "get")) throw new Error("declined");
    const { assertion, counter } = await getAssertion(options, origin, chosen.record);
    if (counter > 0 && counter !== chosen.record.counter) {
      const updated = { ...chosen.record, counter };
      const encryptedKey = await vault.encryptField(serializePasskey(updated));
      await api.updateSecret(config, chosen.row.id, {
        name: chosen.row.name,
        url: chosen.row.url,
        typeId: chosen.row.typeId,
        key: encryptedKey,
        encryptionSuiteId: vault.activeSuiteId()
      });
    }
    return assertion;
  }
  return { handleCreate, handleGet };
}
function encodeAllowId(id) {
  if (typeof id === "string") return id;
  const bytes = Array.isArray(id) ? Uint8Array.from(id) : new Uint8Array(id);
  let s = "";
  for (const b of bytes) s += String.fromCharCode(b);
  return btoa(s).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
}

// browser-extension/src/passkey/registration.js
function fallThroughError(message) {
  return { name: "NotAllowedError", message: "Doriath: " + message };
}
function registerWebAuthnProxy(orchestrator) {
  const proxy = typeof chrome !== "undefined" ? chrome.webAuthenticationProxy : void 0;
  if (!proxy || !proxy.onCreateRequest) {
    return;
  }
  try {
    proxy.attach(() => {
    });
  } catch {
  }
  proxy.onCreateRequest.addListener(async (details) => {
    try {
      const options = JSON.parse(details.requestDetailsJson).publicKey || JSON.parse(details.requestDetailsJson);
      const credential = await orchestrator.handleCreate(options, originOf(details));
      proxy.completeCreateRequest({ requestId: details.requestId, responseJson: JSON.stringify(credential) });
    } catch (e) {
      proxy.completeCreateRequest({ requestId: details.requestId, error: fallThroughError(e.message || String(e)) });
    }
  });
  proxy.onGetRequest.addListener(async (details) => {
    try {
      const options = JSON.parse(details.requestDetailsJson).publicKey || JSON.parse(details.requestDetailsJson);
      const assertion = await orchestrator.handleGet(options, originOf(details));
      proxy.completeGetRequest({ requestId: details.requestId, responseJson: JSON.stringify(assertion) });
    } catch (e) {
      proxy.completeGetRequest({ requestId: details.requestId, error: fallThroughError(e.message || String(e)) });
    }
  });
}
function originOf(details) {
  if (details.origin) return details.origin;
  try {
    const rp = JSON.parse(details.requestDetailsJson);
    const rpId = rp.publicKey?.rp?.id || rp.publicKey?.rpId || rp.rp?.id || rp.rpId;
    return rpId ? "https://" + rpId : "";
  } catch {
    return "";
  }
}

// src/totp/totp.js
var TOTP_DEFAULTS = { algorithm: "SHA1", digits: 6, period: 30 };
var HASH_BY_ALGORITHM = {
  SHA1: "SHA-1",
  SHA256: "SHA-256",
  SHA512: "SHA-512"
};
var BASE32_ALPHABET = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
function base32Decode(input) {
  const clean = String(input ?? "").toUpperCase().replace(/=+$/, "").replace(/\s+/g, "");
  if (clean === "") {
    throw new Error("Empty base32 secret");
  }
  let bits = 0;
  let value = 0;
  const out = [];
  for (const char of clean) {
    const idx = BASE32_ALPHABET.indexOf(char);
    if (idx === -1) {
      throw new Error("Invalid base32 character");
    }
    value = value << 5 | idx;
    bits += 5;
    if (bits >= 8) {
      bits -= 8;
      out.push(value >>> bits & 255);
    }
  }
  if (out.length === 0) {
    throw new Error("Base32 secret too short");
  }
  return new Uint8Array(out);
}
function parseOtpauth(raw) {
  const value = String(raw ?? "").trim();
  if (value === "") {
    throw new Error("Empty TOTP seed");
  }
  if (!/^otpauth:\/\//i.test(value)) {
    base32Decode(value);
    return {
      secret: value.replace(/\s+/g, "").toUpperCase(),
      algorithm: TOTP_DEFAULTS.algorithm,
      digits: TOTP_DEFAULTS.digits,
      period: TOTP_DEFAULTS.period,
      issuer: null,
      account: null
    };
  }
  let url;
  try {
    url = new URL(value);
  } catch {
    throw new Error("Malformed otpauth URI");
  }
  if (url.host.toLowerCase() !== "totp") {
    throw new Error("Not an otpauth://totp URI");
  }
  const params = url.searchParams;
  const secretParam = params.get("secret");
  if (!secretParam) {
    throw new Error("otpauth URI has no secret");
  }
  base32Decode(secretParam);
  const algorithm = normaliseAlgorithm(params.get("algorithm"));
  const digits = normaliseDigits(params.get("digits"));
  const period = normalisePeriod(params.get("period"));
  const label = decodeURIComponent(url.pathname.replace(/^\//, ""));
  let account = label || null;
  let issuer = params.get("issuer");
  if (label.includes(":")) {
    const [labelIssuer, ...rest] = label.split(":");
    if (!issuer) {
      issuer = labelIssuer.trim() || null;
    }
    account = rest.join(":").trim() || null;
  }
  return {
    secret: secretParam.replace(/\s+/g, "").toUpperCase(),
    algorithm,
    digits,
    period,
    issuer: issuer || null,
    account
  };
}
function normaliseAlgorithm(raw) {
  if (raw == null || raw === "") {
    return TOTP_DEFAULTS.algorithm;
  }
  const token = String(raw).toUpperCase();
  if (!HASH_BY_ALGORITHM[token]) {
    throw new Error(`Unsupported TOTP algorithm: ${token}`);
  }
  return token;
}
function normaliseDigits(raw) {
  const n = parseInt(raw ?? "", 10);
  return n === 8 ? 8 : TOTP_DEFAULTS.digits;
}
function normalisePeriod(raw) {
  const n = parseInt(raw ?? "", 10);
  return Number.isFinite(n) && n > 0 ? n : TOTP_DEFAULTS.period;
}
async function generateTotp(params, epochMs = Date.now()) {
  const { secret, algorithm, digits, period } = params;
  const keyBytes = base32Decode(secret);
  const hash = HASH_BY_ALGORITHM[algorithm] ?? "SHA-1";
  const counter = Math.floor(epochMs / 1e3 / period);
  const counterBytes = new Uint8Array(8);
  let temp = counter;
  for (let i = 7; i >= 0; i--) {
    counterBytes[i] = temp & 255;
    temp = Math.floor(temp / 256);
  }
  const cryptoKey2 = await crypto.subtle.importKey(
    "raw",
    keyBytes,
    { name: "HMAC", hash: { name: hash } },
    false,
    ["sign"]
  );
  const sigBuffer = await crypto.subtle.sign("HMAC", cryptoKey2, counterBytes);
  const hmac = new Uint8Array(sigBuffer);
  const offset = hmac[hmac.length - 1] & 15;
  const binary = (hmac[offset] & 127) << 24 | (hmac[offset + 1] & 255) << 16 | (hmac[offset + 2] & 255) << 8 | hmac[offset + 3] & 255;
  const code = binary % 10 ** digits;
  return String(code).padStart(digits, "0");
}
function secondsRemaining(period, epochMs = Date.now()) {
  const epochSeconds = Math.floor(epochMs / 1e3);
  return period - epochSeconds % period;
}

// browser-extension/src/lib/totp-service.js
async function computeTotp(seed, now = void 0) {
  let params;
  try {
    params = parseOtpauth(seed);
  } catch {
    return { valid: false };
  }
  if (!params || !params.secret) {
    return { valid: false };
  }
  try {
    const epoch = now === void 0 ? void 0 : now;
    const code = epoch === void 0 ? await generateTotp(params) : await generateTotp(params, epoch);
    const remaining = epoch === void 0 ? secondsRemaining(params.period) : secondsRemaining(params.period, epoch);
    return { valid: true, code, secondsRemaining: remaining, period: params.period };
  } catch {
    return { valid: false };
  }
}

// browser-extension/src/background/service-worker.js
var passkey = buildPasskeyOrchestrator({ api: api_exports, vault: vault_exports, loadConfig });
registerWebAuthnProxy(passkey);
var DEFAULT_IDLE_MINUTES = 15;
var pendingCapture = null;
async function idleMs() {
  const config = await loadConfig();
  const minutes = config && config.idleMinutes || DEFAULT_IDLE_MINUTES;
  return minutes * 60 * 1e3;
}
async function touchActivity() {
  armIdleLock(await idleMs());
}
async function getState() {
  const config = await loadConfig();
  return {
    paired: !!config,
    unlocked: isUnlocked(),
    user: config ? config.user : null,
    url: config ? config.url : null
  };
}
async function doPair(payload) {
  const config = { url: payload.url, user: payload.user, appPassword: payload.appPassword };
  await pair(config);
  await saveConfig(config);
  return { ok: true };
}
async function doUnpair() {
  const config = await loadConfig();
  if (config) {
    try {
      await unpair(config);
    } catch {
    }
  }
  lock();
  await clearConfig();
  return { ok: true };
}
async function doUnlock(payload) {
  const config = await loadConfig();
  if (!config) throw new Error("not paired");
  await unlock(config, payload.masterPassword);
  await touchActivity();
  return { ok: true };
}
async function doMatch(payload) {
  const config = await loadConfig();
  if (!config) throw new Error("not paired");
  const rows = await match(config, payload.host);
  const ranked = matchSecrets(rows, payload.host);
  blobCache = new Map(ranked.map((r) => [r.id, r]));
  return ranked.map((r) => ({ id: r.id, name: r.name, url: r.url, typeId: r.typeId }));
}
var blobCache = /* @__PURE__ */ new Map();
async function doFill(payload) {
  if (!isUnlocked()) throw new Error("vault is locked");
  const row = blobCache.get(payload.id) || await getSecret(await loadConfig(), payload.id);
  const { login, secret } = await decryptSecret(row);
  await touchActivity();
  const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
  if (!tab) return { filled: false };
  const results = await chrome.tabs.sendMessage(tab.id, {
    type: "fill-credential",
    payload: { login, secret }
  }).catch(() => ({ filled: false }));
  let host = "";
  try {
    host = tab.url ? new URL(tab.url).hostname : "";
  } catch {
    host = "";
  }
  const totpCode = host ? await totpCodeForHost(host) : null;
  if (totpCode) {
    chrome.tabs.sendMessage(tab.id, { type: "fill-otp", payload: { code: totpCode } }).catch(() => {
    });
  }
  return { filled: !!results?.filled, totpCode };
}
async function doTotpForHost(payload) {
  if (!isUnlocked()) throw new Error("vault is locked");
  const config = await loadConfig();
  const totpTypeId = await typeIdByName(config, "totp");
  if (!totpTypeId) return { valid: false, none: true };
  const rows = matchSecrets(await match(config, payload.host), payload.host);
  const totp = rows.find((r) => r.typeId === totpTypeId);
  if (!totp) return { valid: false, none: true };
  const seed = await decryptField(totp.key);
  await touchActivity();
  return computeTotp(seed);
}
async function totpCodeForHost(host) {
  try {
    const result = await doTotpForHost({ host });
    return result.valid ? result.code : null;
  } catch {
    return null;
  }
}
async function doSaveCapture(payload) {
  if (!isUnlocked()) throw new Error("vault is locked");
  const config = await loadConfig();
  const encryptedKey = await encryptField(payload.secret);
  const encryptedLogin = await encryptField(payload.login || "");
  const body = {
    name: payload.name || hostOf(payload.host),
    url: payload.url || payload.host,
    key: encryptedKey,
    login: encryptedLogin,
    encryptionSuiteId: activeSuiteId()
  };
  if (payload.id) {
    await updateSecret(config, payload.id, body);
  } else {
    await createSecret(config, body);
  }
  pendingCapture = null;
  await touchActivity();
  return { ok: true };
}
function takePendingCapture() {
  return pendingCapture;
}
var handlers = {
  "get-state": getState,
  pair: doPair,
  unpair: doUnpair,
  unlock: doUnlock,
  lock: async () => {
    lock();
    blobCache = /* @__PURE__ */ new Map();
    return { ok: true };
  },
  match: doMatch,
  fill: doFill,
  "save-capture": doSaveCapture,
  "totp-for-host": doTotpForHost,
  "pending-capture": async () => ({ capture: takePendingCapture() }),
  // WebAuthn ceremonies relayed from the page-context shim (Firefox path).
  "webauthn-create": async (p) => ({ credential: await passkey.handleCreate(p.options, p.origin) }),
  "webauthn-get": async (p) => ({ assertion: await passkey.handleGet(p.options, p.origin) })
};
chrome.runtime.onMessage.addListener((msg, sender, sendResponse) => {
  if (msg?.type === "capture-credential") {
    pendingCapture = { ...msg.payload };
    sendResponse({ ok: true });
    return true;
  }
  const handler = handlers[msg?.type];
  if (!handler) return false;
  handler(msg.payload || {}).then((result) => sendResponse(result)).catch((e) => sendResponse({ error: e.message || String(e) }));
  return true;
});
if (chrome.idle && chrome.idle.onStateChanged) {
  chrome.idle.onStateChanged.addListener((state) => {
    if (state === "locked") {
      lock();
      blobCache = /* @__PURE__ */ new Map();
    }
  });
}
