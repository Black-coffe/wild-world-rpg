<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Migrations\DeleteW11DemoBranchQuests;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

/**
 * d3-on-branching-1128 S3 (ask 3) — демо-развилка W11 (`DemoScoutCrossroads` → `DemoPathSettlement` /
 * `DemoPathSalvage`) удаляется до включения `quests.branching_enabled`, чтобы ни один живой игрок её не увидел.
 *
 * Схема как на проде: `quest_steps.quest_id` и `quest_requirements.quest_id` → `quests.id` ON DELETE CASCADE.
 * up() дважды: демо-строк и их шагов/требований нет, чужой квест и его шаги не тронуты, повтор ничего не меняет.
 * down() возвращает три демо-квеста, повтор down() не дублирует их.
 *
 * @internal
 */
final class DeleteW11DemoBranchQuestsMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;

    private const DEMO = ['DemoScoutCrossroads', 'DemoPathSettlement', 'DemoPathSalvage'];

    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'Database/Migrations/2027-01-06-100000_DeleteW11DemoBranchQuests.php';
        $db = Database::connect('tests');
        $this->dropTables();
        $db->query('
            CREATE TABLE quests (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title_ru VARCHAR(255) NULL, title_en VARCHAR(255) NULL,
                description TEXT NULL, status VARCHAR(32) NULL, min_level INT NULL,
                reward INT NULL, reward_type VARCHAR(64) NULL,
                prerequisite_quest VARCHAR(255) NULL,
                objective_type VARCHAR(32) NULL, objective_target VARCHAR(100) NULL, objective_qty INT NULL,
                branch_group VARCHAR(64) NULL, branch_label VARCHAR(100) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');
        $db->query('
            CREATE TABLE quest_steps (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                quest_id INT UNSIGNED NOT NULL, character_id INT NOT NULL, step_order INT NOT NULL,
                description TEXT NULL, is_completed TINYINT DEFAULT 0,
                CONSTRAINT fk_t_qs_quest FOREIGN KEY (quest_id) REFERENCES quests (id) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');
        $db->query('
            CREATE TABLE quest_requirements (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                quest_id INT UNSIGNED NOT NULL, requirement VARCHAR(255) NULL,
                CONSTRAINT fk_t_qr_quest FOREIGN KEY (quest_id) REFERENCES quests (id) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');

        $db->table('quests')->insertBatch([
            ['title_ru' => 'Развилка разведчика', 'title_en' => 'DemoScoutCrossroads', 'status' => 'active', 'min_level' => 1, 'reward_type' => 'gold', 'reward' => 500, 'prerequisite_quest' => null, 'objective_type' => 'char_level', 'objective_qty' => 2, 'branch_group' => null, 'branch_label' => null],
            ['title_ru' => 'Путь помощи: поселение', 'title_en' => 'DemoPathSettlement', 'status' => 'active', 'min_level' => 1, 'reward_type' => 'gold', 'reward' => 1500, 'prerequisite_quest' => 'DemoScoutCrossroads', 'objective_type' => 'char_level', 'objective_qty' => 3, 'branch_group' => 'demo_crossroads', 'branch_label' => '🤝 Помочь поселению'],
            ['title_ru' => 'Путь добычи: припасы', 'title_en' => 'DemoPathSalvage', 'status' => 'active', 'min_level' => 1, 'reward_type' => 'gold', 'reward' => 1500, 'prerequisite_quest' => 'DemoScoutCrossroads', 'objective_type' => 'char_level', 'objective_qty' => 3, 'branch_group' => 'demo_crossroads', 'branch_label' => '🎒 Забрать припасы'],
            ['title_ru' => 'Урожай острова', 'title_en' => 'IslandFarmAbundance', 'status' => 'active', 'min_level' => 1, 'reward_type' => 'gold', 'reward' => 100, 'prerequisite_quest' => null, 'objective_type' => 'char_level', 'objective_qty' => 2, 'branch_group' => null, 'branch_label' => null],
        ]);
        $ids = [];
        foreach ($db->table('quests')->select('id, title_en')->get()->getResultArray() as $row) {
            $ids[(string) $row['title_en']] = (int) $row['id'];
        }
        $db->table('quest_steps')->insertBatch([
            ['quest_id' => $ids['DemoScoutCrossroads'], 'character_id' => 491, 'step_order' => 1, 'description' => 'демо', 'is_completed' => 1],
            ['quest_id' => $ids['DemoPathSalvage'], 'character_id' => 491, 'step_order' => 1, 'description' => 'демо', 'is_completed' => 0],
            ['quest_id' => $ids['IslandFarmAbundance'], 'character_id' => 491, 'step_order' => 1, 'description' => 'живой', 'is_completed' => 1],
        ]);
        $db->table('quest_requirements')->insertBatch([
            ['quest_id' => $ids['DemoPathSettlement'], 'requirement' => 'демо'],
            ['quest_id' => $ids['IslandFarmAbundance'], 'requirement' => 'живой'],
        ]);
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        parent::tearDown();
    }

    public function testUpTwiceRemovesDemoQuestsWithTheirStepsAndKeepsOthers(): void
    {
        $forge = Database::forge('tests');

        (new DeleteW11DemoBranchQuests($forge))->up();
        $afterFirst = $this->snapshot();

        $this->assertSame(['IslandFarmAbundance'], array_column($afterFirst['quests'], 'title_en'), 'демо-квестов больше нет, чужой квест на месте');
        $this->assertSame(['живой'], array_column($afterFirst['quest_steps'], 'description'), 'шаги демо-квестов ушли, чужой шаг на месте');
        $this->assertSame(['живой'], array_column($afterFirst['quest_requirements'], 'requirement'), 'требования демо-квестов ушли');

        (new DeleteW11DemoBranchQuests($forge))->up();
        $this->assertSame($afterFirst, $this->snapshot(), 'повтор up() ничего не меняет');
    }

    public function testDownReseedsTheThreeDemoQuestsOnce(): void
    {
        $forge = Database::forge('tests');
        $db    = Database::connect('tests');

        $db->table('quests')->whereIn('title_en', self::DEMO)->delete();
        (new DeleteW11DemoBranchQuests($forge))->down();
        (new DeleteW11DemoBranchQuests($forge))->down();

        $rows = $db->table('quests')->whereIn('title_en', self::DEMO)->orderBy('title_en')->get()->getResultArray();
        $this->assertSame(['DemoPathSalvage', 'DemoPathSettlement', 'DemoScoutCrossroads'], array_column($rows, 'title_en'), 'down() возвращает три демо-квеста без дублей');
        $byKey = array_column($rows, null, 'title_en');
        $this->assertSame('demo_crossroads', $byKey['DemoPathSalvage']['branch_group']);
        $this->assertSame('🎒 Забрать припасы', $byKey['DemoPathSalvage']['branch_label']);
        $this->assertSame('DemoScoutCrossroads', $byKey['DemoPathSettlement']['prerequisite_quest']);
        $this->assertNull($byKey['DemoScoutCrossroads']['branch_group']);
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        $db = Database::connect('tests');

        return [
            'quests'             => $db->table('quests')->orderBy('id')->get()->getResultArray(),
            'quest_steps'        => $db->table('quest_steps')->orderBy('id')->get()->getResultArray(),
            'quest_requirements' => $db->table('quest_requirements')->orderBy('id')->get()->getResultArray(),
        ];
    }

    private function dropTables(): void
    {
        $db = Database::connect('tests');
        foreach (['quest_requirements', 'quest_steps', 'quests'] as $t) {
            $db->query('DROP TABLE IF EXISTS ' . $db->prefixTable($t));
        }
    }
}
