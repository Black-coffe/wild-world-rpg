<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Migrations\W13AddIslandHeartObject;
use App\Database\Migrations\W13SeedIslandCapstoneQuests;
use App\Models\BiomeWorldObjectMapModel;
use App\Models\TelegramUserModel;
use App\Models\WorldObjectModel;
use App\Services\Quest\QuestChainService;
use App\Services\World\MoveService;
use App\Services\World\ObjectDiscoveryService;
use App\Services\World\StrategicObjectService;
use App\TaskHandlers\Objects\StrategicLootHandler;
use App\TaskHandlers\Quests\QuestObjectiveHandler;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use ReflectionMethod;
use ReflectionProperty;

/**
 * d3-on-islandheart-1128 S1 (asks 2, 2b, 3) — «Сердце острова»: гейт уровня на поиске и одна выплата
 * золота цепочки.
 *
 * - Ниже `min_level` корневого квеста `StrategicCaptureIslandHeart` (20) поиск отказывает строкой
 *   «🔒 … с 20 уровня (сейчас N)»: ни лута, ни шага цепочки, ни золота, объект остаётся `active` — один
 *   низкоуровневый игрок не сжигает единственное Сердце на 48 ч. Так и по кнопке «🔍 Обыскать»
 *   ({@see StrategicObjectService} → handler), и в авто-луте похода ({@see ObjectDiscoveryService}).
 * - Корневое золото платится, только если запись шага действительно легла: параллельный тап, который
 *   успел первым, не даёт второй выплаты.
 * - Вся цепочка L20→30: находка → L25 → L28 → развилка → выбор → финал, каждый этап платит свою строку
 *   `quests.reward`; повторное подтверждение финала тем же отпечатком финал второй раз не платит.
 *
 * Контент — из настоящих сидов W13 (квесты и объект); остальная схема строится тестом.
 * `quest_steps` — обычная таблица (её видит второе соединение «параллельного тапа»), остальное —
 * `CREATE TEMPORARY TABLE`, затеняющие реальные таблицы только для этого соединения.
 *
 * @internal
 */
