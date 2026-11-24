<?php

namespace App\Modules\Core\Services;

use MongoDB\Client;
use MongoDB\Collection;
use MongoDB\Database;

class MongoClientService
{
    protected ?Client $client = null;

    /**
     * Lấy singleton MongoDB Client từ cấu hình config/mongodb.php.
     */
    public function getClient(): Client
    {
        if ($this->client === null) {
            $uri = (string) config('mongodb.uri', 'mongodb://admin:password123@127.0.0.1:27017/?authSource=admin');
            $options = (array) config('mongodb.options', []);

            $this->client = new Client($uri, $options);
        }

        return $this->client;
    }

    /**
     * Lấy đối tượng Database mặc định (mặc định: restaurant_reviews).
     */
    public function getDatabase(?string $databaseName = null): Database
    {
        $dbName = $databaseName ?: (string) config('mongodb.database', 'restaurant_reviews');

        return $this->getClient()->selectDatabase($dbName);
    }

    /**
     * Lấy đối tượng Collection bất kỳ (ví dụ: dish_reviews).
     */
    public function collection(string $collectionName, ?string $databaseName = null): Collection
    {
        return $this->getDatabase($databaseName)->selectCollection($collectionName);
    }

    /**
     * Kiểm tra kết nối tới MongoDB server (an toàn, không ném ngoại lệ ra ngoài).
     *
     * @return array{connected: bool, database: string, error: string|null}
     */
    public function ping(): array
    {
        $dbName = (string) config('mongodb.database', 'restaurant_reviews');

        try {
            $this->getDatabase($dbName)->command(['ping' => 1]);

            return [
                'connected' => true,
                'database' => $dbName,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            return [
                'connected' => false,
                'database' => $dbName,
                'error' => $e->getMessage(),
            ];
        }
    }
}
