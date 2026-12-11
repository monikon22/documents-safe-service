import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { after, describe, it } from 'node:test';
import { fileURLToPath } from 'node:url';

import { classify, globToRegExp, matchesGlob } from '../e2e-affected.mjs';

const SCRIPT = fileURLToPath(new URL('../e2e-affected.mjs', import.meta.url));
const REPO_ROOT = path.resolve(path.dirname(SCRIPT), '..');
const MAP = path.join(REPO_ROOT, 'tests/e2e/affected-map.json');
const realMap = JSON.parse(readFileSync(MAP, 'utf8'));
const SPECS = 'tests/e2e/specs';

const tmpDirs = [];
after(() => {
    for (const d of tmpDirs) rmSync(d, { recursive: true, force: true });
});

function tmp() {
    const d = mkdtempSync(path.join(tmpdir(), 'e2e-affected-'));
    tmpDirs.push(d);
    return d;
}

function write(root, rel, content = 'x') {
    const full = path.join(root, rel);
    mkdirSync(path.dirname(full), { recursive: true });
    writeFileSync(full, content);
}

/** A plain directory holding every spec from the catalog (the specs do not exist in the repo yet). */
function fixtureDir() {
    const d = tmp();
    for (const s of realMap.specs) write(d, `${SPECS}/${s}`);
    return d;
}

const cleanEnv = () => {
    const env = { ...process.env };
    delete env.GITHUB_EVENT_NAME;
    delete env.E2E_BASE_REF;
    delete env.GITHUB_OUTPUT;
    return env;
};

function node(args, { cwd, env = {}, input } = {}) {
    const r = spawnSync(process.execPath, [SCRIPT, '--map', MAP, ...args], {
        cwd,
        input,
        encoding: 'utf8',
        env: { ...cleanEnv(), ...env },
    });
    return { code: r.status, out: r.stdout, err: r.stderr };
}

/** Runs the selector on an injected file list. */
function files(list, extra = [], opts = {}) {
    const dir = opts.cwd ?? fixtureDir();
    // injected files are treated as deleted when they are absent from disk, so create the ones that should exist
    for (const p of list) {
        if (!p.startsWith(SPECS) && !opts.missing?.includes(p) && !p.includes('\\')) write(dir, p);
    }
    const r = node(['--files', '-', '--format', 'json', ...extra], { cwd: dir, input: `${list.join('\n')}\n`, env: opts.env });
    return { ...r, dir, json: r.code === 0 ? JSON.parse(r.out) : null };
}

const sp = (...names) => names.map((n) => `${SPECS}/${n}`).sort();

describe('glob matcher', () => {
    it('handles ** with and without a directory', () => {
        assert.ok(matchesGlob('app/Jobs/A.php', 'app/Jobs/**'));
        assert.ok(matchesGlob('app/Jobs/deep/er/A.php', 'app/Jobs/**'));
        assert.ok(matchesGlob('tests/e2e/helper.ts', 'tests/e2e/**/*.ts'));
        assert.ok(matchesGlob('tests/e2e/a/b/helper.ts', 'tests/e2e/**/*.ts'));
        assert.ok(!matchesGlob('tests/e2e/helper.js', 'tests/e2e/**/*.ts'));
    });
    it('keeps * inside one path segment', () => {
        assert.ok(matchesGlob('scripts/run.sh', 'scripts/*.sh'));
        assert.ok(!matchesGlob('scripts/sub/run.sh', 'scripts/*.sh'));
        assert.ok(matchesGlob('docker-compose.staging.yml', 'docker-compose*.yml'));
        assert.ok(!matchesGlob('docs/docker-compose.yml', 'docker-compose*.yml'));
    });
    it('matches dotfiles and expands braces', () => {
        assert.ok(matchesGlob('.env.staging', '.env*'));
        assert.ok(matchesGlob('.github/workflows/ci.yml', '.github/**'));
        assert.ok(matchesGlob('a.mts', '*.{ts,mts}'));
        assert.ok(!matchesGlob('a.js', '*.{ts,mts}'));
    });
    it('escapes regex metacharacters and anchors the pattern', () => {
        assert.ok(!matchesGlob('Dockerfile.dev', 'Dockerfile'));
        assert.ok(!matchesGlob('xcomposer.json', 'composer.json'));
        assert.ok(!matchesGlob('composerXjson', 'composer.json'));
        assert.ok(globToRegExp('a+b(c)').test('a+b(c)'));
    });
});

