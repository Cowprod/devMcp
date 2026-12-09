<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Notification;

use RuntimeException;

final class SmtpJobMail
{
    public function __construct(
        private readonly string $username,
        private readonly string $password,
        private readonly string $recipient,
    ) {
        foreach ([$username, $recipient] as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $address)) {
                throw new RuntimeException('Invalid SMTP address');
            }
        }
        if ($password === '') {
            throw new RuntimeException('Missing SMTP password');
        }
    }

    public function send(array $job): void
    {
        foreach (['id', 'source', 'project', 'action', 'status'] as $key) {
            if (!is_string($job[$key] ?? null) || !preg_match('/^[a-zA-Z0-9._:-]{1,128}$/D', $job[$key])) {
                throw new RuntimeException('Invalid job notification metadata');
            }
        }
        $domain = substr(strrchr($this->username, '@'), 1);
        $messageId = "devmcp.{$job['source']}.{$job['id']}@$domain";
        $subject = "[devMCP] {$job['project']} / {$job['action']} : {$job['status']}";
        $body = "Projet : {$job['project']}\r\nAction : {$job['action']}\r\n"
            . "Statut : {$job['status']}\r\nTache : {$job['id']}\r\n";
        foreach ($job['links'] ?? [] as $label => $url) {
            $body .= "$label : $url\r\n";
        }
        $message = "From: <{$this->username}>\r\nTo: <{$this->recipient}>\r\n"
            . 'Date: ' . gmdate(DATE_RFC2822) . "\r\n"
            . "Message-ID: <$messageId>\r\nSubject: $subject\r\n"
            . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n$body";

        $this->transmit($message);
    }

    public function sendAlternative(string $subject, string $text, string $html): string
    {
        [$id, $message] = $this->composeAlternative($subject, $text, $html);
        $this->transmit($message, requireAcceptance: true);
        return $id;
    }

    /** @return array{string, string} Message-ID and MIME payload. */
    public function composeAlternative(string $subject, string $text, string $html): array
    {
        TestMail::validateSubject($subject);
        TestMail::validateBody($text);
        TestMail::validateBody($html);
        $domain = substr(strrchr($this->username, '@'), 1);
        $id = 'devmcp.test.' . bin2hex(random_bytes(16)) . '@' . $domain;
        $boundary = 'devmcp-' . bin2hex(random_bytes(18));
        $encodedSubject = mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n", 9);
        $message = "From: <{$this->username}>\r\nTo: <{$this->recipient}>\r\n"
            . 'Date: ' . gmdate(DATE_RFC2822) . "\r\n"
            . "Message-ID: <$id>\r\nSubject: $encodedSubject\r\nMIME-Version: 1.0\r\n"
            . "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n\r\n";
        foreach (['plain' => $text, 'html' => $html] as $type => $body) {
            $message .= "--$boundary\r\nContent-Type: text/$type; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body));
        }
        return ["<$id>", $message . "--$boundary--\r\n"];
    }

    private function transmit(string $message, bool $requireAcceptance = false): void
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $message);
        rewind($stream);
        $curl = curl_init('smtps://ssl0.ovh.net:465');
        try {
            curl_setopt_array($curl, [
                CURLOPT_USERNAME => $this->username,
                CURLOPT_PASSWORD => $this->password,
                CURLOPT_MAIL_FROM => '<' . $this->username . '>',
                CURLOPT_MAIL_RCPT => ['<' . $this->recipient . '>'],
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILE => $stream,
                CURLOPT_INFILESIZE => strlen($message),
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_RETURNTRANSFER => true,
            ]);
            if (curl_exec($curl) === false) {
                throw new RuntimeException('SMTP delivery failed with cURL code ' . curl_errno($curl));
            }
            if ($requireAcceptance && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 250) {
                throw new RuntimeException('SMTP acceptance could not be confirmed');
            }
        } finally {
            fclose($stream);
        }
    }
}
