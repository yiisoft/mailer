<?php

declare(strict_types=1);

namespace Yiisoft\Mailer\Debug;

use DateTimeImmutable;
use Yiisoft\Mailer\MessageInterface;
use Yiisoft\Yii\Debug\Collector\CollectorTrait;
use Yiisoft\Yii\Debug\Collector\SummaryCollectorInterface;

use function count;

/**
 * @api
 */
final class MailerCollector implements SummaryCollectorInterface
{
    use CollectorTrait;

    /**
     * @var MessageInterface[]
     */
    private array $messages = [];

    public function collectMessage(
        MessageInterface $message,
    ): void {
        $this->messages[] = $message;
    }

    /**
     * @param MessageInterface[] $messages
     */
    public function collectMessages(
        array $messages,
    ): void {
        $this->messages = array_merge($this->messages, $messages);
    }

    /**
     * @return array{}|array{
     *     messages: array<array{
     *         from: string[],
     *         to: string[],
     *         subject: string|null,
     *         textBody: string|null,
     *         htmlBody: string|null,
     *         replyTo: string[],
     *         cc: string[],
     *         bcc: string[],
     *         charset: string|null,
     *         date: DateTimeImmutable|null,
     *         raw: string,
     *     }>,
     * } The collected messages or an empty array when the collector is not active.
     */
    public function getCollected(): array
    {
        if (!$this->isActive()) {
            return [];
        }
        return [
            'messages' => array_map(fn(MessageInterface $message) => [
                'from' => (array) $message->getFrom(),
                'to' => (array) $message->getTo(),
                'subject' => $message->getSubject(),
                'textBody' => $message->getTextBody(),
                'htmlBody' => $message->getCharset() === 'quoted-printable'
                    ? quoted_printable_decode($message->getHtmlBody() ?? '')
                    : $message->getHtmlBody(),
                'replyTo' => (array) $message->getReplyTo(),
                'cc' => (array) $message->getCc(),
                'bcc' => (array) $message->getBcc(),
                'charset' => $message->getCharset(),
                'date' => $message->getDate(),
                'raw' => (string) $message,
            ], $this->messages),
        ];
    }

    /**
     * @return array{}|array{total: int} The number of collected messages or an empty array when the collector is
     * not active.
     */
    public function getSummary(): array
    {
        if (!$this->isActive()) {
            return [];
        }
        return [
            'total' => count($this->messages),
        ];
    }

    private function reset(): void
    {
        $this->messages = [];
    }
}
