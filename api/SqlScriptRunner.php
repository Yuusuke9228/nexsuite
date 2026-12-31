<?php

class SqlScriptRunner
{
    public static function executeFile(PDO $pdo, $path, $skipPrefixes = [])
    {
        if (!is_file($path)) {
            throw new Exception('SQLファイルが見つかりません: ' . $path);
        }

        $sql = file_get_contents($path);
        if ($sql === false) {
            throw new Exception('SQLファイルの読み込みに失敗しました。');
        }

        self::executeSql($pdo, $sql, $skipPrefixes);
    }

    public static function executeSql(PDO $pdo, $sql, $skipPrefixes = [])
    {
        $statements = self::splitStatements($sql);
        foreach ($statements as $statement) {
            $trimmed = trim($statement);
            if ($trimmed === '') {
                continue;
            }
            if (self::shouldSkip($trimmed, $skipPrefixes)) {
                continue;
            }
            $pdo->exec($trimmed);
        }
    }

    public static function splitStatements($sql)
    {
        $sql = preg_replace('/^\xEF\xBB\xBF/', '', strval($sql));
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        $sql = preg_replace('/^\s*#.*$/m', '', $sql);

        $statements = [];
        $buffer = '';
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $prev = $i > 0 ? $sql[$i - 1] : '';

            if ($char === "'" && !$inDouble && !$inBacktick && $prev !== '\\') {
                $inSingle = !$inSingle;
            } elseif ($char === '"' && !$inSingle && !$inBacktick && $prev !== '\\') {
                $inDouble = !$inDouble;
            } elseif ($char === '`' && !$inSingle && !$inDouble) {
                $inBacktick = !$inBacktick;
            }

            if ($char === ';' && !$inSingle && !$inDouble && !$inBacktick) {
                $statements[] = $buffer;
                $buffer = '';
                continue;
            }

            $buffer .= $char;
        }

        if (trim($buffer) !== '') {
            $statements[] = $buffer;
        }

        return $statements;
    }

    private static function shouldSkip($statement, $skipPrefixes)
    {
        $normalized = strtoupper(ltrim($statement));
        foreach ($skipPrefixes as $prefix) {
            if (strpos($normalized, strtoupper($prefix)) === 0) {
                return true;
            }
        }
        return false;
    }
}
