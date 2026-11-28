<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Services\GameSettings\GameSettingsService;
use App\Services\Player\Gather\GatherFormulaService;
use App\TaskHandlers\GatherTaskHandler;
use CodeIgniter\Database\Migration;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

/**
 * relic-option-a-1128 S1 (asks 2, 3) — рычаг `gather.relic_yield_multiplier` в добыче персонажа.
 *
 * Точка — последний дробный шаг `GatherTaskHandler::calculateFoundResources()` перед округлением: тот же расчёт
 * идёт в обычное завершение и в прерванную добычу (`GatherFloorInterrupt` берёт `rollLoot`). Сравниваются два
 * прогона с одним `mt_srand`: разброс ±20 % у каждого ресурса тот же, поэтому видна только разница от ключа.
 *
 * Ресурсы без инструмента (`ToolManager` их не знает) и без событий — расчёт не ходит в БД, кроме `game_settings`.
 * Здоровье и усталость 50 — множитель 1.0.
 *
 * @internal
 */
final class GatherRelicYieldTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;

    private const COMMON_ID = 5;
    private const RELIC_ID  = 69;

    protected function setUp(): void
    {
        parent::setUp();
        $db = Database::connect('tests');
        $db->query('DROP TABLE IF EXISTS game_settings');
        $db->query('CREATE TABLE game_settings (
            id INT AUTO_INCREMENT PRIMARY KEY, setting_key VARCHAR(191) NOT NULL, category VARCHAR(64) NULL,
            value_type VARCHAR(16) NULL, value_int INT NULL, value_float DECIMAL(15,5) NULL, value_bool TINYINT NULL,
            value_string TEXT NULL, hard_min VARCHAR(32) NULL, hard_max VARCHAR(32) NULL)');
        service('cache')->clean();
    }

    protected function tearDown(): void
    {
        Database::connect('tests')->query('DROP TABLE IF EXISTS game_settings');
        service('cache')->clean();
        parent::tearDown();
    }

    public function testRelicKeyAtHalfHalvesCharacterRelicsOnly(): void
    {
        foreach ([11, 2026, 424242] as $seed) {
            $base = $this->gatherWithRelicKey(null, $seed);
            $half = $this->gatherWithRelicKey(0.5, $seed);

            $this->assertGreaterThan(50, $base[self::RELIC_ID] ?? 0, 'предусловие: 10 часов дают десятки реликвий');
            $this->assertSame($base[self::COMMON_ID], $half[self::COMMON_ID], 'relic key changed a non-relic resource');
            // round(x) против вероятностного округления x/2: расхождение меньше 1.25.
            $this->assertEqualsWithDelta($base[self::RELIC_ID] / 2, $half[self::RELIC_ID] ?? 0, 1.25, 'character relics at 0.5 are not halved');
        }
    }

    public function testRelicKeyAtOneKeepsCharacterYieldAsToday(): void
    {
        foreach ([11, 2026] as $seed) {
            $this->assertSame($this->gatherWithRelicKey(null, $seed), $this->gatherWithRelicKey(1.0, $seed));
        }
    }

    public function testRelicKeyAtZeroStopsCharacterRelics(): void
    {
        $found = $this->gatherWithRelicKey(0.0, 11);
        $this->assertArrayNotHasKey(self::RELIC_ID, $found, 'relic gathered with the key at 0');
        $this->assertGreaterThan(0, $found[self::COMMON_ID] ?? 0);
    }

    /**
     * Ask 1: посев на настоящей схеме `game_settings` — дефолт посева равен дефолту кода (1.0), повторный `up()` не
     * дублирует строку, жёсткие границы 0.0–2.0 держит `set()`, сброс возвращает 1.0.
     */
    public function testSeedMatchesCodeDefaultAndHoldsBoundsAndReset(): void
    {
        $db = Database::connect('tests');
        $db->query('DROP TABLE IF EXISTS game_settings');
        $this->migration('2026-05-19-100000_CreateGameSettingsTable')->up();
        $seed = $this->migration('2027-01-04-100000_SeedRelicYieldMultiplier');
        $seed->up();
        $seed->up();
        service('cache')->clean();

        $rows = $db->table('game_settings')->where('setting_key', GatherFormulaService::RELIC_YIELD_KEY)->get()->getResultArray();
        $this->assertCount(1, $rows, 'seed is not idempotent');
        $this->assertSame('resources', $rows[0]['category']);
        $this->assertSame('float', $rows[0]['value_type']);
        $this->assertSame(1.0, (float) $rows[0]['value_float']);
        $this->assertSame(['0.1', '1.0', '0.0', '2.0'], [$rows[0]['recommended_min'], $rows[0]['recommended_max'], $rows[0]['hard_min'], $rows[0]['hard_max']]);
        foreach (['rationale_text', 'effect_text', 'above_effect_text', 'below_effect_text'] as $text) {
            $this->assertNotSame('', trim((string) $rows[0][$text]), "{$text} is empty");
        }

        $settings = new GameSettingsService();
        $formula  = new GatherFormulaService($settings);
        $this->assertSame(1.0, $formula->relicYieldMultiplier(69), 'seeded default differs from code default');

        $this->assertFalse($settings->set(GatherFormulaService::RELIC_YIELD_KEY, 2.5), 'hard max 2.0 not enforced');
        $this->assertFalse($settings->set(GatherFormulaService::RELIC_YIELD_KEY, -0.1), 'hard min 0.0 not enforced');
        $this->assertTrue($settings->set(GatherFormulaService::RELIC_YIELD_KEY, 0.25));
        $this->assertSame(0.25, $formula->relicYieldMultiplier(70));
        $this->assertTrue($settings->reset(GatherFormulaService::RELIC_YIELD_KEY));
        $this->assertSame(1.0, $formula->relicYieldMultiplier(71), 'reset does not return to 1.0');

        $seed->down();
        $this->assertSame(0, $db->table('game_settings')->where('setting_key', GatherFormulaService::RELIC_YIELD_KEY)->countAllResults());
    }

    private function migration(string $file): Migration
    {
        require_once APPPATH . 'Database/Migrations/' . $file . '.php';
        $class = 'App\\Database\\Migrations\\' . substr($file, 18);
        $m = new $class(Database::forge('tests'));
        $this->assertInstanceOf(Migration::class, $m);

        return $m;
    }

    /** @return array<int,int> resource_id => amount */
    private function gatherWithRelicKey(?float $value, int $seed): array
    {
        $db = Database::connect('tests');
        $db->table('game_settings')->truncate();
        if ($value !== null) {
            $db->table('game_settings')->insert([
                'setting_key' => 'gather.relic_yield_multiplier', 'category' => 'resources', 'value_type' => 'float',
                'value_float' => $value, 'hard_min' => '0.0', 'hard_max' => '2.0',
            ]);
        }
        service('cache')->clean();

        mt_srand($seed);
        $found = (new RelicYieldGatherProbe())->found([
            ['id' => self::COMMON_ID, 'name' => 'Тестовый щебень', 'rarity' => 10, 'type' => 'mineral'],
            ['id' => self::RELIC_ID, 'name' => 'Тестовая реликвия', 'rarity' => 1, 'type' => 'mineral'],
        ], 600);

        $out = [];
        foreach ($found as $row) {
            $out[(int) $row['resource_id']] = (int) $row['amount'];
        }

        return $out;
    }
}

/** Открывает расчёт добычи без записи и сообщений. */
final class RelicYieldGatherProbe extends GatherTaskHandler
{
    /**
     * @param list<array<string,mixed>> $resources
     * @return list<array<string,mixed>>
     */
    public function found(array $resources, int $minutes): array
    {
        return $this->calculateFoundResources(
            resources: $resources,
            spentMinutes: $minutes,
            character: ['id' => 1, 'level' => 100, 'health' => 50, 'tired' => 50],
            task: [],
            loadedEvents: []
        );
    }
}
