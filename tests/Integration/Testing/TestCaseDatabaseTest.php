<?php

declare(strict_types=1);

namespace Sloop\Tests\Integration\Testing;

use Sloop\Database\Connection;
use Sloop\Database\ConnectionManager;
use Sloop\Foundation\Application;
use Sloop\Support\Arr;
use Sloop\Testing\TestCase;
use Sloop\Tests\Integration\Testing\Stub\OrderController;

final class TestCaseDatabaseTest extends TestCase
{
    private string $directory = '';

    private string|false $environmentBefore = false;

    protected function setUp(): void
    {
        $this->db()->statement('CREATE TABLE IF NOT EXISTS testing_orders (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20) NOT NULL) ENGINE=InnoDB');
        $this->db()->statement('DELETE FROM testing_orders WHERE id > 0');
    }

    protected function tearDown(): void
    {
        putenv($this->environmentBefore === false ? 'APP_ENV' : 'APP_ENV=' . $this->environmentBefore);
        unlink($this->directory . '/config/database.php');
        unlink($this->directory . '/routes/api.php');
        rmdir($this->directory . '/config');
        rmdir($this->directory . '/routes');
        rmdir($this->directory);
    }

    protected function createApplication(): Application
    {
        if ($this->directory === '') {
            $this->directory = sys_get_temp_dir() . '/sloop_testing_db_' . bin2hex(random_bytes(8));
            mkdir($this->directory . '/config', 0o777, true);
            mkdir($this->directory . '/routes');
            file_put_contents($this->directory . '/config/database.php', '<?php return ["default" => "master", "connections" => ["master" => [
                "driver"    => "mysql",
                "host"      => env("DB_HOST", "127.0.0.1"),
                "port"      => (int) env("DB_PORT", "3306"),
                "database"  => env("DB_NAME", "sloop_test"),
                "username"  => env("DB_USER", "sloop"),
                "password"  => env("DB_PASS", "secret"),
                "charset"   => "utf8mb4",
                "collation" => "utf8mb4_unicode_ci",
            ]]];');
            file_put_contents($this->directory . '/routes/api.php', '<?php $router->post("/orders", \\' . OrderController::class . '::class, "store");');
            $this->environmentBefore = getenv('APP_ENV');
        }
        putenv('APP_ENV=testing');

        return new Application($this->directory);
    }

    private function db(): Connection
    {
        return $this->resolve(ConnectionManager::class)->connection();
    }

    private function countRows(string $table): int
    {
        return Arr::getInt($this->db()->query('SELECT COUNT(*) AS n FROM ' . $table)->first() ?? [], 'n', -1);
    }

    public function testRequestWritesThroughATransactionAndTheTestReadsIt(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            $this->request('POST', '/orders', json: ['name' => $name])->assertStatus(201)->assertJson(['name' => $name]);
        }

        $this->assertSame(3, $this->countRows('testing_orders'));
    }

    public function testConnectionsOfEarlierApplicationsAreNotKept(): void
    {
        $before = $this->countRows('information_schema.PROCESSLIST');
        $this->assertGreaterThan(0, $before);
        for ($i = 0; $i < 20; $i++) {
            $this->dropSloopApplication();
            $this->bootSloopApplication();
            $this->db();
        }

        $this->assertLessThan($before + 5, $this->countRows('information_schema.PROCESSLIST'));
    }
}
