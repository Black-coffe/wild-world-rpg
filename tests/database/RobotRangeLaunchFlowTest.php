<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Controllers\Telegram\Commands\Actions\Camp\Buildings\Robots\RobotRangeLaunchAction;
use App\Controllers\Telegram\Commands\StartrobotexplorerCommand;
use App\Models\BuildingModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\CallbackRoutes;
use Config\Database;
use Longman\TelegramBot\Entities\CallbackQuery;
use Longman\TelegramBot\Entities\Entity;
use Longman\TelegramBot\Entities\ServerResponse;
use Longman\TelegramBot\Entities\Update;
use Longman\TelegramBot\Telegram;

/**
 * robot-range-cost-1202 S2 (asks 2, 3, 10) — запуск робота-исследователя по координатам идёт через превью.
 *
 * `/startrobotexplorer x=..,y=..` ничего не тратит: показывает расстояние, сколько заряда съест дорога, «в пути X ч,
 * на месте Y ч», «откроет ≈M из N» и кнопки «✅ Запустить» / «✖️ Отмена». Дальше range_max — отказ с расстоянием и
 * допустимой дальностью. Подтверждение перепроверяет всё (дальность, прочность, слот) и пишет d/share в task_settings.
 *
 * Своя схема под приватным префиксом `rrlf_` (паттерн `RobotGatheringStartSlotTest`); GameSettings — дефолты кода
 * (range_free 10, range_max 150, min_share 0.10), переопределение — коробкой кэша GameSettings.
 *
 * Игрок стоит на своей базе в клетке (10, 10), Мастерская L1 → 6 ч, Исследователь T1 (×1) → план 6 × 50 = 300 клеток.
 * Цель (90, 10): d = 80 → share = 1 − 0.9 × 70 / 140 = 0.55 → ≈165 из 300, дорога 45%, в пути 2,7 ч, на месте 3,3 ч.
 *
 * @internal
 */
final class RobotRangeLaunchFlowTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;

    private const PREFIX = 'rrlf_';
    private const TG_ID  = 745_000_222;

    /** @var array<string,string> таблица => колонки (порядок создания; дроп — в обратном). */
    private const TABLES = [
        'telegram_users'      => 'id INT AUTO_INCREMENT PRIMARY KEY, telegram_id BIGINT NULL',
        'characters'          => 'id INT AUTO_INCREMENT PRIMARY KEY, telegram_user_id INT NULL, name VARCHAR(64) NULL, cell_number INT NULL, locale VARCHAR(8) NULL, disable_media TINYINT NULL DEFAULT 0, created_at DATETIME NULL, updated_at DATETIME NULL',
        'buildings'           => 'id INT AUTO_INCREMENT PRIMARY KEY, name_ru VARCHAR(255) NULL, name_en VARCHAR(255) NULL',
        'character_buildings' => 'id INT AUTO_INCREMENT PRIMARY KEY, character_id INT NULL, building_id INT NULL, map_cell_id INT NULL, level INT NULL DEFAULT 1, created_at DATETIME NULL, updated_at DATETIME NULL',
        'claimed_cells'       => 'id INT AUTO_INCREMENT PRIMARY KEY, character_id INT NULL, map_cell_id INT NULL, claimed_at DATETIME NULL, status VARCHAR(16) NULL, camp_name VARCHAR(64) NULL',
        'map'                 => 'id INT PRIMARY KEY, cell_number INT NULL, coordinate_x INT NULL, coordinate_y INT NULL, biome_id INT NULL, created_at DATETIME NULL, updated_at DATETIME NULL',
        'tasks'               => 'id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(64) NULL, name_rus VARCHAR(64) NULL, parallel_execution_allowed TINYINT NOT NULL DEFAULT 1',
        'character_tasks'     => 'id INT AUTO_INCREMENT PRIMARY KEY, character_id INT UNSIGNED NOT NULL, telegram_user_id INT NULL, task_id INT NULL, status VARCHAR(16) NULL, start_time DATETIME NULL, end_time DATETIME NULL, task_settings TEXT NULL, created_at DATETIME NULL, updated_at DATETIME NULL, '
            . '`is_exclusive` TINYINT(1) NOT NULL DEFAULT 0, '
            . "`exclusive_slot` INT UNSIGNED GENERATED ALWAYS AS (IF(`status` = 'in_work' AND `is_exclusive` = 1, `character_id`, NULL)) VIRTUAL, "
            . 'UNIQUE KEY `uq_ct_exclusive_slot` (`exclusive_slot`)',
        'crafted_items'       => 'id INT AUTO_INCREMENT PRIMARY KEY, name_rus VARCHAR(255) NULL, name_eng VARCHAR(255) NULL, durability_count INT NULL, status VARCHAR(16) NULL, created_at DATETIME NULL, updated_at DATETIME NULL',
        'crafted_items_log'   => 'id INT AUTO_INCREMENT PRIMARY KEY, character_id INT NULL, task_id INT NULL, crafted_item_id INT NULL, type VARCHAR(100) NULL, direction_craft VARCHAR(100) NULL, crafting_location VARCHAR(255) NULL, durability_count INT NULL, durability_time DATETIME NULL, quantity INT NULL, insured TINYINT NULL, custom_setting TEXT NULL, created_at DATETIME NULL, updated_at DATETIME NULL',
    ];

    /** GameSettings-ключи, которые тест переопределяет коробкой кэша (чистятся в tearDown). */
    private const SETTING_CACHE_KEYS = [
        'game_settings_robots_exploration_range_max',
        'game_settings_robots_exploration_range_enabled',
    ];

    private string $origPrefix = '';
    private int $robotId       = 0;
    private int $taskId        = 0;
    private int $charId        = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('PHPUNIT_TESTSUITE')) {
            define('PHPUNIT_TESTSUITE', true);
        }
        new Telegram('123456:TEST-fake-token-for-tests', 'test_bot');

        $this->origPrefix = $this->db()->getPrefix();
        $this->db()->setPrefix(self::PREFIX);
        foreach (self::TABLES as $table => $cols) {
            $this->db()->query('DROP TABLE IF EXISTS ' . self::PREFIX . $table);
            $this->db()->query('CREATE TABLE ' . self::PREFIX . $table . " ({$cols}) DEFAULT CHARSET=utf8mb4");
        }
        self::resetBuildingCache();
        $this->cleanCache();

        $this->db()->table('buildings')->insert(['name_ru' => 'Мастерская робототехники', 'name_en' => 'RoboticsWorkshop']);
        $workshopId = (int) $this->db()->insertID();
        $this->db()->table('crafted_items')->insert([
            'name_rus' => 'Робот-исследователь', 'name_eng' => 'RobotExplorer', 'durability_count' => 100,
        ]);
        $this->robotId = (int) $this->db()->insertID();
        $this->db()->table('tasks')->insert(['name' => 'ExploringLocationRobot', 'name_rus' => 'Робот-исследователь', 'parallel_execution_allowed' => 1]);
        $this->taskId = (int) $this->db()->insertID();
        $this->db()->table('map')->insert(['id' => 100, 'cell_number' => 100, 'coordinate_x' => 10, 'coordinate_y' => 10, 'biome_id' => 1]);
        $this->db()->table('map')->insert(['id' => 101, 'cell_number' => 101, 'coordinate_x' => 40, 'coordinate_y' => 10, 'biome_id' => 1]);

        $this->db()->table('telegram_users')->insert(['telegram_id' => self::TG_ID]);
        $tgUid = (int) $this->db()->insertID();
        $this->db()->table('characters')->insert(['telegram_user_id' => $tgUid, 'cell_number' => 100, 'locale' => 'ru']);
        $this->charId = (int) $this->db()->insertID();
        $this->db()->table('claimed_cells')->insert([
            'character_id' => $this->charId, 'map_cell_id' => 100, 'claimed_at' => date('Y-m-d H:i:s'), 'status' => 'active', 'camp_name' => 'Первая',
        ]);
        $this->db()->table('character_buildings')->insert([
            'character_id' => $this->charId, 'building_id' => $workshopId, 'map_cell_id' => 100, 'level' => 1,
        ]);
        $this->db()->table('crafted_items_log')->insert([
            'character_id' => $this->charId, 'crafted_item_id' => $this->robotId, 'quantity' => 1, 'durability_count' => 100,
        ]);
    }

    protected function tearDown(): void
    {
        try {
            foreach (self::SETTING_CACHE_KEYS as $key) {
                service('cache')->delete($key);
            }
            foreach (array_reverse(array_keys(self::TABLES)) as $table) {
                $this->db()->query('DROP TABLE IF EXISTS ' . self::PREFIX . $table);
            }
        } finally {
            $this->db()->setPrefix($this->origPrefix);
            self::resetBuildingCache();
        }

        parent::tearDown();
    }

    private static function resetBuildingCache(): void
    {
        $prop = new \ReflectionProperty(BuildingModel::class, 'byNameEnCache');
        $prop->setValue(null, []);
    }

    private function cleanCache(): void
    {
        $cache = service('cache');
        if (is_object($cache) && method_exists($cache, 'clean')) {
            $cache->clean();
        }
    }

    private function db(): BaseConnection
    {
        return Database::connect('tests');
    }

    private function setting(string $cacheKey, mixed $value, string $type): void
    {
        service('cache')->save($cacheKey, ['v' => $value, 't' => $type], 60);
    }

    /** @return array{text: string, markup: string} */
    private function command(string $args): array
    {
        $update = new Update([
            'update_id' => random_int(1, PHP_INT_MAX),
            'message'   => [
                'message_id' => 2, 'date' => time(),
                'chat' => ['id' => self::TG_ID, 'type' => 'private'],
                'from' => ['id' => self::TG_ID, 'is_bot' => false, 'first_name' => 'Тест'],
                'text' => '/startrobotexplorer ' . $args,
            ],
        ], 'test_bot');
        $telegram = new Telegram('123456:TEST-fake-token-for-tests', 'test_bot');

        return $this->read((new StartrobotexplorerCommand($telegram, $update))->execute());
    }

    /** @return array{text: string, markup: string} */
    private function tap(string $data): array
    {
        $cbq = new CallbackQuery([
            'id'   => 'cbq_' . random_int(1, 999999999),
            'from' => ['id' => self::TG_ID, 'is_bot' => false, 'first_name' => 'Тест'],
            'message' => [
                'message_id' => 7, 'date' => time(),
                'chat' => ['id' => self::TG_ID, 'type' => 'private'],
                'text' => 'preview',
            ],
            'chat_instance' => 'ci_745000222',
            'data' => $data,
        ]);

        return $this->read((new RobotRangeLaunchAction($cbq))->handle());
    }

    /** @return array{text: string, markup: string} */
    private function read(mixed $response): array
    {
        $this->assertInstanceOf(ServerResponse::class, $response);
        $result = $response->getResult();
        if (! $result instanceof Entity) {
            return ['text' => '', 'markup' => ''];
        }
        $text   = $result->getProperty('text');
        $text   = is_string($text) ? $text : '';
        $markup = $result->getProperty('reply_markup', '');
        if (is_string($markup) && $markup !== '') {
            $markup = json_decode($markup, true);
        }

        return ['text' => $text, 'markup' => is_string($markup) ? $markup : (string) json_encode($markup, JSON_UNESCAPED_UNICODE)];
    }

    /** @return list<array<string,mixed>> */
    private function robotTasks(): array
    {
        /** @var list<array<string,mixed>> */
        return $this->db()->table('character_tasks')->where('task_id', $this->taskId)->get()->getResultArray();
    }

    private function durability(): int
    {
        return (int) $this->db()->table('crafted_items_log')->where('character_id', $this->charId)->get()->getRow('durability_count');
    }

    private function goData(int $x, int $y, int $d): string
    {
        return "robotRangeGo_{$this->robotId}_{$x}_{$y}_{$d}";
    }

    public function testConfirmAndCancelCallbacksAreRouted(): void
    {
        $routes = new CallbackRoutes();
        $this->assertSame(RobotRangeLaunchAction::class, $routes->resolve('robotRangeGo'));
        $this->assertSame(RobotRangeLaunchAction::class, $routes->resolve('robotRangeNo'));
        $this->assertLessThanOrEqual(64, strlen('robotRangeGo_99999_1000_1000_1000'), 'callback_data ≤ 64 байт');
    }

    /** ask 3, 10: превью называет расстояние, X%, «в пути / на месте», «≈M из N», несёт обе кнопки и ничего не тратит. */
    public function testFarCoordinatesShowAPreviewWithBothButtonsAndSpendNothing(): void
    {
        $out = $this->command('x=90,y=10');

        $text = $out['text'];
        foreach (['*80*', '*45%*', 'в пути *2,7 ч*', 'на месте *3,3 ч*', '≈*165*', '*300*', 'X=90, Y=10'] as $needle) {
            $this->assertStringContainsString($needle, $text, "Превью не говорит «{$needle}».\n{$text}");
        }
        $this->assertSame(0, substr_count($text, '*') % 2, "Markdown: чётное число «*».\n{$text}");
        $this->assertSame(0, substr_count($text, '_') % 2, "Markdown: чётное число «_».\n{$text}");
        $this->assertLessThanOrEqual(1024, mb_strlen($text));

        $this->assertStringContainsString('✅ Запустить', $out['markup']);
        $this->assertStringContainsString('✖️ Отмена', $out['markup']);
        $this->assertStringContainsString($this->goData(90, 10, 80), $out['markup']);
        $this->assertStringContainsString('robotRangeNo', $out['markup']);

        $this->assertSame([], $this->robotTasks(), 'превью не создаёт задачу');
        $this->assertSame(100, $this->durability(), 'превью не тратит прочность');
    }

    /** ask 10: в пределах range_free дорога бесплатна — весь срок на месте, полный план. */
    public function testNearCoordinatesPreviewHasNoRoadCost(): void
    {
        $text = $this->command('x=15,y=12')['text'];
        $this->assertStringContainsString('≈*300*', $text);
        $this->assertStringContainsString('на месте *6 ч*', $text);
        $this->assertStringNotContainsString('%', $text, 'дорога ничего не съедает');
    }

    /** ask 2: дальше range_max — отказ с причиной, расстоянием и допустимой дальностью; ничего не потрачено. */
    public function testBeyondTheCapIsRefusedWithDistanceAndAllowedRange(): void
    {
        $out = $this->command('x=210,y=10');

        $this->assertStringContainsString('*200*', $out['text']);
        $this->assertStringContainsString('*150*', $out['text']);
        $this->assertStringContainsString('далеко', $out['text']);
        $this->assertStringNotContainsString('robotRangeGo', $out['markup'], 'запустить нельзя — кнопки нет');
        $this->assertSame([], $this->robotTasks());
        $this->assertSame(100, $this->durability());
    }

    /** ask 3, 4: подтверждение создаёт задачу с d и share в task_settings и списывает прочность. */
    public function testConfirmCreatesTheTaskWithDistanceAndShare(): void
    {
        $out = $this->tap($this->goData(90, 10, 80));

        $rows = $this->robotTasks();
        $this->assertCount(1, $rows, "робот запущен\n" . $out['text']);
        $settings = json_decode((string) $rows[0]['task_settings'], true);
        $this->assertIsArray($settings);
        $this->assertSame(['x' => 90, 'y' => 10], $settings['coordinates']);
        $this->assertSame(80, $settings['range_distance']);
        $this->assertEqualsWithDelta(0.55, $settings['range_share'], 1e-9);
        $this->assertSame($this->robotId, $settings['crafted_item_id']);
        $this->assertSame(94, $this->durability(), 'прочность списана: 6 ч × L1');
        $this->assertStringContainsString('в пути *2,7 ч*', $out['text']);

        // Повторный тап по той же кнопке — ничего второй раз.
        $this->tap($this->goData(90, 10, 80));
        $this->assertCount(1, $this->robotTasks(), 'повтор не запускает второго робота');
        $this->assertSame(94, $this->durability());
    }

    /** ask 3: подтверждение перепроверяет дальность — админ сузил range_max после превью → отказ, ничего не потрачено. */
    public function testConfirmRechecksTheRange(): void
    {
        $this->setting('game_settings_robots_exploration_range_max', 50, 'int');

        $out = $this->tap($this->goData(90, 10, 80));

        $this->assertSame([], $this->robotTasks(), 'запуск отклонён');
        $this->assertSame(100, $this->durability());
        $this->assertStringContainsString('*80*', $out['text']);
        $this->assertStringContainsString('*50*', $out['text']);
    }

    /** Игрок сместился между превью и тапом: дорога другая — новое превью, а не запуск по старым цифрам. */
    public function testConfirmAfterThePlayerMovedShowsAFreshPreview(): void
    {
        $this->db()->table('characters')->where('id', $this->charId)->update(['cell_number' => 101]); // (40, 10), d = 50
        $this->db()->table('claimed_cells')->insert([
            'character_id' => $this->charId, 'map_cell_id' => 101, 'claimed_at' => date('Y-m-d H:i:s'), 'status' => 'active', 'camp_name' => 'Вторая',
        ]);

        $out = $this->tap($this->goData(90, 10, 80));

        $this->assertSame([], $this->robotTasks(), 'по старым цифрам не запускаем');
        $this->assertSame(100, $this->durability());
        $this->assertStringContainsString('*50*', $out['text']);
        $this->assertStringContainsString($this->goData(90, 10, 50), $out['markup'], 'новая кнопка — с новым расстоянием');
    }

    /** ask 3: подтверждение перепроверяет прочность и слот. */
    public function testConfirmRechecksDurabilityAndSlot(): void
    {
        $this->db()->table('crafted_items_log')->where('character_id', $this->charId)->update(['durability_count' => 0]);
        $this->tap($this->goData(90, 10, 80));
        $this->assertSame([], $this->robotTasks(), 'робот без прочности не стартует');

        $this->db()->table('crafted_items_log')->where('character_id', $this->charId)->update(['durability_count' => 100]);
        $this->db()->table('character_tasks')->insert([
            'character_id' => $this->charId, 'telegram_user_id' => 1, 'task_id' => $this->taskId,
            'status' => 'in_work', 'start_time' => date('Y-m-d H:i:s'), 'end_time' => date('Y-m-d H:i:s', time() + 3600),
        ]);
        $out = $this->tap($this->goData(90, 10, 80));
        $this->assertCount(1, $this->robotTasks(), 'второй робот не стартует, пока идёт первый');
        $this->assertSame(100, $this->durability());
        $this->assertStringContainsString('уже запущен', $out['text']);
    }

    /** ask 3: «✖️ Отмена» ничего не тратит. */
    public function testCancelSpendsNothing(): void
    {
        $out = $this->tap('robotRangeNo');
        $this->assertSame([], $this->robotTasks());
        $this->assertSame(100, $this->durability());
        $this->assertStringContainsString('отмен', mb_strtolower($out['text']));
    }

    /** ask 6: range_enabled=false — без потолка: 200 клеток — превью с полным планом. */
    public function testKillswitchOffLiftsTheCap(): void
    {
        $this->setting('game_settings_robots_exploration_range_enabled', false, 'bool');

        $out = $this->command('x=210,y=10');
        $this->assertStringContainsString('≈*300*', $out['text']);
        $this->assertStringContainsString($this->goData(210, 10, 200), $out['markup']);
    }
}
