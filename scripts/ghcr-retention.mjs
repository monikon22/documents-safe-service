#!/usr/bin/env node
// GHCR retention for the "<repository>-app" container package.
//
// Decision logic lives in planRetention() (pure, unit-tested). Everything else is
// thin I/O around it: list package versions, fetch the manifests of kept images,
// delete what the plan says (unless dry-run). No npm dependencies, Node 24+.

import { pathToFileURL } from 'node:url';
import { appendFileSync } from 'node:fs';

export const DEFAULT_POLICY = Object.freeze({
    keepRecent: 10,
    untaggedMaxAgeDays: 30,
    // Deployment / rollback markers: always kept, whatever their age.
    protectedTagsRegex: '^(prod|production|release|rollback|deploy)([-_.].+)?$',
    // Throw-away tags: removed once older than untaggedMaxAgeDays.
    temporaryTagsRegex: '^(pr|tmp|temp|cache|buildcache)[-_.].+$',
});

const SEMVER_RE = /^v?\d+\.\d+\.\d+$/;
const DAY_MS = 24 * 60 * 60 * 1000;
const INDEX_TYPES = [
    'application/vnd.oci.image.index.v1+json',
    'application/vnd.docker.distribution.manifest.list.v2+json',
];
const ACCEPT = [...INDEX_TYPES, 'application/vnd.oci.image.manifest.v1+json', 'application/vnd.docker.distribution.manifest.v2+json'].join(', ');

export function tagsOf(version) {
    return version.metadata?.container?.tags ?? [];
}

const short = (digest) => String(digest).replace('sha256:', '').slice(0, 12);

/**
 * Classifies every version and returns the "root" decisions (before child/attestation
 * protection): which versions are kept on their own merits, which are expired.
 * Exposed so the caller knows which manifests it must fetch.
 */
export function classifyVersions(versions, policy, now) {
    const protectedRe = new RegExp(policy.protectedTagsRegex);
    const temporaryRe = new RegExp(policy.temporaryTagsRegex);
    const cutoff = now.getTime() - policy.untaggedMaxAgeDays * DAY_MS;
    const decisions = new Map(); // id -> {version, keep, reason, kind}
    const regular = [];

    for (const version of versions) {
        const tags = tagsOf(version);
        const expired = new Date(version.created_at).getTime() < cutoff;
        const mark = (keep, kind, reason) => decisions.set(version.id, { version, keep, kind, reason });

        if (tags.length === 0) {
            mark(!expired, 'untagged', expired ? `untagged, older than ${policy.untaggedMaxAgeDays}d` : `untagged, younger than ${policy.untaggedMaxAgeDays}d`);
            continue;
        }
        const stable = tags.find((t) => t === 'latest' || SEMVER_RE.test(t));
        if (stable) {
            mark(true, 'protected', `stable tag "${stable}"`);
            continue;
        }
        const guarded = tags.find((t) => protectedRe.test(t));
        if (guarded) {
            mark(true, 'protected', `protected tag "${guarded}"`);
            continue;
        }
        if (tags.every((t) => temporaryRe.test(t))) {
            mark(!expired, 'temporary', expired ? `temporary tags [${tags.join(', ')}], older than ${policy.untaggedMaxAgeDays}d` : `temporary tags [${tags.join(', ')}], younger than ${policy.untaggedMaxAgeDays}d`);
            continue;
        }
        regular.push({ version, expired });
    }

    // Regular (commit SHA / branch) versions: newest N always stay; the rest go only once they are also old.
    regular.sort((a, b) => new Date(b.version.created_at) - new Date(a.version.created_at) || b.version.id - a.version.id);
    regular.forEach(({ version, expired }, index) => {
        const mark = (keep, reason) => decisions.set(version.id, { version, keep, kind: 'regular', reason });
        if (index < policy.keepRecent) mark(true, `one of the ${policy.keepRecent} most recent tagged versions (#${index + 1})`);
        else if (!expired) mark(true, `beyond the ${policy.keepRecent} most recent but younger than ${policy.untaggedMaxAgeDays}d`);
        else mark(false, `beyond the ${policy.keepRecent} most recent and older than ${policy.untaggedMaxAgeDays}d`);
    });

    return decisions;
}

/** Tagged-or-protected versions that stay on their own; their manifests must be resolved. */
export function selectKeptRoots(versions, policy, now) {
    return [...classifyVersions(versions, policy, now).values()].filter((d) => d.keep && tagsOf(d.version).length > 0).map((d) => d.version);
}

/**
 * Pure retention plan.
 * @param versions  package versions as returned by the GitHub Packages API
 * @param manifests Map|object: digest -> child digests (empty array for a leaf manifest).
 *                  Must contain every kept root; nested indexes must be present too.
 * @returns {{keep: Array, remove: Array}} entries {version, reason}
 */
