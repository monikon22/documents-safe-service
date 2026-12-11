import { test } from 'node:test';
import assert from 'node:assert/strict';

import { DEFAULT_POLICY, listVersions, parsePolicy, planRetention, resolveManifests, run, selectKeptRoots } from '../ghcr-retention.mjs';

const NOW = new Date('2026-12-11T00:00:00Z');
const daysAgo = (d) => new Date(NOW.getTime() - d * 86400000).toISOString();
const policy = { ...DEFAULT_POLICY };

const digestOf = (n) => `sha256:${String(n).padStart(64, '0')}`;
function version(n, tags, ageDays) {
    return { id: 1000 + n, name: digestOf(n), created_at: daysAgo(ageDays), metadata: { package_type: 'container', container: { tags } } };
}
const ids = (entries) => entries.map((e) => e.version.id).sort((a, b) => a - b);

function plan(versions, manifests = {}, overrides = {}) {
    const m = {};
    for (const v of versions) if (tagsOf(v).length && !(v.name in manifests)) m[v.name] = [];
    return planRetention(versions, { ...m, ...manifests }, { ...policy, ...overrides }, NOW);
}
const tagsOf = (v) => v.metadata.container.tags;

test('keeps the N most recent tagged versions, even when old', () => {
    const versions = Array.from({ length: 12 }, (_, i) => version(i + 1, [`sha-${i}`], 100 + i)); // all older than 30d
    const { keep, remove } = plan(versions, {}, { keepRecent: 10 });
    assert.equal(keep.length, 10);
    assert.deepEqual(ids(remove), [1011, 1012]); // the two oldest
    assert.match(keep[0].reason, /most recent/);
});

test('regular versions beyond N stay while younger than the age cutoff', () => {
    const versions = Array.from({ length: 5 }, (_, i) => version(i + 1, [`main-${i}`], i + 1));
    const { remove } = plan(versions, {}, { keepRecent: 2 });
    assert.equal(remove.length, 0);
});

test('stable semver, latest and protected tags are kept regardless of age and do not need to fit in N', () => {
    const versions = [
        version(1, ['v1.2.3'], 400),
        version(2, ['1.2.4'], 400),
        version(3, ['latest', 'sha-abc'], 400),
        version(4, ['prod-2026-01'], 400),
        version(5, ['release-1'], 400),
        version(6, ['sha-old'], 400),
    ];
    const { keep, remove } = plan(versions, {}, { keepRecent: 0 });
    assert.deepEqual(ids(keep), [1001, 1002, 1003, 1004, 1005]);
    assert.deepEqual(ids(remove), [1006]);
});

test('custom protected regex is honoured; pre-release semver is a regular version', () => {
    const versions = [version(1, ['keepme-1'], 400), version(2, ['1.0.0-rc.1'], 400)];
    const { keep, remove } = plan(versions, {}, { keepRecent: 0, protectedTagsRegex: '^keepme-' });
    assert.deepEqual(ids(keep), [1001]);
    assert.deepEqual(ids(remove), [1002]);
});

test('untagged versions: old removed, young kept', () => {
    const versions = [version(1, [], 31), version(2, [], 29), version(3, ['latest'], 1)];
    const { keep, remove } = plan(versions);
    assert.deepEqual(ids(remove), [1001]);
    assert.deepEqual(ids(keep), [1002, 1003]);
});

test('temporary tags older than the cutoff are removed, young ones kept, and they do not use the N budget', () => {
    const versions = [
        version(1, ['pr-12'], 45),
        version(2, ['tmp-x', 'cache-y'], 45),
        version(3, ['pr-13'], 2),
        version(4, ['pr-14', 'sha-keep'], 45), // has a non-temporary tag: regular
        version(5, ['sha-recent'], 1),
    ];
    const { keep, remove } = plan(versions, {}, { keepRecent: 10 });
    assert.deepEqual(ids(remove), [1001, 1002]);
    assert.deepEqual(ids(keep), [1003, 1004, 1005]);
});

test('children and attestations of a kept index survive even when untagged and old', () => {
    const index = version(1, ['v2.0.0'], 200);
    const amd64 = version(2, [], 200);
    const arm64 = version(3, [], 200);
    const attestation = version(4, [], 200);
    const orphan = version(5, [], 200);
    const { keep, remove } = plan([index, amd64, arm64, attestation, orphan], { [index.name]: [amd64.name, arm64.name, attestation.name] });
    assert.deepEqual(ids(keep), [1001, 1002, 1003, 1004]);
    assert.deepEqual(ids(remove), [1005]);
    assert.match(keep.find((e) => e.version.id === 1002).reason, /referenced by kept index/);
});

