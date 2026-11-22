#!/usr/bin/env node
/*
 * PHP CLI in php-wasm for this repository, so no local PHP is needed.
 *
 * The repository is mounted at /work, the WordPress core chosen with --wasm-wp at
 * /usr/src/wordpress and dev/phpwasm/data at /dbdata, the paths tests/bootstrap.php and
 * dev/wp-tests-config.php expect. A `php ...` subprocess
 * (system(), proc_open()) starts a fresh php-wasm instance with the same mounts.
 *
 * Usage: node dev/phpwasm/php.mjs [--wasm-php=8.3] [--wasm-wp=7.1.5] [--wasm-cwd=/work] [--wasm-net] <php args>
 * Environment variables named WP_*, SOFTGLAZE_*, PHPUNIT_* and COMPOSER_* are passed to PHP; HOME is /tmp.
 */
import { loadNodeRuntime, createNodeFsMountHandler, withNetworking } from '@php-wasm/node';
import { PHP } from '@php-wasm/universal';
import { createSpawnHandler } from '@php-wasm/util';
import fs from 'node:fs';
import tls from 'node:tls';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const workspace = path.resolve(here, '..', '..');

let args = process.argv.slice(2);
let phpVersion = process.env.SOFTGLAZE_WASM_PHP || '8.3';
let wpVersion = process.env.SOFTGLAZE_WASM_WP || '7.1.5';
let cwd = '/work';
let network = false;
while (args.length && args[0].startsWith('--wasm-')) {
	const [key, value] = args.shift().slice(7).split('=');
	if (key === 'php') phpVersion = value;
	else if (key === 'wp') wpVersion = value;
	else if (key === 'cwd') cwd = value;
	else if (key === 'net') network = true;
	else {
		process.stderr.write(`php.mjs: unknown option --wasm-${key}\n`);
		process.exit(3);
	}
}

const dataDir = path.join(here, 'data');
fs.mkdirSync(dataDir, { recursive: true });
const mounts = [
	[workspace, '/work'],
	[path.join(here, 'wp', wpVersion, 'wordpress'), '/usr/src/wordpress'],
	[dataDir, '/dbdata'],
];
for (const [host] of mounts) {
	if (!fs.existsSync(host)) {
		process.stderr.write(`php.mjs: missing ${host}\n`);
		process.exit(3);
	}
}

const env = { TMPDIR: '/tmp', HOME: '/tmp', TERM: 'dumb', PATH: '/usr/local/bin:/usr/bin:/bin' };
for (const [k, v] of Object.entries(process.env)) {
	if (/^(WP_|SOFTGLAZE_|PHPUNIT_|COMPOSER_)/.test(k)) env[k] = v;
}


// Minimal shell word splitter: quotes, backslash escapes, and dropped redirections.
function splitShell(line) {
	const words = [];
	let cur = '', quote = null, any = false;
	for (let i = 0; i < line.length; i++) {
		const c = line[i];
		if (quote === "'") { if (c === "'") quote = null; else cur += c; continue; }
		if (quote === '"') {
			if (c === '"') quote = null;
			else if (c === '\\' && i + 1 < line.length && '"\\$`'.includes(line[i + 1])) cur += line[++i];
			else cur += c;
			continue;
		}
		if (c === "'" || c === '"') { quote = c; any = true; continue; }
		if (c === '\\' && i + 1 < line.length) { cur += line[++i]; any = true; continue; }
		if (/\s/.test(c)) { if (cur !== '' || any) words.push(cur); cur = ''; any = false; continue; }
		cur += c;
	}
	if (cur !== '' || any) words.push(cur);
	return words.filter((w) => !/^\d?>&?\d*$/.test(w) && w !== '/dev/null');
}

async function exitCodeOf(response) {
	try {
		return await response.exitCode;
	} catch (e) {
		if (e && e.name === 'ExitStatus') return e.status === undefined ? 1 : e.status;
		throw e;
	}
}

async function spawnProgram(command, processApi, options) {
	processApi.notifySpawn();
	if (process.env.SOFTGLAZE_WASM_DEBUG) process.stderr.write('spawn ' + JSON.stringify(command) + String.fromCharCode(10));
	let argv = command;
	if (argv[0] === '/bin/sh' && argv[1] === '-c' && typeof argv[2] === 'string') argv = splitShell(argv[2]);
	if (argv[0] === 'exec') argv = argv.slice(1);
	const program = (argv[0] || '').split('/').pop();
	if (program !== 'php') {
		processApi.stderr(`php.mjs: cannot spawn ${argv[0]}\n`);
		processApi.exit(127);
		return;
	}
	try {
		const child = await makePhp();
		if (options && options.cwd) child.chdir(options.cwd);
		const childEnv = { ...env, ...((options && options.env) || {}) };
		const res = await child.cli(['php', ...iniArgs, ...argv.slice(1)], { env: childEnv });
		const done = [
			res.stdout.pipeTo(new WritableStream({ write(chunk) { processApi.stdout(chunk); } })),
			res.stderr.pipeTo(new WritableStream({ write(chunk) { processApi.stderr(chunk); } })),
		];
		const code = await exitCodeOf(res);
		await Promise.allSettled(done);
		processApi.exit(code);
	} catch (e) {
		processApi.stderr(String((e && e.stack) || e) + '\n');
		processApi.exit(255);
	}
}

const iniArgs = ['-d', 'memory_limit=' + (process.env.SOFTGLAZE_WASM_MEMORY || '512M'), '-d', 'display_errors=stderr', '-d', 'openssl.cafile=/tmp/ca-bundle.crt', '-d', 'curl.cainfo=/tmp/ca-bundle.crt'];
let pid = 1;
async function makePhp() {
	let emscriptenOptions = { processId: pid++, ENV: env };
	// Outbound sockets only when asked (--wasm-net): the build's composer install needs Packagist.
	if (network) emscriptenOptions = await withNetworking(emscriptenOptions);
	const php = new PHP(await loadNodeRuntime(phpVersion, { emscriptenOptions }));
	for (const [host, vfs] of mounts) {
		php.mkdir(vfs);
		await php.mount(vfs, createNodeFsMountHandler(host));
	}
	php.mkdir('/tmp');
	php.writeFile('/tmp/ca-bundle.crt', tls.rootCertificates.join('\n'));
	await php.setSpawnHandler(createSpawnHandler(spawnProgram));
	php.chdir(cwd);
	return php;
}

const php = await makePhp();
const response = await php.cli(['php', ...iniArgs, ...args], { env, cwd });
const pipes = [
	response.stdout.pipeTo(new WritableStream({ write(chunk) { process.stdout.write(chunk); } })),
	response.stderr.pipeTo(new WritableStream({ write(chunk) { process.stderr.write(chunk); } })),
];
const code = await exitCodeOf(response);
await Promise.allSettled(pipes);
process.exitCode = code;
setTimeout(() => process.exit(code), 50);
