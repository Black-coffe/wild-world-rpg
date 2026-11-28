<?php

declare(strict_types=1);

namespace App\TaskHandlers\Objects;

use App\Attributes\HandlerKey;
use App\Entities\ResourceEntity;
use App\Models\BiomeWorldObjectMapModel;
use App\Models\CharacterModel;
use App\Models\CraftedItemsLogModel;
use App\Models\CraftedItemsModel;
use App\Models\QuestModel;
use App\Models\ResourceModel;
use App\Models\TelegramUserModel;
use App\Services\Db\ConditionalWriteService;
use App\Services\Db\WriteOutcome;
use App\Services\Endgame\EndgameProgressionService;
use App\Services\Inventory\WeaponGrantService;
use App\Services\World\StrategicObjectService;
use Config\Database;

/**
 * v0.51.109 — Strategic objects content phase (Bunker / Technopark / GhostCity).
 *
 * Generic auto-loot handler з discovery_tools check.
 * Усі 3 strategic objects (Бункер, Технопарк, Город-призрак) використовують
 * цей handler. Object-specific config (name/loot/photo) береться з world_objects DB.
 *
 * Pattern combines:
 *  - ToolkitHandler (auto-loot processDiscovery)
 *  - ClosedWarehouseHandler (discovery_tools check + insufficient-tools fallback)
 *  - Rich announcement з photo (per-object via convention path).
 *
 * Photo convention: `public/uploads/telegram/objects/{name_en_lowercase}.jpg`.
 * Якщо файл відсутній — Telegram safeSendPhoto fallback'ить на text-only.
 */
#[HandlerKey(
    key: 'world_object_strategic_loot',
    displayName: 'World-object: Стратегический лут (универсал)',
    description: 'Discovery handler для 3 strategic-объектов: Bunker / Technopark / GhostCity (auto-loot с discovery_tools check, per-object config из world_objects DB).',
)]
class StrategicLootHandler extends BaseObjectHandler implements ObjectHandlerInterface
{
    private TelegramUserModel $telegramUserModel;
    private CraftedItemsLogModel $craftedItemsLogModel;
    private CraftedItemsModel $craftedItemsModel;
    private BiomeWorldObjectMapModel $biomeWorldObjectMapModel;
    private ResourceModel $resourceModel;
    private CharacterModel $characterModel;
    private EndgameProgressionService $endgameService;
    private QuestModel $questModel;
    private WeaponGrantService $weaponGrantService;

    public function __construct()
    {
        $this->telegramUserModel        = new TelegramUserModel();
        $this->craftedItemsLogModel     = new CraftedItemsLogModel();
        $this->craftedItemsModel        = new CraftedItemsModel();
        $this->biomeWorldObjectMapModel = new BiomeWorldObjectMapModel();
        $this->resourceModel            = new ResourceModel();
        $this->characterModel           = new CharacterModel();
        $this->endgameService           = new EndgameProgressionService();
        $this->questModel               = new QuestModel();
        $this->weaponGrantService       = new WeaponGrantService();
    }

