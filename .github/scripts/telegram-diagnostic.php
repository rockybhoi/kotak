<?php
// Run from the project root. This probe uses only Telegram and a simulated status handler.
require 'bootstrap.php';
require 'telegram_bot.php';

try {
    $cfg = loadConfig(false);
    validatePaperRuntime($cfg);
    $lock = acquireRuntimeLock($cfg, 'telegram');
    $telegram = new class($cfg) extends Telegram {
        public ?int $messageId = null;
        public bool $pollSucceeded = false;
        public bool $receivedStatus = false;

        public function botFingerprint(): ?string
        {
            $reply = $this->call('getMe', []);
            $id = $reply['result']['id'] ?? null;
            return ($reply['ok'] ?? false) && is_int($id) ? substr(hash('sha256', (string)$id), 0, 16) : null;
        }

        protected function call(string $method, array $params, int $timeout = 10): ?array
        {
            $reply = parent::call($method, $params, $timeout);
            if ($method === 'getUpdates') {
                $this->pollSucceeded = ($reply['ok'] ?? false) === true;
                if ($this->pollSucceeded) {
                    $reply['result'] = array_values(array_filter($reply['result'] ?? [], static fn(array $update): bool =>
                        ($update['message']['date'] ?? 0) >= time() - 1800));
                }
            }
            if ($method === 'sendMessage') {
                $this->messageId = ($reply['ok'] ?? false) ? ($reply['result']['message_id'] ?? null) : null;
            }
            if (($reply['ok'] ?? false) !== true) {
                fprintf(STDERR, "Telegram %s failed (API code %d).\n", $method, (int)($reply['error_code'] ?? 0));
            }
            return $reply;
        }

        public function poll(int $offset, int $timeout = 20): array
        {
            [$next, $messages] = parent::poll($offset, $timeout);
            $this->receivedStatus = in_array('/status', $messages, true);
            return [$next, $this->receivedStatus ? ['/status'] : []];
        }
    };
    $fingerprint = $telegram->botFingerprint();
    if ($fingerprint === null || !$telegram->verifyPrivateChat()) throw new RuntimeException();
    echo "Bot fingerprint: $fingerprint; private chat verified.\n";
    $source = getenv('GITHUB_ACTIONS') === 'true' ? 'GitHub Actions' : 'DigitalOcean VPS';
    if (getenv('KOTAK_TELEGRAM_STATUS_ONLY') !== '1') {
        if (!$telegram->send("[$source Telegram diagnostic] Delivery check. No trading session started.")) throw new RuntimeException();
        echo 'Diagnostic notification accepted by Telegram. Message ID: ', $telegram->messageId, PHP_EOL;
    }
    $telegram->messageId = null;
    $offset = 0;
    // Do not acknowledge queued commands or consume anything other than a read-only /status reply.
    pollTelegramCommands($telegram, $cfg, new PnLCalculator($cfg), $offset, 8);
    if (!$telegram->pollSucceeded || ($telegram->receivedStatus && $telegram->messageId === null)) throw new RuntimeException();
    echo $telegram->receivedStatus
        ? 'Authorized /status reply accepted by Telegram. Message ID: ' . $telegram->messageId . PHP_EOL
        : "No recent authorized /status command was available.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Telegram diagnostic did not complete. Check the sanitized method result above.\n");
    exit(1);
}
