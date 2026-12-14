<?php

declare(strict_types=1);

namespace Tangible\Doctrine\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tangible\Doctrine\DbalHostConnection;
use TangibleDDD\Runtime\NestedTransactionRejected;

/**
 * The adapter's own logic over a mocked DBAL connection. The full
 * IHostConnection contract runs against MariaDB in the LMS integration suite
 * (DbalHostConnectionContractTest).
 */
final class DbalHostConnectionTest extends TestCase {
    /** @var Connection&MockObject */
    private Connection $connection;

    private DbalHostConnection $db;

    protected function setUp(): void {
        $this->connection = $this->createMock(Connection::class);
        $connection = $this->connection;
        $this->db = new DbalHostConnection(static fn (): Connection => $connection);
    }

    public function testBuildingTheAdapterDoesNotResolveTheConnection(): void {
        $resolved = false;
        new DbalHostConnection(static function () use (&$resolved): Connection {
            $resolved = true;

            throw new \LogicException('resolved too early');
        });

        $this->assertFalse($resolved);
    }

    public function testPositionalValuesBindWithTheirTypes(): void {
        $this->connection->expects($this->once())->method('executeStatement')->with(
            'INSERT INTO t VALUES (?, ?, ?, ?, ?)',
            [3, 1, null, 'a', '1.5'],
            [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::NULL, ParameterType::STRING, ParameterType::STRING],
        )->willReturn(1);

        $this->assertSame(1, $this->db->execute('INSERT INTO t VALUES (?, ?, ?, ?, ?)', [3, true, null, 'a', 1.5]));
    }

    public function testNamedValuesBindByNameWithOrWithoutTheColon(): void {
        $this->connection->expects($this->once())->method('fetchAllAssociative')->with(
            'SELECT * FROM t WHERE a = :a AND b = :b',
            ['a' => 1, 'b' => 'x'],
            ['a' => ParameterType::INTEGER, 'b' => ParameterType::STRING],
        )->willReturn([['a' => 1]]);

        $this->assertSame([['a' => 1]], $this->db->fetch_all('SELECT * FROM t WHERE a = :a AND b = :b', [':a' => 1, 'b' => 'x']));
    }

    public function testAValueOfAnotherTypeIsRefused(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot bind a value of type array.');

        $this->db->execute('SELECT ?', [[1]]);
    }

    public function testFetchOneReturnsNullWhenThereIsNoRow(): void {
        $this->connection->method('fetchAssociative')->willReturn(false);

        $this->assertNull($this->db->fetch_one('SELECT 1 WHERE 0'));
    }

    public function testLastInsertIdIsAString(): void {
        $this->connection->method('lastInsertId')->willReturn(42);

        $this->assertSame('42', $this->db->last_insert_id());
    }

    public function testBeginOpensADbalTransaction(): void {
        $this->connection->method('isTransactionActive')->willReturn(false);
        $this->connection->expects($this->once())->method('beginTransaction');

        $this->db->begin();
    }

    public function testBeginInsideAnOpenTransactionIsRefusedWithoutASavepoint(): void {
        $this->connection->method('isTransactionActive')->willReturn(true);
        $this->connection->expects($this->never())->method('beginTransaction');

        $this->expectException(NestedTransactionRejected::class);
        $this->db->begin();
    }

    public function testCommitAndRollbackGoThroughDbal(): void {
        $this->connection->expects($this->once())->method('commit');
        $this->connection->expects($this->once())->method('rollBack');

        $this->db->commit();
        $this->db->rollback();
    }

    public function testInTransactionIsDbalsView(): void {
        $this->connection->method('isTransactionActive')->willReturn(true);

        $this->assertTrue($this->db->in_transaction());
    }

    public function testADuplicateKeyIsFoundAnywhereInTheChain(): void {
        $duplicate = $this->getMockBuilder(UniqueConstraintViolationException::class)->disableOriginalConstructor()->getMock();

        $this->assertTrue($this->db->is_duplicate_key($duplicate));
        $this->assertTrue($this->db->is_duplicate_key(new \RuntimeException('wrapped', 0, $duplicate)));
        $this->assertFalse($this->db->is_duplicate_key(new \RuntimeException('not a database error')));
    }
}
