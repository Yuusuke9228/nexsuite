#!/usr/bin/env node
const fs = require('node:fs');
const path = require('node:path');

const root = process.cwd();
const targets = ['js', 'api', 'scripts', 'native'];

function collectFiles(dir, results = []) {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        if (entry.name === 'node_modules' || entry.name === '.git' || entry.name === '.venv-ocr') {
            continue;
        }
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            collectFiles(full, results);
            continue;
        }
        if (/\.(js|php|py|cpp|html|sh)$/.test(entry.name)) {
            results.push(full);
        }
    }
    return results;
}

const files = targets.flatMap((segment) => {
    const full = path.join(root, segment);
    return fs.existsSync(full) ? collectFiles(full) : [];
});

const candidates = [];
for (const filePath of files) {
    const source = fs.readFileSync(filePath, 'utf8');
    const lines = source.split(/\r?\n/);
    lines.forEach((line, index) => {
        if (!/[\u3040-\u30ff\u3400-\u9fff]/u.test(line)) {
            return;
        }
        if (/data-i18n|registerTranslations\(|AppI18n|console\./.test(line)) {
            return;
        }
        candidates.push({
            file: path.relative(root, filePath),
            line: index + 1,
            text: line.trim()
        });
    });
}

console.log(JSON.stringify(candidates, null, 2));
