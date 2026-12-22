<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Foundation;

use Monolog\Handler\TestHandler;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Uri;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Sloop\Config\Config;
use Sloop\Database\Config\ValidatedConfig;
use Sloop\Database\Connection;
use Sloop\Database\Factory\ConnectionFactory;
use Sloop\Foundation\Application;
use Sloop\Foundation\Path;
use Sloop\Log\Log;
use Sloop\Log\LogManager;
use Sloop\Support\Env;
use Sloop\Validation\ValidationMessages;

final class ApplicationServiceTest extends TestCase
{
    private string $tmpDir;

    private \PDO $pdo;

    private TestHandler $log;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/sloop_service_test_' . bin2hex(random_bytes(8));
        mkdir($this->tmpDir);
        mkdir($this->tmpDir . '/config');
        mkdir($this->tmpDir . '/routes');

        Path::reset();
        Config::reset();
        Env::reset();
        Log::reset();
        ValidationMessages::reset();

        file_put_contents($this->tmpDir . '/config/database.php', '<?php return [
            "default" => "primary",
            "connections" => [
                "primary" => ["driver" => "mysql", "host" => "localhost", "database" => "app"],
            ],
        ];');
        file_put_contents($this->tmpDir . '/routes/api.php', '<?php
            use Sloop\Tests\Unit\Foundation\Stub\Service\StockController;
            $router->get("/items/{id}", StockController::class, "show");
            $router->get("/items/{id}/reserve/{quantity}", StockController::class, "reserve");
        ');

        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, stock INTEGER NOT NULL)');
        $this->pdo->exec('INSERT INTO items (id, stock) VALUES (1, 5)');
    }

    protected function tearDown(): void
    {
        Path::reset();
        Config::reset();
        Env::reset();
        Log::reset();
        ValidationMessages::reset();

        unlink($this->tmpDir . '/config/database.php');
        unlink($this->tmpDir . '/routes/api.php');
        rmdir($this->tmpDir . '/config');
        rmdir($this->tmpDir . '/routes');
        rmdir($this->tmpDir);
    }

    private function send(string $uri): ResponseInterface
    {
        $app = new Application($this->tmpDir);

        $pdo     = $this->pdo;
        $factory = new readonly class ($pdo) implements ConnectionFactory {
            public function __construct(private \PDO $pdo)
            {
            }

            public function make(ValidatedConfig $config, string $name, bool $persistent): Connection
            {
                return new Connection($this->pdo, $name);
            }
        };
        $app->container->instance(ConnectionFactory::class, $factory);

        $this->log  = new TestHandler();
        $logManager = $app->container->get(LogManager::class);
        $this->assertInstanceOf(LogManager::class, $logManager);
        $logManager->channel()->setHandlers([$this->log]);

        return $app->handle(new ServerRequest('GET', new Uri($uri)));
    }

    private function stock(): int
    {
        $statement = $this->pdo->query('SELECT stock FROM items WHERE id = 1');
        $this->assertInstanceOf(\PDOStatement::class, $statement);
        $value = $statement->fetchColumn();
        $this->assertIsInt($value);

        return $value;
    }

    public function testControllerReceivesTheServiceThroughItsConstructor(): void
    {
        $response = $this->send('/items/1');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('"stock":5', (string) $response->getBody());
    }

    public function testServiceReturnsNullForAMissingItemAndTheControllerAnswers404WithoutLogging(): void
    {
        $response = $this->send('/items/2');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([], $this->log->getRecords());
    }

    public function testControllerReceivesTheServiceThroughTheActionAndTheWriteIsKept(): void
    {
        $response = $this->send('/items/1/reserve/2');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('"stock":3', (string) $response->getBody());
        $this->assertSame(3, $this->stock());
    }

    public function testShortageThrownInsideTheTransactionIsUndoneAndReturnedAs409WithoutLogging(): void
    {
        $response = $this->send('/items/1/reserve/9');

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(5, $this->stock());
        $this->assertSame([], $this->log->getRecords());
    }

    public function testReservingAMissingItemAnswers404(): void
    {
        $this->assertSame(404, $this->send('/items/2/reserve/1')->getStatusCode());
    }
}