    public function handle($object, $cell, $character): void
    {
        // ADR-129 — callback-вход StrategicSearchAction передаёт CharacterEntity, тогда как
        // march-путь (ObjectDiscoveryService) исторически передаёт массив. Внутренние методы
        // (sendInsufficientToolsMessage / awardContents) строго типизированы `array $character`
        // → Entity ронял TypeError (поймано живым Tier-3 тапом, ADR-129). Нормализуем Entity→array
        // на входе: массив-вызовы не затронуты (is_object=false → ветка пропускается).
        if (is_object($character) && method_exists($character, 'toArray')) {
            $character = $character->toArray();
        }

        // d3-on-islandheart-1128, ревью раунд 2: повторный находчик «Сердца» не лутает его снова и не уводит
        // единственный объект мира на 48 ч — строка остаётся `active` тем, кто ещё не нашёл.
        $charIdForGate = is_numeric($character['id'] ?? null) ? (int) $character['id'] : 0;
        if ((new StrategicObjectService())->alreadyFoundBy($object, $charIdForGate)) {
            $this->sendAlreadyFoundMessage($object, $character);
            return;
        }

        // d3-on-islandheart-1128 S1: гейт уровня до любого лута — объект не трогаем, он остаётся тем, кто дорос.
        $lock = $this->levelLock($object, $character);
        if ($lock !== null) {
            $this->sendLevelLockMessage($object, $character, $lock['min_level'], $lock['level']);
            return;
        }

        $requiredTools = json_decode($object['discovery_tools'] ?? '[]', true) ?: [];

        // Tool check (якщо потребно)
        if (!empty($requiredTools[0])) {
            $rawCharId = $character['id'] ?? null;
            $charId    = is_numeric($rawCharId) ? (int) $rawCharId : 0;
            foreach ($requiredTools[0] as $itemName => $quantity) {
                $item = $this->craftedItemsLogModel->getItemByNameEngAndCharacterId($itemName, $charId);
                if (!$item || $item['quantity'] < $quantity) {
                    $this->sendInsufficientToolsMessage($object, $character, $requiredTools[0]);
                    return;
                }
            }
        }

        // d3-on-islandheart-1128, ревью раунд 2: строку объекта забирает ровно один поиск — условный
        // перевод `active` → `cleared` ДО лута и статов. Двойной тап или два игрока в одно мгновение с одним
        // снимком строки: второй получает 0 строк и «уже обыскали». Для всех стратегических объектов: оба входа
        // (кнопка и поход) отдают только `active`-строки, так что меняется лишь исход проигравшего гонку.
        if (! $this->claimObjectRow($object)) {
            $this->sendAlreadySearchedMessage($object, $character);
            return;
        }

        // XP bump за стратегічну знахідку (більше ніж warehouse — strategic value).
        // Fix 2026-07-13 (клас lost-update): атомарний relative-UPDATE від свіжих
        // значень (CharacterStatsService), а не від снапшота задачі.
        (new \App\Services\Player\CharacterStatsService())->adjust((int) $character['id'], [
            'experience' => 0.5,
            'strength'   => 0.15,
            'agility'    => 0.05,
            'intellect'  => 0.20,
        ]);

        // Auto-loot.
        $contents = json_decode($object['contents'] ?? '[]', true) ?: [];
        $foundItems = $this->awardContents($character, $contents[0] ?? [], $object);

        // v0.51.112 endgame hook: strategic discovery → faction score.
        if (isset($object['name_en']) && is_string($object['name_en'])) {
            $this->endgameService->recordStrategicObjectDiscovery($object['name_en']);

            // v0.51.117 quest hook: auto-complete matching strategic capture quest.
            $this->checkStrategicCaptureQuest($object['name_en'], (int) $character['id']);
        }

        // Rich announcement.
        $this->sendDiscoveryMessage($object, $character, $foundItems);
    }

    /**
     * Ревью раунд 2 — забрать активную строку `biome_world_object_map` этого объекта на этой клетке:
     * `active` → `cleared` условным UPDATE ({@see ConditionalWriteService::transitionIfCurrent()}), затем
     * `updated_at` — от него генератор отсчитывает 48 ч «Сердца» (S2). false — строку уже забрал другой поиск
     * (или её нет): ни лута, ни статов, ни цепочки.
     *
     * @param array<string, mixed> $object
     */
    private function claimObjectRow(array $object): bool
    {
        $rawWorldObjectId = $object['world_object_id'] ?? $object['id'] ?? null;
        $worldObjectId    = is_numeric($rawWorldObjectId) ? (int) $rawWorldObjectId : 0;
        $mapId            = is_numeric($object['map_id'] ?? null) ? (int) $object['map_id'] : 0;

        $row = $this->biomeWorldObjectMapModel
            ->where('world_object_id', $worldObjectId)
            ->where('map_id', $mapId)
            ->where('status', 'active')
            ->orderBy('id', 'ASC')
            ->first();
        $rowId = is_array($row) && is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
        if ($rowId === 0) {
            return false;
        }

        $outcome = (new ConditionalWriteService())->transitionIfCurrent('biome_world_object_map', $rowId, 'status', 'active', 'cleared');
        if ($outcome !== WriteOutcome::Applied) {
            return false;
        }

        Database::connect()->table('biome_world_object_map')->where('id', $rowId)->update(['updated_at' => date('Y-m-d H:i:s')]);

        return true;
    }

