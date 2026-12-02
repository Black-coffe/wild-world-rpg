<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Services\Player\PlayerDetectionService;
use App\Services\Player\RobotService;
use App\TaskHandlers\CompleteRobotExplorationHandler;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Forge;
use CodeIgniter\Database\Migration;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

/**
 * scout-map-reveal-1202 S1 — робот-исследователь раскрывает одно компактное пятно кольцами
 * от центра (клетка игрока без координат, заданная точка с координатами), пропускает уже
 * разведанное, считает только вставленные строки и останавливается на пределе дальности
 * `robots.exploration.max_radius` (GameSettings, ADR-024). Текст называет центр и честное число.
 *
 * Схема — исполнением настоящих миграций. Карта: сетка 35..65 × 35..65 вокруг игрока (50,50) и
 * дальний ряд y=50, x=900..999 (туда уходила старая «змейка»). map.id = cell_number.
 *
 * @internal
 */
final class RobotExplorationPatchTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;

    private const MIGRATIONS = [
        '2024-03-17-222643_CreateBiomesTable',
        '2024-03-18-105708_CreateMapTable',
        '2024-03-20-153728_CreateTelegramUsersTable',
        '2024-03-20-154155_CreateCharactersTable',
        '2024-04-09-132757_AddBiomeIdToCharacters',
        '2026-05-11-150000_AddLastRespawnAtToCharacters',
        '2024-03-24-212921_CreateExploredCellsTable',
        '2024-05-15-131853_CreateFactionsTable',
        '2024-05-23-090819_CreateBuildingsTable',
        '2024-05-27-105534_CreateCharacterBuildingsTable',
        '2026-05-19-100000_CreateGameSettingsTable',
        '2024-04-16-100640_CreateCraftedItemsTable',
        '2024-04-22-133908_CreateGameTipsTable',
        '2026-05-22-300000_TipsAExtendCategories',
    ];

    private const TABLES = [
        'biomes', 'map', 'telegram_users', 'characters', 'explored_cells', 'factions', 'buildings',
        'character_buildings', 'game_settings', 'crafted_items', 'game_tips',
    ];

    private const CHAT_ID = 777000222;

    private BaseConnection $conn;
    private int $tgUserId = 0;
    private int $charId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conn = Database::connect();
        $this->cleanCache();
        $this->dropTables();
        try {
            $forge = Database::forge();
            foreach (self::MIGRATIONS as $file) {
                $this->migration($file, $forge instanceof Forge ? $forge : null)->up();
            }
            $this->seed();
        } catch (\Throwable $e) {
            $this->dropTables();
            throw $e;
        }
        PatchSpyExploration::$texts = [];
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        $this->cleanCache();
        parent::tearDown();
    }

    private function migration(string $file, ?Forge $forge): Migration
    {
        require_once APPPATH . 'Database/Migrations/' . $file . '.php';
        $class = 'App\\Database\\Migrations\\' . substr($file, 18);
        $m = new $class($forge);
        $this->assertInstanceOf(Migration::class, $m);

        return $m;
    }

    private function dropTables(): void
    {
        $this->conn->query('SET FOREIGN_KEY_CHECKS = 0');
        foreach (array_reverse(self::TABLES) as $t) {
            $this->conn->query("DROP TABLE IF EXISTS `{$t}`");
        }
        $this->conn->query('SET FOREIGN_KEY_CHECKS = 1');
        $this->conn->resetDataCache();
    }

    private function cleanCache(): void
    {
        $c = cache();
        if (is_object($c) && method_exists($c, 'clean')) {
            $c->clean();
        }
    }

    private static function cell(int $x, int $y): int
    {
        return $y * 1000 + $x + 1;
    }

    private function seed(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->conn->table('biomes')->insert([
            'id' => 1, 'name' => 'Лес', 'danger_level' => 1, 'survival_difficulty' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $rows = [];
        for ($y = 35; $y <= 65; $y++) {
            for ($x = 35; $x <= 65; $x++) {
                $rows[] = ['id' => self::cell($x, $y), 'cell_number' => self::cell($x, $y), 'coordinate_x' => $x, 'coordinate_y' => $y, 'biome_id' => 1, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        for ($x = 900; $x <= 999; $x++) {
            $rows[] = ['id' => self::cell($x, 50), 'cell_number' => self::cell($x, 50), 'coordinate_x' => $x, 'coordinate_y' => 50, 'biome_id' => 1, 'created_at' => $now, 'updated_at' => $now];
        }
        $this->conn->table('map')->insertBatch($rows);

        $this->conn->table('telegram_users')->insert(['telegram_id' => self::CHAT_ID, 'username' => 'scout', 'created_at' => $now, 'updated_at' => $now]);
        $this->tgUserId = (int) $this->conn->insertID();
        $this->conn->table('characters')->insert([
            'telegram_user_id' => $this->tgUserId, 'name' => 'Scout', 'level' => 5, 'experience' => 1,
            'health' => 100, 'tired' => 100, 'strength' => 1, 'agility' => 1, 'intellect' => 1, 'gold' => 100,
            'cell_number' => self::cell(50, 50), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->charId = (int) $this->conn->insertID();
    }

    private function explore(int $x, int $y): void
    {
        $this->conn->table('explored_cells')->insert([
            'character_id' => $this->charId, 'telegram_user_id' => $this->tgUserId, 'map_cell_id' => self::cell($x, $y),
            'biome_id' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedMaxRadius(int $r): void
    {
        $this->conn->table('game_settings')->insert([
            'setting_key' => 'robots.exploration.max_radius', 'category' => 'resources', 'value_type' => 'int', 'value_int' => $r,
            'default_value_text' => '60', 'rationale_text' => 't', 'effect_text' => 't', 'above_effect_text' => 't', 'below_effect_text' => 't',
        ]);
        $this->cleanCache();
    }

    /** 1 час на L1 без мастерской → 50 клеток по плану (дефолт cells_base). */
    private function launch(?array $coords): void
    {
        $handler = new PatchSpyExploration(new RobotService());
        $prop = new \ReflectionProperty(CompleteRobotExplorationHandler::class, 'playerDetectionService');
        $prop->setValue($handler, new PatchStubDetector());
        $handler->handle([
            'id' => 1, 'character_id' => $this->charId, 'telegram_user_id' => $this->tgUserId,
            'start_time' => date('Y-m-d H:i:s', time() - 3600), 'end_time' => date('Y-m-d H:i:s'),
            'task_settings' => $coords === null ? null : json_encode(['coordinates' => $coords]),
        ]);
    }

    /**
     * scout-launch-centre-1202: задача с произвольным task_settings (1 час на L1 → 50 клеток по плану).
     *
     * @param array<string,mixed>|null $settings
     */
    private function launchWithSettings(?array $settings, int $hours = 1): void
    {
        $handler = new PatchSpyExploration(new RobotService());
        $prop = new \ReflectionProperty(CompleteRobotExplorationHandler::class, 'playerDetectionService');
        $prop->setValue($handler, new PatchStubDetector());
        $start = time() - $hours * 3600;
        $handler->handle([
            'id' => 1, 'character_id' => $this->charId, 'telegram_user_id' => $this->tgUserId,
            'start_time' => date('Y-m-d H:i:s', $start), 'end_time' => date('Y-m-d H:i:s', $start + $hours * 3600),
            'task_settings' => $settings === null ? null : json_encode($settings),
        ]);
    }

    /** Блок карты 185..215 × 185..215 вокруг (200,200) и перенос игрока туда (он ушёл в поход). */
    private function movePlayerFarAway(): void
    {
        $now  = date('Y-m-d H:i:s');
        $rows = [];
        for ($y = 185; $y <= 215; $y++) {
            for ($x = 185; $x <= 215; $x++) {
                $rows[] = ['id' => self::cell($x, $y), 'cell_number' => self::cell($x, $y), 'coordinate_x' => $x, 'coordinate_y' => $y, 'biome_id' => 1, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        $this->conn->table('map')->insertBatch($rows);
        $this->conn->table('characters')->where('id', $this->charId)->update(['cell_number' => self::cell(200, 200)]);
    }

    /** @return list<array{x:int,y:int}> клетки, раскрытые после $sinceId */
    private function newCells(int $sinceId): array
    {
        $rows = $this->conn->query(
            'SELECT m.coordinate_x AS x, m.coordinate_y AS y FROM explored_cells e JOIN map m ON m.cell_number = e.map_cell_id
             WHERE e.character_id = ? AND e.id > ?',
            [$this->charId, $sinceId]
        )->getResultArray();

        return array_map(static fn (array $r): array => ['x' => (int) $r['x'], 'y' => (int) $r['y']], $rows);
    }

    private function lastId(): int
    {
        $row = $this->conn->query('SELECT COALESCE(MAX(id), 0) AS m FROM explored_cells')->getRowArray();

        return (int) ($row['m'] ?? 0);
    }

    private function text(): string
    {
        $this->assertCount(1, PatchSpyExploration::$texts, 'one result message');

        return PatchSpyExploration::$texts[0];
    }

    public function testNoCoordinatesLaunchRevealsCompactPatchAroundPlayerAndCountsHonestly(): void
    {
        for ($y = 48; $y <= 52; $y++) {
            for ($x = 48; $x <= 52; $x++) {
                $this->explore($x, $y);
            }
        }
        $since = $this->lastId();
        $this->launch(null);
        $new = $this->newCells($since);

        foreach ($new as $c) {
            $this->assertLessThan(900, $c['x'], "no cell on the far row (x={$c['x']}, y={$c['y']})");
        }
        // Компактность: ни одна неразведанная клетка не ближе к центру, чем самая дальняя открытая.
        $opened = [];
        $maxD = 0;
        foreach ($new as $c) {
            $opened[$c['x'] . '_' . $c['y']] = true;
            $maxD = max($maxD, ($c['x'] - 50) ** 2 + ($c['y'] - 50) ** 2);
        }
        for ($y = 35; $y <= 65; $y++) {
            for ($x = 35; $x <= 65; $x++) {
                $inBlock = $x >= 48 && $x <= 52 && $y >= 48 && $y <= 52;
                if ($inBlock || isset($opened["{$x}_{$y}"])) {
                    continue;
                }
                $this->assertGreaterThanOrEqual($maxD, ($x - 50) ** 2 + ($y - 50) ** 2, "unexplored ({$x},{$y}) is closer than the patch edge");
            }
        }
        $this->assertCount(50, $new, 'planned 50, ground is free → 50 new cells');
        $text = $this->text();
        $this->assertStringContainsString('Новых клеток на карте: *50*', $text);
        $this->assertStringContainsString('X=50, Y=50', $text, 'names the centre');
        $this->assertStringNotContainsString('уже разведано', $text);
        $this->assertStringContainsString(' - *Лес*', $text, 'biome names resolved');
    }

    public function testCoordinatesLaunchOverExploredGroundOpensNothingAndSaysSo(): void
    {
        $this->seedMaxRadius(3);
        for ($y = 35; $y <= 45; $y++) {
            for ($x = 35; $x <= 45; $x++) {
                $this->explore($x, $y);
            }
        }
        $since = $this->lastId();
        $this->launch(['x' => 40, 'y' => 40]);

        $this->assertSame([], $this->newCells($since), 'nothing new within the cap');
        $text = $this->text();
        $this->assertStringContainsString('Новых клеток на карте: *0*', $text);
        $this->assertStringContainsString('уже разведано', $text);
        $this->assertStringContainsString('другим координатам', $text);
        $this->assertStringContainsString('X=40, Y=40', $text, 'names the centre');
    }

    public function testRadiusCapBoundsThePatch(): void
    {
        $this->seedMaxRadius(2);
        $since = $this->lastId();
        $this->launch(null);
        $new = $this->newCells($since);

        foreach ($new as $c) {
            $this->assertLessThanOrEqual(4, ($c['x'] - 50) ** 2 + ($c['y'] - 50) ** 2, "({$c['x']},{$c['y']}) outside radius 2");
        }
        $this->assertCount(13, $new, 'disk of radius 2 holds 13 cells');
        $text = $this->text();
        $this->assertStringContainsString('Новых клеток на карте: *13*', $text);
        $this->assertStringContainsString('уже разведано', $text);
    }

    /** scout-launch-centre-1202 ask 1: центр — клетка запуска, даже если игрок с тех пор ушёл далеко. */
    public function testLaunchCellCentresThePatchEvenAfterThePlayerMoved(): void
    {
        $this->movePlayerFarAway();
        $since = $this->lastId();
        $this->launchWithSettings(['crafted_item_id' => 0, 'launch_cell' => self::cell(50, 50), 'launch_x' => 50, 'launch_y' => 50]);
        $new = $this->newCells($since);

        $this->assertCount(50, $new, 'planned 50 around the launch point');
        $radius = (new RobotService())->explorationMaxRadius();
        foreach ($new as $c) {
            $this->assertLessThanOrEqual($radius ** 2, ($c['x'] - 50) ** 2 + ($c['y'] - 50) ** 2, "({$c['x']},{$c['y']}) outside the radius of the launch point");
            $this->assertLessThan(100, $c['x'], "({$c['x']},{$c['y']}) opened near where the player stands now");
        }
        $text = $this->text();
        $this->assertStringContainsString('X=50, Y=50', $text, 'names the launch point');
        $this->assertStringContainsString('точки запуска', $text);
        $this->assertStringNotContainsString('вокруг тебя', $text);
    }

    /** ask 2: задача до изменения (без launch_cell) — центр по-прежнему текущая клетка игрока. */
    public function testOldTaskWithoutLaunchCellCentresOnTheCurrentCell(): void
    {
        $this->movePlayerFarAway();
        $since = $this->lastId();
        $this->launchWithSettings(['crafted_item_id' => 0]);
        $new = $this->newCells($since);

        $this->assertCount(50, $new);
        foreach ($new as $c) {
            $this->assertGreaterThanOrEqual(185, $c['x'], "({$c['x']},{$c['y']}) not around the current cell");
        }
        $this->assertStringContainsString('X=200, Y=200', $this->text());
    }

    /** Сохранённая клетка больше не находится на карте — откат к текущей клетке, без падения. */
    public function testUnresolvableLaunchCellFallsBackToTheCurrentCell(): void
    {
        $this->movePlayerFarAway();
        $since = $this->lastId();
        $this->launchWithSettings(['launch_cell' => 987654321, 'launch_x' => 5, 'launch_y' => 5]);
        $new = $this->newCells($since);

        $this->assertCount(50, $new);
        foreach ($new as $c) {
            $this->assertGreaterThanOrEqual(185, $c['x']);
        }
        $this->assertStringContainsString('X=200, Y=200', $this->text());
    }

    /**
     * robot-range-cost-1202 asks 4, 5: доля плана, сохранённая при запуске по дальним координатам,
     * режет число клеток на завершении (2 ч × 50 = 100 по плану, доля 0.5 → 50), а итог говорит,
     * сколько съела дорога.
     */
    public function testStoredRangeShareCutsThePlanAndTheResultSaysHowMuchTheRoadAte(): void
    {
        $since = $this->lastId();
        $this->launchWithSettings(['coordinates' => ['x' => 50, 'y' => 50], 'crafted_item_id' => 0, 'range_distance' => 80, 'range_share' => 0.5], 2);

        $this->assertCount(50, $this->newCells($since), 'planned 100, the road ate half → 50 on clean ground');
        $text = $this->text();
        $this->assertStringContainsString('Новых клеток на карте: *50*', $text);
        $this->assertStringContainsString('съела *50%*', $text, 'says how much the road ate');
        $this->assertStringContainsString('*80*', $text, 'names the distance');
        $this->assertStringContainsString('*100*', $text, 'names the full plan');
        $this->assertStringNotContainsString('уже разведано', $text, 'the cut is the road, not explored ground');
    }

    /** ask 4: задача без сохранённой доли (в полёте до выкатки, запуск «вокруг») — полный план, без строки о дороге. */
    public function testTaskWithoutRangeShareOpensTheFullPlan(): void
    {
        $since = $this->lastId();
        $this->launchWithSettings(['coordinates' => ['x' => 50, 'y' => 50], 'crafted_item_id' => 0], 2);

        $this->assertCount(100, $this->newCells($since));
        $text = $this->text();
        $this->assertStringContainsString('Новых клеток на карте: *100*', $text);
        $this->assertStringNotContainsString('Дорога', $text);
    }

    /**
     * robot-range-cost-1202 ask 10: итог делит срок на дорогу и место — на месте H × share, в пути остальное
     * (2 ч, доля 0.55 → на месте 1,1 ч, в пути 0,9 ч); клеток — пропорционально часам на месте (100 × 0.55 = 55).
     */
    public function testResultSplitsTheRunIntoRoadAndOnSiteHours(): void
    {
        $since = $this->lastId();
        $this->launchWithSettings(['coordinates' => ['x' => 50, 'y' => 50], 'range_distance' => 80, 'range_share' => 0.55], 2);

        $this->assertCount(55, $this->newCells($since));
        $text = $this->text();
        $this->assertStringContainsString('в пути *0,9 ч*', $text);
        $this->assertStringContainsString('на месте *1,1 ч*', $text);
        $this->assertSame(0, substr_count($text, '*') % 2, "Markdown: чётное число «*».\n{$text}");
    }

    /** ask 10: запуск в пределах дальности не открывает 0 клеток из-за округления — минимум 1, когда план ≥ 1. */
    public function testTinyShareStillOpensAtLeastOneCell(): void
    {
        $since = $this->lastId();
        $this->launchWithSettings(['coordinates' => ['x' => 50, 'y' => 50], 'range_distance' => 150, 'range_share' => 0.001], 1);

        $this->assertCount(1, $this->newCells($since), 'план 50 × 0.001 = 0.05 → не 0, а 1');
        $this->assertStringContainsString('Новых клеток на карте: *1*', $this->text());
    }

    /** Доля вне [0,1] или не число — не раздувает план: 1.7 → 1, мусор → 1. */
    public function testMalformedRangeShareNeverInflatesThePlan(): void
    {
        $since = $this->lastId();
        $this->launchWithSettings(['coordinates' => ['x' => 50, 'y' => 50], 'range_share' => 1.7], 2);
        $this->assertCount(100, $this->newCells($since));
        $this->assertStringNotContainsString('Дорога', $this->text());

        PatchSpyExploration::$texts = [];
        $since = $this->lastId();
        $this->launchWithSettings(['coordinates' => ['x' => 40, 'y' => 60], 'range_share' => 'abc'], 1);
        $this->assertCount(50, $this->newCells($since));
    }

    /** ask 4: совет на проде обновляется миграцией по title_en; повторный прогон — одна строка с новым текстом. */
    public function testTipUpdateMigrationRewritesTheSeededTipOnceAndIsIdempotent(): void
    {
        $this->migration('2026-12-02-100100_SeedRobotExplorerPatchTip', null)->up();
        $m = $this->migration('2026-12-02-110000_UpdateRobotExplorerPatchTipLaunchPoint', null);
        $m->up();
        $m->up();

        $rows = $this->conn->table('game_tips')->where('title_en', 'RobotExplorerPatch')->get()->getResultArray();
        $this->assertCount(1, $rows, 'no duplicate tip');
        $this->assertSame(\App\Database\Migrations\UpdateRobotExplorerPatchTipLaunchPoint::CONTENT, $rows[0]['content']);
        $this->assertStringContainsString('точки запуска', (string) $rows[0]['content']);
    }

    /** ask 4: на базе без старого сида миграция вставляет совет один раз. */
    public function testTipUpdateMigrationInsertsWhenTheTipIsMissing(): void
    {
        $m = $this->migration('2026-12-02-110000_UpdateRobotExplorerPatchTipLaunchPoint', null);
        $m->up();
        $m->up();

        $rows = $this->conn->table('game_tips')->where('title_en', 'RobotExplorerPatch')->get()->getResultArray();
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('точки запуска', (string) $rows[0]['content']);
    }

    /** robot-range-cost-1202 ask 8: совет о дальности сеется один раз, рядом с советом о пятне, и снимается down(). */
    public function testRangeTipSeedIsIdempotent(): void
    {
        $this->migration('2026-12-02-100100_SeedRobotExplorerPatchTip', null)->up();
        $m = $this->migration('2026-12-02-120100_SeedRobotRangeTip', null);
        $m->up();
        $m->up();

        $rows = $this->conn->table('game_tips')->where('title_en', 'RobotRangeCost')->get()->getResultArray();
        $this->assertCount(1, $rows, 'no duplicate tip');
        $this->assertSame(\App\Database\Migrations\SeedRobotRangeTip::CONTENT, $rows[0]['content']);
        $this->assertSame('фракции', $rows[0]['tip_type']);
        $this->assertSame(1, $this->conn->table('game_tips')->where('title_en', 'RobotExplorerPatch')->countAllResults(), 'patch tip untouched');

        $m->down();
        $this->assertSame(0, $this->conn->table('game_tips')->where('title_en', 'RobotRangeCost')->countAllResults());
        $this->assertSame(1, $this->conn->table('game_tips')->where('title_en', 'RobotExplorerPatch')->countAllResults());
    }

    public function testMaxRadiusDefaultsToSeventy(): void
    {
        $this->assertSame(70, (new RobotService())->explorationMaxRadius());
        $this->seedMaxRadius(25);
        $this->assertSame(25, (new RobotService())->explorationMaxRadius());
    }

    /**
     * Review round 1: самый длинный запуск на дефолтах — мастерская L10 (6 ч × 10 = 60 ч),
     * T2 Разведчик (×1.6): 60 × (50 + 9 × 10) × 1.6 = 13 440 клеток. Дефолтный радиус должен
     * вмещать его на неразведанной земле целиком (круг радиуса 60 — лишь ~11 300 клеток).
     */
    public function testDefaultRadiusHoldsTheLongestRunOnUnexploredGround(): void
    {
        $now  = date('Y-m-d H:i:s');
        $rows = [];
        for ($y = 225; $y <= 375; $y++) {
            for ($x = 225; $x <= 375; $x++) {
                $rows[] = ['id' => self::cell($x, $y), 'cell_number' => self::cell($x, $y), 'coordinate_x' => $x, 'coordinate_y' => $y, 'biome_id' => 1, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        foreach (array_chunk($rows, 2000) as $chunk) {
            $this->conn->table('map')->insertBatch($chunk);
        }
        $this->conn->table('buildings')->insert([
            'name_ru' => 'Мастерская робототехники', 'name_en' => 'RoboticsWorkshop', 'building_type' => 'engineering',
            'hp' => 100, 'construction_time' => 1, 'tax' => 0, 'usage' => 'personal', 'required_resources' => '{}',
        ]);
        $buildingId = (int) $this->conn->insertID();
        $this->conn->table('character_buildings')->insert([
            'character_id' => $this->charId, 'building_id' => $buildingId, 'map_cell_id' => self::cell(50, 50),
            'character_level_during_construction' => 5, 'hp' => 100, 'level' => 10, 'built_at' => $now,
            'building_type' => 'engineering', 'tax' => 0, 'usage' => 'personal', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->conn->table('crafted_items')->insert(['name_rus' => 'Робот-разведчик', 'name_eng' => 'RobotScout']);
        $robotId = (int) $this->conn->insertID();

        $since   = $this->lastId();
        $handler = new PatchSpyExploration(new RobotService());
        $prop    = new \ReflectionProperty(CompleteRobotExplorationHandler::class, 'playerDetectionService');
        $prop->setValue($handler, new PatchStubDetector());
        $start = time() - 60 * 3600;
        $handler->handle([
            'id' => 1, 'character_id' => $this->charId, 'telegram_user_id' => $this->tgUserId,
            'start_time' => date('Y-m-d H:i:s', $start), 'end_time' => date('Y-m-d H:i:s', $start + 60 * 3600),
            'task_settings' => json_encode(['coordinates' => ['x' => 300, 'y' => 300], 'crafted_item_id' => $robotId]),
        ]);

        $this->assertCount(13440, $this->newCells($since), 'planned 13 440, all opened within the default radius');
        $text = $this->text();
        $this->assertStringContainsString('Новых клеток на карте: *13440*', $text);
        $this->assertStringNotContainsString('уже разведано', $text);
    }

    /** Review round 1: префиксы трёх миграций спеки не совпадают ни с одной другой миграцией. */
    public function testSpecMigrationPrefixesAreUnique(): void
    {
        $files    = array_map('basename', glob(APPPATH . 'Database/Migrations/*.php') ?: []);
        $prefixes = array_count_values(array_map(static fn (string $f): string => explode('_', $f, 2)[0], $files));
        foreach (['SeedRobotExplorationMaxRadius', 'SeedRobotExplorerPatchTip', 'SeedExploredMapWindowSize', 'UpdateRobotExplorerPatchTipLaunchPoint', 'SeedRobotRangeTip'] as $class) {
            $mine = array_values(array_filter($files, static fn (string $f): bool => str_ends_with($f, '_' . $class . '.php')));
            $this->assertCount(1, $mine, $class);
            $prefix = explode('_', $mine[0], 2)[0];
            $this->assertSame(1, $prefixes[$prefix], "{$class}: prefix {$prefix} is shared with another migration");
        }
    }

    public function testSeedMigrationMatchesCodeDefaultAndIsIdempotent(): void
    {
        $file = array_values(array_filter(
            array_map('basename', glob(APPPATH . 'Database/Migrations/*_SeedRobotExplorationMaxRadius.php') ?: []),
        ));
        $this->assertCount(1, $file);
        $m = $this->migration(substr($file[0], 0, -4), null);
        $m->up();
        $m->up();
        $rows = $this->conn->table('game_settings')->where('setting_key', 'robots.exploration.max_radius')->get()->getResultArray();
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame(70, (int) $row['value_int']);
        $this->assertSame('70', $row['default_value_text']);
        foreach (['rationale_text', 'effect_text', 'above_effect_text', 'below_effect_text'] as $f) {
            $this->assertNotSame('', trim((string) $row[$f]), $f);
        }
        // hard_max 150: квадрат выборки (2R+1)² ≤ 301² ≈ 90 тыс. строк — в памяти PHP безопасно.
        $this->assertSame(['40', '100', '10', '150'], [$row['recommended_min'], $row['recommended_max'], $row['hard_min'], $row['hard_max']]);
        $this->cleanCache();
        $this->assertSame(70, (new RobotService())->explorationMaxRadius());
    }
}

final class PatchSpyExploration extends CompleteRobotExplorationHandler
{
    /** @var list<string> */
    public static array $texts = [];

    protected function safeSendMessage($chatId, string $text, array $extra = []): void
    {
        self::$texts[] = $text;
    }
}

final class PatchStubDetector extends PlayerDetectionService
{
    public function detectNearbyPlayers(int $characterId): bool
    {
        return false;
    }
}