describe('map', () => {
    it('is valid and every rule refers to the catalog', () => {
        const r = files(['README.md']);
        assert.equal(r.code, 0, r.err);
    });

    it('lists the eight specs of contract 3.11', () => {
        assert.deepEqual([...realMap.specs].sort(), [
            'documents-delete.spec.ts', 'documents-list.spec.ts', 'expiration.spec.ts', 'navigation.spec.ts',
            'notifications.spec.ts', 'responsive.spec.ts', 'upload-validation.spec.ts', 'upload.spec.ts',
        ]);
    });

    it('classifies every tracked path and every target-layout path on purpose', (t) => {
        // TRACKED_FILES: optional file with a git ls-files listing, for runs where the worktree .git is not reachable
        const ls = process.env.TRACKED_FILES
            ? { status: 0, stdout: readFileSync(process.env.TRACKED_FILES, 'utf8') }
            : spawnSync('git', ['ls-files'], { cwd: REPO_ROOT, encoding: 'utf8' });
        const tracked = ls.status === 0 ? ls.stdout.split('\n').filter(Boolean) : [];
        if (tracked.length === 0) t.diagnostic('git ls-files unavailable, only the layout list is checked');
        const layout = [
            'app/Http/Controllers/DocumentController.php', 'app/Http/Controllers/DocumentPageController.php',
            'app/Http/Controllers/Testing/ExpireController.php', 'app/Http/Requests/StoreDocumentRequest.php',
            'app/Http/Resources/DocumentResource.php', 'app/Models/Document.php', 'app/Models/DocumentDeletionEvent.php',
            'app/Models/NotificationDelivery.php', 'app/Enums/DeletionReason.php',
            'app/Services/Documents/DocumentUploadService.php', 'app/Services/Documents/Validation/PdfInspector.php',
            'app/Services/Outbox/OutboxRelay.php', 'app/Queue/ConfirmingRabbitMQQueue.php',
            'app/Jobs/SendDocumentDeletedNotification.php', 'app/Mail/DocumentDeletedMail.php',
            'app/Console/Commands/CleanupDocuments.php', 'app/Console/Commands/RelayOutbox.php',
            'resources/views/layouts/app.blade.php', 'resources/views/documents/upload.blade.php',
            'resources/views/documents/index.blade.php', 'resources/views/mail/document-deleted.blade.php',
            'resources/js/upload.js', 'resources/js/documents.js', 'resources/css/app.css',
            'tests/Fixtures/files/sample.pdf', 'tests/e2e/specs/upload.spec.ts', 'tests/e2e/support/mailpit.ts',
            'tests/e2e/pages/upload-page.ts', 'playwright.config.ts', 'tests/e2e/affected-map.json',
            'scripts/deploy.sh', '.github/workflows/ci.yml', '.github/workflows/ghcr-retention.yml',
            'docker-compose.traefik.yml', 'docker-compose.traefik-tls.yml', 'README.md', 'README.ru.md',
        ];
        const unmapped = [...new Set([...tracked, ...layout])].filter((f) => classify(f, realMap).kind === 'unmapped');
        assert.deepEqual(unmapped, []);
    });

    it('rejects a spec name that is not in the catalog (exit 2)', () => {
        const dir = tmp();
        const bad = structuredClone(realMap);
        bad.rules.unshift({ pattern: 'app/Foo.php', specs: ['nope.spec.ts'], reason: 'typo' });
        write(dir, 'map.json', JSON.stringify(bad));
        const r = spawnSync(process.execPath, [SCRIPT, '--map', path.join(dir, 'map.json'), '--files', '-'], { input: 'app/Foo.php\n', encoding: 'utf8', cwd: dir, env: cleanEnv() });
        assert.equal(r.status, 2);
        assert.match(r.stderr, /unknown spec "nope\.spec\.ts"/);
    });

    it('rejects malformed JSON and a missing map (exit 2)', () => {
        const dir = tmp();
        write(dir, 'map.json', '{ nope');
        for (const m of [path.join(dir, 'map.json'), path.join(dir, 'missing.json')]) {
            const r = spawnSync(process.execPath, [SCRIPT, '--map', m, '--files', '-'], { input: 'a\n', encoding: 'utf8', cwd: dir, env: cleanEnv() });
            assert.equal(r.status, 2);
        }
    });

    it('rejects a rule with an invalid "specs" value (exit 2)', () => {
        const dir = tmp();
        const bad = structuredClone(realMap);
        bad.rules[0].specs = 'EVERYTHING';
        write(dir, 'map.json', JSON.stringify(bad));
        const r = spawnSync(process.execPath, [SCRIPT, '--map', path.join(dir, 'map.json'), '--files', '-'], { input: 'a\n', encoding: 'utf8', cwd: dir, env: cleanEnv() });
        assert.equal(r.status, 2);
    });
});