final class IslandHeartChainTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;

    private const CELL   = 4321;
    private const MAP_ID = 901;

    private const TEMP_TABLES = [
        'game_settings', 'quests', 'characters', 'character_factions', 'telegram_users', 'world_objects',
        'map', 'biome_world_object_map', 'resources', 'character_resources', 'crafted_items', 'crafted_items_log',
    ];

    /** @var (callable(mixed): void)|null */
    private $listener = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanCache();
        $db = Database::connect('tests');
        $this->dropAll();

        $db->query('CREATE TEMPORARY TABLE game_settings (
            id INT AUTO_INCREMENT PRIMARY KEY, setting_key VARCHAR(191) NOT NULL, category VARCHAR(64) NULL,
            value_type VARCHAR(16) NULL, value_int INT NULL, value_float DECIMAL(15,5) NULL, value_bool TINYINT NULL,
            value_string TEXT NULL, hard_min VARCHAR(32) NULL, hard_max VARCHAR(32) NULL)');
        foreach (['quests.chains_enabled', 'quests.branching_enabled'] as $key) {
            $db->table('game_settings')->insert(['setting_key' => $key, 'category' => 'world', 'value_type' => 'bool', 'value_bool' => 1]);
        }

        $db->query('CREATE TEMPORARY TABLE quests (
            id INT AUTO_INCREMENT PRIMARY KEY, title_ru VARCHAR(255) NULL, title_en VARCHAR(255) NULL,
            description TEXT NULL, status VARCHAR(32) NULL, min_level INT NULL, reward INT NULL,
            reward_type VARCHAR(64) NULL, prerequisite_quest VARCHAR(255) NULL, objective_type VARCHAR(32) NULL,
            objective_target VARCHAR(100) NULL, objective_qty INT NULL, faction_id INT NULL,
            branch_group VARCHAR(64) NULL, branch_label VARCHAR(100) NULL) DEFAULT CHARSET=utf8mb4');
        $db->query('CREATE TABLE quest_steps (
            id INT AUTO_INCREMENT PRIMARY KEY, quest_id INT NOT NULL, character_id INT NOT NULL,
            step_order INT NOT NULL, description TEXT NULL, is_completed TINYINT DEFAULT 0,
            created_at DATETIME NULL, updated_at DATETIME NULL,
            UNIQUE KEY uq_qs_quest_character (quest_id, character_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $db->query('CREATE TEMPORARY TABLE characters (
            id INT PRIMARY KEY, telegram_user_id INT NULL, level INT DEFAULT 1, cell_number INT NULL,
            gold DECIMAL(15,2) DEFAULT 0, experience DECIMAL(15,5) DEFAULT 0, strength DECIMAL(15,5) DEFAULT 0,
            agility DECIMAL(15,5) DEFAULT 0, intellect DECIMAL(15,5) DEFAULT 0,
            created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB');
        $db->query('CREATE TEMPORARY TABLE character_factions (id INT AUTO_INCREMENT PRIMARY KEY, character_id INT, faction_id INT)');
        $db->query('CREATE TEMPORARY TABLE telegram_users (id INT AUTO_INCREMENT PRIMARY KEY, telegram_id BIGINT NULL, blocked_at DATETIME NULL)');

        $db->query('CREATE TEMPORARY TABLE world_objects (
            id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NULL, name_en VARCHAR(255) NULL, description TEXT NULL,
            biome_id TEXT NULL, max_count INT NULL, discovery_tools TEXT NULL, contents TEXT NULL, respawn_time INT NULL,
            status VARCHAR(32) NULL, handler_key VARCHAR(100) NULL, created_at DATETIME NULL, updated_at DATETIME NULL
            ) DEFAULT CHARSET=utf8mb4');
        $db->query('CREATE TEMPORARY TABLE map (id INT PRIMARY KEY, cell_number INT NOT NULL, biome_id INT NOT NULL)');
        $db->query('CREATE TEMPORARY TABLE biome_world_object_map (
            id INT AUTO_INCREMENT PRIMARY KEY, biome_id INT NULL, world_object_id INT NULL, map_id INT NULL,
            status VARCHAR(32) NULL, object_type VARCHAR(32) NULL, created_at DATETIME NULL, updated_at DATETIME NULL)');

        $db->query('CREATE TEMPORARY TABLE resources (id INT PRIMARY KEY, name VARCHAR(255) NULL, name_en VARCHAR(255) NULL) DEFAULT CHARSET=utf8mb4');
        $db->query('CREATE TEMPORARY TABLE character_resources (
            id INT AUTO_INCREMENT PRIMARY KEY, id_characters INT, id_resources INT, quantity INT DEFAULT 0,
            custom_data TEXT NULL, created_at DATETIME NULL, updated_at DATETIME NULL,
            UNIQUE KEY uq_cr (id_characters, id_resources))');
        $db->query('CREATE TEMPORARY TABLE crafted_items (id INT PRIMARY KEY, name_rus VARCHAR(255) NOT NULL, name_eng VARCHAR(255) NOT NULL) DEFAULT CHARSET=utf8mb4');
        $db->query('CREATE TEMPORARY TABLE crafted_items_log (id INT AUTO_INCREMENT PRIMARY KEY, character_id INT, crafted_item_id INT, quantity INT DEFAULT 0, task_id INT NULL)');
        $db->query("INSERT INTO resources (id, name, name_en) VALUES (1, 'Камни', 'Stones')");

        // Настоящий контент W13: шесть квестов арки и объект «Сердце острова».
        require_once APPPATH . 'Database/Migrations/2026-06-04-150000_W13AddIslandHeartObject.php';
        require_once APPPATH . 'Database/Migrations/2026-06-04-170000_W13SeedIslandCapstoneQuests.php';
        $forge = Database::forge('tests');
        (new W13SeedIslandCapstoneQuests($forge))->up();
        (new W13AddIslandHeartObject($forge))->up();

        $heart = $db->table('world_objects')->where('name_en', 'IslandHeart')->get()->getRowArray();
        $this->assertIsArray($heart);
        $db->query('INSERT INTO map (id, cell_number, biome_id) VALUES (?, ?, 8)', [self::MAP_ID, self::CELL]);
        $db->table('biome_world_object_map')->insert([
            'biome_id' => 8, 'world_object_id' => (int) $heart['id'], 'map_id' => self::MAP_ID,
            'status' => 'active', 'object_type' => 'single_use',
        ]);

        foreach ([505 => 5, 520 => 20, 530 => 30] as $id => $level) {
            $db->table('characters')->insert(['id' => $id, 'telegram_user_id' => 1, 'level' => $level, 'cell_number' => self::CELL]);
        }
    }

    protected function tearDown(): void
    {
        if ($this->listener !== null) {
            Events::removeListener('DBQuery', $this->listener);
        }
        $this->dropAll();
        $this->cleanCache();
        parent::tearDown();
    }

    private function dropAll(): void
    {
        $db = Database::connect('tests');
        foreach (self::TEMP_TABLES as $t) {
            $db->query("DROP TEMPORARY TABLE IF EXISTS {$t}");
        }
        $db->query('DROP TABLE IF EXISTS quest_steps');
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

    // ── помощники ────────────────────────────────────────────────────────

    /** Обыскать Сердце на клетке так, как это делает кнопка «🔍 Обыскать». Возвращает caption ответа. */
    private function searchByButton(int $characterId): string
    {
        $object = (new StrategicObjectService())->activeStrategicOnCell(self::CELL);
        $this->assertIsArray($object, 'Сердце должно стоять на клетке до поиска');
        $cell = Database::connect('tests')->table('map')->where('id', self::MAP_ID)->get()->getRowArray() ?? [];

        $handler = $this->capturingHandler();
        $handler->handle($object, $cell, $this->character($characterId));

        return $handler->caption;
    }

    /** Handler, чья отправка оседает в `caption` (чат у персонажа есть). */
    private function capturingHandler(): IslandHeartCapturingHandler
    {
        $handler = new IslandHeartCapturingHandler();
        $p = new ReflectionProperty(StrategicLootHandler::class, 'telegramUserModel');
        $p->setAccessible(true);
        $p->setValue($handler, new class () extends TelegramUserModel {
            public function find($id = null)
            {
                return ['telegram_id' => 1];
            }
        });

        return $handler;
    }

    /** @return array<string, mixed> */
    private function character(int $id): array
    {
        $row = Database::connect('tests')->table('characters')->where('id', $id)->get()->getRowArray();
        $this->assertIsArray($row);

        return $row;
    }

    private function gold(int $characterId): int
    {
        return (int) round((float) $this->character($characterId)['gold']);
    }

    private function reward(string $titleEn): int
    {
        $row = Database::connect('tests')->table('quests')->where('title_en', $titleEn)->get()->getRowArray();
        $this->assertIsArray($row, "квест {$titleEn} не засеян");

        return (int) $row['reward'];
    }

    private function questId(string $titleEn): int
    {
        $row = Database::connect('tests')->table('quests')->where('title_en', $titleEn)->get()->getRowArray();
        $this->assertIsArray($row);

        return (int) $row['id'];
    }

    /** @return array<string, mixed>|null */
    private function step(int $characterId, string $titleEn): ?array
    {
        $row = Database::connect('tests')->table('quest_steps')
            ->where('character_id', $characterId)->where('quest_id', $this->questId($titleEn))->get()->getRowArray();

        return is_array($row) ? $row : null;
    }

    private function heartStatus(): string
    {
        $row = Database::connect('tests')->table('biome_world_object_map')->where('map_id', self::MAP_ID)->get()->getRowArray();

        return is_array($row) ? (string) $row['status'] : '';
    }

    private function assertNothingHappenedTo(int $characterId): void
    {
        $db = Database::connect('tests');
        $this->assertSame(0, $this->gold($characterId), 'золота нет');
        $this->assertSame(0, $db->table('quest_steps')->where('character_id', $characterId)->countAllResults(), 'цепочка не начата');
        $this->assertSame(0, $db->table('character_resources')->where('id_characters', $characterId)->countAllResults(), 'лута нет');
        $this->assertSame(0.0, (float) $this->character($characterId)['experience'], 'статы не тронуты');
        $this->assertSame('active', $this->heartStatus(), 'Сердце осталось на месте');
    }

    private function runObjectives(): void
    {
        (new QuestObjectiveHandler())->handle();
    }

    /**
     * Событие strategic-объекта на экране шага — тот же метод, что собирает хвост клетки в {@see MoveService}.
     *
     * @return array{type: string, text: string, buttons: list<array{text: string, callback_data: string}>}|null
     */
    private function moveScreenEvent(int $characterId): ?array
    {
        $method = new ReflectionMethod(MoveService::class, 'strategicEvent');
        $method->setAccessible(true);
        $event = $method->invoke(new MoveService(), $characterId, self::CELL);
        $this->assertTrue($event === null || is_array($event));

        return $event;
    }

    // ── ask 2: порог виден на экране шага до действия ────────────────────

    public function testTheMoveScreenShowsALockButtonWithTheLevelToAnUnderLevelCharacter(): void
    {
        $event = $this->moveScreenEvent(505);

        $this->assertIsArray($event, 'объект на клетке виден и ниже порога (вход не прячется)');
        $this->assertSame('🔒 Сердце острова (нужно: 20 уровень)', $event['buttons'][0]['text']);
        $this->assertSame('strategicSearch', $event['buttons'][0]['callback_data'], 'тап объясняет причину строкой отказа');
    }

    public function testTheMoveScreenShowsTheSearchButtonFromTheThreshold(): void
    {
        $event = $this->moveScreenEvent(520);

        $this->assertIsArray($event);
        $this->assertSame('🔍 Обыскать: Сердце острова', $event['buttons'][0]['text']);
    }

    public function testTheMoveScreenLockReadsTheSameRootQuestMinLevelAsTheSearch(): void
    {
        Database::connect('tests')->table('quests')->where('title_en', 'StrategicCaptureIslandHeart')->update(['min_level' => 3]);

        $event = $this->moveScreenEvent(505);

        $this->assertIsArray($event);
        $this->assertSame('🔍 Обыскать: Сердце острова', $event['buttons'][0]['text'], 'экран и проверка — один порог');
    }

    /** S2 (ask 2a): срок возврата считается от `updated_at`, значит очистка обязана его записать. */
    public function testSearchingTheHeartStampsTheClearTime(): void
    {
        Database::connect('tests')->table('biome_world_object_map')->where('map_id', self::MAP_ID)
            ->update(['updated_at' => '2020-01-01 00:00:00']);

        $this->searchByButton(520);

        $row = Database::connect('tests')->table('biome_world_object_map')->where('map_id', self::MAP_ID)->get()->getRowArray();
        $this->assertIsArray($row);
        $this->assertSame('cleared', $row['status']);
        $this->assertLessThan(120, abs(time() - (int) strtotime((string) $row['updated_at'])), 'updated_at = момент очистки');
    }

    // ── ask 2: гейт уровня ───────────────────────────────────────────────

    public function testAnUnderLevelSearchByButtonIsRefusedWithTheLockLineAndLeavesTheHeart(): void
    {
        $caption = $this->searchByButton(505);

        $this->assertStringContainsString('🔒', $caption);
        $this->assertStringContainsString('с 20 уровня', $caption);
        $this->assertStringContainsString('сейчас 5', $caption);
        $this->assertStringContainsString('Поднимай уровень', $caption);
        $this->assertNothingHappenedTo(505);
    }

    public function testAnUnderLevelCharacterEndingAMarchOnTheHeartDoesNotLootIt(): void
    {
        (new ObjectDiscoveryService(new BiomeWorldObjectMapModel(), new WorldObjectModel()))
            ->discoverObjectsAtPlayerPosition($this->character(505));

        $this->assertNothingHappenedTo(505);
    }

    public function testTheGateReadsTheRootQuestMinLevel(): void
    {
        Database::connect('tests')->table('quests')->where('title_en', 'StrategicCaptureIslandHeart')->update(['min_level' => 3]);

        $this->searchByButton(505);

        $this->assertSame($this->reward('StrategicCaptureIslandHeart'), $this->gold(505), 'порог из строки квеста, не константа');
        $this->assertSame('cleared', $this->heartStatus());
    }

    // ── asks 2, 2b: находка и одна выплата ───────────────────────────────

    public function testAnL20FinderGetsTheRootStepAndItsRewardOnce(): void
    {
        $this->searchByButton(520);

        $root = $this->step(520, 'StrategicCaptureIslandHeart');
        $this->assertIsArray($root);
        $this->assertSame(1, (int) $root['is_completed']);
        $this->assertSame($this->reward('StrategicCaptureIslandHeart'), $this->gold(520));
        $this->assertIsArray($this->step(520, 'IslandHeartAwakening'), 'следующий этап назначен');
        $this->assertSame('cleared', $this->heartStatus());

        // Повторный поиск тем же персонажем (следующее Сердце) — золота цепочки больше нет.
        $object = Database::connect('tests')->table('world_objects')->where('name_en', 'IslandHeart')->get()->getRowArray();
        $this->assertIsArray($object);
        $handler = new IslandHeartCapturingHandler();
        $handler->handle($object + ['world_object_id' => $object['id'], 'map_id' => self::MAP_ID], [], $this->character(520));

        $this->assertSame($this->reward('StrategicCaptureIslandHeart'), $this->gold(520));
    }

    /**
     * Параллельный тап — детерминированно: шаг корня уже открыт (квест начат из «Доступных»), и в момент
     * первого обращения поиска к `quest_steps` второе соединение пытается завершить тот же шаг и
     * заплатить, как сделал бы второй тап. Золото корня в сумме — ровно одна награда.
     */
    public function testAConcurrentSearchCannotPayTheRootRewardTwice(): void
    {
        $db     = Database::connect('tests');
        $rootId = $this->questId('StrategicCaptureIslandHeart');
        $reward = $this->reward('StrategicCaptureIslandHeart');
        $db->table('quest_steps')->insert([
            'quest_id' => $rootId, 'character_id' => 520, 'step_order' => 1, 'description' => 'Сердце острова', 'is_completed' => 0,
        ]);

        $otherPaid = 0;
        $fired     = false;
        $this->listener = static function ($query) use (&$otherPaid, &$fired, $rootId, $reward): void {
            if ($fired || ! str_contains((string) $query->getQuery(), 'quest_steps')) {
                return;
            }
            $fired = true;
            $other = Database::connect('tests', false);
            $other->query('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                $other->query(
                    'UPDATE quest_steps SET is_completed = 1 WHERE quest_id = ? AND character_id = ? AND is_completed = 0',
                    [$rootId, 520]
                );
                if ($other->affectedRows() === 1) {
                    $otherPaid += $reward; // второй тап завершил шаг и заплатил бы сам
                }
            } catch (\Throwable) {
                // шаг под блокировкой первого тапа — второй не завершил ничего
            }
            $other->close();
        };
        Events::on('DBQuery', $this->listener);

        $this->searchByButton(520);

        $this->assertTrue($fired, 'поиск обращался к quest_steps');
        $this->assertSame($reward, $this->gold(520) + $otherPaid, 'золото корня — одна награда на двоих');
        $this->assertSame(1, (int) ($this->step(520, 'StrategicCaptureIslandHeart')['is_completed'] ?? 0));
    }

    // ── ревью, раунд 2: одна строка — одна находка; повторный находчик ───

    /**
     * Двойной тап / два игрока в одно мгновение: оба держат один и тот же снимок активной строки
     * (как его отдал {@see StrategicObjectService::activeStrategicOnCell()} до первой очистки).
     * Лут и прибавка статов — одна, второй получает «уже обыскан».
     */
    public function testTwoSearchesOfOneActiveHeartRowAwardTheLootOnce(): void
    {
        $object = (new StrategicObjectService())->activeStrategicOnCell(self::CELL);
        $this->assertIsArray($object);
        $db = Database::connect('tests');

        $first  = $this->capturingHandler();
        $second = $this->capturingHandler();
        $first->handle($object, [], $this->character(520));
        $second->handle($object, [], $this->character(530));

        $this->assertSame(1, $db->table('character_resources')->whereIn('id_characters', [520, 530])->countAllResults(), 'лут — одна выдача на строку');
        $this->assertSame(0.0, (float) $this->character(530)['experience'], 'второй тап статы не прибавил');
        $this->assertSame(0, $this->gold(530), 'второй тап золота не получил');
        $this->assertNull($this->step(530, 'StrategicCaptureIslandHeart'), 'второй тап цепочку не начал');
        $this->assertStringContainsString('уже обыскали', $second->caption, 'второму — причина, не молчание');
        $this->assertSame('cleared', $this->heartStatus());
    }

    /**
     * Повторный находчик (корень цепочки уже завершён) не лутает новое Сердце и не уводит его на 48 ч:
     * строка остаётся `active`, ответ — причина и путь к своей цепочке.
     */
    public function testASecondSearchByACharacterWhoCompletedTheRootLeavesTheHeartActive(): void
    {
        $db = Database::connect('tests');
        $db->table('quest_steps')->insert([
            'quest_id' => $this->questId('StrategicCaptureIslandHeart'), 'character_id' => 520, 'step_order' => 1,
            'description' => 'Сердце острова', 'is_completed' => 1,
        ]);

        $caption = $this->searchByButton(520);

        $this->assertSame('active', $this->heartStatus(), 'Сердце осталось тем, кто ещё не нашёл');
        $this->assertSame(0, $db->table('character_resources')->where('id_characters', 520)->countAllResults(), 'лута нет');
        $this->assertSame(0.0, (float) $this->character(520)['experience'], 'статы не тронуты');
        $this->assertSame(0, $this->gold(520));
        $this->assertStringContainsString('Ты уже открыл', $caption);
        $this->assertStringContainsString('📜 Квесты и задания', $caption, 'путь к своей цепочке');
    }

    public function testTheMoveScreenShowsTheRepeatFinderThatTheHeartIsAlreadyTheirs(): void
    {
        Database::connect('tests')->table('quest_steps')->insert([
            'quest_id' => $this->questId('StrategicCaptureIslandHeart'), 'character_id' => 520, 'step_order' => 1,
            'description' => 'Сердце острова', 'is_completed' => 1,
        ]);

        $event = $this->moveScreenEvent(520);

        $this->assertIsArray($event);
        $this->assertSame('✅ Сердце острова (ты уже открыл)', $event['buttons'][0]['text']);
        $this->assertSame('strategicSearch', $event['buttons'][0]['callback_data'], 'тап объясняет причину');
    }

    public function testAnOpenRootStepDoesNotCountAsAlreadyFound(): void
    {
        // Квест начат из «Доступных», но Сердце ещё не найдено — поиск открыт.
        Database::connect('tests')->table('quest_steps')->insert([
            'quest_id' => $this->questId('StrategicCaptureIslandHeart'), 'character_id' => 520, 'step_order' => 1,
            'description' => 'Сердце острова', 'is_completed' => 0,
        ]);

        $this->searchByButton(520);

        $this->assertSame($this->reward('StrategicCaptureIslandHeart'), $this->gold(520));
        $this->assertSame('cleared', $this->heartStatus());
    }

    // ── ask 3: вся цепочка L20→30 и финал ────────────────────────────────

    public function testTheWholeChainPaysEachStepOnceAndTheFinaleOnce(): void
    {
        $this->searchByButton(530);
        $this->assertSame($this->reward('StrategicCaptureIslandHeart'), $this->gold(530));

        $this->runObjectives(); // L25: Пробуждение
        $this->assertSame(1, (int) ($this->step(530, 'IslandHeartAwakening')['is_completed'] ?? 0));
        $this->runObjectives(); // L28: Откровение → развилка
        $this->assertSame(1, (int) ($this->step(530, 'IslandHeartRevelation')['is_completed'] ?? 0));

        $paidBeforeFork = $this->reward('StrategicCaptureIslandHeart') + $this->reward('IslandHeartAwakening')
            + $this->reward('IslandHeartRevelation');
        $this->assertSame($paidBeforeFork, $this->gold(530));

        $chain   = new QuestChainService();
        $pending = $chain->pendingBranchesForCharacter(530);
        $this->assertCount(1, $pending, 'развилка «судьба острова» ждёт выбора');
        $this->assertCount(3, $pending[0]['options'], 'три пути');
        $byTitle = array_column($pending[0]['options'], null, 'title_en');
        $beacon  = $byTitle['IslandFateBeacon'] ?? null;
        $this->assertIsArray($beacon);
        $this->assertFalse($beacon['locked']);

        $first  = $chain->chooseBranch(530, $beacon['quest_id'], $beacon['fingerprint']);
        $repeat = $chain->chooseBranch(530, $beacon['quest_id'], $beacon['fingerprint']);
        $this->assertTrue($first['ok']);
        $this->assertSame('already_chosen', $repeat['reason']);

        $this->runObjectives(); // L30: финал
        $this->runObjectives(); // повтор крона ничего не платит

        $this->assertSame(1, (int) ($this->step(530, 'IslandFateBeacon')['is_completed'] ?? 0));
        $this->assertNull($this->step(530, 'IslandFateSanctuary'));
        $this->assertNull($this->step(530, 'IslandFateUnity'));
        $this->assertSame($paidBeforeFork + $this->reward('IslandFateBeacon'), $this->gold(530));
    }
}

/**
 * Перехват отправки: caption оседает в свойстве, в сеть ничего не уходит.
 *
 * @internal
 */
final class IslandHeartCapturingHandler extends StrategicLootHandler
{
    public string $caption = '';

    protected function safeSendPhoto($chatId, string $photoPath, string $caption = '', array $extra = []): void
    {
        $this->caption = $caption;
    }
}