test('nested indexes are followed transitively', () => {
    const outer = version(1, ['latest'], 200);
    const inner = version(2, [], 200);
    const leaf = version(3, [], 200);
    const { keep, remove } = plan([outer, inner, leaf], { [outer.name]: [inner.name], [inner.name]: [leaf.name] });
    assert.equal(remove.length, 0);
    assert.equal(keep.length, 3);
});

test('children of a deleted index are deleted with it, children of a kept one are not shared away', () => {
    const deletedIndex = version(1, ['sha-old'], 200);
    const deletedChild = version(2, [], 200);
    const sharedChild = version(3, [], 200);
    const keptIndex = version(4, ['v1.0.0'], 200);
    const { keep, remove } = plan(
        [deletedIndex, deletedChild, sharedChild, keptIndex],
        { [deletedIndex.name]: [deletedChild.name, sharedChild.name], [keptIndex.name]: [sharedChild.name] },
        { keepRecent: 0 },
    );
    assert.deepEqual(ids(remove), [1001, 1002]);
    assert.deepEqual(ids(keep), [1003, 1004]);
});

test('planning refuses to run when the manifest of a kept version is unknown', () => {
    const versions = [version(1, ['v1.0.0'], 5)];
    assert.throws(() => planRetention(versions, new Map(), policy, NOW), /was not resolved/);
});

test('selectKeptRoots returns only tagged versions that are kept', () => {
    const versions = [version(1, [], 1), version(2, ['pr-1'], 90), version(3, ['v1.0.0'], 90)];
    assert.deepEqual(selectKeptRoots(versions, policy, NOW).map((v) => v.id), [1003]);
});

test('parsePolicy reads env, applies defaults and rejects garbage', () => {
    assert.deepEqual(parsePolicy({}), DEFAULT_POLICY);
    assert.equal(parsePolicy({ KEEP_RECENT: '3', UNTAGGED_MAX_AGE_DAYS: '7' }).keepRecent, 3);
    assert.throws(() => parsePolicy({ KEEP_RECENT: 'many' }), /KEEP_RECENT/);
    assert.throws(() => parsePolicy({ PROTECTED_TAGS_REGEX: '(' }));
});

// ------------------------------------------------------------------ mocked registry / API

function mockRegistry({ versions, manifests, ownerType = 'User', pageSize = 100 }) {
    const calls = [];
    const fetchImpl = async (url, options = {}) => {
        const method = options.method ?? 'GET';
        calls.push({ method, url });
        const u = new URL(url);
        const json = (body, headers = {}) => new Response(JSON.stringify(body), { status: 200, headers });
        if (u.host === 'api.github.com' && u.pathname === '/users/acme') return json({ type: ownerType });
        const versionsPath = /^\/(users|orgs)\/acme\/packages\/container\/repo-app\/versions(\/(\d+))?$/.exec(u.pathname);
        if (u.host === 'api.github.com' && versionsPath) {
            if (method === 'DELETE') return new Response(null, { status: 204 });
            const page = Number(u.searchParams.get('page') ?? 1);
            const slice = versions.slice((page - 1) * pageSize, page * pageSize);
            const hasNext = page * pageSize < versions.length;
            const link = hasNext ? `<https://api.github.com${u.pathname}?per_page=100&page=${page + 1}>; rel="next"` : '';
            return json(slice, link ? { link } : {});
        }
        if (u.host === 'ghcr.io' && u.pathname === '/token') return json({ token: 'registry-token' });
        const manifest = /^\/v2\/acme\/repo-app\/manifests\/(.+)$/.exec(u.pathname);
        if (u.host === 'ghcr.io' && manifest) {
            const children = manifests[decodeURIComponent(manifest[1])];
            if (!children) return new Response('missing', { status: 404 });
            return json({ manifests: children.map((digest) => ({ digest, mediaType: 'application/vnd.oci.image.manifest.v1+json' })) });
        }
        return new Response('unexpected', { status: 500 });
    };
    return { fetchImpl, calls };
}

const baseEnv = { GITHUB_TOKEN: 't', GITHUB_REPOSITORY: 'Acme/Repo' };
const quiet = () => {};

