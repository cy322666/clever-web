import test from 'node:test';
import assert from 'node:assert/strict';
import {execFileSync, spawnSync} from 'node:child_process';
import {mkdtempSync, readFileSync, rmSync, statSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';

const prepare = fileURLToPath(new URL('../../../ops/deploy/prepare-ssh.sh', import.meta.url));

test('the deployment client negotiates only the verified ED25519 host key', () => {
    const root = mkdtempSync(join(tmpdir(), 'deploy-ssh-'));
    try {
        const hostKey = join(root, 'host');
        execFileSync('ssh-keygen', ['-q', '-t', 'ed25519', '-N', '', '-f', hostKey]);
        const key = readFileSync(hostKey + '.pub', 'utf8').trim().split(' ').slice(0, 2).join(' ');
        const env = {...process.env, RUNNER_TEMP: root,
            PROD_SSH_HOST: 'server.test', PROD_SSH_USER: 'deploy', PROD_SSH_PORT: '2222',
            PROD_SSH_HOST_KEY: key, PROD_SSH_PRIVATE_KEY: 'test fixture'};
        execFileSync('bash', [prepare], {env});
        const dir = join(root, 'clever-production-ssh');
        const config = execFileSync('ssh', ['-T', '-G', '-F', join(dir, 'config'), 'clever-production'], {encoding: 'utf8'});
        assert.match(config, /^stricthostkeychecking (true|yes)$/m);
        assert.match(config, /^hostkeyalgorithms ssh-ed25519$/m);
        assert.match(config, /^hostkeyalias clever-production$/m);
        assert.equal(readFileSync(join(dir, 'known_hosts'), 'utf8'), 'clever-production ' + key + '\n');
        assert.equal(statSync(join(dir, 'identity')).mode & 0o777, 0o600);
        const rejected = spawnSync('bash', [prepare], {env: {...env, PROD_SSH_HOST_KEY: key + '\n' + 'another entry'}, encoding: 'utf8'});
        assert.notEqual(rejected.status, 0);
        assert.match(rejected.stderr, /Invalid production ED25519/);
    } finally {
        rmSync(root, {recursive: true, force: true});
    }
});
