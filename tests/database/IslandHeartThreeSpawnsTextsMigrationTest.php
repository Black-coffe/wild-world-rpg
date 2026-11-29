<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Migrations\IslandHeartThreeSpawnsTexts;
use App\Database\Migrations\SeedIslandHeartTip;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

/**
 * После решения владельца 2026-11-29 (`max_spawns`=3) совет и тексты настройки не говорят «одно Сердце».
 * Строки — как после сидов `SeedIslandHeartTip` и `IslandHeartRewardsAndTexts`. up() дважды: фраза совета
 * и тексты новые, значение настройки и чужие строки не тронуты; down() возвращает прежнее.
 *
 * @internal
 */
final class IslandHeartThreeSpawnsTextsMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;

    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'Database/Migrations/2027-01-09-100000_SeedIslandHeartTip.php';
        require_once APPPATH . 'Database/Migrations/2027-01-10-100000_IslandHeartThreeSpawnsTexts.php';
        $db = Database::connect('tests');
        $this->dropTables();
        $db->query('CREATE TABLE game_tips (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, title_en VARCHAR(255) NULL,
            content MEDIUMTEXT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $db->query('CREATE TABLE game_settings (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            setting_key VARCHAR(191) NOT NULL, value_int INT NULL, rationale_text TEXT NULL,
            above_effect_text TEXT NULL, recommended_max VARCHAR(32) NULL, updated_at DATETIME NULL,
            UNIQUE KEY uq_key (setting_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $db->table('game_tips')->insertBatch([
            ['title_en' => 'IslandHeart', 'content' => SeedIslandHeartTip::CONTENT],
            ['title_en' => 'Other', 'content' => IslandHeartThreeSpawnsTexts::TIP_OLD],
        ]);
        $db->table('game_settings')->insert([
            'setting_key'       => IslandHeartThreeSpawnsTexts::SETTING_KEY,
            'value_int'         => 3,
            'rationale_text'    => IslandHeartThreeSpawnsTexts::OLD_TEXTS['rationale_text'],
            'above_effect_text' => IslandHeartThreeSpawnsTexts::OLD_TEXTS['above_effect_text'],
            'recommended_max'   => '1',
        ]);
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        parent::tearDown();
    }

    public function testUpTwiceDropsTheOnlyOneHeartWordingAndDownRestores(): void
    {
        $db = Database::connect('tests');
        $m  = new IslandHeartThreeSpawnsTexts(Database::forge('tests'));
        $m->up();
        $m->up();

        $tip = (string) $db->table('game_tips')->where('title_en', 'IslandHeart')->get()->getRow()->content;
        $this->assertStringNotContainsString('единственн', $tip, 'совет не говорит «единственное Сердце»');
        $this->assertStringContainsString('редкая находка', $tip);
        $this->assertSame(1, substr_count($tip, 'редкая находка'), 'повтор up() не дублирует фразу');
        $other = (string) $db->table('game_tips')->where('title_en', 'Other')->get()->getRow()->content;
        $this->assertSame(IslandHeartThreeSpawnsTexts::TIP_OLD, $other, 'чужой совет не тронут');

        $row = $db->table('game_settings')->where('setting_key', IslandHeartThreeSpawnsTexts::SETTING_KEY)->get()->getRowArray();
        $this->assertIsArray($row);
        $this->assertSame(IslandHeartThreeSpawnsTexts::NEW_TEXTS['rationale_text'], $row['rationale_text']);
        $this->assertStringNotContainsString('одно Сердце на мир', (string) $row['rationale_text']);
        $this->assertSame('3', $row['recommended_max']);
        $this->assertSame('3', (string) $row['value_int'], 'значение настройки не трогается');

        $m->down();
        $tip = (string) $db->table('game_tips')->where('title_en', 'IslandHeart')->get()->getRow()->content;
        $this->assertSame(SeedIslandHeartTip::CONTENT, $tip);
        $row = $db->table('game_settings')->where('setting_key', IslandHeartThreeSpawnsTexts::SETTING_KEY)->get()->getRowArray();
        $this->assertIsArray($row);
        $this->assertSame('1', $row['recommended_max']);
        $this->assertSame(IslandHeartThreeSpawnsTexts::OLD_TEXTS['rationale_text'], $row['rationale_text']);
        $this->assertSame(IslandHeartThreeSpawnsTexts::OLD_TEXTS['above_effect_text'], $row['above_effect_text']);
    }

    private function dropTables(): void
    {
        $db = Database::connect('tests');
        foreach (['game_tips', 'game_settings'] as $t) {
            $db->query('DROP TABLE IF EXISTS ' . $db->prefixTable($t));
        }
    }
}
