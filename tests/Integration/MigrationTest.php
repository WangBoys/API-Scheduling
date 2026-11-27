<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the shipped SQL migration applies cleanly against MySQL.
 * Run with: docker compose up -d && vendor/bin/phpunit --testsuite Integration
 */
class MigrationTest extends TestCase
{
    public function testAllTablesExistAfterMigration(): void
    {
        $dsn = getenv('API_SCHED_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=api_scheduling_test;charset=utf8mb4';
        $user = getenv('API_SCHED_TEST_USER') ?: 'root';
        $pass = getenv('API_SCHED_TEST_PASS') ?: 'root';
        try {
            $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } catch (\PDOException $e) {
            $this->markTestSkipped('MySQL not available: ' . $e->getMessage());
        }

        $expected = [
            'api_scheduling_provider',
            'api_scheduling_endpoint',
            'api_scheduling_task',
            'api_scheduling_call_log',
            'api_scheduling_audit_log',
        ];
        foreach ($expected as $table) {
            $stmt = $pdo->query("SHOW TABLES LIKE '{$table}'");
            $this->assertNotFalse($stmt, "query for {$table}");
            $this->assertSame(1, $stmt->rowCount(), "table {$table} should exist");
        }
    }
}
