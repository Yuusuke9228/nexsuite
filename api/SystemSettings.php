<?php

require_once __DIR__ . '/AppConfig.php';

class SystemSettings
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
        $this->ensureSchema();
    }

    public function ensureSchema()
    {
        $this->db->query("
            CREATE TABLE IF NOT EXISTS system_settings (
                setting_key VARCHAR(120) PRIMARY KEY,
                setting_value LONGTEXT NULL,
                updated_by INT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
    }

    public function getSpeechToTextSettings()
    {
        return [
            'openai_api_key' => strval(defined('OPENAI_API_KEY') ? OPENAI_API_KEY : ''),
            'openai_stt_model' => strval(defined('OPENAI_STT_MODEL') ? OPENAI_STT_MODEL : 'whisper-1'),
            'openai_stt_endpoint' => strval(defined('OPENAI_STT_ENDPOINT') ? OPENAI_STT_ENDPOINT : 'https://api.openai.com/v1/audio/transcriptions'),
            'local_stt_model' => strval(defined('LOCAL_STT_MODEL') ? LOCAL_STT_MODEL : 'small'),
            'local_stt_compute_type' => strval(defined('LOCAL_STT_COMPUTE_TYPE') ? LOCAL_STT_COMPUTE_TYPE : 'int8'),
            'faster_whisper_command' => strval(defined('FASTER_WHISPER_COMMAND') ? FASTER_WHISPER_COMMAND : ''),
            'whisper_cli_command' => strval(defined('WHISPER_CLI_COMMAND') ? WHISPER_CLI_COMMAND : ''),
            'local_translation_command' => strval(defined('LOCAL_TRANSLATION_COMMAND') ? LOCAL_TRANSLATION_COMMAND : '')
        ];
    }

    public function updateSpeechToTextSettings($payload, $updatedBy)
    {
        $allowed = [
            'openai_api_key',
            'openai_stt_model',
            'openai_stt_endpoint',
            'local_stt_model',
            'local_stt_compute_type',
            'faster_whisper_command',
            'whisper_cli_command',
            'local_translation_command'
        ];

        $normalized = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $payload)) {
                $normalized[$key] = trim(strval($payload[$key]));
            }
        }

        $values = array_merge(AppConfig::getWritableConfigValues(), $this->getSpeechToTextSettings(), $normalized);

        if (!AppConfig::isLocalConfigWritable()) {
            throw new Exception('config.local.php に書き込めません。authorityをconfirmationしてください。');
        }

        $written = file_put_contents(AppConfig::getLocalConfigPath(), AppConfig::buildGeneratedConfig($values));
        if ($written === false) {
            throw new Exception('config.local.php の書き込みに失敗しました。');
        }
        $this->persistValues($normalized, $updatedBy);

        return [
            'openai_api_key' => $values['openai_api_key'],
            'openai_stt_model' => $values['openai_stt_model'],
            'openai_stt_endpoint' => $values['openai_stt_endpoint'],
            'local_stt_model' => $values['local_stt_model'],
            'local_stt_compute_type' => $values['local_stt_compute_type'],
            'faster_whisper_command' => $values['faster_whisper_command'],
            'whisper_cli_command' => $values['whisper_cli_command'],
            'local_translation_command' => $values['local_translation_command']
        ];
    }

    public function getAppSummary()
    {
        $summary = AppConfig::getInternalSummary();
        $summary['install_lock_exists'] = AppConfig::hasInstallLock();
        $summary['sso_metadata_url'] = rtrim(APP_URL, '/') . '/api/api.php?type=sso&action=metadata';
        $summary['sso_acs_url'] = rtrim(APP_URL, '/') . '/api/api.php?type=sso&action=login';
        return $summary;
    }

    public static function persistValuesPdo(PDO $pdo, array $values, $updatedBy = null)
    {
        if (empty($values)) {
            return;
        }

        $stmt = $pdo->prepare("
            INSERT INTO system_settings (setting_key, setting_value, updated_by)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE
                setting_value = VALUES(setting_value),
                updated_by = VALUES(updated_by),
                updated_at = CURRENT_TIMESTAMP
        ");

        foreach ($values as $key => $value) {
            $stmt->execute([
                strval($key),
                $value === null ? null : strval($value),
                $updatedBy === null ? null : intval($updatedBy)
            ]);
        }
    }

    private function persistValues(array $values, $updatedBy)
    {
        if (empty($values)) {
            return;
        }

        foreach ($values as $key => $value) {
            $this->db->query("
                INSERT INTO system_settings (setting_key, setting_value, updated_by)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    setting_value = VALUES(setting_value),
                    updated_by = VALUES(updated_by),
                    updated_at = CURRENT_TIMESTAMP
            ", [
                strval($key),
                $value === null ? null : strval($value),
                $updatedBy === null ? null : intval($updatedBy)
            ]);
        }
    }
}
