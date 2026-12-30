<?php

declare(strict_types=1);

namespace Yiisoft\Mailer;

use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use RuntimeException;

use function addcslashes;
use function array_change_key_case;
use function array_filter;
use function array_map;
use function base64_encode;
use function basename;
use function bin2hex;
use function chunk_split;
use function file_get_contents;
use function implode;
use function in_array;
use function is_string;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function quoted_printable_encode;
use function random_bytes;
use function rawurlencode;
use function rtrim;
use function str_replace;
use function str_split;
use function strlen;
use function strtolower;
use function substr;
use function ucfirst;
use function wordwrap;

/**
 * Converts a message to a complete MIME message (RFC 5322, RFC 2045 - 2047) that can be opened in any mail client.
 *
 * Note that the result contains all the message data including the `Bcc` header. If you are going to send the result,
 * remove hidden recipients from the message before serialization.
 *
 * @api
 */
final class MimeMessageSerializer
{
    private const EOL = "\r\n";

    /**
     * Maximum length of a line without a line break.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc5322#section-2.1.1
     */
    private const MAX_LINE_LENGTH = 998;

    /**
     * Headers that describe the structure of the resulting message, so they can't be customized.
     */
    private const STRUCTURE_HEADERS = ['mime-version', 'content-type', 'content-transfer-encoding'];

    /**
     * Converts the message to a string.
     *
     * If the message has no date, the current date is used, because the `Date` header is required.
     *
     * @throws RuntimeException If unable to read an attached or embedded file.
     * @throws Exception {@see https://www.php.net/manual/en/function.random-bytes.php}
     */
    public function serialize(MessageInterface $message): string
    {
        return implode(self::EOL, [
            ...$this->createHeaders($message),
            'MIME-Version: 1.0',
            $this->createContent($message),
        ]);
    }

    /**
     * @return list<string>
     */
    private function createHeaders(MessageInterface $message): array
    {
        $charset = $this->getCharset($message);
        $customHeaders = array_filter(
            $message->getHeaders() ?? [],
            static fn(array $values): bool => $values !== [],
        );
        $headers = [];

        $returnPath = $message->getReturnPath();
        if ($returnPath !== null) {
            $headers[] = 'Return-Path: <' . $this->removeControlCharacters($returnPath) . '>';
        }

        $date = $message->getDate();
        if ($date === null && !isset(array_change_key_case($customHeaders)['date'])) {
            $date = new DateTimeImmutable();
        }
        if ($date !== null) {
            $headers[] = 'Date: ' . $date->format(DateTimeInterface::RFC2822);
        }

        $addressHeaders = [
            'From' => $message->getFrom(),
            'Sender' => $message->getSender(),
            'Reply-To' => $message->getReplyTo(),
            'To' => $message->getTo(),
            'Cc' => $message->getCc(),
            'Bcc' => $message->getBcc(),
        ];
        foreach ($addressHeaders as $name => $addresses) {
            if ($addresses !== null && $addresses !== []) {
                $headers[] = $name . ': ' . $this->createAddressList((array) $addresses, $charset);
            }
        }

        $subject = $message->getSubject();
        if ($subject !== null) {
            $headers[] = $this->createTextHeader('Subject', $subject, $charset);
        }

        $priority = $message->getPriority();
        if ($priority !== null) {
            $headers[] = 'X-Priority: ' . $priority->value . ' (' . ucfirst(strtolower($priority->name)) . ')';
        }

        foreach ($customHeaders as $name => $values) {
            $name = $this->removeControlCharacters($name);
            if (in_array(strtolower($name), self::STRUCTURE_HEADERS, true)) {
                continue;
            }
            foreach ($values as $value) {
                $headers[] = $this->createTextHeader($name, $value, $charset);
            }
        }

        return $headers;
    }

    /**
     * Creates headers and body that represent the message content:
     *
     * ```
     * multipart/mixed             - if there are attachments
     *   multipart/alternative     - if there are both text and HTML bodies
     *     text/plain
     *     multipart/related       - if there are embeddings
     *       text/html
     *       embeddings
     *   attachments
     * ```
     *
     * Embeddings can be used in HTML body only, so without it, they are placed next to attachments.
     */
    private function createContent(MessageInterface $message): string
    {
        $charset = $this->getCharset($message);
        $text = $message->getTextBody();
        $html = $message->getHtmlBody();
        $embeddings = array_map(
            fn(File $file): string => $this->createFilePart($file, 'inline'),
            $message->getEmbeddings() ?? [],
        );
        $attachments = array_map(
            fn(File $file): string => $this->createFilePart($file, 'attachment'),
            $message->getAttachments() ?? [],
        );

        if ($html === null) {
            $body = $this->createTextPart('text/plain', $text ?? '', $charset);
            $files = [...$embeddings, ...$attachments];
        } else {
            $body = $this->createTextPart('text/html', $html, $charset);
            if ($embeddings !== []) {
                $body = $this->createMultipart('multipart/related; type="text/html"', [$body, ...$embeddings]);
            }
            if ($text !== null) {
                $body = $this->createMultipart(
                    'multipart/alternative',
                    [$this->createTextPart('text/plain', $text, $charset), $body],
                );
            }
            $files = $attachments;
        }

        return $files === [] ? $body : $this->createMultipart('multipart/mixed', [$body, ...$files]);
    }