export function planRetention(versions, manifests, policy, now) {
    const children = manifests instanceof Map ? manifests : new Map(Object.entries(manifests));
    const decisions = classifyVersions(versions, policy, now);

    // Walk the reference graph from every tagged kept version.
    const referencedBy = new Map(); // child digest -> root description
    for (const root of selectKeptRoots(versions, policy, now)) {
        if (!children.has(root.name)) {
            throw new Error(`manifest of kept version ${root.name} was not resolved; refusing to plan deletions`);
        }
        const label = `${short(root.name)} [${tagsOf(root).join(', ')}]`;
        const stack = [root.name];
        const seen = new Set(stack);
        while (stack.length > 0) {
            for (const child of children.get(stack.pop()) ?? []) {
                if (seen.has(child)) continue;
                seen.add(child);
                if (!referencedBy.has(child)) referencedBy.set(child, label);
                stack.push(child);
            }
        }
    }

    const keep = [];
    const remove = [];
    for (const decision of decisions.values()) {
        const { version } = decision;
        const owner = referencedBy.get(version.name);
        if (!decision.keep && owner) keep.push({ version, reason: `referenced by kept index/manifest ${owner} (child, attestation or provenance)` });
        else if (decision.keep) keep.push({ version, reason: decision.reason });
        else remove.push({ version, reason: decision.reason });
    }
    return { keep, remove };
}

export function parsePolicy(env) {
    const number = (name, fallback) => {
        const raw = env[name];
        if (raw === undefined || raw === '') return fallback;
        const value = Number(raw);
        if (!Number.isInteger(value) || value < 0) throw new Error(`${name} must be a non-negative integer, got "${raw}"`);
        return value;
    };
    const text = (name, fallback) => (env[name] === undefined || env[name] === '' ? fallback : env[name]);
    const policy = {
        keepRecent: number('KEEP_RECENT', DEFAULT_POLICY.keepRecent),
        untaggedMaxAgeDays: number('UNTAGGED_MAX_AGE_DAYS', DEFAULT_POLICY.untaggedMaxAgeDays),
        protectedTagsRegex: text('PROTECTED_TAGS_REGEX', DEFAULT_POLICY.protectedTagsRegex),
        temporaryTagsRegex: text('TEMPORARY_TAGS_REGEX', DEFAULT_POLICY.temporaryTagsRegex),
    };
    new RegExp(policy.protectedTagsRegex); // fail early on a bad regex
    new RegExp(policy.temporaryTagsRegex);
    return policy;
}

// ---------------------------------------------------------------- I/O

function nextLink(header) {
    const match = /<([^>]+)>;\s*rel="next"/.exec(header ?? '');
    return match ? match[1] : null;
}

async function githubJson(fetchImpl, token, url) {
    const response = await fetchImpl(url, {
        headers: { Authorization: `Bearer ${token}`, Accept: 'application/vnd.github+json', 'X-GitHub-Api-Version': '2022-11-28' },
    });
    if (!response.ok) throw new Error(`GET ${url} failed: ${response.status} ${await response.text()}`);
    return response;
}

export async function listVersions(fetchImpl, { apiUrl, token, scope, packageName }) {
    let url = `${apiUrl}/${scope}/packages/container/${encodeURIComponent(packageName)}/versions?per_page=100`;
    const all = [];
    while (url) {
        const response = await githubJson(fetchImpl, token, url);
        all.push(...(await response.json()));
        url = nextLink(response.headers.get('link'));
    }
    return all;
}

export async function resolveOwnerScope(fetchImpl, { apiUrl, token, owner, ownerType }) {
    const type = ownerType || (await (await githubJson(fetchImpl, token, `${apiUrl}/users/${owner}`)).json()).type;
    return type === 'Organization' ? `orgs/${owner}` : `users/${owner}`;
}

async function registryToken(fetchImpl, { registryUrl, token, actor, repositoryPath }) {
    const url = `${registryUrl}/token?service=ghcr.io&scope=repository:${repositoryPath}:pull`;
    const basic = Buffer.from(`${actor || 'github'}:${token}`).toString('base64');
    const response = await fetchImpl(url, { headers: { Authorization: `Basic ${basic}` } });
    if (response.ok) return (await response.json()).token;
    // GHCR also accepts the base64-encoded token as a bearer credential.
    return Buffer.from(token).toString('base64');
}

