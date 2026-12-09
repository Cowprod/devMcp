<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\Notification;

use Cowprod\DevMcp\Project\RemoteProjectPackage;
use RuntimeException;

final class TestMail
{
    public const ACTION = 'mail.test';
    public const SOCKET = 'unix:///run/devmcp-mail-test.sock';
    public const BODY_BYTES = 16384;
    public const WIRE_BYTES = 48 * 1024;

    public static function describe(string $target): array
    {
        return [
            'id' => self::ACTION, 'target' => $target, 'sync_allowed' => false,
            'description' => 'Envoie un email HTML de test à un destinataire autorisé. Le résultat confirme l’acceptation SMTP.',
            'parameters' => [
                ['id' => 'recipient', 'type' => 'text', 'required' => true, 'description' => 'Adresse de test autorisée.'],
                ['id' => 'subject', 'type' => 'text', 'required' => true, 'description' => 'Objet du message en UTF-8.'],
                ['id' => 'html_path', 'type' => 'relative_path', 'required' => true, 'description' => 'Fichier HTML relatif au workspace.'],
                ['id' => 'text_path', 'type' => 'relative_path', 'required' => false, 'description' => 'Alternative texte. Générée si absente.'],
            ],
            'arguments_schema' => [
                'type' => 'object',
                'properties' => [
                    'recipient' => ['type' => 'string', 'format' => 'email'],
                    'subject' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                    'html_path' => ['type' => 'string'],
                    'text_path' => ['type' => 'string'],
                ],
                'required' => ['recipient', 'subject', 'html_path'],
                'additionalProperties' => false,
            ],
        ];
    }

    public static function arguments(array $arguments): array
    {
        if (array_diff(array_keys($arguments), ['recipient', 'subject', 'html_path', 'text_path']) !== []) {
            throw new RuntimeException('Unexpected mail.test parameter');
        }
        self::validateRecipient($arguments['recipient'] ?? null);
        self::validateSubject($arguments['subject'] ?? null);
        foreach (array_key_exists('text_path', $arguments) ? ['html_path', 'text_path'] : ['html_path'] as $name) {
            if (!is_string($arguments[$name] ?? null)) {
                throw new RuntimeException("Missing or invalid $name");
            }
            RemoteProjectPackage::path($arguments[$name]);
        }
        return $arguments;
    }

    public static function validateRecipient(mixed $recipient): void
    {
        if (!is_string($recipient) || strlen($recipient) > 254 || !filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || preg_match('/[\x00-\x20\x7f]/', $recipient)) {
            throw new RuntimeException('Invalid email recipient');
        }
    }

    public static function validateSubject(mixed $subject): void
    {
        if (!is_string($subject) || trim($subject) === '' || strlen($subject) > 255
            || preg_match('//u', $subject) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $subject)) {
            throw new RuntimeException('Invalid email subject');
        }
    }

    public static function validateBody(mixed $body): void
    {
        if (!is_string($body) || strlen($body) > self::BODY_BYTES
            || preg_match('//u', $body) !== 1 || str_contains($body, "\0")) {
            throw new RuntimeException('Email body must be UTF-8 and at most 16 KiB per part');
        }
    }

    public static function read(string $root, string $relative): string
    {
        $path = $root . '/' . RemoteProjectPackage::path($relative);
        clearstatcache(true, $path);
        if (realpath($path) !== $path || !is_file($path)) {
            throw new RuntimeException('Mail source is unavailable or uses a symbolic link');
        }
        $before = stat($path);
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Mail source is unavailable');
        }
        try {
            $opened = fstat($stream);
            clearstatcache(true, $path);
            if ($before === false || $opened === false || $opened['ino'] !== $before['ino']
                || $opened['dev'] !== $before['dev'] || realpath($path) !== $path) {
                throw new RuntimeException('Mail source changed during validation');
            }
            $body = stream_get_contents($stream, self::BODY_BYTES + 1);
            self::validateBody($body);
            return $body;
        } finally {
            fclose($stream);
        }
    }

    public static function plainText(string $html): string
    {
        $text = preg_replace('~<(head|style|script)\b[^>]*>.*?</\1\s*>~is', '', $html);
        $text = preg_replace('~<br\b[^>]*>|</(?:p|div|h[1-6]|li|tr|table)\s*>~i', "\n", $text);
        $text = preg_replace('~</t[dh]\s*>~i', ' ', $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\n[ \t]*\n(?:[ \t]*\n)*/', "\n\n", $text));
    }
}
