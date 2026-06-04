<?php

namespace danvick\jumbefupi\migrations;

use yii\db\Migration;

/**
 * Widens the `status` column on `sms_message` from VARCHAR(15) to VARCHAR(32).
 *
 * The longest status value emitted by the gateway is `invalid-phone-number` (20 chars).
 * The previous limit of 15 caused silent truncation for statuses such as:
 *   - insufficient-funds  (18)
 *   - invalid-sender-name (19)
 *   - invalid-phone-number (20)
 *   - duplicate-message   (17)
 */
class m260604_000000_fix_sms_message_status_column_length extends Migration
{
    public function safeUp(): void
    {
        $this->alterColumn('{{%sms_message}}', 'status', $this->string(32));
    }

    public function safeDown(): void
    {
        $this->alterColumn('{{%sms_message}}', 'status', $this->string(15));
    }
}
