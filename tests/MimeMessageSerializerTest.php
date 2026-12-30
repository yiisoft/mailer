<?php

declare(strict_types=1);

namespace Yiisoft\Mailer\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yiisoft\Mailer\File;
use Yiisoft\Mailer\Message;
use Yiisoft\Mailer\MimeMessageSerializer;
use Yiisoft\Mailer\Priority;

use function array_map;
use function array_search;
use function base64_decode;
use function basename;
use function count;
use function explode;
use function file_put_contents;
use function implode;
use function max;
use function preg_match;
use function preg_match_all;
use function preg_replace_callback;
use function rawurldecode;
use function str_repeat;
use function str_replace;
use function strlen;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function unlink;

final class MimeMessageSerializerTest extends TestCase
{
    private const DATE = '2026-12-31 10:00:00 +0300';

    public function testAllHeaders(): void
    {
        $message = new Message(
            from: 'from@example.com',
            to: [
                'to1@example.com' => 'John Doe',
                'to2@example.com' => '',
                'to3@example.com',
                'to4@example.com' => 'Kate',
            ],
            replyTo: ['reply@example.com' => 'O"Neil \ Co'],
            cc: ['cc@example.com' => 'Иван'],
            bcc: 'bcc@example.com',
            subject: 'Test subject',
            date: new DateTimeImmutable(self::DATE),
            priority: Priority::HIGHEST,
            returnPath: 'bounce@example.com',
            sender: 'sender@example.com',
            textBody: 'Hello',
            headers: ['X-One' => 'value', 'X-Many' => ['a', 'б']],
        );

        $this->assertSerialized(
            <<<'EML'
            Return-Path: <bounce@example.com>
            Date: Thu, 31 Dec 2026 10:00:00 +0300
            From: from@example.com
            Sender: sender@example.com
            Reply-To: "O\"Neil \\ Co" <reply@example.com>
            To: "John Doe" <to1@example.com>,
             to2@example.com,
             to3@example.com,
             "Kate" <to4@example.com>
            Cc: =?utf-8?B?0JjQstCw0L0=?= <cc@example.com>
            Bcc: bcc@example.com
            Subject: Test subject
            X-Priority: 1 (Highest)
            X-One: value
            X-Many: a
            X-Many: =?utf-8?B?0LE=?=
            MIME-Version: 1.0
            Content-Type: text/plain; charset=utf-8
            Content-Transfer-Encoding: quoted-printable

            Hello
            EML,
            $message,
        );
    }

    public function testEmptyAddressLists(): void
    {
        $this->assertSerialized(
            <<<'EML'
            Date: Thu, 31 Dec 2026 10:00:00 +0300
            MIME-Version: 1.0
            Content-Type: text/plain; charset=utf-8
            Content-Transfer-Encoding: quoted-printable


            EML,
            new Message(from: [], to: [], date: new DateTimeImmutable(self::DATE)),
        );
    }

    public function testCurrentDateByDefault(): void
    {
        $before = time();
        $result = (new MimeMessageSerializer())->serialize(new Message());
        $after = time();

        $this->assertSame(1, preg_match('/^Date: (.+)\r\n/', $result, $matches));
        $timestamp = (new DateTimeImmutable($matches[1]))->getTimestamp();
        $this->assertGreaterThanOrEqual($before, $timestamp);
        $this->assertLessThanOrEqual($after, $timestamp);
    }

    public function testCustomDateHeader(): void
    {
        $this->assertSerialized(
            <<<'EML'
            Date: Fri, 1 Jan 2027 00:00:00 +0000
            MIME-Version: 1.0
            Content-Type: text/plain; charset=utf-8
            Content-Transfer-Encoding: quoted-printable


            EML,
            new Message(headers: ['Date' => 'Fri, 1 Jan 2027 00:00:00 +0000']),
        );
    }

    public function testCurrentDateWithEmptyCustomDateHeader(): void
    {
        $result = (new MimeMessageSerializer())->serialize(new Message(headers: ['Date' => [], 'X-Test' => 'a']));

        $this->assertMatchesRegularExpression('/^Date: .+ [+-]\d{4}\r\nX-Test: a\r\n/', $result);
    }