/** Fetches manifests of the kept roots (and nested indexes) and returns Map(digest -> child digests). */
export async function resolveManifests(fetchImpl, roots, { registryUrl, token, actor, repositoryPath }) {
    const bearer = await registryToken(fetchImpl, { registryUrl, token, actor, repositoryPath });
    const result = new Map();
    const queue = roots.map((r) => r.name);
    while (queue.length > 0) {
        const digest = queue.shift();
        if (result.has(digest)) continue;
        const response = await fetchImpl(`${registryUrl}/v2/${repositoryPath}/manifests/${digest}`, {
            headers: { Authorization: `Bearer ${bearer}`, Accept: ACCEPT },
        });
        if (!response.ok) throw new Error(`manifest ${digest} could not be fetched: ${response.status}`);
        const manifest = await response.json();
        const entries = Array.isArray(manifest.manifests) ? manifest.manifests : [];
        result.set(digest, entries.map((e) => e.digest));
        for (const entry of entries) {
            if (INDEX_TYPES.includes(entry.mediaType)) queue.push(entry.digest);
        }
    }
    return result;
}

export async function deleteVersions(fetchImpl, removals, { apiUrl, token, scope, packageName, dryRun, log }) {
    const failures = [];
    for (const { version, reason } of removals) {
        const label = `${version.id} ${short(version.name)} [${tagsOf(version).join(', ') || 'untagged'}]`;
        if (dryRun) {
            log(`DRY-RUN would delete ${label}: ${reason}`);
            continue;
        }
        const url = `${apiUrl}/${scope}/packages/container/${encodeURIComponent(packageName)}/versions/${version.id}`;
        const response = await fetchImpl(url, {
            method: 'DELETE',
            headers: { Authorization: `Bearer ${token}`, Accept: 'application/vnd.github+json', 'X-GitHub-Api-Version': '2022-11-28' },
        });
        if (response.ok || response.status === 404) {
            log(`DELETED ${label}: ${reason}`);
        } else {
            failures.push(`${label}: ${response.status}`);
            log(`::error::failed to delete ${label}: ${response.status}`);
        }
    }
    return failures;
}

export async function run(env, { fetchImpl = fetch, now = new Date(), log = console.log } = {}) {
    const token = env.GITHUB_TOKEN;
    if (!token) throw new Error('GITHUB_TOKEN is required');
    const repository = (env.GITHUB_REPOSITORY ?? '').toLowerCase();
    const [owner, repo] = repository.split('/');
    if (!owner || !repo) throw new Error('GITHUB_REPOSITORY must be "owner/repository"');

    const packageName = (env.PACKAGE_NAME || `${repo}-app`).toLowerCase();
    const apiUrl = (env.GITHUB_API_URL || 'https://api.github.com').replace(/\/$/, '');
    const registryUrl = (env.REGISTRY_URL || 'https://ghcr.io').replace(/\/$/, '');
    const dryRun = (env.DRY_RUN ?? 'true').toLowerCase() !== 'false'; // anything but an explicit "false" is a dry run
    const policy = parsePolicy(env);

    log(`Package: ghcr.io/${owner}/${packageName} | mode: ${dryRun ? 'DRY-RUN (nothing is deleted)' : 'DELETE'}`);
    log(`Policy: ${JSON.stringify(policy)}`);

    const scope = await resolveOwnerScope(fetchImpl, { apiUrl, token, owner, ownerType: env.OWNER_TYPE });
    const versions = await listVersions(fetchImpl, { apiUrl, token, scope, packageName });
    log(`Found ${versions.length} package version(s) via ${scope}`);

    const roots = selectKeptRoots(versions, policy, now);
    const manifests = await resolveManifests(fetchImpl, roots, { registryUrl, token, actor: env.GITHUB_ACTOR, repositoryPath: `${owner}/${packageName}` });
    const { keep, remove } = planRetention(versions, manifests, policy, now);

    log('::group::Kept versions');
    for (const { version, reason } of keep) log(`KEEP   ${version.id} ${short(version.name)} [${tagsOf(version).join(', ') || 'untagged'}] created ${version.created_at}: ${reason}`);
    log('::endgroup::');
    log('::group::Versions to delete');
    for (const { version, reason } of remove) log(`REMOVE ${version.id} ${short(version.name)} [${tagsOf(version).join(', ') || 'untagged'}] created ${version.created_at}: ${reason}`);
    log('::endgroup::');

    const failures = await deleteVersions(fetchImpl, remove, { apiUrl, token, scope, packageName, dryRun, log });
    const summary = `Kept ${keep.length}, ${dryRun ? 'would delete' : 'deleted'} ${remove.length - failures.length}, failed ${failures.length} (of ${versions.length}).`;
    log(summary);
    if (env.GITHUB_STEP_SUMMARY) {
        appendFileSync(env.GITHUB_STEP_SUMMARY, `### GHCR retention (${dryRun ? 'dry-run' : 'delete'})\n\n\`ghcr.io/${owner}/${packageName}\`: ${summary}\n`);
    }
    if (failures.length > 0) throw new Error(`${failures.length} deletion(s) failed`);
    return { keep, remove, dryRun };
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    run(process.env).catch((error) => {
        console.error(`::error::${error.message}`);
        process.exit(1);
    });
}
