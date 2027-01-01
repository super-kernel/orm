<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Support;

use Closure;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Config\MysqlOptionLoader;
use SuperKernel\Mysql\Database;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Orm\Backend\MysqlBackend;
use SuperKernel\Orm\EntityManager;
use SuperKernel\Orm\Tests\Fixture\ConfigurationRegistry;
use SuperKernel\Reflector\Reflector;
use SuperKernel\Testing\TestContainer;
use Throwable;

/** Runs a test in a coroutine with an entity manager over fresh tables of the disposable MySQL server. */
abstract class EntityTestCase extends CoroutineTestCase
{
    /**
     * Run the test in a coroutine against fresh tables, with the default item and an archive item, and with the event
     * dispatcher when one is given.
     *
     * @param Closure(EntityManager, MysqlFactory, ContainerInterface): void $test
     *
     * @throws Throwable When the test or closing the pool fails
     */
    protected function withEntities(
        Closure                   $test,
        ?MysqlConfig              $primary = null,
        ?EventDispatcherInterface $events = null,
    ): void
    {
        $registry = new ConfigurationRegistry([
            'primary' => $primary ?? MysqlServer::config(),
            'archive' => MysqlServer::config(),
        ]);
        $pool = new MysqlPool();
        $mysql = new MysqlFactory($pool, new MysqlOptionLoader($registry));
        $container = TestContainer::create([]);
        $entities = new EntityManager(new MysqlBackend($mysql), new Reflector(), $container, $events);

        $this->runCoroutine(static function () use ($test, $pool, $mysql, $entities, $container): void {
            try {
                self::createTables($mysql->get());
                $test($entities, $mysql, $container);
            } finally {
                $pool->close();
            }
        });
    }

    /**
     * @return int The number of UPDATE statements that the coroutine's session of the default item ran
     *
     * @throws Throwable When acquiring the database or running the statement fails
     */
    protected static function updates(MysqlFactory $mysql): int
    {
        return (int) ($mysql->get()->selectOne("SHOW SESSION STATUS LIKE 'Com_update'")['Value'] ?? 0);
    }

    /**
     * @return int The number of SELECT statements that the coroutine's session of the default item ran
     *
     * @throws Throwable When acquiring the database or running the statement fails
     */
    protected static function selects(MysqlFactory $mysql): int
    {
        return (int) ($mysql->get()->selectOne("SHOW SESSION STATUS LIKE 'Com_select'")['Value'] ?? 0);
    }

    private static function createTables(Database $database): void
    {
        foreach ([
            'members' => 'id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40) NOT NULL, score DOUBLE NULL,'
                . ' admin TINYINT(1) NOT NULL, joined_at DATETIME(6) NOT NULL, status VARCHAR(10) NOT NULL,'
                . ' level TINYINT NOT NULL, tags JSON NOT NULL',
            'archived_notes' => 'id INT AUTO_INCREMENT PRIMARY KEY, text VARCHAR(40) NOT NULL',
            'settings'       => 'setting_key VARCHAR(40) PRIMARY KEY, value VARCHAR(40) NOT NULL',
            'tokens'         => 'id CHAR(36) NOT NULL DEFAULT (UUID()) PRIMARY KEY, label VARCHAR(40) NOT NULL',
            'accounts'       => 'id INT AUTO_INCREMENT PRIMARY KEY, owner VARCHAR(40) NOT NULL, balance BIGINT NULL,'
                . ' created_at DATETIME NULL, updated_at DATETIME NULL',
            'authors' => 'id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40) NOT NULL, code VARCHAR(10) NULL UNIQUE',
            'books'   => 'id INT AUTO_INCREMENT PRIMARY KEY, author_id INT NULL, title VARCHAR(40) NOT NULL,'
                . ' published TINYINT(1) NOT NULL DEFAULT 0',
            'chapters'        => 'id INT AUTO_INCREMENT PRIMARY KEY, book_id INT NOT NULL, title VARCHAR(40) NOT NULL',
            'author_profiles' => 'id INT AUTO_INCREMENT PRIMARY KEY, author_code VARCHAR(10) NOT NULL,'
                . ' bio VARCHAR(80) NOT NULL',
        ] as $table => $columns) {
            $database->execute('DROP TABLE IF EXISTS ' . $table);
            $database->execute('CREATE TABLE ' . $table . ' (' . $columns . ')');
        }
    }
}