    public function testStructureHeadersAreNotCustomizable(): void
    {
        $this->assertSerialized(
            <<<'EML'
            Date: Thu, 31 Dec 2026 10:00:00 +0300
            X-Last: yes
            MIME-Version: 1.0
            Content-Type: text/plain; charset=utf-8
            Content-Transfer-Encoding: quoted-printable


            EML,
            new Message(
                date: new DateTimeImmutable(self::DATE),
                headers: [
                    'MIME-Version' => '2.0',
                    'Content-Type' => 'text/html',
                    'content-transfer-encoding' => '8bit',
                    'X-Last' => 'yes',
                ],
            ),
        );
    }

    public static function dataContent(): array
    {
        $textPart = <<<'EML'
            Content-Type: text/plain; charset=utf-8
            Content-Transfer-Encoding: quoted-printable

            Text
            EML;
        $htmlPart = <<<'EML'
            Content-Type: text/html; charset=utf-8
            Content-Transfer-Encoding: quoted-printable

            <b>HTML</b>
            EML;
        $emptyPart = <<<'EML'
            Content-Type: text/plain; charset=utf-8
            Content-Transfer-Encoding: quoted-printable


            EML;
        $attachment = File::fromContent('PDF content', 'doc.pdf', 'application/pdf');
        $attachmentPart = <<<EML
            Content-Type: application/pdf
            Content-Transfer-Encoding: base64
            Content-ID: <{$attachment->id()}>
            Content-Disposition: attachment;
             filename="doc.pdf"

            UERGIGNvbnRlbnQ=
            EML;
        $embedding = File::fromContent('PNG content');
        $embeddingPart = <<<EML
            Content-Type: application/octet-stream
            Content-Transfer-Encoding: base64
            Content-ID: <{$embedding->id()}>
            Content-Disposition: inline

            UE5HIGNvbnRlbnQ=
            EML;

        return [
            'nothing' => [$emptyPart, new Message()],
            'text' => [$textPart, new Message(textBody: 'Text')],
            'html' => [$htmlPart, new Message(htmlBody: '<b>HTML</b>')],
            'text, html' => [
                self::multipart('alternative', 1, $textPart, $htmlPart),
                new Message(textBody: 'Text', htmlBody: '<b>HTML</b>'),
            ],
            'html, embeddings' => [
                self::multipart('related; type="text/html"', 1, $htmlPart, $embeddingPart, $embeddingPart),
                new Message(htmlBody: '<b>HTML</b>', embeddings: [$embedding, $embedding]),
            ],
            'text, embedding, attachment' => [
                self::multipart('mixed', 1, $textPart, $embeddingPart, $attachmentPart),
                new Message(textBody: 'Text', attachments: [$attachment], embeddings: [$embedding]),
            ],
            'attachment' => [
                self::multipart('mixed', 1, $emptyPart, $attachmentPart),
                new Message(attachments: [$attachment]),
            ],
            'text, html, embedding, attachments' => [
                self::multipart(
                    'mixed',
                    1,
                    self::multipart(
                        'alternative',
                        2,
                        $textPart,
                        self::multipart('related; type="text/html"', 3, $htmlPart, $embeddingPart),
                    ),
                    $attachmentPart,
                    $attachmentPart,
                ),
                new Message(
                    textBody: 'Text',
                    htmlBody: '<b>HTML</b>',
                    attachments: [$attachment, $attachment],
                    embeddings: [$embedding],
                ),
            ],
        ];
    }

    #[DataProvider('dataContent')]
    public function testContent(string $expected, Message $message): void
    {
        $this->assertSerialized(
            <<<EML
            Date: Thu, 31 Dec 2026 10:00:00 +0300
            MIME-Version: 1.0
            $expected
            EML,
            $message->withDate(new DateTimeImmutable(self::DATE)),
        );
    }

