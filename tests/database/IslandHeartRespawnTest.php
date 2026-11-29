<?php

declare(strict_types=1);

namespace Tests\Database;

use App\TaskHandlers\Other\WorldObjectGeneratorHandler;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

/**
 * d3-on-islandheart-1128 S2 (ask 2a) — «Сердце острова» возвращается через свой `respawn_time` (48 ч).
 *
 * Генератор раньше удалял все `cleared`-строки каждый прогон (раз в минуту) и тут же ставил новое Сердце.
 * Теперь только для `IslandHeart`: очищенная строка живёт до `updated_at + respawn_time` часов и занимает
 * место в лимите `max_spawns`, после срока — удаляется, и встаёт одно новое Сердце. Остальные
 * стратегические объекты (Бункер) ведут себя как раньше: очищенный заменяется на следующем прогоне.
 *
 * @internal
 */
final class IslandHeartRespawnTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;

    private const TABLES = ['biome_world_object_map', 'world_objects', 'map', 'game_settings'];

    private int $heartId  = 0;
    private int $bunkerId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanCache();
        $db = Database::connect('tests');
        $this->dropAll();

        $db->query('CREATE TABLE map (
            id INT AUTO_INCREMENT PRIMARY KEY, cell_number INT NOT NULL, biome_id INT NULL,
            coordinate_x INT NULL, coordinate_y INT NULL, created_at DATETIME NULL, updated_at DATETIME NULL)');
        $db->query('CREATE TABLE world_objects (
            id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NULL, name_en VARCHAR(255) NULL, description TEXT NULL,
            biome_id VARCHAR(255) NULL, max_count INT NOT NULL DEFAULT 0, discovery_tools TEXT NULL, contents TEXT NULL,
            respawn_time INT NULL, status VARCHAR(32) NOT NULL DEFAULT "inactive", handler_key VARCHAR(64) NULL,
            created_at DATETIME NULL, updated_at DATETIME NULL) DEFAULT CHARSET=utf8mb4');
        $db->query('CREATE TABLE biome_world_object_map (
            id INT AUTO_INCREMENT PRIMARY KEY, biome_id INT NULL, world_object_id INT NULL, map_id INT NULL,
            status VARCHAR(32) NULL, object_type VARCHAR(32) NULL, created_at DATETIME NULL, updated_at DATETIME NULL)');
        $db->query('CREATE TABLE game_settings (
            id INT AUTO_INCREMENT PRIMARY KEY, setting_key VARCHAR(191) NOT NULL, category VARCHAR(64) NULL,
            value_type VARCHAR(16) NULL, value_int INT NULL, value_float DECIMAL(15,5) NULL, value_bool TINYINT NULL,
            value_string TEXT NULL, hard_min VARCHAR(32) NULL, hard_max VARCHAR(32) NULL)');

        $cells = [];
        for ($i = 1; $i <= 40; $i++) {
            $cells[] = ['cell_number' => 7000 + $i, 'biome_id' => 8, 'coordinate_x' => $i, 'coordinate_y' => $i];
        }
        $db->table('map')->insertBatch($cells);

        $this->heartId  = $this->seedObject('Сердце острова', 'IslandHeart', 48);
        $this->bunkerId = $this->seedObject('Бункер', 'Bunker', 24);
        foreach (['islandheart', 'bunker'] as $key) {
            $db->table('game_settings')->insert([
                'setting_key' => "world.strategic.{$key}.max_spawns", 'category' => 'world',
                'value_type'  => 'int', 'value_int' => 1, 'hard_min' => '0', 'hard_max' => '200',
            ]);
        }
        $this->cleanCache();
    }

    protected function tearDown(): void
    {
        $this->dropAll();
        $this->cleanCache();
        parent::tearDown();
    }

    private function dropAll(): void
    {
        $db = Database::connect('tests');
        foreach (self::TABLES as $t) {
            $db->query("DROP TABLE IF EXISTS {$t}");
        }
    }

    private function cleanCache(): void
    {
        if (function_exists('cache')) {
            $c = cache();
            if (is_object($c) && method_exists($c, 'clean')) {
                $c->clean();
            }
        }
    }

    private function seedObject(string $name, string $nameEn, int $respawnHours): int
    {
        $db = Database::connect('tests');
        $db->table('world_objects')->insert([
            'name' => $name, 'name_en' => $nameEn, 'description' => 'test', 'biome_id' => json_encode(['8']),
            'max_count' => 0, 'discovery_tools' => json_encode([]), 'contents' => json_encode([[]]),
            'respawn_time' => $respawnHours, 'status' => 'active', 'handler_key' => 'world_object_strategic_loot',
        ]);

        return (int) $db->insertID();
    }

    /** Очищенная строка объекта, очищенная `$hoursAgo` часов назад (часы — те же, что пишет модель). */
    private function seedCleared(int $worldObjectId, float $hoursAgo): int
    {
        $db   = Database::connect('tests');
        $map  = $db->table('map')->orderBy('id', 'ASC')->get(1, $worldObjectId)->getRowArray();
        $this->assertIsArray($map);
        $when = date('Y-m-d H:i:s', (int) (time() - $hoursAgo * 3600));
        $db->table('biome_world_object_map')->insert([
            'biome_id' => 8, 'world_object_id' => $worldObjectId, 'map_id' => (int) $map['id'],
            'status' => 'cleared', 'object_type' => 'single_use', 'created_at' => $when, 'updated_at' => $when,
        ]);

        return (int) $db->insertID();
    }

    private function rows(int $worldObjectId, string $status): int
    {
        return Database::connect('tests')->table('biome_world_object_map')
            ->where('world_object_id', $worldObjectId)->where('status', $status)->countAllResults();
    }

    private function exists(int $rowId): bool
    {
        return Database::connect('tests')->table('biome_world_object_map')->where('id', $rowId)->countAllResults() === 1;
    }

    public function testAClearedHeartYoungerThanItsRespawnTimeIsNeitherDeletedNorReplaced(): void
    {
        $row = $this->seedCleared($this->heartId, 1);

        (new WorldObjectGeneratorHandler())->handle();
        (new WorldObjectGeneratorHandler())->handle();

        $this->assertTrue($this->exists($row), 'очищенное Сердце младше 48 ч остаётся');
        $this->assertSame(0, $this->rows($this->heartId, 'active'), 'новое Сердце не встаёт до срока');
    }

    public function testAClearedHeartOlderThanItsRespawnTimeIsReplacedByOneNewHeart(): void
    {
        $row = $this->seedCleared($this->heartId, 49);

        (new WorldObjectGeneratorHandler())->handle();
        (new WorldObjectGeneratorHandler())->handle();

        $this->assertFalse($this->exists($row), 'старая очищенная строка удалена');
        $this->assertSame(1, $this->rows($this->heartId, 'active'), 'ровно одно новое Сердце');
        $this->assertSame(0, $this->rows($this->heartId, 'cleared'));
    }

    public function testTheRespawnTimeIsReadFromTheObjectRow(): void
    {
        Database::connect('tests')->table('world_objects')->where('id', $this->heartId)->update(['respawn_time' => 2]);
        $row = $this->seedCleared($this->heartId, 3);

        (new WorldObjectGeneratorHandler())->handle();

        $this->assertFalse($this->exists($row), 'срок из world_objects.respawn_time, не константа');
        $this->assertSame(1, $this->rows($this->heartId, 'active'));
    }

    public function testAClearedBunkerIsStillReplacedOnTheNextRun(): void
    {
        $row = $this->seedCleared($this->bunkerId, 0.02);

        (new WorldObjectGeneratorHandler())->handle();

        $this->assertFalse($this->exists($row), 'Бункер — как раньше: очищенный удаляется сразу');
        $this->assertSame(1, $this->rows($this->bunkerId, 'active'));
    }
}
