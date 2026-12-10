<?php

declare(strict_types=1);

namespace Yiisoft\Mailer;

use Throwable;

/**
 * Result of {@see MailerInterface::sendMultiple()}.
 *
 * @api
 */
final class SendResults
{
    /**
     * @param list<MessageInterface> $successMessages List of successfully sent messages.
     * @param list<array{message: MessageInterface, error: Throwable}> $failMessages List of failed sent messages.
     * Each element of array is array in format:
     * ```php
     * [
     *     'message' => MessageInterface,
     *     'error' => Throwable,
     * ]
     * ```
     */
    public function __construct(
        public readonly array $successMessages,
        public readonly array $failMessages,
    ) {}
}
