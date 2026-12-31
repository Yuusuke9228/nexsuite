<?php
// LocalTranslationService.php - Local translation command連携

class LocalTranslationService
{
    public function translateTexts(array $texts, string $sourceLanguage, string $targetLanguage): array
    {
        if (!defined('LOCAL_TRANSLATION_COMMAND') || trim(strval(LOCAL_TRANSLATION_COMMAND)) === '') {
            throw new Exception('The local translation command is not configured. Save LOCAL_TRANSLATION_COMMAND in the system settings.');
        }

        $normalizedTexts = array_map(static function ($text) {
            return trim(strval($text ?? ''));
        }, $texts);

        $tmpDir = sys_get_temp_dir() . '/video_manual_translate_' . uniqid('', true);
        if (!@mkdir($tmpDir, 0755, true) && !is_dir($tmpDir)) {
            throw new Exception('The temporary directory for translation could not be created.');
        }

        $inputPath = $tmpDir . '/input.json';
        $outputPath = $tmpDir . '/output.json';
        file_put_contents(
            $inputPath,
            json_encode([
                'source_language' => $this->normalizeLanguageCode($sourceLanguage),
                'target_language' => $this->normalizeLanguageCode($targetLanguage),
                'texts' => $normalizedTexts
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        $command = trim(strval(LOCAL_TRANSLATION_COMMAND))
            . ' --input ' . escapeshellarg($inputPath)
            . ' --output ' . escapeshellarg($outputPath)
            . ' --source-language ' . escapeshellarg($this->normalizeLanguageCode($sourceLanguage))
            . ' --target-language ' . escapeshellarg($this->normalizeLanguageCode($targetLanguage))
            . ' --lang ' . escapeshellarg(class_exists('AppLocale') ? AppLocale::current() : 'ja');

        exec($command . ' 2>&1', $outputLines, $exitCode);
        $stderr = trim(implode("\n", $outputLines));
        if ($exitCode !== 0) {
            $this->cleanupTmpDir($tmpDir);
            throw new Exception($stderr !== '' ? $stderr : 'Failed to run the local translation command.');
        }

        $raw = is_file($outputPath) ? file_get_contents($outputPath) : '';
        $decoded = json_decode(strval($raw), true);
        $this->cleanupTmpDir($tmpDir);

        if (!is_array($decoded)) {
            throw new Exception('The local translation result could not be parsed.');
        }

        $translated = $decoded['texts'] ?? $decoded;
        if (!is_array($translated) || count($translated) !== count($normalizedTexts)) {
            throw new Exception('The number of returned local translations does not match.');
        }

        return array_map(static function ($item, $fallback) {
            if (is_array($item)) {
                return trim(strval($item['text'] ?? $fallback));
            }
            return trim(strval($item ?? $fallback));
        }, $translated, $normalizedTexts);
    }

    private function normalizeLanguageCode(string $languageCode): string
    {
        $value = strtolower(trim(str_replace('_', '-', $languageCode)));
        if ($value === '') {
            return 'ja';
        }
        if (strpos($value, 'zh') === 0) {
            return 'zh';
        }
        return preg_replace('/-.+$/', '', $value) ?: 'ja';
    }

    private function cleanupTmpDir(string $tmpDir): void
    {
        foreach (['input.json', 'output.json'] as $file) {
            @unlink($tmpDir . '/' . $file);
        }
        @rmdir($tmpDir);
    }
}
