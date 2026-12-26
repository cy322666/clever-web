import test from 'node:test';
import assert from 'node:assert/strict';
import {execFileSync, spawnSync} from 'node:child_process';
import {mkdtempSync, readFileSync, rmSync, statSync, writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';

const prepare = fileURLToPath(new URL('../../../ops/deploy/prepare-ssh.sh', import.meta.url));

test('the deployment client negotiates only the verified ED25519 host key', () => {
    const root = mkdtempSync(join(tmpdir(), 'deploy-ssh-'));
    try {
        const hostKey = join(root, 'host');
        execFileSync('ssh-keygen', ['-q', '-t', 'ed25519', '-N', '', '-f', hostKey]);
        const fingerprint = execFileSync('ssh-keygen', ['-E', 'sha256', '-lf', hostKey + '.pub'], {encoding: 'utf8'}).split(' ')[1];
        const key = readFileSync(hostKey + '.pub', 'utf8').trim().split(' ').slice(0, 2).join(' ');
        writeFileSync(join(root, 'ssh-keyscan'), '#!/bin/sh\nprintf "server %s\\n" "$FIXTURE_HOST_KEY"\n', {mode: 0o700});
        const env = {...process.env, PATH: root + ':' + process.env.PATH, RUNNER_TEMP: root, FIXTURE_HOST_KEY: key,
            PROD_SSH_HOST: 'server.test', PROD_SSH_USER: 'deploy', PROD_SSH_PORT: '2222',
            PROD_SSH_FINGERPRINT: fingerprint, PROD_SSH_PRIVATE_KEY: 'test fixture'};
        execFileSync('bash', [prepare], {env});
        const dir = join(root, 'clever-production-ssh');
        const config = execFileSync('ssh', ['-G', '-F', join(dir, 'config'), 'clever-production'], {encoding: 'utf8'});
        assert.match(config, /^stricthostkeychecking (true|yes)$/m);
        assert.match(config, /^hostkeyalgorithms ssh-ed25519$/m);
        assert.match(config, /^hostkeyalias clever-production$/m);
        assert.equal(readFileSync(join(dir, 'known_hosts'), 'utf8'), 'clever-production ' + key + '\n');
        assert.equal(statSync(join(dir, 'identity')).mode & 0o777, 0o600);
        const rejected = spawnSync('bash', [prepare], {env: {...env, PROD_SSH_FINGERPRINT: 'wrong'}, encoding: 'utf8'});
        assert.notEqual(rejected.status, 0);
        assert.match(rejected.stderr, /does not match/);
    } finally {
        rmSync(root, {recursive: true, force: true});
    }
});