    /**
     * Выдаёт каждую строку `contents` и возвращает только реально выданное (H6.1): ключ, которому
     * нет ресурса / предмета / оружия, не попадает в находку и пишет ERROR с объектом и ключом.
     *
     * @param array<string, mixed> $character
     * @param array<string, mixed> $contents
     * @param array<string, mixed> $object
     * @return array{resources: array<string, int>, crafted_items: array<string, int>, weapons: list<array{name: string, qty: int}>}
     */
    private function awardContents(array $character, array $contents, array $object = []): array
    {
        $foundResources = [];
        $foundCrafted   = [];
        $foundWeapons   = [];
        $charId         = is_numeric($character['id'] ?? null) ? (int) $character['id'] : 0;

        if (isset($contents['resources']) && is_array($contents['resources'])) {
            foreach ($contents['resources'] as $resourceName => $maxAmount) {
                $resourceName = (string) $resourceName;
                $randomAmount = rand(1, max(1, is_numeric($maxAmount) ? (int) $maxAmount : 1));
                if ($this->resourceModel->addOrIncreaseResource($charId, $resourceName, $randomAmount) === false) {
                    $this->logMiss($object, 'resources', $resourceName);
                    continue;
                }
                $foundResources[$resourceName] = $randomAmount;
            }
        }

        if (isset($contents['crafted_items']) && is_array($contents['crafted_items'])) {
            foreach ($contents['crafted_items'] as $itemName => $maxAmount) {
                $itemName     = (string) $itemName;
                $randomAmount = rand(1, max(1, is_numeric($maxAmount) ? (int) $maxAmount : 1));
                if ($this->craftedItemsModel->addOrIncreaseItem($charId, $itemName, $randomAmount) !== true) {
                    $this->logMiss($object, 'crafted_items', $itemName);
                    continue;
                }
                $foundCrafted[$itemName] = $randomAmount;
            }
        }

        // H6.1: оружие (Бункер) — тем же upsert'ом, что PvE-лут: полная прочность, не экипировано.
        if (isset($contents['weapons']) && is_array($contents['weapons'])) {
            foreach ($contents['weapons'] as $weaponName => $maxAmount) {
                $weaponName   = (string) $weaponName;
                $randomAmount = rand(1, max(1, is_numeric($maxAmount) ? (int) $maxAmount : 1));
                $granted      = $this->weaponGrantService->grantByNameEn($charId, $weaponName, $randomAmount);
                if ($granted === null) {
                    $this->logMiss($object, 'weapons', $weaponName);
                    continue;
                }
                $foundWeapons[] = ['name' => $granted['name'], 'qty' => $randomAmount];
            }
        }

        return ['resources' => $foundResources, 'crafted_items' => $foundCrafted, 'weapons' => $foundWeapons];
    }

    /**
     * @param array<string, mixed> $object
     */
    private function logMiss(array $object, string $section, string $key): void
    {
        $objectKey = is_string($object['name_en'] ?? null) ? $object['name_en'] : 'unknown';
        log_message('error', "StrategicLootHandler: {$objectKey} {$section} key {$key} not granted (no matching row)");
    }

