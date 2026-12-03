<?php
// Telegram.php - notifications + command polling. Kabhi exception nahi fenkta; secrets kabhi message me nahi jate.
class Telegram
{
    private string $token;
    private string $chatId;
    private array $sentTs = [];
    private array $once = [];

    public function __construct(array $cfg)
    {
        $this->token  = (string)($cfg['telegram_token'] ?? '');
        $this->chatId = (string)($cfg['telegram_chat_id'] ?? '');
    }

    public function enabled(): bool
    {
        return $this->token !== '' && preg_match('/^[1-9]\d*$/D', $this->chatId) === 1;
    }

    public function chatId(): string
    {
        return $this->chatId;
    }

    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_NOQUOTES, 'UTF-8');
    }

    protected function call(string $method, array $params, int $timeout = 10): ?array
    {
        if ($this->token === '') return null;
        $ch = curl_init("https://api.telegram.org/bot{$this->token}/{$method}");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $res = curl_exec($ch);
        $err = curl_errno($ch);
        curl_close($ch);
        if ($err || $res === false) return null;
        $j = json_decode($res, true);
        return is_array($j) ? $j : null;
    }

    public function verifyPrivateChat(): bool
    {
        if (!$this->enabled()) return false;
        $r = $this->call('getChat', ['chat_id' => $this->chatId]);
        return ($r['ok'] ?? false) === true
            && (string)($r['result']['id'] ?? '') === $this->chatId
            && ($r['result']['type'] ?? '') === 'private';
    }

    // HTML parse mode. Rate limit: max 15 msg/min (flood se bachne ke liye)
    public function send(string $html, bool $silent = false): bool
    {
        if (!$this->enabled()) return false;
        $now = time();
        $this->sentTs = array_values(array_filter($this->sentTs, fn($t) => $now - $t < 60));
        if (count($this->sentTs) >= 15) return false;
        $this->sentTs[] = $now;
        if (mb_strlen($html) > 3900) $html = mb_substr($html, 0, 3900) . '…';
        $r = $this->call('sendMessage', [
            'chat_id' => $this->chatId, 'text' => $html, 'parse_mode' => 'HTML',
            'disable_notification' => $silent ? 'true' : 'false',
        ]);
        return is_array($r) && !empty($r['ok']);
    }

    public function sendOnce(string $key, string $html): bool
    {
        if (isset($this->once[$key])) return false;
        $this->once[$key] = true;
        return $this->send($html);
    }

    // Long-poll updates. Sirf authorised chat_id ke messages return hote hain.
    public function poll(int $offset, int $timeout = 20): array
    {
        $r = $this->call('getUpdates', ['offset' => $offset, 'timeout' => $timeout, 'allowed_updates' => json_encode(['message'])], $timeout + 5);
        if (!is_array($r) || empty($r['ok'])) return [$offset, []];
        $msgs = [];
        foreach (($r['result'] ?? []) as $u) {
            $offset = max($offset, (int)$u['update_id'] + 1);
            $m = $u['message'] ?? null;
            if (!is_string($m['text'] ?? null) || ($m['chat']['type'] ?? '') !== 'private') continue;
            if ((string)($m['chat']['id'] ?? '') !== $this->chatId) continue; // unauthorised
            $msgs[] = trim($m['text']);
        }
        return [$offset, $msgs];
    }
}
