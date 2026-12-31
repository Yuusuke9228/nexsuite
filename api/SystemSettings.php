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
            'local_stt_model' => LOCAL_STT_MODEL,
            'local_stt_compute_type' => LOCAL_STT_COMPUTE_TYPE,
            'local_enabled' => FASTER_WHISPER_COMMAND !== '' || WHISPER_CLI_COMMAND !== '',
            'external_enabled' => OPENAI_API_KEY !== ''
        ];
    }

    public function getAppSummary()
    {
        return AppConfig::getPublicSummary();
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