    /**
     * @param array{resources: array<string, int>, crafted_items: array<string, int>, weapons?: list<array{name: string, qty: int}>} $foundItems
     */
    private function sendDiscoveryMessage(array $object, array $character, array $foundItems): void
    {
        $tg = $this->telegramUserModel->find($character['telegram_user_id']);
        if (!$tg || empty($tg['telegram_id'])) {
            log_message('error', "StrategicLootHandler: no telegram_id for character_id={$character['id']}");
            return;
        }

        $name        = $object['name'] ?? 'Стратегический объект';
        $description = $object['description'] ?? '';

        $msg  = "🏛 *Найден стратегический объект!*\n";
        $msg .= "📍 *{$name}*\n\n";
        if ($description !== '') {
            $msg .= "_{$description}_\n\n";
        }

        if (!empty($foundItems['resources'])) {
            $msg .= "📦 *Добытые ресурсы:*\n";
            foreach ($foundItems['resources'] as $resName => $qty) {
                // ResourceModel::$returnType = ResourceEntity (не массив): is_array() тут всегда
                // было ложно, и в находку утекал сырой name_en («Crops» вместо «Зерновые культуры»).
                $resRow = $this->resourceModel->where('name_en', $resName)->first();
                $resNameRus = $resRow instanceof ResourceEntity && $resRow->name !== ''
                    ? $resRow->name
                    : $resName;
                $msg .= "— *{$resNameRus}*: {$qty} шт.\n";
            }
            $msg .= "\n";
        }

        if (!empty($foundItems['crafted_items'])) {
            $msg .= "🛠 *Добытые предметы:*\n";
            foreach ($foundItems['crafted_items'] as $itemName => $qty) {
                $itemRow = $this->craftedItemsModel->getRowByName($itemName);
                $itemNameRus = is_array($itemRow) && isset($itemRow['name_rus']) && is_string($itemRow['name_rus'])
                    ? $itemRow['name_rus']
                    : $itemName;
                $msg .= "— *{$itemNameRus}*: {$qty} шт.\n";
            }
            $msg .= "\n";
        }

        $foundWeapons = $foundItems['weapons'] ?? [];
        if ($foundWeapons !== []) {
            $msg .= "⚔️ *Добытое оружие:*
";
            foreach ($foundWeapons as $weapon) {
                $msg .= "— *{$weapon['name']}*: {$weapon['qty']} шт.
";
            }
            $msg .= "
";
        }

        if (empty($foundItems['resources']) && empty($foundItems['crafted_items']) && $foundWeapons === []) {
            $msg .= "_Внутри ничего ценного не нашлось..._\n\n";
        }

        $msg .= "💪 Стратегическая находка прокачала твои характеристики!";

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '🎒 Инвентарь', 'callback_data' => 'inventory'],
                    ['text' => '🧑‍🌾 Действия 🛠️', 'callback_data' => 'characterActions'],
                ],
            ],
        ];

        $photoPath = 'uploads/telegram/objects/' . strtolower($object['name_en'] ?? 'strategic') . '.jpg';

        $this->safeSendPhoto(
            $tg['telegram_id'],
            base_url($photoPath),
            $msg,
            ['parse_mode' => 'Markdown', 'reply_markup' => json_encode($keyboard)]
        );
    }

    /**
     * @param array<string, mixed> $object
     * @param array<string, mixed> $character
     * @param array<string, int|string> $requiredTools
     */
    /**
     * v0.51.117: Auto-complete strategic capture quests on object discovery.
     *
     * Looks up `quests` row by title_en='StrategicCapture<NameEn>' (e.g. for
     * Bunker → 'StrategicCaptureBunker'). Якщо character має active step для
     * цього quest з `is_completed=0` — mark complete + give gold reward.
     *
     * Triggers `recordQuestCompletion` через EndgameProgressionService для
     * additional +100 endgame score (на topu strategic discovery's +500).
     */
    private function checkStrategicCaptureQuest(string $objectNameEn, int $characterId): void
    {
        $quest = $this->questModel
            ->where('title_en', 'StrategicCapture' . $objectNameEn)
            ->first();
        if (!is_array($quest)) {
            return;
        }
        $questId = is_numeric($quest['id'] ?? null) ? (int) $quest['id'] : 0;
        $titleEn = is_string($quest['title_en'] ?? null) ? $quest['title_en'] : '';
        $titleRu = is_string($quest['title_ru'] ?? null) ? $quest['title_ru'] : 'Захват объекта';
        $reward  = is_numeric($quest['reward'] ?? null) ? (int) $quest['reward'] : 0;
        if ($questId === 0) {
            return;
        }

        // V12 (ADR-037): discovery сам стартует И завершает capture-квест (шаг создаётся, если его нет).
        // d3-on-islandheart-1128 S1 (ask 2b): золото платится только тому, чья запись шага легла —
        // вставка завершённого шага через UNIQUE (quest_id, character_id), иначе условный перевод
        // открытого шага 0→1. Параллельный тап получает 0 строк и не платит.
        if (! $this->claimCaptureStep($questId, $characterId, $titleRu, $reward)) {
            return; // уже завершён (раньше или параллельно) — без повторной награды.
        }

        // Endgame score for quest completion (+100).
        $this->endgameService->recordQuestCompletion($characterId);

        // V12 (ADR-037): авто-назначить следующий этап цепочки (BunkerArmory и т.п.).
        (new \App\Services\Quest\QuestChainService())->advanceChain($characterId, $titleEn);

        log_message('info', "[StrategicLootHandler] Auto-completed quest {$titleEn} for char_id={$characterId} (+{$reward} gold)");
    }

    /**
     * d3-on-islandheart-1128 S1 — шаг capture-квеста завершён ЭТИМ вызовом, и в той же транзакции
     * начислена награда. false — шаг уже был завершён (повторный поиск или параллельный тап).
     */
    private function claimCaptureStep(int $questId, int $characterId, string $titleRu, int $reward): bool
    {
        $db = Database::connect();
        $db->transBegin();

        try {
            $now     = date('Y-m-d H:i:s');
            $outcome = (new ConditionalWriteService($db))->insertUnique('quest_steps', [
                'quest_id'     => $questId,
                'character_id' => $characterId,
                'step_order'   => 1,
                'description'  => $titleRu,
                'is_completed' => 1,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);

            $claimed = $outcome === WriteOutcome::Applied;
            if (! $claimed) {
                // Строка пары уже есть: квест начат из «Доступных» (шаг открыт) или уже завершён.
                $db->query(
                    'UPDATE ' . $db->prefixTable('quest_steps')
                    . ' SET is_completed = 1, updated_at = ? WHERE quest_id = ? AND character_id = ? AND is_completed = 0',
                    [$now, $questId, $characterId]
                );
                $claimed = $db->affectedRows() === 1;
            }

            if ($claimed && $reward > 0 && ! $this->characterModel->increaseGold($characterId, $reward)) {
                $claimed = false;
            }

            if (! $claimed || $db->transStatus() === false) {
                $db->transRollback();
                $db->resetTransStatus();

                return false;
            }
            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();

            throw $e;
        }

        return true;
    }

    /**
     * d3-on-islandheart-1128 S1 — порог поиска; один хелпер с кнопкой экрана шага (S2):
     * {@see StrategicObjectService::levelLock()}.
     *
     * @param array<string, mixed> $object
     * @param array<string, mixed> $character
     * @return array{min_level: int, level: int}|null null — поиск открыт
     */
    private function levelLock(array $object, array $character): ?array
    {
        $charId = is_numeric($character['id'] ?? null) ? (int) $character['id'] : 0;
        $level  = is_numeric($character['level'] ?? null) ? (int) $character['level'] : 0;

        return (new StrategicObjectService())->levelLock($object, $charId, $level);
    }

    /**
     * Отказ с причиной и путём (`.claude/rules/player-text.md`, молчаливый отказ); caption самодостаточен
     * без фото (media-off).
     *
     * @param array<string, mixed> $object
     * @param array<string, mixed> $character
     */
    private function sendLevelLockMessage(array $object, array $character, int $minLevel, int $level): void
    {
        $tgUserId = is_numeric($character['telegram_user_id'] ?? null) ? (int) $character['telegram_user_id'] : 0;
        $tg       = $tgUserId > 0 ? $this->telegramUserModel->find($tgUserId) : null;
        $chatId   = is_array($tg) && is_numeric($tg['telegram_id'] ?? null) ? (int) $tg['telegram_id'] : 0;
        if ($chatId === 0) {
            $charId = is_numeric($character['id'] ?? null) ? (int) $character['id'] : 0;
            log_message('error', "StrategicLootHandler: no telegram_id for character_id={$charId} (level lock).");
            return;
        }

        $name   = is_string($object['name'] ?? null) && $object['name'] !== '' ? $object['name'] : 'Стратегический объект';
        $nameEn = is_string($object['name_en'] ?? null) ? $object['name_en'] : 'strategic';

        $msg  = "🔒 *{$name}* откроется тебе с {$minLevel} уровня (сейчас {$level}).\n\n";
        $msg .= 'Поднимай уровень — объект останется на месте для тех, кто дорос.';

        $keyboard = [
            'inline_keyboard' => [
                [['text' => '🧑‍🌾 Действия 🛠️', 'callback_data' => 'characterActions']],
            ],
        ];

        $this->safeSendPhoto(
            $chatId,
            base_url('uploads/telegram/objects/' . strtolower($nameEn) . '.jpg'),
            $msg,
            ['parse_mode' => 'Markdown', 'reply_markup' => json_encode($keyboard)]
        );
    }

    /**
     * Ревью раунд 2 — проигравший гонку за одну строку: причина и что делать (`.claude/rules/player-text.md`),
     * caption самодостаточен без фото (media-off).
     *
     * @param array<string, mixed> $object
     * @param array<string, mixed> $character
     */
    private function sendAlreadySearchedMessage(array $object, array $character): void
    {
        $name = is_string($object['name'] ?? null) && $object['name'] !== '' ? $object['name'] : 'Стратегический объект';

        $msg  = "🏛 *{$name}* уже обыскали — кто-то успел раньше тебя.\n\n";
        $msg .= 'Новый объект появится в мире позже — ищи его на карте.';

        $this->sendRefusal($object, $character, $msg, [
            [['text' => '🧑‍🌾 Действия 🛠️', 'callback_data' => 'characterActions']],
        ], 'already searched');
    }

    /**
     * Ревью раунд 2 — повторный находчик «Сердца»: причина и путь к своей цепочке.
     *
     * @param array<string, mixed> $object
     * @param array<string, mixed> $character
     */
    private function sendAlreadyFoundMessage(array $object, array $character): void
    {
        $name = is_string($object['name'] ?? null) && $object['name'] !== '' ? $object['name'] : 'Стратегический объект';

        $msg  = "🌋 Ты уже открыл *{$name}* — оставь его тем, кто ещё не нашёл.\n\n";
        $msg .= 'Твоя цепочка идёт дальше: кнопка «📜 Квесты и задания» ниже.';

        $this->sendRefusal($object, $character, $msg, [
            [
                ['text' => '📜 Квесты и задания', 'callback_data' => 'questAndTask'],
                ['text' => '🧑‍🌾 Действия 🛠️', 'callback_data' => 'characterActions'],
            ],
        ], 'already found');
    }

    /**
     * @param array<string, mixed> $object
     * @param array<string, mixed> $character
     * @param list<list<array{text: string, callback_data: string}>> $rows
     */
    private function sendRefusal(array $object, array $character, string $msg, array $rows, string $why): void
    {
        $tgUserId = is_numeric($character['telegram_user_id'] ?? null) ? (int) $character['telegram_user_id'] : 0;
        $tg       = $tgUserId > 0 ? $this->telegramUserModel->find($tgUserId) : null;
        $chatId   = is_array($tg) && is_numeric($tg['telegram_id'] ?? null) ? (int) $tg['telegram_id'] : 0;
        if ($chatId === 0) {
            $charId = is_numeric($character['id'] ?? null) ? (int) $character['id'] : 0;
            log_message('error', "StrategicLootHandler: no telegram_id for character_id={$charId} ({$why}).");
            return;
        }

        $nameEn = is_string($object['name_en'] ?? null) ? $object['name_en'] : 'strategic';

        $this->safeSendPhoto(
            $chatId,
            base_url('uploads/telegram/objects/' . strtolower($nameEn) . '.jpg'),
            $msg,
            ['parse_mode' => 'Markdown', 'reply_markup' => json_encode(['inline_keyboard' => $rows])]
        );
    }

    private function sendInsufficientToolsMessage(array $object, array $character, array $requiredTools): void
    {
        $tg = $this->telegramUserModel->find($character['telegram_user_id']);
        if (!$tg || empty($tg['telegram_id'])) {
            log_message('error', "StrategicLootHandler: no telegram_id for character_id={$character['id']} (insufficient tools).");
            return;
        }

        $name = $object['name'] ?? 'Стратегический объект';

        $msg  = "🏛 Ты обнаружил *{$name}*, но без специальных инструментов внутрь не пробиться.\n\n";
        $msg .= "🛠 *Тебе нужны:*\n";

        foreach ($requiredTools as $itemName => $quantity) {
            $itemRow = $this->craftedItemsModel->getRowByName($itemName);
            $itemNameRus = is_array($itemRow) && isset($itemRow['name_rus']) && is_string($itemRow['name_rus'])
                ? $itemRow['name_rus']
                : $itemName;
            $inStock = is_array($itemRow) && isset($itemRow['id'])
                ? $this->craftedItemsLogModel
                    ->where('crafted_item_id', (int) $itemRow['id'])
                    ->where('character_id', $character['id'])
                    ->countAllResults()
                : 0;
            $msg .= "— *{$itemNameRus}*: {$quantity} шт. _(в наличии: {$inStock})_\n";
        }

        $msg .= "\n🛒 Скрафти или купи нужные инструменты — и приходи снова.";

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '🎒 Инвентарь', 'callback_data' => 'inventory'],
                    ['text' => '🛒 Магазин',   'callback_data' => 'shop'],
                ],
            ],
        ];

        $photoPath = 'uploads/telegram/objects/' . strtolower($object['name_en'] ?? 'strategic') . '.jpg';

        $this->safeSendPhoto(
            $tg['telegram_id'],
            base_url($photoPath),
            $msg,
            ['parse_mode' => 'Markdown', 'reply_markup' => json_encode($keyboard)]
        );
    }
}
