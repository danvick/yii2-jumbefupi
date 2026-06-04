<?php

namespace danvick\jumbefupi;

use yii\base\BaseObject;
use yii\helpers\ArrayHelper;
use yii\helpers\Json;

class BatchTextMessage extends BaseObject
{
    /**
     * @var TextMessage[]
     */
    public array $messages = [];

    public ?string $senderId = null;

    public ?string $scheduledAt = null;

    public function toString(): string
    {
        return "SenderID:\t$this->senderId\nScheduledAt:\t$this->scheduledAt\nMessages:\t"
            . Json::encode(
                ArrayHelper::toArray($this->messages),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
            );
    }
}