    /**
     * @param non-empty-list<string> $parts
     */
    private function createMultipart(string $type, array $parts): string
    {
        // Encoded content of parts can't contain "=_", so it never matches the boundary.
        $boundary = '=_' . bin2hex(random_bytes(16));
        $delimiter = self::EOL . '--' . $boundary;

        return 'Content-Type: ' . $type . ';' . self::EOL . ' boundary="' . $boundary . '"' . self::EOL
            . $delimiter . self::EOL
            . implode($delimiter . self::EOL, $parts)
            . $delimiter . '--';
    }

    private function createTextPart(string $type, string $content, string $charset): string
    {
        $content = str_replace(["\r\n", "\r", "\n"], ["\n", "\n", self::EOL], $content);

        // A space is encoded only before a line break, so the line break is needed to keep a space at the end of content.
        $content = substr(quoted_printable_encode($content . self::EOL), 0, -2);

        return implode(self::EOL, [
            'Content-Type: ' . $type . '; charset=' . $charset,
            'Content-Transfer-Encoding: quoted-printable',
            '',
            $content,
        ]);
    }

    private function createFilePart(File $file, string $disposition): string
    {
        $path = $file->path();
        $name = $file->name();
        if ($path === null) {
            $content = $file->content() ?? '';
        } else {
            $content = @file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException("Unable to read the file \"$path\".");
            }
            $name ??= basename($path);
        }

        if ($name !== null) {
            $disposition .= ';' . self::EOL . ' ' . $this->createFilenameParameter($name);
        }

        return implode(self::EOL, [
            'Content-Type: ' . $this->removeControlCharacters($file->contentType() ?? 'application/octet-stream'),
            'Content-Transfer-Encoding: base64',
            'Content-ID: <' . $file->id() . '>',
            'Content-Disposition: ' . $disposition,
            '',
            rtrim(chunk_split(base64_encode($content))),
        ]);
    }

    /**
     * @see https://datatracker.ietf.org/doc/html/rfc2183#section-2.3
     * @see https://datatracker.ietf.org/doc/html/rfc2231#section-3
     * @see https://datatracker.ietf.org/doc/html/rfc2231#section-4
     */
    private function createFilenameParameter(string $name): string
    {
        $parameter = $this->isPrintableAscii($name)
            ? 'filename="' . addcslashes($name, '"\\') . '"'
            : "filename*=utf-8''" . rawurlencode($name);

        // The parameter is placed on its own line after a space.
        if (strlen($parameter) < self::MAX_LINE_LENGTH) {
            return $parameter;
        }

        $lines = [];
        foreach (str_split($name, 20) as $i => $chunk) {
            $lines[] = "filename*$i*=" . ($i === 0 ? "utf-8''" : '') . rawurlencode($chunk);
        }

        return implode(';' . self::EOL . ' ', $lines);
    }

    /**
     * @param string[] $addresses
     */
    private function createAddressList(array $addresses, string $charset): string
    {
        $result = [];
        foreach ($addresses as $email => $name) {
            if (!is_string($email)) {
                $result[] = $this->removeControlCharacters($name);
                continue;
            }

            $email = $this->removeControlCharacters($email);
            if ($name === '') {
                $result[] = $email;
                continue;
            }

            $name = $this->isPrintableAscii($name)
                ? '"' . addcslashes($name, '"\\') . '"'
                : $this->encodeText($name, $charset);
            $result[] = $name . ' <' . $email . '>';
        }

        return implode(',' . self::EOL . ' ', $result);
    }

    private function createTextHeader(string $name, string $value, string $charset): string
    {
        // A text can be folded at spaces only, so a too long word has to be encoded.
        $isFoldable = preg_match('/[^ ]{' . self::MAX_LINE_LENGTH . '}/', $value) === 0;

        return $isFoldable && $this->isPrintableAscii($value)
            ? wordwrap($name . ': ' . $value, 76, self::EOL . ' ')
            : $name . ': ' . $this->encodeText($value, $charset);
    }

    /**
     * Encodes a text to use it in a header. The text is split because the length of an encoded word is limited.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc2047#section-2
     */
    private function encodeText(string $text, string $charset): string
    {
        if (preg_match('//u', $text) === 1) {
            $charset = 'utf-8';
            // Bytes of the same character must be in the same encoded word.
            preg_match_all('/.{1,39}(?![\x80-\xBF])/s', $text, $matches);
            $chunks = $matches[0];
        } else {
            $chunks = str_split($text, 39);
        }

        return implode(
            self::EOL . ' ',
            array_map(
                static fn(string $chunk): string => "=?$charset?B?" . base64_encode($chunk) . '?=',
                $chunks,
            ),
        );
    }

    private function getCharset(MessageInterface $message): string
    {
        return $this->removeControlCharacters($message->getCharset() ?? 'utf-8');
    }

    private function isPrintableAscii(string $value): bool
    {
        return preg_match('/[^\x20-\x7E]/', $value) === 0;
    }

    /**
     * Control characters aren't allowed in headers. Line breaks among them make it possible to add extra headers.
     */
    private function removeControlCharacters(string $value): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]+/', '', $value);
    }
}