    public static function dataTextEncoding(): array
    {
        return [
            'line breaks' => ["a\r\nb\r\nc\r\nd", "a\nb\r\nc\rd"],
            'space before line break' => ["a=20\r\nb", "a \nb"],
            'space at the end' => ['a=20', 'a '],
            'line break at the end' => ["a\r\n", "a\n"],
            'non-ASCII' => ['=D0=AF =3D 1', 'Я = 1'],
            'long line' => [str_repeat('x', 75) . "=\r\n" . str_repeat('x', 25), str_repeat('x', 100)],
        ];
    }

    #[DataProvider('dataTextEncoding')]
    public function testTextEncoding(string $expected, string $text): void
    {
        $result = (new MimeMessageSerializer())->serialize(new Message(textBody: $text));

        $this->assertSame($expected, explode("\r\n\r\n", $result, 2)[1]);
    }

    public function testCharset(): void
    {
        $this->assertSerialized(
            <<<'EML'
            Date: Thu, 31 Dec 2026 10:00:00 +0300
            From: =?windows-1251?B?yOLg7Q==?= <from@example.com>
            Subject: =?windows-1251?B?3+DB3+DB3+DB3+DB3+DB3+DB3+DB3+DB3+DB3+DB3+DB3+DB3+DB?=
             =?windows-1251?B?3+DB?=
            X-Utf: =?utf-8?B?0K8=?=
            MIME-Version: 1.0
            Content-Type: text/plain; charset=windows-1251
            Content-Transfer-Encoding: quoted-printable

            =DF
            EML,
            new Message(
                charset: 'windows-1251',
                from: ['from@example.com' => "\xC8\xE2\xE0\xED"],
                subject: str_repeat("\xDF\xE0\xC1", 14),
                date: new DateTimeImmutable(self::DATE),
                textBody: "\xDF",
                headers: ['X-Utf' => 'Я'],
            ),
        );
    }

    public static function dataLongSubject(): array
    {
        return [
            'one-byte characters' => [str_repeat('Long subject ', 20) . '!'],
            'one-byte characters with encoding' => [str_repeat("Long\nsubject", 20)],
            'two-byte characters' => [str_repeat('Длинная тема ', 20)],
            'three-byte characters' => [str_repeat('長い件名', 30)],
            'four-byte characters' => [str_repeat('😀', 60)],
        ];
    }

    #[DataProvider('dataLongSubject')]
    public function testLongSubject(string $subject): void
    {
        $result = (new MimeMessageSerializer())->serialize(new Message(subject: $subject));

        $this->assertSame(1, preg_match('/^Subject: (.+(?:\r\n .+)+)\r\n/m', $result, $matches));
        $lines = explode("\r\n", $matches[0]);
        $this->assertLessThanOrEqual(76, max(array_map(strlen(...), $lines)));

        $value = str_replace("\r\n", '', $matches[1]);
        if (preg_match_all('/=\?utf-8\?B\?(.+?)\?=/', $value, $words) > 0) {
            $value = '';
            foreach ($words[1] as $word) {
                $text = base64_decode($word, true);
                $this->assertSame(1, preg_match('//u', $text), 'Encoded word must contain whole characters.');
                $value .= $text;
            }
        }
        $this->assertSame($subject, $value);
    }

    public function testHeaderFolding(): void
    {
        $firstLine = 'Subject: ' . str_repeat('x', 67);
        $this->assertSame(76, strlen($firstLine));

        $result = (new MimeMessageSerializer())->serialize(new Message(subject: str_repeat('x', 67) . ' y'));

        $this->assertStringContainsString("\r\n$firstLine\r\n y\r\n", $result);
    }

