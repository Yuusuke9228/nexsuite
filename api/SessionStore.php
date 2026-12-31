<?php
final class SessionStore
{
    public function __construct(private PDO $db) {}

    public function allowLogin(string $username): bool
    {
        $this->db->exec("DELETE FROM login_windows WHERE expires_at <= UTC_TIMESTAMP() LIMIT 500");
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        foreach (['ip:'.$ip => 120, 'account:'.mb_strtolower(trim($username)) => 15] as $key => $limit) {
            $bucket = hash('sha256', $key);
            $request = $this->db->prepare("INSERT INTO login_windows VALUES (?,1,UTC_TIMESTAMP()+INTERVAL 5 MINUTE)
                ON DUPLICATE KEY UPDATE attempts=IF(expires_at<=UTC_TIMESTAMP(),1,attempts+1),
                    expires_at=IF(expires_at<=UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 5 MINUTE,expires_at)");
            $request->execute([$bucket]);
            $read = $this->db->prepare('SELECT attempts FROM login_windows WHERE bucket=?');
            $read->execute([$bucket]);
            if ($read->fetchColumn() > $limit) return false;
        }
        return true;
    }

    public function register(string $token, int $id): void
    {
        $this->db->exec("DELETE FROM app_sessions WHERE expires_at<=UTC_TIMESTAMP() LIMIT 500");
        $this->db->prepare("INSERT INTO app_sessions VALUES (?,?,UTC_TIMESTAMP()+INTERVAL 12 HOUR)")
            ->execute([hash('sha256',$token), $id]);
        $this->cookie($token);
    }

    public function active(string $token): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM app_sessions s JOIN users u ON u.id=s.user_id
            WHERE s.token_hash=? AND s.expires_at>UTC_TIMESTAMP() AND u.is_active=1");
        $stmt->execute([hash('sha256',$token)]);
        return (bool)$stmt->fetchColumn();
    }

    public function logout(string $token): void
    {
        $this->db->prepare("DELETE FROM app_sessions WHERE token_hash=?")->execute([hash('sha256',$token)]);
        $this->cookie('');
    }

    private function cookie(string $token): void
    {
        setcookie('nx_media', $token, [
            'path'=>'/uploads/', 'secure'=>(bool)SESSION_COOKIE_SECURE, 'httponly'=>true,
            'samesite'=>'Strict', 'expires'=>$token === '' ? 1 : time()+43200
        ]);
    }
}
