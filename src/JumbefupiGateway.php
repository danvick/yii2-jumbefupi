<?php

namespace danvick\jumbefupi;

use danvick\jumbefupi\models\SmsMessage;
use RuntimeException;
use Yii;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\caching\Cache;
use yii\db\ActiveRecord;
use yii\db\Connection;
use yii\db\Expression;
use yii\di\Instance;
use yii\helpers\ArrayHelper;
use yii\helpers\Json;
use yii\helpers\VarDumper;
use yii\httpclient\Client;
use yii\httpclient\Exception;

/**
 * @property-read Client $httpClient
 */
class JumbefupiGateway extends Component
{
    /**
     * @var class-string<ActiveRecord>
     */
    public string $model = SmsMessage::class;

    public ?string $senderId = null;

    public ?string $gatewayUsername = null;

    public ?string $gatewayApiKey = null;

    public ?string $callbackUrl = null;

    public bool $cacheBalance = false;

    public string $balanceCacheKey = 'JUMBEFUPI_BALANCE';

    /**
     * Base URL of the JumbeFupi API. Override to point at a staging or sandbox environment.
     */
    public string $baseUrl = 'https://api.jumbefupi.com/v2';

    /**
     * @var Cache|array|string
     */
    public $cache = 'cache';

    /**
     * @var Connection|array|string
     */
    public $db = 'db';

    /**
     * Whether to persist sent messages to the local database.
     *
     * Set to false if your application fetches message history directly from the
     * JumbeFupi API via getMessages() instead of maintaining a local copy. When
     * false the `db` component is not required and getMessageStatus() will still
     * return the live status from the API without attempting a local update.
     */
    public bool $storeMessages = true;

    public bool $useFileTransport = false;

    public string $fileTransportPath = '@runtime/messages';

    private ?Client $_httpClient = null;

    /**
     * @inheritdoc
     * @throws InvalidConfigException
     */
    public function init(): void
    {
        parent::init();
        if (empty($this->gatewayUsername)) {
            throw new InvalidConfigException('JumbeFupi gatewayUsername must be set.');
        }
        if (empty($this->gatewayApiKey)) {
            throw new InvalidConfigException('JumbeFupi gatewayApiKey must be set.');
        }
        // Only resolve the DB component when local message storage is enabled.
        if ($this->storeMessages) {
            $this->db = Instance::ensure($this->db, Connection::class);
        }
        // Only resolve the cache component when caching is actually enabled — avoids
        // failing init() on apps that have no cache component configured.
        if ($this->cacheBalance) {
            $this->cache = Instance::ensure($this->cache, Cache::class);
        }
    }

    public function getHttpClient(): Client
    {
        return $this->_httpClient ??= new Client(['baseUrl' => $this->baseUrl]);
    }

    private function authHeader(): string
    {
        return 'Basic ' . base64_encode("$this->gatewayUsername:$this->gatewayApiKey");
    }

    /**
     * @throws Exception
     * @throws InvalidConfigException
     * @throws \yii\base\Exception
     */
    public function send(TextMessage $message): string
    {
        if ($this->useFileTransport) {
            return $this->saveMessage($message);
        }

        return $this->sendMessage($message);
    }

    /**
     * @throws Exception
     * @throws InvalidConfigException
     * @throws \yii\base\Exception
     */
    public function sendBatch(BatchTextMessage $batch): string
    {
        if ($this->useFileTransport) {
            return $this->saveBatch($batch);
        }

        return $this->sendMessagesBatch($batch);
    }

    /**
     * @throws Exception
     * @throws InvalidConfigException
     * @throws \yii\base\Exception
     */
    protected function sendMessage(TextMessage $message): string
    {
        $effectiveSenderId = $message->senderId ?: $this->senderId;
        $payload = $message->toArray();
        if ($effectiveSenderId !== null) {
            $payload['sender_id'] = $effectiveSenderId;
        }
        if ($this->callbackUrl !== null) {
            $payload['callback_url'] = $this->callbackUrl;
        }

        $data     = Json::encode($payload);
        $response = $this->getHttpClient()
            ->post('send-message')
            ->addHeaders([
                'Authorization' => $this->authHeader(),
                'Content-Type'  => 'application/json',
            ])
            ->setContent($data)
            ->send();

        $responseContent = Json::decode($response->content);
        if (!$response->isOk) {
            Yii::error('RESPONSE ERROR: ' . VarDumper::dumpAsString($responseContent) . " \nREQUEST DATA: " . VarDumper::dumpAsString($data));
            throw new \yii\base\Exception($responseContent['message']);
        }

        return $this->processSendMessageResponse($responseContent);
    }