function scenario() {
    const index = version(1, ['v1.0.0'], 100);
    const child = version(2, [], 100);
    const stale = version(3, [], 100);
    return { index, child, stale, versions: [index, child, stale], manifests: { [index.name]: [child.name] } };
}

test('dry-run issues no DELETE calls but plans the removal', async () => {
    const { versions, manifests } = scenario();
    const { fetchImpl, calls } = mockRegistry({ versions, manifests });
    const result = await run({ ...baseEnv, DRY_RUN: 'true' }, { fetchImpl, now: NOW, log: quiet });
    assert.equal(calls.filter((c) => c.method === 'DELETE').length, 0);
    assert.deepEqual(ids(result.remove), [1003]);
});

test('DRY_RUN defaults to dry-run when unset', async () => {
    const { versions, manifests } = scenario();
    const { fetchImpl, calls } = mockRegistry({ versions, manifests });
    await run(baseEnv, { fetchImpl, now: NOW, log: quiet });
    assert.equal(calls.filter((c) => c.method === 'DELETE').length, 0);
});

test('real run deletes only the planned version through the user endpoint', async () => {
    const { versions, manifests } = scenario();
    const { fetchImpl, calls } = mockRegistry({ versions, manifests });
    await run({ ...baseEnv, DRY_RUN: 'false' }, { fetchImpl, now: NOW, log: quiet });
    const deletes = calls.filter((c) => c.method === 'DELETE');
    assert.equal(deletes.length, 1);
    assert.equal(deletes[0].url, 'https://api.github.com/users/acme/packages/container/repo-app/versions/1003');
});

test('organization owners use the orgs endpoint', async () => {
    const { versions, manifests } = scenario();
    const { fetchImpl, calls } = mockRegistry({ versions, manifests, ownerType: 'Organization' });
    await run({ ...baseEnv, DRY_RUN: 'false' }, { fetchImpl, now: NOW, log: quiet });
    assert.ok(calls.some((c) => c.method === 'DELETE' && c.url.includes('/orgs/acme/packages/container/repo-app/versions/1003')));
});

test('a manifest that cannot be fetched aborts before any deletion', async () => {
    const { versions } = scenario();
    const { fetchImpl, calls } = mockRegistry({ versions, manifests: {} });
    await assert.rejects(run({ ...baseEnv, DRY_RUN: 'false' }, { fetchImpl, now: NOW, log: quiet }), /could not be fetched/);
    assert.equal(calls.filter((c) => c.method === 'DELETE').length, 0);
});

test('listVersions follows pagination via the Link header', async () => {
    const versions = Array.from({ length: 5 }, (_, i) => version(i + 1, ['sha-x'], 1));
    const { fetchImpl, calls } = mockRegistry({ versions, manifests: {}, pageSize: 2 });
    const all = await listVersions(fetchImpl, { apiUrl: 'https://api.github.com', token: 't', scope: 'users/acme', packageName: 'repo-app' });
    assert.equal(all.length, 5);
    assert.equal(calls.filter((c) => c.url.includes('/versions')).length, 3);
});

test('resolveManifests recurses into nested indexes only', async () => {
    const inner = digestOf(20);
    const leaf = digestOf(21);
    const calls = [];
    const fetchImpl = async (url) => {
        calls.push(url);
        if (url.includes('/token')) return new Response(JSON.stringify({ token: 'x' }), { status: 200 });
        if (url.endsWith(digestOf(10))) {
            return new Response(JSON.stringify({ manifests: [{ digest: inner, mediaType: 'application/vnd.oci.image.index.v1+json' }, { digest: leaf, mediaType: 'application/vnd.oci.image.manifest.v1+json' }] }), { status: 200 });
        }
        if (url.endsWith(inner)) return new Response(JSON.stringify({ manifests: [{ digest: digestOf(22), mediaType: 'application/vnd.oci.image.manifest.v1+json' }] }), { status: 200 });
        return new Response('nope', { status: 404 });
    };
    const map = await resolveManifests(fetchImpl, [{ name: digestOf(10) }], { registryUrl: 'https://ghcr.io', token: 't', actor: 'me', repositoryPath: 'acme/repo-app' });
    assert.deepEqual([...map.keys()], [digestOf(10), inner]);
    assert.deepEqual(map.get(inner), [digestOf(22)]);
});
