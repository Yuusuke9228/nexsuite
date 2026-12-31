#!/usr/bin/env node
const fs = require('node:fs');
const path = require('node:path');

const root = process.cwd();
const localeDir = path.join(root, 'locales');
const uiLocaleDir = path.join(localeDir, 'ui');
const pageLocaleDir = path.join(localeDir, 'pages');
const supportedLanguages = ['ja', 'en', 'vi', 'th', 'id', 'zh-CN', 'es'];
const requiredPages = ['help', 'terms', 'admin-manual', 'share', 'install'];
const uiCatalogs = Object.fromEntries(
    supportedLanguages
        .map((language) => {
            const filePath = path.join(uiLocaleDir, `${language}.json`);
            if (!fs.existsSync(filePath)) {
                return [language, null];
            }
            return [language, JSON.parse(fs.readFileSync(filePath, 'utf8'))];
        })
);
const ja = uiCatalogs.ja;

function compareKeySets(name, left, right) {
    const leftKeys = new Set(Object.keys(left || {}));
    const rightKeys = new Set(Object.keys(right || {}));
    const missingInRight = [...leftKeys].filter((key) => !rightKeys.has(key)).sort();
    return { name, missingInRight, missingInLeft: [] };
}

function collectFiles(dir, extensions, results = []) {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        if (entry.name === 'node_modules' || entry.name === '.git' || entry.name === '.venv-ocr') {
            continue;
        }
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            collectFiles(full, extensions, results);
            continue;
        }
        if (extensions.some((ext) => entry.name.endsWith(ext))) {
            results.push(full);
        }
    }
    return results;
}

function getProjectFiles(extensions) {
    const directories = ['js', 'api', 'scripts', 'native', 'tests'];
    const rootFiles = ['index.html', 'view.html', 'share.html', 'help.html', 'admin-manual.html', 'knowledge.html', 'install.php', 'terms.html', 'package.json', 'readme.md'];
    const results = [];
    directories.forEach((segment) => {
        const full = path.join(root, segment);
        if (fs.existsSync(full)) {
            collectFiles(full, extensions, results);
        }
    });
    rootFiles.forEach((fileName) => {
        const full = path.join(root, fileName);
        if (fs.existsSync(full) && extensions.some((ext) => full.endsWith(ext))) {
            results.push(full);
        }
    });
    return results;
}

function needsCatalog(value) {
    const text = String(value || '').trim();
    if (!text) return false;
    if (/[\u3040-\u30ff\u3400-\u9fff]/u.test(text)) return true;
    return [
        'Toggle navigation',
        'Python runtime not found for local AI scripts.',
        'Usage: run_local_ai_python.sh <script_path> [args...]',
        'usage: video_motion_analyzer <frame_path...>'
    ].includes(text);
}

function addMatch(collection, filePath, value) {
    const normalized = String(value || '').replace(/\\n/g, '\n').trim().replace(/[:：]\s*$/, '');
    if (!needsCatalog(normalized)) {
        return;
    }
    collection.add(`${path.relative(root, filePath)}::${normalized}`);
}

function scanCandidates() {
    const files = [
        'js/api.js',
        'js/install.js',
        'js/projects.js',
        'js/editor.js',
        'api/api.php',
        'api/setup.php',
        'api/VideoOcrService.php',
        'api/VideoSceneAnalysisService.php',
        'api/AudioTranscriptionService.php',
        'api/LocalTranslationService.php',
        'api/AiProcedureService.php',
        'scripts/local_translate_subtitles.py',
        'scripts/run_local_ai_python.sh',
        'native/video_motion_analyzer.cpp',
    ].map((filePath) => path.join(root, filePath)).filter((filePath) => fs.existsSync(filePath));
    const matches = new Set();

    for (const filePath of files) {
        const source = fs.readFileSync(filePath, 'utf8');
        const lines = source.split(/\r?\n/);
        lines.forEach((line) => {
            const patterns = [
                /\b(?:window\.)?(?:alert|confirm|prompt)\(\s*['"`]([^'"`]+)['"`]/,
                /new Error\(\s*['"`]([^'"`]+)['"`]/,
                /throw new (?:Exception|RuntimeException)\(\s*'([^']+)'/,
                /throw new (?:Exception|RuntimeException)\(\s*"([^"]+)"/,
                /'message'\s*=>\s*'([^']+)'/,
                /'error'\s*=>\s*'([^']+)'/,
                /std::cerr\s*<<\s*"([^"]+)"/,
                /echo\s+"([^"]+)"/,
                /print\(\s*"([^"]+)"/,
            ];
            patterns.forEach((pattern) => {
                const match = line.match(pattern);
                if (match?.[1] && !match[1].includes('${')) {
                    addMatch(matches, filePath, match[1]);
                }
            });
        });
    }

    return [...matches].sort();
}

