<?php

declare(strict_types=1);

final class ImapClient
{
    /** @var resource|null */
    private $socket = null;
    private int $seq = 0;

    public function connect(string $host, int $port, bool $secure, bool $allowBadCert): void
    {
        $remote = ($secure ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => !$allowBadCert,
                'verify_peer_name' => !$allowBadCert,
                'allow_self_signed' => $allowBadCert,
            ],
        ]);
        $socket = @stream_socket_client($remote, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) {
            throw new RuntimeException('Could not reach the mail server.');
        }
        stream_set_timeout($socket, 30);
        $this->socket = $socket;
        $this->readResponse(null);
    }

    public function login(string $user, string $password): void
    {
        $this->run('LOGIN ' . $this->quote($user) . ' ' . $this->quote($password));
    }

    public function listMailboxes(): array
    {
        $raw = $this->run('LIST "" "*"');
        $boxes = [];
        foreach (preg_split("/\r\n/", $raw) ?: [] as $line) {
            if (!preg_match('/^\* LIST \(([^)]*)\) "[^"]*" (.+)$/', $line, $match) &&
                !preg_match('/^\* LIST \(([^)]*)\) NIL (.+)$/', $line, $match)) {
                continue;
            }
            $boxes[] = [
                'flags' => $match[1],
                'path' => trim($match[2], "\" \t"),
            ];
        }
        return $boxes;
    }

    public function select(string $mailbox): int
    {
        $raw = $this->run('SELECT ' . $this->quote($mailbox));
        if (preg_match('/\* (\d+) EXISTS/', $raw, $match)) {
            return (int) $match[1];
        }
        return 0;
    }

    public function fetchHeaders(int $start, int $end): string
    {
        return $this->run(sprintf(
            'FETCH %d:%d (UID FLAGS BODY.PEEK[HEADER.FIELDS (FROM TO CC SUBJECT DATE)])',
            $start,
            $end
        ));
    }

    public function fetchUidHeader(string $uid): string
    {
        return $this->run('UID FETCH ' . $uid . ' (UID FLAGS BODY.PEEK[HEADER.FIELDS (FROM TO CC SUBJECT DATE)])');
    }

    public function search(string $criteria): array
    {
        $raw = $this->run('UID SEARCH ' . $criteria);
        if (!preg_match('/\* SEARCH(.*)/', $raw, $match)) {
            return [];
        }
        $ids = array_filter(preg_split('/\s+/', trim($match[1])) ?: []);
        return array_values($ids);
    }

    public function fetchBody(string $uid): string
    {
        return $this->run('UID FETCH ' . $uid . ' (FLAGS BODY.PEEK[])');
    }

    public function storeFlag(string $uid, string $flag, bool $add): void
    {
        $action = $add ? '+FLAGS' : '-FLAGS';
        $this->run('UID STORE ' . $uid . ' ' . $action . ' (' . $flag . ')');
    }

    /**
     * Save a raw RFC822 message into a mailbox (Sent / Drafts).
     *
     * @param list<string> $flags
     */
    public function append(string $mailbox, string $message, array $flags = ['\\Seen']): void
    {
        if (!$this->socket) {
            throw new RuntimeException('Not connected to IMAP.');
        }
        $flagPart = $flags !== [] ? ' (' . implode(' ', $flags) . ')' : '';
        $size = strlen($message);
        $this->seq++;
        $tag = 'A' . $this->seq;
        fwrite($this->socket, $tag . ' APPEND ' . $this->quote($mailbox) . $flagPart . ' {' . $size . "}\r\n");

        $line = fgets($this->socket);
        if ($line === false) {
            throw new RuntimeException('The mail server closed the connection.');
        }
        if (isset($line[0]) && $line[0] === '+') {
            fwrite($this->socket, $message . "\r\n");
            $this->readResponse($tag);
            return;
        }
        // Some servers answer tagged OK/NO immediately (rare) or reject without +.
        if (stripos($line, $tag . ' OK') === 0) {
            return;
        }
        throw new RuntimeException(trim($line) !== '' ? trim($line) : 'IMAP APPEND was rejected.');
    }

    public function moveTo(string $uid, string $mailbox): void
    {
        try {
            $this->run('UID MOVE ' . $uid . ' ' . $this->quote($mailbox));
        } catch (Throwable $error) {
            $this->run('UID COPY ' . $uid . ' ' . $this->quote($mailbox));
            $this->run('UID STORE ' . $uid . ' +FLAGS (\\Deleted)');
            $this->expungeUid($uid);
        }
    }

    public function deleteForever(string $uid): void
    {
        $this->run('UID STORE ' . $uid . ' +FLAGS (\\Deleted)');
        $this->expungeUid($uid);
    }

    /** Prefer UID EXPUNGE so other deleted messages are not purged. */
    private function expungeUid(string $uid): void
    {
        try {
            $this->run('UID EXPUNGE ' . $uid);
        } catch (Throwable $error) {
            $this->run('EXPUNGE');
        }
    }

    public function close(): void
    {
        if (!$this->socket) {
            return;
        }
        try {
            $this->run('LOGOUT');
        } catch (Throwable $error) {
            // already closed
        }
        fclose($this->socket);
        $this->socket = null;
    }

    private function run(string $command): string
    {
        $this->seq++;
        $tag = 'A' . $this->seq;
        fwrite($this->socket, $tag . ' ' . $command . "\r\n");
        return $this->readResponse($tag);
    }

    private function readResponse(?string $tag): string
    {
        $out = '';
        while (!feof($this->socket)) {
            $line = fgets($this->socket);
            if ($line === false) {
                break;
            }
            $out .= $line;
            if (preg_match('/\{(\d+)\}\r?\n$/', $line, $match)) {
                $needed = (int) $match[1];
                $chunk = '';
                while (strlen($chunk) < $needed && !feof($this->socket)) {
                    $piece = fread($this->socket, $needed - strlen($chunk));
                    if ($piece === false || $piece === '') {
                        break;
                    }
                    $chunk .= $piece;
                }
                $out .= $chunk;
                continue;
            }
            if ($tag === null) {
                return $out;
            }
            if (stripos($line, $tag . ' OK') === 0) {
                return $out;
            }
            if (stripos($line, $tag . ' NO') === 0 || stripos($line, $tag . ' BAD') === 0) {
                throw new RuntimeException(trim($line));
            }
        }
        throw new RuntimeException('The mail server closed the connection.');
    }

    private function quote(string $value): string
    {
        return '"' . addcslashes($value, "\\\"") . '"';
    }
}