    /**
     * @throws Exception
     * @throws InvalidConfigException
     * @throws \yii\base\Exception
     */
    protected function sendMessagesBatch(BatchTextMessage $batch): string
    {
        $messages = [];
        foreach ($batch->messages as $message) {
            $messages[] = $message->toArray();
        }

        $effectiveSenderId = $batch->senderId ?: $this->senderId;
        $payload = ['messages' => $messages];
        if ($effectiveSenderId !== null) {
            $payload['sender_id'] = $effectiveSenderId;
        }
        if ($batch->scheduledAt !== null) {
            $payload['send_at'] = $batch->scheduledAt;
        }
        if ($this->callbackUrl !== null) {
            $payload['callback_url'] = $this->callbackUrl;
        }

        $data     = Json::encode($payload);
        $response = $this->getHttpClient()
            ->post('send-message/batch')
            ->addHeaders([
                'Authorization' => $this->authHeader(),
                'Content-Type'  => 'application/json',
            ])
            ->setContent($data)
            ->send();

        $responseContent = Json::decode($response->content);
        if (!$response->isOk) {
            Yii::error('RESPONSE ERROR: ' . VarDumper::dumpAsString($responseContent) . " \nREQUEST DATA: " . VarDumper::dumpAsString($data));
            throw new \yii\base\Exception($responseContent['message']);
        }

        return $this->processSendMessageResponse($responseContent);
    }

    /**
     * @throws \yii\db\Exception
     */
    protected function processSendMessageResponse(array $responseContent): string
    {
        if ($this->cacheBalance) {
            $this->cache->delete($this->balanceCacheKey);
        }

        $requestId = $responseContent['request_id'];

        if ($this->storeMessages) {
            $messages = $responseContent['messages'];
            $userId   = Yii::$app->has('user') && !Yii::$app->user->isGuest
                ? Yii::$app->user->id
                : null;

            /** @var class-string<ActiveRecord> $modelClass */
            $modelClass = $this->model;
            $now        = new Expression('NOW()');
            $columns    = ['text', 'sms_count', 'message_id', 'phone_number', 'status', 'request_id', 'created_at', 'updated_at', 'created_by', 'updated_by'];
            $rows       = [];

            foreach ($messages as $msg) {
                $rows[] = [
                    $msg['text'],
                    $msg['sms_count'],
                    $msg['message_id'],
                    $msg['phone_number'],
                    $msg['status'],
                    $requestId,
                    $now,
                    $now,
                    $userId,
                    $userId,
                ];
            }

            $this->db->createCommand()
                ->batchInsert($modelClass::tableName(), $columns, $rows)
                ->execute();
        }

        return $requestId;
    }

    /**
     * @throws Exception
     * @throws InvalidConfigException
     * @throws \yii\base\Exception
     */
    public function getMessageStatus(string $messageId): string
    {
        $response = $this->getHttpClient()
            ->get('status/message', ['id' => $messageId])
            ->addHeaders([
                'Authorization' => $this->authHeader(),
                'Content-Type'  => 'application/json',
            ])
            ->send();

        $responseContent = Json::decode($response->content, true);
        if (!$response->isOk) {
            Yii::error('JUMBEFUPI RESPONSE ERROR: ' . VarDumper::dumpAsString($responseContent));
            throw new \yii\base\Exception($responseContent['message']);
        }

        if ($this->storeMessages) {
            /** @var class-string<ActiveRecord> $modelClass */
            $modelClass = $this->model;
            $message    = $modelClass::find()->where(['message_id' => $messageId])->one($this->db);
            if ($message) {
                $message->status = $responseContent['status'];
                $message->save(false);
            }
        }

        return $responseContent['status'];
    }

