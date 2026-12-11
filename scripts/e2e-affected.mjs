#!/usr/bin/env node
// Selects the Playwright specs affected by a Git change set.
//
// Usage:
//   node scripts/e2e-affected.mjs [--base <ref>] [--head <ref>] [--event <name>]
//        [--files <path|->] [--format text|json|github] [--specs-dir <dir>] [--map <file>]
//
// The decision is based on tests/e2e/affected-map.json. When anything about the change
// cannot be classified with certainty the whole suite is selected (see decide()).
// Exit codes: 0 success (including a fallback to the full suite), 2 invalid arguments or map.
// Progress and reasons go to stderr; the result goes to stdout (or $GITHUB_OUTPUT).

import { spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { appendFileSync, existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { parseArgs } from 'node:util';

const SPECIAL = new Set(['ALL', 'SELF', 'ONLY_CHANGED']);
const SPEC_FILE = /\.(spec|test)\.[cm]?[jt]s$/;
const FORMATS = new Set(['text', 'json', 'github']);

export class UsageError extends Error {}

// --- glob matching -----------------------------------------------------------------------------

/** Translates a glob (`**`, `*`, `?`, `{a,b}`) to an anchored RegExp. Dotfiles are matched like any other file. */
export function globToRegExp(glob) {
    let re = '';
    let inBraces = false;
    for (let i = 0; i < glob.length; i++) {
        const c = glob[i];
        if (c === '*' && glob[i + 1] === '*') {
            if (glob[i + 2] === '/') {
                re += '(?:.*/)?';
                i += 2;
            } else {
                re += '.*';
                i += 1;
            }
        } else if (c === '*') {
            re += '[^/]*';
        } else if (c === '?') {
            re += '[^/]';
        } else if (c === '{') {
            inBraces = true;
            re += '(?:';
        } else if (c === '}' && inBraces) {
            inBraces = false;
            re += ')';
        } else if (c === ',' && inBraces) {
            re += '|';
        } else {
            re += c.replace(/[.+^$()|[\]\\{}]/g, '\\$&');
        }
    }
    return new RegExp(`^${re}$`);
}

export function matchesGlob(file, glob) {
    return globToRegExp(glob).test(file);
}

// --- map ---------------------------------------------------------------------------------------

/** Throws UsageError when the map is malformed or refers to a spec that is not in its own catalog. */
export function validateMap(map) {
    const fail = (msg) => {
        throw new UsageError(`invalid map: ${msg}`);
    };
    const isObj = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
    const isText = (v) => typeof v === 'string' && v.trim() !== '';

    if (!isObj(map)) fail('top level must be an object');
    if (!Array.isArray(map.specs) || map.specs.length === 0) fail('"specs" must be a non-empty array of spec file names');
    const known = new Set();
    for (const s of map.specs) {
        if (!isText(s) || !SPEC_FILE.test(s) || s.includes('/')) fail(`"specs" entry ${JSON.stringify(s)} is not a spec file name`);
        if (known.has(s)) fail(`"specs" lists ${s} twice`);
        known.add(s);
    }
    if (!Array.isArray(map.ignore)) fail('"ignore" must be an array');
    map.ignore.forEach((e, i) => {
        if (!isObj(e) || !isText(e.pattern) || !isText(e.reason)) fail(`ignore[${i}] needs "pattern" and "reason"`);
    });
    if (!Array.isArray(map.rules) || map.rules.length === 0) fail('"rules" must be a non-empty array');
    map.rules.forEach((r, i) => {
        if (!isObj(r) || !isText(r.pattern) || !isText(r.reason)) fail(`rules[${i}] needs "pattern" and "reason"`);
        if (typeof r.specs === 'string') {
            if (!SPECIAL.has(r.specs)) fail(`rules[${i}] (${r.pattern}): "specs" must be an array or one of ${[...SPECIAL].join(', ')}`);
        } else if (Array.isArray(r.specs) && r.specs.length > 0) {
            for (const s of r.specs) {
                if (!known.has(s)) fail(`rules[${i}] (${r.pattern}): unknown spec ${JSON.stringify(s)}`);
            }
        } else {
            fail(`rules[${i}] (${r.pattern}): "specs" must be a non-empty array or one of ${[...SPECIAL].join(', ')}`);
        }
    });
    return map;
}

export function loadMap(file) {
    let raw;
    try {
        raw = readFileSync(file, 'utf8');
    } catch (e) {
        throw new UsageError(`cannot read map ${file}: ${e.message}`);
    }
    let map;
    try {
        map = JSON.parse(raw);
    } catch (e) {
        throw new UsageError(`map ${file} is not valid JSON: ${e.message}`);
    }
    return validateMap(map);
}

/** Ignore list first, then the first matching rule. Anything else is "unmapped". */
export function classify(file, map) {
    const ig = map.ignore.find((e) => matchesGlob(file, e.pattern));
    if (ig) return { file, kind: 'ignored', pattern: ig.pattern, reason: ig.reason };
    const rule = map.rules.find((r) => matchesGlob(file, r.pattern));
    if (rule) return { file, kind: 'rule', pattern: rule.pattern, reason: rule.reason, specs: rule.specs };
    return { file, kind: 'unmapped', reason: 'no rule or ignore pattern matches' };
}

// --- decision ----------------------------------------------------------------------------------

/**
 * files: [{ path, deleted }]; specExists(repoRelativePath) -> boolean.
 * Returns { mode: 'full'|'subset'|'none', specs: string[], onlyChanged: boolean, fullReasons: string[], entries: [...] }.
 *
 * Invariants: `none` only when the change set is non-empty and every file is on the ignore list;
 * a subset never ends up empty (it has specs, an only-changed request, or becomes `full`).
 */
export function decide({ files, map, specsDir, specExists }) {
    const entries = files.map((f) => ({ ...classify(f.path, map), deleted: f.deleted }));
    const fullReasons = [];
    const selected = new Set();
    let onlyChanged = false;
    let allIgnored = entries.length > 0;

    if (entries.length === 0) {
        fullReasons.push('the change set is empty, nothing can be ruled out (for example HEAD equals the base)');
    }

    for (const e of entries) {
        if (e.kind === 'ignored') continue;
        allIgnored = false;
        if (e.kind === 'unmapped') {
            fullReasons.push(`${e.file}: ${e.reason}`);
        } else if (e.specs === 'ALL') {
            fullReasons.push(`${e.file}: ${e.reason} [${e.pattern}]`);
        } else if (e.specs === 'SELF') {
            if (!SPEC_FILE.test(e.file)) {
                fullReasons.push(`${e.file}: not a spec file but lives in the specs directory`);
            } else if (!e.deleted) {
                selected.add(e.file);
            }
        } else if (e.specs === 'ONLY_CHANGED') {
            if (e.deleted) fullReasons.push(`${e.file}: a deleted helper may break importers that are not changed`);
            else onlyChanged = true;
        } else {
            for (const name of e.specs) selected.add(`${specsDir}/${name}`);
        }
    }

    for (const spec of selected) {
        if (!specExists(spec)) fullReasons.push(`${spec}: selected by the map but missing on disk (map drift)`);
    }

    let mode;
    if (fullReasons.length > 0) {
        mode = 'full';
    } else if (allIgnored) {
        mode = 'none';
    } else if (selected.size === 0 && !onlyChanged) {
        mode = 'full';
        fullReasons.push('only deleted specs changed, there is nothing left to run selectively');
    } else {
        mode = 'subset';
    }
    return {
        mode,
        specs: mode === 'subset' ? [...selected].sort() : [],
        onlyChanged: mode === 'subset' && onlyChanged,
        fullReasons,
        entries,
    };
}

// --- git ---------------------------------------------------------------------------------------

function git(cwd, args) {
    const r = spawnSync('git', args, { cwd, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
    return { ok: r.status === 0, out: (r.stdout ?? '').trim(), raw: r.stdout ?? '', err: (r.stderr ?? '').trim() || r.error?.message || '' };
}

/** Resolves base/head and lists changed files. Returns { ok:false, reason } on anything unusual. */
export function gitChanges(cwd, baseRef, headRef) {
    const base = git(cwd, ['rev-parse', '--verify', '--quiet', `${baseRef}^{commit}`]);
    if (!base.ok || !base.out) return { ok: false, reason: `base ref "${baseRef}" does not resolve to a commit` };
    const head = git(cwd, ['rev-parse', '--verify', '--quiet', `${headRef}^{commit}`]);
    if (!head.ok || !head.out) return { ok: false, reason: `head ref "${headRef}" does not resolve to a commit` };

    const mb = git(cwd, ['merge-base', base.out, head.out]);
    if (!mb.ok || !mb.out) {
        const shallow = git(cwd, ['rev-parse', '--is-shallow-repository']).out === 'true';
        return {
            ok: false,
            reason: shallow
                ? `no merge base between ${baseRef} and ${headRef}: the clone is shallow, fetch more history`
                : `no merge base between ${baseRef} and ${headRef}`,
        };
    }

    const diff = git(cwd, ['diff', '--name-status', '-z', '--no-renames', mb.out, head.out]);
    if (!diff.ok) return { ok: false, reason: `git diff failed: ${diff.err}` };

    const tokens = diff.raw.split('\0');
    const files = [];
    for (let i = 0; i + 1 < tokens.length; i += 2) {
        files.push({ path: tokens[i + 1], deleted: tokens[i].startsWith('D') });
    }
    return { ok: true, files, baseSha: mb.out, headSha: head.out };
}

// --- cli ---------------------------------------------------------------------------------------

const log = (msg) => process.stderr.write(`[e2e-affected] ${msg}\n`);

function parseCli(argv, env) {
    let values;
    try {
        ({ values } = parseArgs({
            args: argv,
            allowPositionals: false,
            strict: true,
            options: {
                base: { type: 'string' },
                head: { type: 'string' },
                event: { type: 'string' },
                files: { type: 'string' },
                format: { type: 'string' },
                'specs-dir': { type: 'string' },
                map: { type: 'string' },
            },
        }));
    } catch (e) {
        throw new UsageError(e.message);
    }
    const opts = {
        base: values.base ?? (env.E2E_BASE_REF || undefined),
        baseExplicit: values.base !== undefined || Boolean(env.E2E_BASE_REF),
        head: values.head ?? 'HEAD',
        event: values.event ?? (env.GITHUB_EVENT_NAME || ''),
        files: values.files,
        format: values.format ?? 'text',
        specsDir: (values['specs-dir'] ?? 'tests/e2e/specs').replace(/\/+$/, ''),
        map: values.map,
    };
    if (!FORMATS.has(opts.format)) throw new UsageError(`--format must be one of ${[...FORMATS].join(', ')}`);
    for (const key of ['base', 'head']) {
        if (opts[key] !== undefined && (opts[key] === '' || opts[key].startsWith('-'))) {
            throw new UsageError(`--${key} must be a git ref, got "${opts[key]}"`);
        }
    }
    return opts;
}

function readFileList(source) {
    let raw;
    try {
        raw = source === '-' ? readFileSync(0, 'utf8') : readFileSync(source, 'utf8');
    } catch (e) {
        throw new UsageError(`cannot read --files ${source}: ${e.message}`);
    }
    // A line is a path, or `<git status letter><TAB><path>` as `git diff --name-status` prints it. Plain
    // paths count as deleted when they are missing on disk; a status line says so itself, which matters
    // when the selector runs where the working tree is absent (scripts/run-e2e.sh, runner image).
    return raw
        .split(/\r?\n/)
        .map((l) => l.trim())
        .filter(Boolean)
        .map((l) => {
            const m = /^([A-Z])\t(.+)$/.exec(l);
            const clean = (v) => v.trim().replace(/\\/g, '/').replace(/^\.\//, '');
            return m ? { path: clean(m[2]), deleted: m[1] === 'D' } : { path: clean(l), deleted: null };
        });
}

function render(result, format) {
    const only = result.onlyChanged ? `--only-changed=${result.onlyChangedBase}` : '';
    if (format === 'json') {
        const { mode, specs, base, event, reasons } = result;
        return `${JSON.stringify({ mode, specs, onlyChanged: only || null, base, event, reasons }, null, 2)}\n`;
    }
    if (format === 'github') {
        const delim = `E2E_AFFECTED_${randomBytes(8).toString('hex')}`;
        return `mode=${result.mode}\nspecs=${result.specs.join(' ')}\nonly_changed=${only}\nreasons<<${delim}\n${result.reasons.join('\n')}\n${delim}\n`;
    }
    return [
        `mode: ${result.mode}`,
        `specs: ${result.mode === 'full' ? '(all)' : result.specs.join(' ') || '(none)'}`,
        `only-changed: ${only || '(not requested)'}`,
        'reasons:',
        ...result.reasons.map((r) => `  - ${r}`),
        '',
    ].join('\n');
}

function emit(text, format, env) {
    if (format === 'github' && env.GITHUB_OUTPUT) {
        appendFileSync(env.GITHUB_OUTPUT, text);
    } else {
        process.stdout.write(text);
    }
}

export function run(argv, env = process.env, cwd = process.cwd()) {
    const opts = parseCli(argv, env);
    const top = git(cwd, ['rev-parse', '--show-toplevel']);
    const root = top.ok && top.out ? path.resolve(top.out) : cwd;
    const map = loadMap(path.resolve(opts.map ?? path.join(root, 'tests/e2e/affected-map.json')));
    const specExists = (p) => existsSync(path.join(root, p));

    const baseLabel = opts.base ?? (opts.files === undefined ? 'origin/main' : undefined);
    log(`event: ${opts.event || '(none)'}`);
    log(`base: ${baseLabel ?? '(none)'}${opts.baseExplicit ? '' : ' (default)'}, head: ${opts.head}`);

    let files = null;
    let baseSha = null;
    let fallback = null;

    if (opts.event === 'schedule' || opts.event === 'workflow_dispatch') {
        fallback = `event "${opts.event}" always runs the full suite (pass --event push to override)`;
    } else if (opts.files !== undefined) {
        log(`changed files read from ${opts.files === '-' ? 'stdin' : opts.files} (git is not consulted)`);
        files = readFileList(opts.files).map((f) => ({ path: f.path, deleted: f.deleted ?? !specExists(f.path) }));
        baseSha = baseLabel ?? null;
    } else {
        const g = gitChanges(root, baseLabel, opts.head);
        if (g.ok) {
            files = g.files;
            baseSha = g.baseSha;
            log(`merge base: ${g.baseSha}, head commit: ${g.headSha}`);
        } else {
            fallback = g.reason;
        }
    }

    let result;
    if (fallback) {
        log(`full suite: ${fallback}`);
        result = { mode: 'full', specs: [], onlyChanged: false, reasons: [fallback], entries: [] };
    } else {
        const d = decide({ files, map, specsDir: opts.specsDir, specExists });
        log(`changed files: ${d.entries.length}`);
        for (const e of d.entries) {
            const flag = e.deleted ? ' (deleted)' : '';
            if (e.kind === 'ignored') log(`  ${e.file}${flag}: ignored [${e.pattern}] ${e.reason}`);
            else if (e.kind === 'unmapped') log(`  ${e.file}${flag}: UNMAPPED -> full suite`);
            else log(`  ${e.file}${flag}: ${Array.isArray(e.specs) ? e.specs.join(', ') : e.specs} [${e.pattern}] ${e.reason}`);
        }
        let { mode, onlyChanged } = d;
        const reasons = [...d.fullReasons];
        if (onlyChanged && !baseSha) {
            mode = 'full';
            onlyChanged = false;
            reasons.push('--only-changed needs a base ref and none is known');
        }
        if (mode === 'full') {
            result = { mode, specs: [], onlyChanged: false, reasons, entries: d.entries };
        } else {
            for (const e of d.entries) {
                if (e.kind === 'ignored') reasons.push(`${e.file}: ignored, ${e.reason}`);
                else if (e.specs === 'ONLY_CHANGED') reasons.push(`${e.file}: ${e.reason}; Playwright --only-changed`);
                else if (e.specs === 'SELF') reasons.push(e.deleted ? `${e.file}: deleted spec, dropped` : `${e.file}: ${e.reason}`);
                else reasons.push(`${e.file}: ${e.reason} -> ${e.specs.join(', ')}`);
            }
            if (mode === 'none') reasons.push('every changed file is on the ignore list, no E2E run is needed');
            result = { mode, specs: d.specs, onlyChanged, reasons, entries: d.entries };
        }
    }
    result.base = baseSha;
    result.onlyChangedBase = result.onlyChanged ? baseSha : null;
    result.event = opts.event || null;

    log(`mode: ${result.mode}`);
    if (result.mode === 'subset') {
        if (result.specs.length) log(`specs: ${result.specs.join(' ')}`);
        if (result.onlyChanged) log(`also run: playwright test --only-changed=${result.onlyChangedBase} --pass-with-no-tests`);
    }
    for (const r of result.reasons) log(`reason: ${r}`);

    emit(render(result, opts.format), opts.format, env);
    return result;
}

const isMain = process.argv[1] && import.meta.url === pathToFileURL(path.resolve(process.argv[1])).href;
if (isMain) {
    try {
        run(process.argv.slice(2));
    } catch (e) {
        if (e instanceof UsageError) {
            process.stderr.write(`[e2e-affected] error: ${e.message}\n`);
            process.exit(2);
        }
        throw e;
    }
}
