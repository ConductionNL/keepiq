/**
 * Attaches the file Firefox Add-ons signed to the GitHub release of an extension version.
 *
 * Firefox Add-ons signs a submitted package after its review and publishes the signed file with a sha256 hash.
 * This script reads the versions of the add-on, picks the approved file of one version, checks the hash of the
 * download and checks that nothing but the signature (`META-INF/`) differs from the Firefox package of the release.
 * `npm run signed-firefox -- <version> <release package> <output file>` (spec `extension-store-release`).
 */
import { createHash } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import { mkdtempSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, relative } from 'node:path'
import { fileURLToPath } from 'node:url'

/** The add-on id in `browser_specific_settings.gecko`, as the Firefox Add-ons API takes it. */
export const ADDON_ID = 'keepiq@conduction.nl'

/** The entries a signature adds to a package; they are the only ones allowed to differ. */
export const SIGNATURE_PREFIX = 'META-INF/'

/** One version of the add-on as the Firefox Add-ons `versions` endpoint lists it. */
export interface AddonVersion {
	version: string
	file?: { url: string; hash: string; status: string }
}

/** The signed file of one version: where to download it and the hash it must have. */
export interface SignedFile {
	url: string
	hash: string
}

/** The versions endpoint of one add-on. */
export function versionsUrl(addonId: string = ADDON_ID): string {
	return `https://addons.mozilla.org/api/v5/addons/addon/${encodeURIComponent(addonId)}/versions/?page_size=50`
}

/**
 * The signed file of `version`, or an error saying why there is none yet: the version is not listed, has no file,
 * or Firefox Add-ons has not approved it (`public`).
 */
export function signedFileOf(versions: AddonVersion[], version: string): SignedFile {
	const found = versions.find((candidate) => candidate.version === version)
	if (found === undefined) throw new Error(`Firefox Add-ons lists no version ${version}`)
	if (found.file === undefined) throw new Error(`Version ${version} has no file yet`)
	if (found.file.status !== 'public') throw new Error(`Version ${version} is not approved yet (status ${found.file.status})`)
	return { url: found.file.url, hash: found.file.hash }
}

/** Whether `bytes` has the hash Firefox Add-ons published, written `sha256:<hex>`. */
export function hashMatches(bytes: Uint8Array, published: string): boolean {
	const [algorithm, digest] = published.split(':')
	if (algorithm !== 'sha256' || digest === undefined || digest === '') return false
	return createHash('sha256').update(bytes).digest('hex') === digest.toLowerCase()
}

/** The sha256 of every file under `dir`, keyed by its path relative to `dir`. */
export function hashTree(dir: string): Record<string, string> {
	const hashes: Record<string, string> = {}
	const walk = (current: string): void => {
		for (const name of readdirSync(current)) {
			const path = join(current, name)
			if (statSync(path).isDirectory()) walk(path)
			else hashes[relative(dir, path).split('\\').join('/')] = createHash('sha256').update(readFileSync(path)).digest('hex')
		}
	}
	walk(dir)
	return hashes
}

/** The paths outside the signature that the two packages do not share or hold different content for, sorted. */
export function differences(release: Record<string, string>, signed: Record<string, string>): string[] {
	const paths = new Set([...Object.keys(release), ...Object.keys(signed)])
	return [...paths]
		.filter((path) => !path.startsWith(SIGNATURE_PREFIX))
		.filter((path) => release[path] !== signed[path])
		.sort()
}

/** Unpack a package into a fresh directory. */
function unpack(file: string): string {
	const dir = mkdtempSync(join(tmpdir(), 'keepiq-xpi-'))
	execFileSync('unzip', ['-q', file, '-d', dir])
	return dir
}

/** Download, verify and write the signed file; throws when it cannot be trusted. */
export async function fetchSigned(version: string, releasePackage: string, outputFile: string): Promise<void> {
	const listing = await fetch(versionsUrl())
	if (!listing.ok) throw new Error(`Firefox Add-ons answered ${listing.status} for the version list`)
	const { results } = (await listing.json()) as { results: AddonVersion[] }
	const signed = signedFileOf(results, version)

	const download = await fetch(signed.url)
	if (!download.ok) throw new Error(`Firefox Add-ons answered ${download.status} for the signed file`)
	const bytes = new Uint8Array(await download.arrayBuffer())
	if (!hashMatches(bytes, signed.hash)) throw new Error(`The signed file of ${version} does not have the hash Firefox Add-ons publishes`)

	writeFileSync(outputFile, bytes)
	const changed = differences(hashTree(unpack(releasePackage)), hashTree(unpack(outputFile)))
	if (changed.length > 0) throw new Error(`The signed file differs from the release package outside the signature: ${changed.join(', ')}`)
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
	const [version, releasePackage, outputFile] = process.argv.slice(2)
	if (!version || !releasePackage || !outputFile) {
		console.error('usage: signed-firefox.ts <version> <release package> <output file>')
		process.exit(2)
	}
	fetchSigned(version, releasePackage, outputFile).catch((error: Error) => {
		console.error(error.message)
		process.exit(1)
	})
}