describe('arguments', () => {
    it('exit 2 on unknown option, bad format, bad ref', () => {
        for (const args of [['--bogus'], ['--format', 'xml'], ['--base', '--evil'], ['--files']]) {
            const r = node(args, { cwd: fixtureDir() });
            assert.equal(r.code, 2, args.join(' '));
        }
    });
});

describe('selection by injected file list', () => {
    it('blade change selects the UI specs', () => {
        const r = files(['resources/views/documents/index.blade.php']);
        assert.equal(r.code, 0);
        assert.equal(r.json.mode, 'subset');
        assert.deepEqual(r.json.specs, sp('documents-delete.spec.ts', 'documents-list.spec.ts', 'expiration.spec.ts', 'navigation.spec.ts', 'responsive.spec.ts'));
        assert.equal(r.json.onlyChanged, null);
    });

    it('the layout selects every UI spec but not notifications', () => {
        const r = files(['resources/views/layouts/app.blade.php']);
        assert.equal(r.json.mode, 'subset');
        assert.ok(r.json.specs.includes(`${SPECS}/navigation.spec.ts`));
        assert.ok(!r.json.specs.includes(`${SPECS}/notifications.spec.ts`));
    });

    it('frontend js and css select UI specs', () => {
        assert.deepEqual(files(['resources/js/upload.js']).json.specs, sp('responsive.spec.ts', 'upload-validation.spec.ts', 'upload.spec.ts'));
        assert.equal(files(['resources/css/app.css']).json.mode, 'subset');
    });

    it('controller change selects the relevant specs', () => {
        const r = files(['app/Http/Controllers/DocumentController.php']);
        assert.equal(r.json.mode, 'subset');
        assert.deepEqual(r.json.specs, sp('documents-delete.spec.ts', 'documents-list.spec.ts', 'expiration.spec.ts', 'notifications.spec.ts', 'upload-validation.spec.ts', 'upload.spec.ts'));
    });

    it('messaging code selects notifications, expiration and delete', () => {
        for (const f of ['app/Jobs/SendDocumentDeletedNotification.php', 'app/Mail/DocumentDeletedMail.php', 'app/Queue/ConfirmingRabbitMQQueue.php', 'app/Services/Outbox/OutboxRelay.php', 'resources/views/mail/document-deleted.blade.php']) {
            const r = files([f]);
            assert.equal(r.json.mode, 'subset', f);
            assert.deepEqual(r.json.specs, sp('documents-delete.spec.ts', 'expiration.spec.ts', 'notifications.spec.ts'), f);
        }
    });

    it('migrations, models, config, routes select the full suite', () => {
        for (const f of ['database/migrations/2026_01_01_000000_create_documents_table.php', 'app/Models/Document.php', 'config/app.php', 'routes/web.php', 'database/seeders/StagingSeeder.php']) {
            const r = files([f]);
            assert.equal(r.json.mode, 'full', f);
            assert.match(r.err, new RegExp(`${f.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`));
        }
    });

    it('narrow config rules stay narrow', () => {
        assert.deepEqual(files(['config/mail.php']).json.specs, sp('documents-delete.spec.ts', 'expiration.spec.ts', 'notifications.spec.ts'));
        assert.equal(files(['routes/console.php']).json.mode, 'subset');
    });

    it('lockfiles and manifests select the full suite', () => {
        for (const f of ['composer.lock', 'package-lock.json', 'composer.json', 'package.json']) {
            assert.equal(files([f]).json.mode, 'full', f);
        }
    });

    it('docker and infrastructure files select the full suite', () => {
        for (const f of ['Dockerfile', 'docker/app/Caddyfile', 'docker-compose.yml', 'docker-compose.staging.yml', '.env.staging', 'Makefile', 'scripts/run-tests.sh', '.github/workflows/ci.yml']) {
            assert.equal(files([f]).json.mode, 'full', f);
        }
    });

    it('shared fixtures, E2E support and playwright config select the full suite', () => {
        for (const f of ['tests/Fixtures/files/sample.pdf', 'tests/e2e/support/mailpit.ts', 'playwright.config.ts', 'tests/e2e/affected-map.json']) {
            assert.equal(files([f]).json.mode, 'full', f);
        }
    });

    it('docs-only change selects nothing and says why', () => {
        const r = files(['README.md', 'README.ru.md', 'decisions/STAGE_06A_DECISIONS.md', 'tests/Unit/ExampleTest.php', 'tests/Feature/HealthCheckTest.php', '.github/workflows/ghcr-retention.yml']);
        assert.equal(r.code, 0);
        assert.equal(r.json.mode, 'none');
        assert.deepEqual(r.json.specs, []);
        assert.match(r.err, /README\.md: ignored/);
        assert.match(r.err, /ghcr-retention\.yml: ignored/);
    });

    it('never returns none once a non-ignored file is present', () => {
        const r = files(['README.md', 'app/Providers/AppServiceProvider.php']);
        assert.equal(r.json.mode, 'full');
    });

    it('an unknown path selects the full suite', () => {
        const r = files(['something/unheard-of.txt', 'README.md']);
        assert.equal(r.json.mode, 'full');
        assert.match(r.err, /something\/unheard-of\.txt.*UNMAPPED/);
    });

    it('an empty change set selects the full suite', () => {
        const r = files([]);
        assert.equal(r.json.mode, 'full');
        assert.match(r.json.reasons.join('\n'), /empty/);
    });

    it('ignore list wins over a later catch-all but not over ALL rules for other paths', () => {
        assert.equal(files(['.github/workflows/ghcr-retention.yml']).json.mode, 'none');
        assert.equal(files(['.github/workflows/ci.yml']).json.mode, 'full');
    });

    it('one ALL file overrides a narrow selection', () => {
        const r = files(['resources/js/upload.js', 'composer.lock']);
        assert.equal(r.json.mode, 'full');
        assert.deepEqual(r.json.specs, []);
    });

    it('normalizes backslashes and ./ prefixes', () => {
        assert.deepEqual(files(['.\\resources\\js\\upload.js'.replace('.\\', './')]).json.specs, sp('responsive.spec.ts', 'upload-validation.spec.ts', 'upload.spec.ts'));
        assert.equal(files(['app\\Jobs\\X.php']).json.mode, 'subset');
    });
});