    /**
     * Fetch messages from the JumbeFupi API.
     *
     * Returns a paginated list of messages for the authenticated account, newest
     * first by default. All parameters are optional.
     *
     * @param int    $page       Page number (1-based). Defaults to 1.
     * @param int    $perPage    Results per page (1–100). Defaults to 20.
     * @param array  $filters    Associative array of filter values. Supported keys:
     *                             - status       — exact match (e.g. 'delivered')
     *                             - sender_id    — exact match (e.g. 'MYAPP')
     *                             - phone_number — partial match
     *                             - created_at   — date range 'YYYY-MM-DD - YYYY-MM-DD'
     * @param string $sort       Sort field with optional '-' prefix for descending.
     *                           Supported: created_at, status, cost, sms_count.
     *                           Defaults to '-created_at' (newest first).
     *
     * @return array{
     *     messages: array<int, array<string, mixed>>,
     *     pagination: array{total_count: int, page_count: int, current_page: int, per_page: int},
     *     links: string
     * }
     *
     * @throws Exception
     * @throws \yii\base\Exception
     */
    public function getMessages(
        int    $page = 1,
        int    $perPage = 20,
        array  $filters = [],
        string $sort = '-created_at'
    ): array {
        $params = ['page' => $page, 'per-page' => $perPage, 'sort' => $sort];

        $activeFilters = array_filter($filters, fn($v) => $v !== null && $v !== '');
        if (!empty($activeFilters)) {
            $params['filter'] = $activeFilters;
        }

        $response = $this->getHttpClient()
            ->get('messages', $params)
            ->addHeaders([
                'Authorization' => $this->authHeader(),
                'Content-Type'  => 'application/json',
            ])
            ->send();

        $responseContent = Json::decode($response->content);
        if (!$response->isOk) {
            Yii::error('JUMBEFUPI RESPONSE ERROR: ' . VarDumper::dumpAsString($responseContent));
            throw new \yii\base\Exception($responseContent['message']);
        }

        $headers = $response->headers;

        return [
            'messages'   => $responseContent,
            'pagination' => [
                'total_count'  => (int) $headers->get('X-Pagination-Total-Count'),
                'page_count'   => (int) $headers->get('X-Pagination-Page-Count'),
                'current_page' => (int) $headers->get('X-Pagination-Current-Page'),
                'per_page'     => (int) $headers->get('X-Pagination-Per-Page'),
            ],
            'links' => (string) $headers->get('Link'),
        ];
    }

    /**
     * Fetch a single message by its ID from the JumbeFupi API.
     *
     * Returns the full message detail including request_id and text_encoding.
     *
     * @param string $messageId The message ID (ULID) to fetch.
     *
     * @return array{
     *     message_id: string,
     *     phone_number: string,
     *     text: string,
     *     cost: float,
     *     status: string,
     *     status_message: string,
     *     sms_count: int,
     *     created_at: string,
     *     last_status_update: string|null,
     *     request_id: string,
     *     text_encoding: string|null
     * }
     *
     * @throws Exception
     * @throws \yii\base\Exception
     */
    public function getMessage(string $messageId): array
    {
        $response = $this->getHttpClient()
            ->get('messages/' . urlencode($messageId))
            ->addHeaders([
                'Authorization' => $this->authHeader(),
                'Content-Type'  => 'application/json',
            ])
            ->send();

        $responseContent = Json::decode($response->content);
        if (!$response->isOk) {
            Yii::error('JUMBEFUPI RESPONSE ERROR: ' . VarDumper::dumpAsString($responseContent));
            throw new \yii\base\Exception($responseContent['message']);
        }

        return $responseContent;
    }

    /**
     * @throws \yii\base\Exception
     */
    public function checkBalance(bool $fromCache = true): string|float
    {
        if ($fromCache && $this->cacheBalance) {
            $cachedValue = $this->cache->get($this->balanceCacheKey);
            if ($cachedValue !== false) {
                return $cachedValue;
            }
        }

        $response = $this->getHttpClient()
            ->get('balance')
            ->addHeaders([
                'Authorization' => $this->authHeader(),
                'Content-Type'  => 'application/json',
            ])
            ->send();

        $responseContent = Json::decode($response->content);
        if (!$response->isOk) {
            Yii::error('JUMBEFUPI RESPONSE ERROR: ' . VarDumper::dumpAsString($responseContent));
            throw new \yii\base\Exception($responseContent['message']);
        }

        $balance = $responseContent['balance'];
        if ($this->cacheBalance) {
            $this->cache->add($this->balanceCacheKey, $balance);
        }

        return $balance;
    }

    /**
     * @throws \Exception
     */
    protected function saveMessage(TextMessage $message): string
    {
        $path            = $this->ensureTransportPath();
        $messageFilename = $this->generateMessageFileName();
        file_put_contents("$path/$messageFilename", $message->toString());

        return $messageFilename;
    }

    /**
     * @throws \Exception
     */
    protected function saveBatch(BatchTextMessage $batch): string
    {
        $path          = $this->ensureTransportPath();
        $batchFilename = $this->generateMessageFileName();
        file_put_contents("$path/$batchFilename", $batch->toString());

        return $batchFilename;
    }

    private function ensureTransportPath(): string
    {
        $path = Yii::getAlias($this->fileTransportPath);
        if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
            throw new RuntimeException(sprintf('Directory "%s" was not created', $path));
        }

        return $path;
    }

    /**
     * @throws \Exception
     */
    protected function generateMessageFileName(): string
    {
        $time = microtime(true);

        return date('Ymd-His-', (int) $time)
            . sprintf('%04d', (int) (($time - (int) $time) * 10000))
            . '-' . sprintf('%04d', mt_rand(0, 10000))
            . '.txt';
    }
}
