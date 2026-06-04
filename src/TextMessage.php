<?php

namespace danvick\jumbefupi;

use yii\base\BaseObject;

/**
 * @property-read string $recipientsString
 */
class TextMessage extends BaseObject
{
    /**
     * @var string|string[]|null
     */
    public $recipients = null;

    public ?string $text = null;

    public ?string $senderId = null;

    public ?string $scheduledAt = null;

    public function getRecipientsString(): string
    {
        if (is_array($this->recipients)) {
            return implode(',', $this->recipients);
        }

        return (string) $this->recipients;
    }

    public function toArray(): array
    {
        return array_filter([
            'message'    => $this->text,
            'send_at'    => $this->scheduledAt,
            'recipients' => $this->recipientsString,
            'sender_id'  => $this->senderId,
        ], fn($v) => $v !== null);
    }

    public function toString(): string
    {
        return "SenderID:\t$this->senderId\nRecipients:\t{$this->recipientsString}\nText:\t$this->text\nScheduledAt:\t$this->scheduledAt";
    }
}