describe('spec files', () => {
    it('a changed spec selects only that spec', () => {
        const r = files([`${SPECS}/upload.spec.ts`]);
        assert.equal(r.json.mode, 'subset');
        assert.deepEqual(r.json.specs, sp('upload.spec.ts'));
    });

    it('a new spec that is not in the catalog still runs', () => {
        const dir = fixtureDir();
        write(dir, `${SPECS}/brand-new.spec.ts`);
        const r = files([`${SPECS}/brand-new.spec.ts`], [], { cwd: dir });
        assert.deepEqual(r.json.specs, sp('brand-new.spec.ts'));
    });

    it('a deleted spec is dropped when other specs are selected', () => {
        const dir = fixtureDir();
        rmSync(path.join(dir, SPECS, 'responsive.spec.ts'));
        const r = files([`${SPECS}/responsive.spec.ts`, `${SPECS}/upload.spec.ts`], [], { cwd: dir });
        assert.equal(r.json.mode, 'subset');
        assert.deepEqual(r.json.specs, sp('upload.spec.ts'));
        assert.match(r.err, /responsive\.spec\.ts \(deleted\)/);
    });

    it('only deleted specs fall back to the full suite instead of an empty selection', () => {
        const dir = fixtureDir();
        rmSync(path.join(dir, SPECS, 'responsive.spec.ts'));
        const r = files([`${SPECS}/responsive.spec.ts`], [], { cwd: dir });
        assert.equal(r.json.mode, 'full');
    });

    it('map drift: a mapped spec missing on disk selects the full suite and logs it', () => {
        const dir = fixtureDir();
        rmSync(path.join(dir, SPECS, 'notifications.spec.ts'));
        const r = files(['app/Jobs/SendDocumentDeletedNotification.php'], [], { cwd: dir });
        assert.equal(r.json.mode, 'full');
        assert.match(r.err, /notifications\.spec\.ts.*map drift/);
    });

    it('--specs-dir changes where specs are expected', () => {
        const dir = tmp();
        for (const s of realMap.specs) write(dir, `e2e/${s}`);
        const r = files(['resources/js/upload.js'], ['--specs-dir', 'e2e/'], { cwd: dir });
        assert.deepEqual(r.json.specs, ['e2e/responsive.spec.ts', 'e2e/upload-validation.spec.ts', 'e2e/upload.spec.ts']);
    });
});