    public function testLineBreaksDoNotAddHeaders(): void
    {
        $this->assertSerialized(
            <<<'EML'
            Return-Path: <bounce@example.comBcc: a@example.com>
            Date: Thu, 31 Dec 2026 10:00:00 +0300
            From: =?utf-8?B?Sm9obg0KQmNjOiBhQGV4YW1wbGUuY29t?= <from@example.comBcc: a@example.com>
            To: to@example.comBcc: a@example.com
            Subject: =?utf-8?B?SGVsbG8NCkJjYzogYUBleGFtcGxlLmNvbQ==?=
            X-Test: =?utf-8?B?YQ0KQmNjOiBhQGV4YW1wbGUuY29t?=
            MIME-Version: 1.0
            Content-Type: text/plain; charset=utf-8Bcc: a@example.com
            Content-Transfer-Encoding: quoted-printable


            EML,
            new Message(
                charset: "utf-8\r\nBcc: a@example.com",
                from: ["from@example.com\r\nBcc: a@example.com" => "John\r\nBcc: a@example.com"],
                to: "to@example.com\r\nBcc: a@example.com",
                subject: "Hello\r\nBcc: a@example.com",
                date: new DateTimeImmutable(self::DATE),
                returnPath: "bounce@example.com\r\nBcc: a@example.com",
                headers: ['X-Test' => "a\r\nBcc: a@example.com"],
            ),
        );
    }

    public function testLineBreaksInHeaderNamesDoNotAddHeaders(): void
    {
        $this->assertSerialized(
            <<<'EML'
            Date: Thu, 31 Dec 2026 10:00:00 +0300
            X-Test: 1Bcc: a@example.com
            MIME-Version: 1.0
            Content-Type: text/plain; charset=utf-8
            Content-Transfer-Encoding: quoted-printable


            EML,
            new Message(
                date: new DateTimeImmutable(self::DATE),
                headers: ["X-Test: 1\r\nBcc" => 'a@example.com', "Content-\r\nType" => 'text/html'],
            ),
        );
    }

    public function testLineBreaksInCharsetDoNotAddHeaders(): void
    {
        $this->assertSerialized(
            <<<'EML'
            Date: Thu, 31 Dec 2026 10:00:00 +0300
            Subject: =?windows-1251Bcc: a@example.com?B?z/Do4uXy?=
            MIME-Version: 1.0
            Content-Type: text/plain; charset=windows-1251Bcc: a@example.com
            Content-Transfer-Encoding: quoted-printable


            EML,
            new Message(
                charset: "windows-1251\r\nBcc: a@example.com",
                subject: "\xCF\xF0\xE8\xE2\xE5\xF2",
                date: new DateTimeImmutable(self::DATE),
            ),
        );
    }

    public function testWordOfMaximumLengthInHeader(): void
    {
        $word = str_repeat('x', 997);

        $result = (new MimeMessageSerializer())->serialize(new Message(subject: 'a ' . $word));

        $this->assertStringContainsString("\r\nSubject: a\r\n $word\r\n", $result);
    }

    public function testTooLongWordInHeader(): void
    {
        $subject = 'a ' . str_repeat('x', 998);

        $result = (new MimeMessageSerializer())->serialize(new Message(subject: $subject));

        $this->assertLessThanOrEqual(76, max(array_map(strlen(...), explode("\r\n", $result))));
        preg_match_all('/=\?utf-8\?B\?(.+?)\?=/', $result, $words);
        $this->assertSame($subject, implode('', array_map(base64_decode(...), $words[1])));
    }

    public function testFilenameOfMaximumLength(): void
    {
        $name = str_repeat('x', 986);

        $result = (new MimeMessageSerializer())->serialize(
            new Message(attachments: [File::fromContent('', $name)]),
        );

        $this->assertStringContainsString("attachment;\r\n filename=\"$name\"\r\n", $result);
        $this->assertSame(998, max(array_map(strlen(...), explode("\r\n", $result))));
    }

    public static function dataTooLongFilename(): array
    {
        return [
            'one-byte characters' => [str_repeat('x', 20), str_repeat('x', 983) . '.txt'],
            'two-byte characters' => [str_repeat('%D0%B6', 10), str_repeat('ж', 251) . '.txt'],
        ];
    }