final class SmtpClient
{
    /** @var resource|null */
    private $socket = null;
    private string $ehloHost = 'localhost';

    public function connect(string $host, int $port, $encryption = 'ssl', bool $allowBadCert = true, int $timeout = 25): void
    {
        $port = (int) $port;
        $isSsl = ($encryption === 'ssl' || $encryption === true) && $port !== 587;
        $isTls = ($encryption === 'tls' || $encryption === 'starttls') || $port === 587;

        $remote = ($isSsl ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => !$allowBadCert,
                'verify_peer_name' => !$allowBadCert,
                'allow_self_signed' => $allowBadCert,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) {
            $msg = $errstr !== '' ? "$errstr (code $errno)" : 'Connection timed out or refused';
            throw new RuntimeException("Could not connect to SMTP server {$host}:{$port} - {$msg}");
        }

        stream_set_timeout($socket, 30);
        $this->socket = $socket;
        $this->expect(220);

        $hostName = !empty($_SERVER['SERVER_NAME']) ? (string) $_SERVER['SERVER_NAME'] : (gethostname() ?: 'localhost');
        $cleanHost = preg_replace('/[^a-zA-Z0-9.-]/', '', $hostName);
        $this->ehloHost = $cleanHost !== '' ? $cleanHost : 'localhost';

        $this->ehlo();

        if ($isTls) {
            $this->command('STARTTLS', 220);
            $cryptoMethod = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            }
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            }
            $cryptoOk = stream_socket_enable_crypto($this->socket, true, $cryptoMethod);
            if (!$cryptoOk) {
                throw new RuntimeException('Failed to negotiate STARTTLS encryption with SMTP server.');
            }
            // Resend EHLO after TLS handshake per RFC 3207
            $this->ehlo();
        }
    }

    private function ehlo(): void
    {
        fwrite($this->socket, "EHLO " . $this->ehloHost . "\r\n");
        $code = $this->readResponseCode();
        if ($code !== 250) {
            fwrite($this->socket, "HELO " . $this->ehloHost . "\r\n");
            $this->expect(250);
        }
    }

    public function auth(string $user, string $password): void
    {
        if ($user === '') {
            return;
        }

        try {
            $this->command('AUTH LOGIN', 334);
            $this->command(base64_encode($user), 334);
            $this->command(base64_encode($password), 235);
        } catch (Throwable $loginError) {
            // Attempt AUTH PLAIN fallback
            try {
                $token = base64_encode("\0" . $user . "\0" . $password);
                $this->command('AUTH PLAIN ' . $token, 235);
            } catch (Throwable $plainError) {
                throw new RuntimeException('SMTP Authentication failed: ' . $loginError->getMessage());
            }
        }
    }

    public function send(string $from, array $recipients, string $data): void
    {
        $this->command('MAIL FROM:<' . $from . '>', 250);
        foreach ($recipients as $recipient) {
            $this->command('RCPT TO:<' . $recipient . '>', 250);
        }
        $this->command('DATA', 354);
        $payload = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $data));
        $payload = str_replace("\n", "\r\n", (string) $payload);
        fwrite($this->socket, $payload . "\r\n.\r\n");
        $this->expect(250);
    }

    public function close(): void
    {
        if (!$this->socket) {
            return;
        }
        try {
            $this->command('QUIT', 221);
        } catch (Throwable $error) {
            // ignore
        }
        fclose($this->socket);
        $this->socket = null;
    }

    private function command(string $command, int $code): void
    {
        fwrite($this->socket, $command . "\r\n");
        $this->expect($code);
    }

    private function readResponse(): string
    {
        $buffer = '';
        while (!feof($this->socket)) {
            $line = fgets($this->socket);
            if ($line === false) {
                break;
            }
            $buffer .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        return $buffer;
    }

    private function readResponseCode(): int
    {
        $buffer = $this->readResponse();
        return (int) substr($buffer, 0, 3);
    }

    private function expect(int $code): void
    {
        $buffer = $this->readResponse();
        $actual = (int) substr($buffer, 0, 3);
        if ($actual !== $code) {
            $clean = trim($buffer);
            throw new RuntimeException($clean !== '' ? "SMTP error ($clean)" : "SMTP server rejected command (expected $code, got $actual).");
        }
    }
}