describe('E2E helpers and --only-changed', () => {
    it('a helper change requests --only-changed with the base', () => {
        const r = files(['tests/e2e/pages/upload-page.ts'], ['--base', 'abc123']);
        assert.equal(r.json.mode, 'subset');
        assert.deepEqual(r.json.specs, []);
        assert.equal(r.json.onlyChanged, '--only-changed=abc123');
    });

    it('rule specs and --only-changed are combined', () => {
        const r = files(['tests/e2e/pages/upload-page.ts', 'resources/js/upload.js'], ['--base', 'abc123']);
        assert.deepEqual(r.json.specs, sp('responsive.spec.ts', 'upload-validation.spec.ts', 'upload.spec.ts'));
        assert.equal(r.json.onlyChanged, '--only-changed=abc123');
    });

    it('without a base the helper change falls back to the full suite', () => {
        const r = files(['tests/e2e/pages/upload-page.ts']);
        assert.equal(r.json.mode, 'full');
        assert.equal(r.json.onlyChanged, null);
    });

    it('a deleted helper selects the full suite', () => {
        const r = files(['tests/e2e/pages/gone.ts'], ['--base', 'abc123'], { missing: ['tests/e2e/pages/gone.ts'] });
        assert.equal(r.json.mode, 'full');
    });

    it('E2E_BASE_REF is used as the base', () => {
        const r = files(['tests/e2e/pages/upload-page.ts'], [], { env: { E2E_BASE_REF: 'envsha' } });
        assert.equal(r.json.onlyChanged, '--only-changed=envsha');
    });
});

describe('events', () => {
    it('schedule always selects the full suite', () => {
        const r = files(['README.md'], ['--event', 'schedule']);
        assert.equal(r.json.mode, 'full');
        assert.match(r.err, /schedule/);
    });

    it('workflow_dispatch selects the full suite, taken from GITHUB_EVENT_NAME too', () => {
        assert.equal(files(['README.md'], [], { env: { GITHUB_EVENT_NAME: 'workflow_dispatch' } }).json.mode, 'full');
    });

    it('--event push overrides the event from the environment', () => {
        const r = files(['README.md'], ['--event', 'push'], { env: { GITHUB_EVENT_NAME: 'workflow_dispatch' } });
        assert.equal(r.json.mode, 'none');
    });
});

