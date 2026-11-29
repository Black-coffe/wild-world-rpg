<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Migrations\IslandHeartRewardsAndTexts;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

/**
 * d3-on-islandheart-1128 S3 (asks 1, 4) — цепочка «Сердце острова» платит 22 500 (решение владельца 2026-11-28:
 * 2 500 за находку, 4 000 на 25 уровне, 6 000 на 28, 10 000 за выбранный финал), а тексты настройки
 * `world.strategic.islandheart.max_spawns` говорят то, что делает код: обыскать можно с 20 уровня (ниже — замок),
 * обысканное Сердце возвращается через 48 ч, обещания «+500» больше нет.
 *
 * Строки как в сидах W13 (`2026-06-04-160000`, `2026-06-04-170000`). Ожидаемые значения — литералы теста.
 * up() дважды: награды и тексты новые, значение настройки не тронуто (флип — отдельный шаг), чужие строки не
 * тронуты, повтор ничего не меняет. Награду, которую админ уже поменял, миграция не перезаписывает. down()
 * возвращает прежние награды и тексты.
 *
 * @internal
 */
final class IslandHeartRewardsAndTextsMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;

    private const KEY = 'world.strategic.islandheart.max_spawns';

    /** title_en → [старая награда, новая награда]. */
    private const REWARDS = [
        'StrategicCaptureIslandHeart' => [5000, 2500],
        'IslandHeartAwakening'        => [8000, 4000],
        'IslandHeartRevelation'       => [12000, 6000],
        'IslandFateBeacon'            => [20000, 10000],
        'IslandFateSanctuary'         => [20000, 10000],
        'IslandFateUnity'             => [20000, 10000],
    ];

    private const OLD_RATIONALE = 'Сколько «Сердец острова» (faction-agnostic ландмарк-капстон главы 1, ADR-067 W13) одновременно на карте. Default 0 = DORMANT: объект не спавнится, островная story-arc не запускается. Активация в конце ROADMAP (флип на 1-3) вместе с branching killswitch и консолидированным анонсом.';

    private const OLD_EFFECT = 'WorldObjectGeneratorHandler докидывает IslandHeart до этого числа в biome_world_object_map (биом 8, Вулканические). Discovery → +500 + лут + авто-завершение StrategicCaptureIslandHeart → advanceChain → арка (Пробуждение → Откровение → ветвящийся финал «судьба острова»).';

    private const OLD_ABOVE = 'При 5+ «Сердце острова» теряет уникальность капстона (должно быть редким, почти-единственным финальным открытием главы).';

    private const OLD_BELOW = 'При 0 (текущий default) — dormant: капстон выключен до активации. После активации 1-2 достаточно (rare endgame-открытие на 1000×1000).';

    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'Database/Migrations/2027-01-08-100000_IslandHeartRewardsAndTexts.php';
        $db = Database::connect('tests');
        $this->dropTables();
        $db->query('
            CREATE TABLE quests (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title_ru VARCHAR(255) NULL, title_en VARCHAR(255) NULL,
                status VARCHAR(32) NULL, min_level INT NULL,
                reward INT NULL, reward_type VARCHAR(64) NULL,
                prerequisite_quest VARCHAR(255) NULL, branch_group VARCHAR(64) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');
        $db->query('
            CREATE TABLE game_settings (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                setting_key VARCHAR(191) NOT NULL, category VARCHAR(32) NULL, value_type VARCHAR(16) NULL,
                value_int INT NULL, default_value_text VARCHAR(255) NULL,
                rationale_text TEXT NULL, effect_text TEXT NULL, above_effect_text TEXT NULL, below_effect_text TEXT NULL,
                recommended_min VARCHAR(32) NULL, recommended_max VARCHAR(32) NULL,
                hard_min VARCHAR(32) NULL, hard_max VARCHAR(32) NULL,
                created_at DATETIME NULL, updated_at DATETIME NULL,
                UNIQUE KEY uq_key (setting_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');

        $rows = [];
        foreach (self::REWARDS as $titleEn => [$old, $new]) {
            $rows[] = ['title_ru' => $titleEn, 'title_en' => $titleEn, 'status' => 'active', 'min_level' => 20, 'reward' => $old, 'reward_type' => 'gold'];
        }
        // Чужой квест с той же суммой — не трогается.
        $rows[] = ['title_ru' => 'Бункер', 'title_en' => 'StrategicCaptureBunker', 'status' => 'active', 'min_level' => 1, 'reward' => 5000, 'reward_type' => 'gold'];
        $db->table('quests')->insertBatch($rows);

        $db->table('game_settings')->insertBatch([
            [
                'setting_key' => self::KEY, 'category' => 'world', 'value_type' => 'int', 'value_int' => 0,
                'default_value_text' => '0', 'rationale_text' => self::OLD_RATIONALE, 'effect_text' => self::OLD_EFFECT,
                'above_effect_text' => self::OLD_ABOVE, 'below_effect_text' => self::OLD_BELOW,
                'recommended_min' => '0', 'recommended_max' => '3', 'hard_min' => '0', 'hard_max' => '50',
            ],
            [
                'setting_key' => 'world.strategic.islandfarm.max_spawns', 'category' => 'world', 'value_type' => 'int', 'value_int' => 8,
                'default_value_text' => '8', 'rationale_text' => 'Фермеры → +500', 'effect_text' => 'Discovery: +500 Фермерам',
                'above_effect_text' => 'При 40+', 'below_effect_text' => 'При 0',
                'recommended_min' => '4', 'recommended_max' => '16', 'hard_min' => '0', 'hard_max' => '200',
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        parent::tearDown();
    }

    public function testUpTwicePaysTwentyTwoAndAHalfThousandAndWritesHonestTexts(): void
    {
        $forge  = Database::forge('tests');
        $before = $this->snapshot();

        (new IslandHeartRewardsAndTexts($forge))->up();
        $after = $this->snapshot();

        foreach (self::REWARDS as $titleEn => [, $new]) {
            $this->assertSame($new, $after['rewards'][$titleEn], "награда {$titleEn}");
        }
        $chain = $after['rewards']['StrategicCaptureIslandHeart'] + $after['rewards']['IslandHeartAwakening']
            + $after['rewards']['IslandHeartRevelation'] + $after['rewards']['IslandFateBeacon'];
        $this->assertSame(22500, $chain, 'цепочка с одним финалом платит 22 500');
        $this->assertSame(5000, $after['rewards']['StrategicCaptureBunker'], 'чужой квест не тронут');

        $heart = $after['settings'][self::KEY];
        $this->assertSame(0, $heart['value_int'], 'значение не тронуто: флип — отдельный шаг');
        $texts = $heart['rationale_text'] . ' ' . $heart['effect_text'] . ' ' . $heart['above_effect_text'] . ' ' . $heart['below_effect_text'];
        $this->assertStringNotContainsString('+500', $texts, 'обещания «+500» больше нет');
        $this->assertStringNotContainsString('1-3', $texts, 'нет старого «флип на 1-3»');
        $this->assertStringContainsString('с 20 уровня', $heart['effect_text'], 'порог поиска назван');
        $this->assertStringContainsString('(нужно: 20 уровень)', $heart['effect_text'], 'замок на кнопке назван');
        $this->assertStringContainsString('48 ч', $heart['effect_text'], 'возврат через 48 ч назван в эффекте');
        $this->assertStringContainsString('48 ч', $heart['rationale_text'], 'возврат через 48 ч назван в обосновании');
        $this->assertStringContainsString('22 500', $heart['effect_text'], 'сумма цепочки названа');
        $this->assertStringContainsString('очков фракции не даёт', $heart['effect_text'], 'находка без очков фракции');
        $this->assertSame('0', $heart['recommended_min']);
        $this->assertSame('1', $heart['recommended_max'], 'одно Сердце на мир');
        $this->assertSame($before['settings']['world.strategic.islandfarm.max_spawns'], $after['settings']['world.strategic.islandfarm.max_spawns'], 'чужая настройка не тронута');

        (new IslandHeartRewardsAndTexts($forge))->up();
        $this->assertSame($after, $this->snapshot(), 'повтор up() ничего не меняет');
    }

    public function testUpKeepsARewardTheAdminAlreadyChanged(): void
    {
        $db = Database::connect('tests');
        $db->table('quests')->where('title_en', 'IslandHeartAwakening')->update(['reward' => 7777]);

        (new IslandHeartRewardsAndTexts(Database::forge('tests')))->up();
        $after = $this->snapshot();

        $this->assertSame(7777, $after['rewards']['IslandHeartAwakening'], 'правка админа не перезаписана');
        $this->assertSame(2500, $after['rewards']['StrategicCaptureIslandHeart']);
    }

    public function testDownRestoresOldRewardsAndTexts(): void
    {
        $forge  = Database::forge('tests');
        $before = $this->snapshot();

        (new IslandHeartRewardsAndTexts($forge))->up();
        (new IslandHeartRewardsAndTexts($forge))->down();

        $this->assertSame($before, $this->snapshot(), 'down() возвращает прежние награды и тексты');
    }

    /**
     * @return array{rewards: array<string, int>, settings: array<string, array<string, mixed>>}
     */
    private function snapshot(): array
    {
        $db      = Database::connect('tests');
        $rewards = [];
        foreach ($db->table('quests')->select('title_en, reward')->orderBy('id')->get()->getResultArray() as $row) {
            $rewards[(string) $row['title_en']] = (int) $row['reward'];
        }
        $settings = [];
        $columns  = 'setting_key, value_int, rationale_text, effect_text, above_effect_text, below_effect_text, recommended_min, recommended_max, hard_min, hard_max';
        foreach ($db->table('game_settings')->select($columns)->orderBy('id')->get()->getResultArray() as $row) {
            $row['value_int']                         = (int) $row['value_int'];
            $settings[(string) $row['setting_key']] = $row;
        }

        return ['rewards' => $rewards, 'settings' => $settings];
    }

    private function dropTables(): void
    {
        $db = Database::connect('tests');
        foreach (['quests', 'game_settings'] as $t) {
            $db->query('DROP TABLE IF EXISTS ' . $db->prefixTable($t));
        }
    }
}
