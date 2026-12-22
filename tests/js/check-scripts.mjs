// Syntax check of a JavaScript file: node tests/js/check-scripts.mjs <file.js>
// Exit code 0 when the file parses, non-zero otherwise.
import { spawnSync } from 'node:child_process';

const file = process.argv[2];
if (!file) {
    console.error('usage: node check-scripts.mjs <file.js>');
    process.exit(2);
}

const result = spawnSync(process.execPath, ['--check', file], { encoding: 'utf8' });
process.stdout.write(result.stdout || '');
process.stderr.write(result.stderr || '');
process.exit(result.status === null ? 1 : result.status);