describe('output formats', () => {
    it('github format appends mode, specs, only_changed and a multi-line reasons block', () => {
        const dir = fixtureDir();
        const out = path.join(dir, 'github_output');
        write(dir, 'tests/e2e/pages/upload-page.ts');
        writeFileSync(out, 'previous=1\n');
        const r = node(['--files', '-', '--format', 'github', '--base', 'abc123'], {
            cwd: dir,
            env: { GITHUB_OUTPUT: out },
            input: 'resources/js/upload.js\ntests/e2e/pages/upload-page.ts\n',
        });
        assert.equal(r.code, 0, r.err);
        assert.equal(r.out, '');
        const text = readFileSync(out, 'utf8');
        assert.match(text, /^previous=1\nmode=subset\n/);
        assert.match(text, new RegExp(`\\nspecs=${SPECS}/responsive\\.spec\\.ts ${SPECS}/upload-validation\\.spec\\.ts ${SPECS}/upload\\.spec\\.ts\\n`));
        assert.match(text, /\nonly_changed=--only-changed=abc123\n/);
        const m = text.match(/\nreasons<<(E2E_AFFECTED_[0-9a-f]+)\n([\s\S]*?)\n\1\n$/);
        assert.ok(m, text);
        assert.ok(m[2].split('\n').length >= 2);
        assert.match(m[2], /resources\/js\/upload\.js/);
    });

    it('github format for full has empty specs and only_changed', () => {
        const dir = fixtureDir();
        const out = path.join(dir, 'github_output');
        const r = node(['--files', '-', '--format', 'github'], { cwd: dir, env: { GITHUB_OUTPUT: out }, input: 'composer.lock\n' });
        assert.equal(r.code, 0);
        const text = readFileSync(out, 'utf8');
        assert.match(text, /^mode=full\nspecs=\nonly_changed=\nreasons<</);
    });

    it('github format falls back to stdout when GITHUB_OUTPUT is unset', () => {
        const r = node(['--files', '-', '--format', 'github'], { cwd: fixtureDir(), input: 'README.md\n' });
        assert.match(r.out, /^mode=none\nspecs=\n/);
    });

    it('text format is the default and readable', () => {
        const r = node(['--files', '-'], { cwd: fixtureDir(), input: 'composer.lock\n' });
        assert.match(r.out, /^mode: full\nspecs: \(all\)\n/);
    });

    it('--files reads a file path too', () => {
        const dir = fixtureDir();
        write(dir, 'changed.txt', 'resources/js/upload.js\n');
        const r = node(['--files', 'changed.txt', '--format', 'json'], { cwd: dir });
        assert.equal(JSON.parse(r.out).mode, 'subset');
    });

    it('--files accepts `git diff --name-status` lines and trusts their status instead of the disk', () => {
        const dir = fixtureDir();
        // none of these exists on disk: a plain path would count as deleted, a status line must not
        const r = node(['--files', '-', '--format', 'json'], { cwd: dir, input: 'M\tresources/js/upload.js\nA\ttests/e2e/pages/upload-page.ts\n', env: {} });
        assert.equal(r.code, 0, r.err);
        assert.doesNotMatch(r.err, /\(deleted\)/);
        // no base is known with --files only, so the only-changed request degrades to the full suite
        assert.equal(JSON.parse(r.out).mode, 'full');
        assert.match(r.err, /--only-changed needs a base ref/);
    });

    it('a D status line marks a helper as deleted even when the file exists', () => {
        const dir = fixtureDir();
        write(dir, 'tests/e2e/pages/upload-page.ts');
        const r = node(['--files', '-', '--format', 'json', '--base', 'abc123'], { cwd: dir, input: 'D\ttests/e2e/pages/upload-page.ts\n' });
        assert.equal(JSON.parse(r.out).mode, 'full');
        assert.match(r.err, /a deleted helper may break importers/);
    });

    it('logs base, head, every file with its rule, mode and specs on stderr', () => {
        const r = files(['resources/js/upload.js'], ['--base', 'abc123']);
        assert.match(r.err, /base: abc123/);
        assert.match(r.err, /head: HEAD/);
        assert.match(r.err, /resources\/js\/upload\.js: .*\[resources\/js\/upload\.js\] upload page script/);
        assert.match(r.err, /mode: subset/);
        assert.match(r.err, /specs: tests\/e2e\/specs\/responsive\.spec\.ts/);
    });
});

