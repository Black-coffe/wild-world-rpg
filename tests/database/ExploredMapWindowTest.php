<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Controllers\Telegram\Commands\Actions\ExploredMapAction;
use App\Services\World\ExploredMapService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Forge;
use CodeIgniter\Database\Migration;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

/**
 * scout-map-reveal-1202 S3 — картинка «🔍 Что я открыл» рисует квадратное окно вокруг игрока
 * (сторона — `explored_map.window_size`, GameSettings, ADR-024), зажатое в края мира. Старые
 * «змейки» робота (линия в 1 клетку на сотни клеток) больше не сплющивают картинку: данные не
 * трогаются, рисуется только район. Caption говорит, что показан район вокруг игрока, и даёт
 * число ВСЕХ разведанных клеток, а не только попавших в окно.
 *
 * Схема — исполнением настоящих миграций. Игрок в (100,100): блок 95..105 вокруг и линия y=100
 * от x=106 до x=999 (след старой «змейки»). map.id = cell_number.
 *
 * @internal
 */
final class ExploredMapWindowTest extends CIUnitTestCase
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
        '2026-05-19-100000_CreateGameSettingsTable',
        '2026-12-02-100200_SeedExploredMapWindowSize',
    ];

    private const TABLES = ['biomes', 'map', 'telegram_users', 'characters', 'explored_cells', 'game_settings'];

    private BaseConnection $conn;
    private int $tgUserId = 0;
    private int $charId = 0;
    private int $explored = 0;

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
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        $this->cleanCache();
        @unlink(WRITEPATH . 'tmp_map/explored_' . $this->charId . '.png');
        parent::tearDown();
    }

    private function migration(string $file, ?Forge $forge): Migration
    {
        $path = APPPATH . 'Database/Migrations/' . $file . '.php';
        $this->assertFileExists($path, "migration {$file} is missing");
        require_once $path;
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

        $coords = [];
        for ($y = 95; $y <= 105; $y++) {
            for ($x = 95; $x <= 105; $x++) {
                $coords[] = [$x, $y];
            }
        }
        for ($x = 106; $x <= 999; $x++) {
            $coords[] = [$x, 100];
        }
        $map = [];
        foreach ($coords as [$x, $y]) {
            $map[] = ['id' => self::cell($x, $y), 'cell_number' => self::cell($x, $y), 'coordinate_x' => $x, 'coordinate_y' => $y, 'biome_id' => 1, 'created_at' => $now, 'updated_at' => $now];
        }
        $this->conn->table('map')->insertBatch($map);

        $this->conn->table('telegram_users')->insert(['telegram_id' => 777000333, 'username' => 'mapper', 'created_at' => $now, 'updated_at' => $now]);
        $this->tgUserId = (int) $this->conn->insertID();
        $this->conn->table('characters')->insert([
            'telegram_user_id' => $this->tgUserId, 'name' => 'Mapper', 'level' => 5, 'experience' => 1,
            'health' => 100, 'tired' => 100, 'strength' => 1, 'agility' => 1, 'intellect' => 1, 'gold' => 100,
            'cell_number' => self::cell(100, 100), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->charId = (int) $this->conn->insertID();

        $rows = [];
        foreach ($coords as [$x, $y]) {
            $rows[] = ['character_id' => $this->charId, 'telegram_user_id' => $this->tgUserId, 'map_cell_id' => self::cell($x, $y), 'biome_id' => 1, 'created_at' => $now, 'updated_at' => $now];
        }
        $this->conn->table('explored_cells')->insertBatch($rows);
        $this->explored = count($rows);
    }

    private function setWindowSize(int $size): void
    {
        $this->conn->table('game_settings')->where('setting_key', 'explored_map.window_size')->update(['value_int' => $size]);
        $this->cleanCache();
    }

    /** @return array{0:int,1:int} ширина/высота PNG */
    private function renderSize(?int $x = 100, ?int $y = 100): array
    {
        $file = (new ExploredMapService())->renderPng($this->charId, $x, $y);
        $this->assertNotNull($file, 'PNG rendered');
        $info = getimagesize((string) $file);
        $this->assertIsArray($info);

        return [(int) $info[0], (int) $info[1]];
    }

    public function testKeyIsSeededWithFullRationale(): void
    {
        $row = $this->conn->table('game_settings')->where('setting_key', 'explored_map.window_size')->get()->getRowArray();
        $this->assertIsArray($row, 'key seeded');
        $this->assertSame(200, (int) $row['value_int']);
        $this->assertSame('100', $row['recommended_min']);
        $this->assertSame('300', $row['recommended_max']);
        $this->assertSame('30', $row['hard_min']);
        $this->assertSame('1000', $row['hard_max']);
        foreach (['rationale_text', 'effect_text', 'above_effect_text', 'below_effect_text'] as $col) {
            $this->assertNotSame('', trim((string) $row[$col]), "{$col} filled");
        }
        $this->assertSame(200, (new ExploredMapService())->windowSize());
    }

    public function testPictureIsTheConfiguredSquareAroundThePlayerNotTheWholeSnake(): void
    {
        // 200 клеток → 4 px на клетку → 800×800. Старый bbox 93..999 × 93..107 дал бы 907×15.
        $this->assertSame([800, 800], $this->renderSize());

        $this->setWindowSize(50);
        // 50 клеток → min(12, 900/50=18) = 12 px → 600×600.
        $this->assertSame([600, 600], $this->renderSize());
    }

    public function testCellsOutsideTheWindowAreNotDrawn(): void
    {
        $this->setWindowSize(50);
        $svc    = new ExploredMapService();
        $window = $svc->playerWindow(100, 100, $svc->windowSize());
        $this->assertSame(['min_x' => 75, 'max_x' => 124, 'min_y' => 75, 'max_y' => 124], $window);

        $cells = $svc->windowCells($this->charId, $window);
        $this->assertNotSame([], $cells);
        foreach ($cells as $c) {
            $this->assertGreaterThanOrEqual(75, $c['x']);
            $this->assertLessThanOrEqual(124, $c['x'], "cell x={$c['x']} is outside the window and must not be loaded");
        }
        // 11×11 блок + линия x=106..124 на y=100.
        $this->assertCount(121 + 19, $cells);
    }

    public function testWindowClampsAtMapEdgesAndKeepsItsSize(): void
    {
        $svc = new ExploredMapService();
        $this->assertSame(['min_x' => 0, 'max_x' => 199, 'min_y' => 800, 'max_y' => 999], $svc->playerWindow(5, 995, 200));
        $this->assertSame(['min_x' => 800, 'max_x' => 999, 'min_y' => 0, 'max_y' => 199], $svc->playerWindow(999, 0, 200));
        $this->assertSame(['min_x' => 0, 'max_x' => 999, 'min_y' => 0, 'max_y' => 999], $svc->playerWindow(500, 500, 5000));
    }

    public function testCaptionSaysAreaAroundPlayerAndGivesTotalCount(): void
    {
        $svc     = new ExploredMapService();
        $summary = $svc->summary($this->charId);
        $window  = $svc->playerWindow(100, 100, $svc->windowSize());
        $text    = ExploredMapAction::captionFor($summary, $window, 100, 100);

        $this->assertSame(1015, $this->explored);
        $this->assertStringContainsString('Открыто клеток: *1 015*', $text, 'total count, not the windowed one');
        $this->assertStringContainsString('🗺 Показан район вокруг тебя', $text, 'true with and without the picture');
        $this->assertStringNotContainsString('На картинке —', $text, 'media-off and /play: no picture on screen');
        $this->assertStringContainsString('всего разведано *1 015*', $text);
        $this->assertStringContainsString('`X 0–199`, `Y 0–199`', $text, 'window bounds named in text (media-off)');
        $this->assertLessThanOrEqual(1024, mb_strlen($text), 'caption limit');
        $this->assertSame(substr_count($text, '*') % 2, 0, 'legacy Markdown: bold markers paired');
        $this->assertSame(substr_count($text, '`') % 2, 0, 'legacy Markdown: code markers paired');
        $this->assertSame(substr_count($text, '_') % 2, 0, 'legacy Markdown: italic markers paired');
    }
}