function collectUnusedExactKeys(exactMap, fileContents) {
    return Object.keys(exactMap).filter((key) => {
        if (!key.trim()) {
            return false;
        }
        return !fileContents.some((source) => source.includes(key));
    }).sort();
}

function shouldCheckUnusedExactKeys() {
    return process.env.CHECK_UNUSED_EXACT_KEYS === '1';
}

const comparisons = supportedLanguages.flatMap((language) => {
    const catalog = uiCatalogs[language];
    if (!catalog || language === 'ja') {
        return [];
    }
    return [
        compareKeySets(`${language} keys`, ja.keys, catalog.keys),
        compareKeySets(`${language} exact`, ja.exact, catalog.exact),
    ];
});

const candidateMessages = scanCandidates();
const jaExact = new Set(Object.keys(ja.exact || {}));
const missingCatalogEntries = candidateMessages
    .map((entry) => entry.split('::'))
    .filter(([, value]) => !jaExact.has(value))
    .map(([file, value]) => `${file} -> ${value}`);

const usageFiles = shouldCheckUnusedExactKeys()
    ? getProjectFiles(['.js', '.php', '.html', '.py', '.cpp', '.sh', '.md', '.json'])
    : [];
const usageSources = shouldCheckUnusedExactKeys()
    ? usageFiles.map((filePath) => fs.readFileSync(filePath, 'utf8'))
    : [];
const unusedExactKeys = shouldCheckUnusedExactKeys()
    ? collectUnusedExactKeys(ja.exact || {}, usageSources)
    : [];

let failed = false;
for (const language of supportedLanguages) {
    if (!uiCatalogs[language]) {
        failed = true;
        console.error(`Missing UI locale catalog: locales/ui/${language}.json`);
    }
}

for (const result of comparisons) {
    if (result.missingInRight.length || result.missingInLeft.length) {
        failed = true;
        console.error(`Locale mismatch in ${result.name}:`);
        if (result.missingInRight.length) {
            console.error(`  Missing in target: ${result.missingInRight.join(', ')}`);
        }
        if (result.missingInLeft.length) {
            console.error(`  Missing in ja: ${result.missingInLeft.join(', ')}`);
        }
    }
}

for (const pageName of requiredPages) {
    for (const language of supportedLanguages) {
        const filePath = path.join(pageLocaleDir, pageName, `${language}.html`);
        if (!fs.existsSync(filePath)) {
            failed = true;
            console.error(`Missing localized page fragment: locales/pages/${pageName}/${language}.html`);
            continue;
        }
        const visibleText = fs.readFileSync(filePath, 'utf8')
            .replace(/<script[\s\S]*?<\/script>/gi, ' ')
            .replace(/<style[\s\S]*?<\/style>/gi, ' ')
            .replace(/<[^>]+>/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
        if (!visibleText) {
            failed = true;
            console.error(`Localized page fragment is empty: locales/pages/${pageName}/${language}.html`);
        }
    }
}

if (missingCatalogEntries.length) {
    failed = true;
    console.error('Locale catalog is missing user-facing strings:');
    missingCatalogEntries.forEach((entry) => console.error(`  ${entry}`));
}

if (unusedExactKeys.length) {
    const preview = unusedExactKeys.slice(0, 20);
    console.log(`Unused exact locale keys: ${unusedExactKeys.length}`);
    preview.forEach((key) => console.log(`  ${key}`));
    if (unusedExactKeys.length > preview.length) {
        console.log(`  ... ${unusedExactKeys.length - preview.length} more`);
    }
}

if (failed) {
    process.exit(1);
}

console.log('Locale catalogs are consistent.');