    #[DataProvider('dataTooLongFilename')]
    public function testTooLongFilename(string $expectedFirstPart, string $name): void
    {
        $result = (new MimeMessageSerializer())->serialize(
            new Message(attachments: [File::fromContent('', $name)]),
        );

        $this->assertStringContainsString(
            "attachment;\r\n filename*0*=utf-8''$expectedFirstPart;\r\n filename*1*=",
            $result,
        );
        $this->assertLessThanOrEqual(81, max(array_map(strlen(...), explode("\r\n", $result))));

        $this->assertSame(1, preg_match('/attachment;\r\n (.+?)\r\n\r\n/s', $result, $matches));
        $value = '';
        foreach (explode(";\r\n ", $matches[1]) as $i => $parameter) {
            $this->assertStringStartsWith("filename*$i*=", $parameter);
            $value .= explode('=', $parameter)[1];
        }
        $this->assertSame("utf-8''" . $name, rawurldecode($value));
    }

    public static function dataFilename(): array
    {
        return [
            'spaces, quotes and backslashes' => ['filename="my \"best\" \\\\ file.txt"', 'my "best" \ file.txt'],
            'non-ASCII' => ["filename*=utf-8''%D0%AF%201.txt", 'Я 1.txt'],
            'line break' => ["filename*=utf-8''a%0D%0Ab.txt", "a\r\nb.txt"],
        ];
    }

    #[DataProvider('dataFilename')]
    public function testFilename(string $expected, string $name): void
    {
        $result = (new MimeMessageSerializer())->serialize(
            new Message(attachments: [File::fromContent('', $name)]),
        );

        $this->assertStringContainsString("Content-Disposition: attachment;\r\n $expected\r\n\r\n", $result);
    }

    public function testFileFromPath(): void
    {
        $serializer = new MimeMessageSerializer();
        $path = (string) tempnam(sys_get_temp_dir(), 'yii');
        try {
            file_put_contents($path, str_repeat('content', 10));

            $result = $serializer->serialize(new Message(attachments: [File::fromPath($path)]));
            $this->assertStringContainsString('filename="' . basename($path) . '"', $result);
            $this->assertStringContainsString(
                "\r\n\r\nY29udGVudGNvbnRlbnRjb250ZW50Y29udGVudGNvbnRlbnRjb250ZW50Y29udGVudGNvbnRlbnRj"
                . "\r\nb250ZW50Y29udGVudA==\r\n--",
                $result,
            );

            $result = $serializer->serialize(new Message(attachments: [File::fromPath($path, 'custom.txt')]));
            $this->assertStringContainsString('filename="custom.txt"', $result);
        } finally {
            unlink($path);
        }
    }

    public function testUnreadableFile(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'yii');
        $message = new Message(attachments: [File::fromPath($path)]);
        unlink($path);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to read the file "' . $path . '".');
        (new MimeMessageSerializer())->serialize($message);
    }

    public function testFileContentTypeLineBreaks(): void
    {
        $result = (new MimeMessageSerializer())->serialize(
            new Message(attachments: [File::fromContent('', null, "text/plain\r\nX-Test: 1")]),
        );

        $this->assertStringContainsString("\r\nContent-Type: text/plainX-Test: 1\r\nContent-Transfer-Encoding: base64\r\n", $result);
        $this->assertStringNotContainsString("\r\nX-Test", $result);
    }

    private static function multipart(string $type, int $number, string ...$parts): string
    {
        return "Content-Type: multipart/$type;\n boundary=\"BOUNDARY-$number\"\n\n--BOUNDARY-$number\n"
            . implode("\n--BOUNDARY-$number\n", $parts)
            . "\n--BOUNDARY-$number--";
    }

    /**
     * @param string $expected Expected message with "\n" line breaks and "BOUNDARY-N" boundaries, where "N" is the order
     * of appearance.
     */
    private function assertSerialized(string $expected, Message $message): void
    {
        $boundaries = [];
        $actual = preg_replace_callback(
            '/=_[0-9a-f]{32}(?![0-9a-f])/',
            static function (array $matches) use (&$boundaries): string {
                $index = array_search($matches[0], $boundaries, true);
                if ($index === false) {
                    $boundaries[] = $matches[0];
                    $index = count($boundaries) - 1;
                }
                return 'BOUNDARY-' . ($index + 1);
            },
            (new MimeMessageSerializer())->serialize($message),
        );

        $this->assertSame(str_replace(["\r\n", "\n"], ["\n", "\r\n"], $expected), $actual);
    }
}