describe('git history', () => {
    const git = (cwd, ...args) => {
        const r = spawnSync('git', ['-c', 'user.name=t', '-c', 'user.email=t@example.com', '-c', 'commit.gpgsign=false', ...args], { cwd, encoding: 'utf8' });
        assert.equal(r.status, 0, `git ${args.join(' ')}: ${r.stderr}`);
        return r.stdout.trim();
    };

    /** main: initial tree; returns repo dir and the initial sha. */
    function repo() {
        const dir = tmp();
        git(dir, 'init', '-q', '-b', 'main');
        for (const s of realMap.specs) write(dir, `${SPECS}/${s}`);
        write(dir, 'README.md', 'hello');
        write(dir, 'decisions/a.md', 'a');
        write(dir, 'resources/js/upload.js', '1');
        write(dir, 'app/Services/Documents/DocumentUploadService.php', '<?php');
        git(dir, 'add', '-A');
        git(dir, 'commit', '-q', '-m', 'initial');
        return { dir, base: git(dir, 'rev-parse', 'HEAD') };
    }

    const commit = (dir, msg = 'change') => {
        git(dir, 'add', '-A');
        git(dir, 'commit', '-q', '-m', msg);
    };

    const sel = (dir, args = [], env = {}) => {
        const r = node(['--format', 'json', ...args], { cwd: dir, env });
        return { ...r, json: r.code === 0 ? JSON.parse(r.out) : null };
    };

    it('selects specs for a blade change between base and HEAD', () => {
        const { dir, base } = repo();
        write(dir, 'resources/views/documents/upload.blade.php', 'new');
        commit(dir);
        const r = sel(dir, ['--base', base]);
        assert.equal(r.code, 0, r.err);
        assert.equal(r.json.mode, 'subset');
        assert.deepEqual(r.json.specs, sp('navigation.spec.ts', 'responsive.spec.ts', 'upload-validation.spec.ts', 'upload.spec.ts'));
        assert.match(r.err, /merge base: [0-9a-f]{40}/);
    });

    it('uses E2E_BASE_REF by default', () => {
        const { dir, base } = repo();
        write(dir, 'composer.lock', '{}');
        commit(dir);
        assert.equal(sel(dir, [], { E2E_BASE_REF: base }).json.mode, 'full');
    });

    it('an unknown base ref selects the full suite with exit 0', () => {
        const { dir } = repo();
        write(dir, 'README.md', 'x');
        commit(dir);
        for (const bad of ['no-such-branch', '0'.repeat(40)]) {
            const r = sel(dir, ['--base', bad]);
            assert.equal(r.code, 0);
            assert.equal(r.json.mode, 'full', bad);
            assert.match(r.err, /does not resolve to a commit/);
        }
    });

    it('the default base origin/main is missing in a fresh repo: full suite', () => {
        const { dir } = repo();
        const r = sel(dir);
        assert.equal(r.json.mode, 'full');
        assert.match(r.err, /origin\/main/);
    });

    it('an empty diff (HEAD equals the base) selects the full suite', () => {
        const { dir, base } = repo();
        const r = sel(dir, ['--base', base]);
        assert.equal(r.json.mode, 'full');
        assert.match(r.err, /empty/);
    });

    it('docs-only commits select nothing', () => {
        const { dir, base } = repo();
        write(dir, 'README.md', 'changed');
        write(dir, 'decisions/a.md', 'changed');
        commit(dir);
        const r = sel(dir, ['--base', base]);
        assert.equal(r.json.mode, 'none');
    });

    it('a rename counts as old and new path', () => {
        const { dir, base } = repo();
        git(dir, 'mv', 'decisions/a.md', 'app/moved.php');
        commit(dir);
        const r = sel(dir, ['--base', base]);
        assert.equal(r.json.mode, 'full');
        assert.match(r.err, /decisions\/a\.md \(deleted\): ignored/);
        assert.match(r.err, /app\/moved\.php/);
    });

    it('a deleted spec is dropped, deleting only a spec falls back to full', () => {
        const { dir, base } = repo();
        git(dir, 'rm', '-q', `${SPECS}/responsive.spec.ts`);
        commit(dir);
        assert.equal(sel(dir, ['--base', base]).json.mode, 'full');

        write(dir, 'app/Jobs/Notify.php', '<?php');
        commit(dir);
        const r = sel(dir, ['--base', base]);
        assert.equal(r.json.mode, 'subset');
        assert.ok(!r.json.specs.includes(`${SPECS}/responsive.spec.ts`));
    });

    it('--only-changed carries the merge base, not the tip of the base branch', () => {
        const { dir, base } = repo();
        git(dir, 'checkout', '-q', '-b', 'feature');
        write(dir, 'tests/e2e/pages/page.ts', 'export {}');
        commit(dir, 'feature');
        git(dir, 'checkout', '-q', 'main');
        write(dir, 'README.md', 'main moved on');
        commit(dir, 'main moved');
        git(dir, 'checkout', '-q', 'feature');
        const r = sel(dir, ['--base', 'main']);
        assert.equal(r.json.mode, 'subset');
        assert.equal(r.json.onlyChanged, `--only-changed=${base}`);
        assert.deepEqual(r.json.specs, []);
    });

    it('commits on the base branch do not leak into the diff', () => {
        const { dir } = repo();
        git(dir, 'checkout', '-q', '-b', 'feature');
        write(dir, 'resources/js/upload.js', 'feature');
        commit(dir, 'feature');
        git(dir, 'checkout', '-q', 'main');
        write(dir, 'composer.lock', 'main only');
        commit(dir, 'main moved');
        git(dir, 'checkout', '-q', 'feature');
        const r = sel(dir, ['--base', 'main']);
        assert.equal(r.json.mode, 'subset');
        assert.doesNotMatch(r.err, /composer\.lock/);
    });

    it('--head selects another commit', () => {
        const { dir, base } = repo();
        write(dir, 'composer.lock', '{}');
        commit(dir);
        write(dir, 'README.md', 'later');
        commit(dir);
        const r = sel(dir, ['--base', base, '--head', 'HEAD~1']);
        assert.equal(r.json.mode, 'full');
    });

    it('a shallow clone without the base selects the full suite', () => {
        const { dir, base } = repo();
        write(dir, 'resources/js/upload.js', '2');
        commit(dir);
        write(dir, 'resources/js/upload.js', '3');
        commit(dir);
        const clone = path.join(tmp(), 'clone');
        git(path.dirname(clone), 'clone', '-q', '--depth', '1', `file://${dir}`, clone);
        const r = sel(clone, ['--base', base]);
        assert.equal(r.code, 0);
        assert.equal(r.json.mode, 'full');
        assert.match(r.err, /does not resolve|shallow/);
    });

    it('a shallow clone where the base exists but has no merge base selects the full suite', () => {
        const { dir } = repo();
        write(dir, 'resources/js/upload.js', '2');
        commit(dir);
        const clone = path.join(tmp(), 'clone');
        git(path.dirname(clone), 'clone', '-q', '--depth', '1', `file://${dir}`, clone);
        // an orphan commit unrelated to the shallow history
        git(clone, 'checkout', '-q', '--orphan', 'unrelated');
        write(clone, 'resources/js/upload.js', 'unrelated');
        git(clone, 'add', '-A');
        git(clone, 'commit', '-q', '-m', 'unrelated');
        git(clone, 'checkout', '-q', 'main');
        const r = sel(clone, ['--base', 'unrelated']);
        assert.equal(r.json.mode, 'full');
        assert.match(r.err, /no merge base.*shallow|no merge base/);
    });

    it('the schedule event skips git and still logs why', () => {
        const { dir, base } = repo();
        const r = sel(dir, ['--base', base, '--event', 'schedule']);
        assert.equal(r.json.mode, 'full');
        assert.match(r.err, /event "schedule"/);
    });
});
