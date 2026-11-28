<?php

namespace App\TaskHandlers;

use App\Attributes\HandlerKey;
use App\Models\CharacterModel;
use App\Models\CharacterBuildingModel;
use App\Models\CharacterTaskModel;
use App\Models\CharacterResourceModel;
use App\Models\ClaimedCellModel;
use App\Models\BuildingModel;
use App\Models\MapModel;
use App\Models\ResourceModel;
use App\Models\TelegramUserModel;
use App\Models\TaskModel;
use App\Models\BiomeModel;
use App\Models\CraftedItemsModel;
use App\Services\Db\ConditionalWriteService;
use App\Services\Db\WriteOutcome;
use App\Services\Display\MarkdownSafe;
use App\Services\Player\Gather\GatherFormulaService;
use App\Services\Player\RobotService;
use App\Services\Telegram\TelegramChatResolver;
use Config\GameBalance;

/**
 * v0.51.21 (F2.9 batch-3): extends BaseTaskHandler (per F2.9 contract).
 * Раніше extends Controller — handler НЕ контроллер.
 * Telegram lazy-init через BaseTaskHandler::telegram(),
 * Request::sendMessage/sendPhoto → safeSendMessage/safeSendPhoto.
 * `handle(array $task)` → `handle(array $task = []): void` (TaskHandlerInterface signature).
 */
#[HandlerKey(
    key: 'complete_robot_gathering',
    displayName: 'Завершение сбора роботом',
    description: 'Робот-сборщик: добывает ресурсы с заявленных клеток (claimed_cells) вокруг базы.',
)]
class CompleteRobotGatheringHandler extends BaseTaskHandler
{
    /** W28 (ADR-083) — рутинное завершение задачи: при активном killswitch уведомление шлётся тихо (disable_notification). */
    protected function isRoutineNotification(): bool
    {
        return true;
    }

    /** Fallback building_id, если RoboticsWorkshop не найден в `buildings`. Infra-константа, не balance. */
    private const FALLBACK_WORKSHOP_ID = 9;

    protected $characterModel;
    protected $characterBuildingModel;
    protected $characterTaskModel;
    protected $characterResourceModel;
    protected $claimedCellModel;
    protected $buildingModel;
    protected $mapModel;
    protected $resourceModel;
    protected $telegramUserModel;
    protected $taskModel;
    protected $biomeModel;

    private int $workshopBuildingId;
    private GameBalance $cfg;
    private RobotService $robotService;
    /** relic-option-a-1128: рычаг добычи реликвий — тот же, что у добычи персонажа. */
    private GatherFormulaService $formula;

    /**
     * F2.10 wire-in (v0.51.4): RANDOM_PERCENT (±20% yield variance) читається
     * через config('GameBalance')->robotGatheringRandomPercent.
     * FALLBACK_WORKSHOP_ID — private const (infra fallback, не balance).
     *
     * v0.51.21 (F2.9 batch-3): Telegram init removed (lazy через BaseTaskHandler).
     */
    public function __construct(?GameBalance $cfg = null, ?RobotService $robotService = null, ?GatherFormulaService $formula = null)
    {
        $this->cfg = $cfg ?? config('GameBalance');
        // V18 (ADR-049): tier-множители + random_percent — через RobotService (GameSettings).
        $this->robotService = $robotService ?? new RobotService();
        $this->formula      = $formula ?? new GatherFormulaService();

        $this->characterModel         = new CharacterModel();
        $this->characterBuildingModel = new CharacterBuildingModel();
        $this->characterTaskModel     = new CharacterTaskModel();
        $this->characterResourceModel = new CharacterResourceModel();
        $this->claimedCellModel       = new ClaimedCellModel();
        $this->buildingModel          = new BuildingModel();
        $this->mapModel               = new MapModel();
        $this->resourceModel          = new ResourceModel();
        $this->telegramUserModel      = new TelegramUserModel();
        $this->taskModel              = new TaskModel();
        $this->biomeModel             = new BiomeModel();

        // Ищем RoboticsWorkshop
        $ws = $this->buildingModel->where('name_en', 'RoboticsWorkshop')->first();
        $this->workshopBuildingId = $ws ? (int)$ws['id'] : self::FALLBACK_WORKSHOP_ID;
    }

    /**
     * @param array<string,mixed> $task — запис з character_tasks
     *                                    (id, character_id, start_time, end_time, task_settings).
     */
    public function handle(array $task = []): void
    {
        // 1) Статус задачи не пишем: Worker уже атомарно перевёл её `in_work → completed`
        // до вызова handle() (s2-conditional-writes F24; единственный вызывающий — Worker).

        // 2) Ищем персонажа
        $character = $this->characterModel->find($task['character_id']);
        if (!$character) {
            return;
        }

        // 2.1) Чат для отчёта. Web-only персонаж без Telegram (ADR-188) → null: добыча всё равно
        // зачисляется ниже, отправки (sendTextOnly/sendPhotoWithCaption) пропускаются.
        $chatId = (new TelegramChatResolver())->chatIdForCharacter((int) $character['id']);

        // Story chat-requests-batch-01: имя робота из того же резолвера
        // crafted_item_id, что и tier-бонусы (resolveRobotNameEn ниже) —
        // все тексты отчёта подписываются именем реально запущенной машины,
        // а не зашитым «Робот-добытчик». Не нашлось — нейтральное «Робот».
        $robotName = $this->resolveRobotDisplayName($task);

        // 3) База
        // multibase-picker-05: задание несёт `base_cell` базы запуска — копаем вокруг неё,
        // если она всё ещё активная база персонажа. Нет ключа (легаси) или база с тех пор
        // заброшена/перенесена — прежнее правило ниже (v0.51.30: не ронять сбор).
        $launchCell = $this->resolveLaunchBaseCell($task);
        $baseRow    = null;
        if ($launchCell !== null) {
            $baseRow = (new ClaimedCellModel())
                ->where('character_id', $character['id'])
                ->where('map_cell_id', $launchCell)
                ->where('status', 'active')
                ->first();
        }
        $usesLaunchBase = is_array($baseRow);
        if (!$usesLaunchBase) {
            // multibase-picker-09: детерминированно — активная база с наименьшим `id`.
            $baseRow = $this->claimedCellModel
                ->where('character_id', $character['id'])
                ->where('status', 'active')
                ->orderBy('id', 'ASC')
                ->first();
        }
        if (!$baseRow) {
            $this->sendTextOnly($chatId, "⚙ *{$robotName} вернулся...*\nНо базы тут нет, всё потеряно!");
            return;
        }

        // 4) Ячейка базы
        $mapRec = $this->mapModel->find($baseRow['map_cell_id']);
        if (!$mapRec) {
            $this->sendTextOnly($chatId, "⚙ *{$robotName} вернулся...*\nНо базы тут нет, всё потеряно!");
            return;
        }
        $baseCellNumber = (int)$mapRec['cell_number'];
        $baseLabel      = $this->baseLabel($baseRow, $mapRec);

        // 5) Мастерская => уровень
        // v0.51.30 fix (Bug #8): drop `map_cell_id` filter — інконсистентно з
        // StartRobotGatheringAction (line 126-129) яка не фільтрує по cell.
        // Якщо user moved base / built another base / has multiple workshops —
        // completion handler знаходить workshop на старому cell і фейлить.
        // Reported у Bugs-info: "Робот-добытчик прибыл / Мастерская
        // робототехники отсутствует" хоча у user'а вона є у списку построек.
        // multibase-picker-05: при живой базе запуска сначала берём Мастерскую ЭТОЙ базы;
        // не нашлась (снесли после запуска) — прежний поиск без клетки, не обнуляем сбор.
        $workshop = null;
        if ($usesLaunchBase) {
            $workshop = (new CharacterBuildingModel())
                ->where('character_id', $character['id'])
                ->where('building_id', $this->workshopBuildingId)
                ->where('map_cell_id', $baseCellNumber)
                ->orderBy('level', 'DESC')
                ->first();
        }
        if (!$workshop) {
            $workshop = $this->characterBuildingModel
                ->where('character_id', $character['id'])
                ->where('building_id', $this->workshopBuildingId)
                ->first();
        }
        if (!$workshop) {
            $this->sendTextOnly($chatId, "⚙ *{$robotName} прибыл*\nНо 🤖 Мастерская робототехники отсутствует — без неё робот не разгружает добычу.\nПострой её: 🏠 База → 🏗 Строить.");
            return;
        }
        $workshopLevel = (int)$workshop['level'];

        // 6) Сколько часов прошло
        $startTime  = strtotime($task['start_time']);
        $endTime    = strtotime($task['end_time']);
        $now        = time();
        $actualEnd  = min($endTime, $now);
        $hoursSpent = max(0, ($actualEnd - $startTime) / 3600);

        // V18 (ADR-049): какой робот запущен → tier-бонусы (T2 Промышленник:
        // +extra_cells к охвату, ×yield_multiplier к выходу). T1/неизвестный → 0/1.0.
        $robotNameEn = $this->resolveRobotNameEn($task);
        $extraCells  = $this->robotService->gatheringExtraCellsFor($robotNameEn);
        $yieldMult   = $this->robotService->gatheringYieldMultiplierFor($robotNameEn);

        // 7) Собираем ячейки BFS
        $desiredCellsCount = max(1, $workshopLevel + $extraCells);
        $uniqueCells = $this->getLimitedCells($baseCellNumber, $desiredCellsCount);

        if (empty($uniqueCells)) {
            $this->sendTextOnly($chatId, "⚙ *{$robotName} завершил работу*, но не удалось собрать ни одной ячейки?");
            return;
        }

        // Подсчёт ячеек по биомам
        $biomeCellCounts = [];
        $totalCells      = 0;
        foreach ($uniqueCells as $cellNum) {
            $row = $this->mapModel->where('cell_number', $cellNum)->first();
            if (!$row) {
                continue;
            }
            $bId = (int)$row['biome_id'];
            if (!isset($biomeCellCounts[$bId])) {
                $biomeCellCounts[$bId] = 0;
            }
            $biomeCellCounts[$bId]++;
            $totalCells++;
        }
        if ($totalCells <= 0) {
            $this->sendTextOnly($chatId, "⚙ *{$robotName} завершил работу*, но нет доступных ячеек?");
            return;
        }

        // 8) Расчёт ресурсов
        $biomeGroupedResources = [];
        $minRarity = max(1, 10 - ($workshopLevel - 1));
        // robot-gather-level-1128: только ресурсы по уровню персонажа (общее правило с событием и добычей).
        // Фильтр оставил биом пустым — пустая карта, ниже обычный путь «ничего не собрано».
        $characterLevel = (int) $character['level'];

        foreach ($biomeCellCounts as $bId => $bCount) {
            $biomeId   = (int) $bId;
            $available = $this->resourceModel
                ->withinCharacterLevel($characterLevel)
                ->where('rarity >=', $minRarity)
                ->where('rarity <=', 10)
                ->where("FIND_IN_SET({$biomeId}, biome_id) > 0", null, false)
                ->findAll();

            $resMap = $this->calculateBiomeResources($available, $hoursSpent);
            $ratio  = $bCount / $totalCells;
            foreach ($resMap as $rId => $val) {
                // V18 (ADR-049): yieldMult = T2 Промышленник (×1.5), иначе ×1.0.
                $val *= $ratio * $yieldMult;
                // relic-option-a-1128: реликвии × gather.relic_yield_multiplier (1.0 → прежний round()).
                $resMap[$rId] = $this->formula->roundGatherAmount((int) $rId, (float) $val);
            }
            $biomeGroupedResources[$bId] = $resMap;
        }

        // Проверяем, всё ли нули
        $allZero = true;
        foreach ($biomeGroupedResources as $rMap) {
            foreach ($rMap as $val) {
                if ($val > 0) {
                    $allZero = false;
                    break 2;
                }
            }
        }

        // Если ничего не добыли
        if ($allZero) {
            $this->sendTextOnly($chatId, "⚙ *{$robotName} завершил работу*, но ничего не собрано.");
            return;
        }

        // Сохраняем — относительной записью (s2-conditional-writes F24, ADR-181): прочитанное
        // количество в UPDATE не участвует, параллельная выдача в ту же строку не теряется.
        foreach ($biomeGroupedResources as $bId=>$resMap) {
            foreach ($resMap as $rId=>$amount) {
                if ($amount<=0) continue;
                $this->awardResource((int) $character['id'], (int) $rId, (int) $amount);
            }
        }

        // Формируем финальное сообщение
        $msg = $this->formatGatheringResultMessage($biomeGroupedResources, $hoursSpent, $workshopLevel, $biomeCellCounts, $robotName, $baseLabel);

        // Проверка длины текста => либо отправить фото, либо только текст
        $safeCaption = $this->sanitizeForTelegram($msg);
        if (mb_strlen($safeCaption, 'UTF-8') > 1000) {
            // Слишком длинно => отправляем только текст
            $this->sendTextOnly($chatId, $msg);
        } else {
            // Отправляем фото + подпись
            $imagePath = base_url('uploads/telegram/craft/standard/robot_gatherer.jpg');
            $this->sendPhotoWithCaption($chatId, $imagePath, $safeCaption);
        }
    }

    /**
     * Зачисление добычи: `quantity = quantity + n` в самую старую строку пары
     * `(id_characters, id_resources)` (у пары нет UNIQUE — инкремент по паре начислил бы
     * в каждый дубль); строки нет — `insertUnique` со всеми NOT NULL-колонками.
     */
    private function awardResource(int $charId, int $resourceId, int $amount): void
    {
        $existing   = $this->characterResourceModel
            ->select('id')
            ->where('id_characters', $charId)
            ->where('id_resources', $resourceId)
            ->orderBy('id', 'ASC')
            ->first();
        $existingId = is_array($existing) && is_numeric($existing['id'] ?? null) ? (int) $existing['id'] : 0;
        $writer     = new ConditionalWriteService();
        if ($existingId > 0
            && $writer->increment('character_resources', ['id' => $existingId], 'quantity', $amount) === WriteOutcome::Applied
        ) {
            return;
        }

        $now     = date('Y-m-d H:i:s');
        $outcome = $writer->insertUnique('character_resources', [
            'id_characters' => $charId,
            'id_resources'  => $resourceId,
            'quantity'      => $amount,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        if ($outcome === WriteOutcome::Refused) {
            $writer->increment('character_resources', ['id_characters' => $charId, 'id_resources' => $resourceId], 'quantity', $amount);
        }
    }

    /**
     * Отправка ТОЛЬКО текста (через safeSendMessage у BaseTaskHandler).
     */
    private function sendTextOnly(?int $chatId, string $rawMessage): void
    {
        if ($chatId === null) {
            return;
        }
        $text = $this->sanitizeForTelegram($rawMessage);
        $this->safeSendMessage($chatId, $text, ['parse_mode' => 'Markdown']);
    }

    /**
     * Отправка фото + подписи (через safeSendPhoto у BaseTaskHandler).
     */
    private function sendPhotoWithCaption(?int $chatId, string $photoUrl, string $caption): void
    {
        if ($chatId === null) {
            return;
        }
        $this->safeSendPhoto($chatId, $photoUrl, $caption, ['parse_mode' => 'Markdown']);
    }

    /**
     * BFS-функция для получения $limit ячеек (или меньше).
     */
    private function getLimitedCells(int $baseCellNumber, int $limit): array
    {
        $result = [];
        $queue  = [];
        $visited= [];

        $result[] = $baseCellNumber;
        $queue[]  = $baseCellNumber;
        $visited[$baseCellNumber] = true;

        while (!empty($queue) && count($result) < $limit) {
            $current = array_shift($queue);
            $neighbors = $this->mapModel->getNeighboringCells($current);
            if (!$neighbors) {
                continue;
            }
            foreach ($neighbors as $n) {
                $nbrCellNum = $n['cell_number'];
                if (!isset($visited[$nbrCellNum])) {
                    $visited[$nbrCellNum] = true;
                    $result[] = $nbrCellNum;
                    $queue[]  = $nbrCellNum;

                    if (count($result) >= $limit) {
                        break 2;
                    }
                }
            }
        }
        return $result;
    }

    /**
     * Расчёт ресурсов для биома (без учёта кол-ва ячеек — это умножается снаружи).
     */
    private function calculateBiomeResources(array $availableResources, float $hoursSpent): array
    {
        $res = [];
        // v0.51.16: yield tables wired-in через GameBalance (admin може ребалансити через .env)
        $baseAt2h = $this->cfg->robotGatheringBaseAt2h;
        $damping  = $this->cfg->robotGatheringLowRarityDamping;
        // V18 (ADR-049): random_percent мигрирован в GameSettings (admin-tunable).
        $rndRange = $this->robotService->gatheringRandomPercent();

        foreach ($availableResources as $r) {
            $rarity= (int)$r['rarity'];
            if (!isset($baseAt2h[$rarity])) {
                continue;
            }
            $base2 = $baseAt2h[$rarity];

            // Вычисляем коэффициент времени
            $timeCoef=0.0;
            if ($hoursSpent<=2) {
                $timeCoef = $hoursSpent/2.0;
            } else {
                if ($rarity>=4) {
                    $timeCoef= $hoursSpent/2.0;
                } else {
                    $k= $damping[$rarity]??1.0;
                    $timeCoef= pow($hoursSpent/2.0, $k);
                }
            }
            $qty= $base2 * $timeCoef;

            // ±20%
            $rnd= rand(-$rndRange,$rndRange);
            $qty*= (1+ $rnd/100.0);

            $final = (int)round($qty);
            if ($final>0) {
                $rId= (int)$r['id'];
                if (!isset($res[$rId])) {
                    $res[$rId] = 0;
                }
                $res[$rId]+= $final;
            }
        }
        return $res;
    }

    /**
     * Формирование итогового текста о добыче.
     */
    private function formatGatheringResultMessage(
        array $biomeGroupedResources,
        float $hoursSpent,
        int   $workshopLevel,
        array $biomeCellCounts,
        string $robotName = 'Робот',
        string $baseLabel = ''
    ): string
    {
        $wh= floor($hoursSpent);
        $mm= floor(($hoursSpent - $wh)*60);
        $timeStr= "{$wh} ч {$mm} мин";

        $msg = "⚙ *{$robotName} завершил работу!* \n\n"
            .($baseLabel !== '' ? "🏠 База: *{$baseLabel}*\n" : '')
            ."⏳ Время сбора: `{$timeStr}`\n"
            ."🏭 Уровень мастерской: *{$workshopLevel}*\n\n"
            ."🎉 *Сводка по биомам:*";

        // v0.51.32 fix (Bug #11): skip biomes без жодного positive ресурсу,
        // skip 0-amount entries inside biome. Раніше — printed empty biome
        // headers + рядки з 0 quantity. Reported у Bugs-info: "форматирования
        // на последних ресах нету" — biome headers без resources внизу.
        // Bonus perf: pre-load усі resources одним запитом замість per-resource find().
        $allResIds = [];
        foreach ($biomeGroupedResources as $rMap) {
            foreach ($rMap as $rId => $amt) {
                if ($amt > 0) {
                    $allResIds[$rId] = true;
                }
            }
        }
        $resourceById = [];
        if (!empty($allResIds)) {
            foreach ($this->resourceModel->whereIn('id', array_keys($allResIds))->findAll() as $r) {
                $resourceById[(int) $r['id']] = $r;
            }
        }

        foreach ($biomeGroupedResources as $bId=>$rMap) {
            // Filter only positive amounts.
            $positive = array_filter($rMap, static fn($amt) => $amt > 0);
            if (empty($positive)) {
                continue;
            }
            $bRow= $this->biomeModel->find($bId);
            $bName= $bRow ? $bRow['name'] : ("Биом#{$bId}");

            $cellCount= $biomeCellCounts[$bId]??1;
            $msg.="\n\n*{$bName}* (ячеек: {$cellCount}):";

            foreach ($positive as $rId=>$amt) {
                $resRow= $resourceById[(int) $rId] ?? null;
                $resName= $resRow ? $resRow['name'] : ("Res#{$rId}");
                $msg.="\n • `{$resName}`: {$amt}";
            }
        }
        $msg.="\n\nУдачи в дальнейших вылазках!";
        return $msg;
    }

    /**
     * Пример «санитизации»/экранирования для Markdown,
     * чтобы избежать ошибок от спецсимволов.
     * Если нужен именно 'MarkdownV2' — расширить список символов.
     */
    private function sanitizeForTelegram(string $text): string
    {
        // Экранируем только самые проблемные символы:
        // *   — жирный / курсив,
        // _   — курсив,
        // `   — блок кода,
        // [   — ссылки.
        //
        // Остальные (, ), ~, >, #, +, -, =, |, {, }, ., ! и т.д. не трогаем.
        // Так не будет лишних слешей перед скобками/восклиц. знаками и т.д.
        //        $charactersToEscape = ['*', '_', '`', '[', ']',];
        //
        //        foreach ($charactersToEscape as $char) {
        //            $text = str_replace($char, '\\' . $char, $text);
        //        }
        return $text;
    }

    /**
     * V18 (ADR-049): name_eng запущенного робота из task_settings.crafted_item_id
     * (StartRobotGatheringAction его пишет). null → старый task / робот не найден →
     * RobotService вернёт нейтральные значения (×1.0 / +0).
     *
     * @param array<string,mixed> $task
     */
    private function resolveRobotNameEn(array $task): ?string
    {
        $raw = $task['task_settings'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['crafted_item_id']) || !is_numeric($decoded['crafted_item_id'])) {
            return null;
        }
        $row  = (new CraftedItemsModel())->find((int) $decoded['crafted_item_id']);
        $name = is_array($row) && isset($row['name_eng']) ? $row['name_eng'] : null;
        return is_string($name) ? $name : null;
    }

    /**
     * multibase-picker-05: клетка базы запуска из `task_settings.base_cell`
     * (StartRobotGatheringAction её пишет). null — легаси-задание без ключа.
     *
     * @param array<string,mixed> $task
     */
    private function resolveLaunchBaseCell(array $task): ?int
    {
        $raw = $task['task_settings'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['base_cell']) || !is_numeric($decoded['base_cell'])) {
            return null;
        }
        $cell = (int) $decoded['base_cell'];
        return $cell > 0 ? $cell : null;
    }

    /**
     * multibase-picker-05: «Имя базы (x, y)» для итога — `MarkdownSafe::name()` +
     * координаты клетки, как в StartRobotGatheringAction::baseLabel().
     *
     * @param array<array-key,mixed> $baseRow строка claimed_cells
     * @param array<array-key,mixed> $mapRec  строка map
     */
    private function baseLabel(array $baseRow, array $mapRec): string
    {
        $campNameRaw = $baseRow['camp_name'] ?? '';
        $name = MarkdownSafe::name(is_scalar($campNameRaw) ? (string) $campNameRaw : '', 'База');
        $xRaw = $mapRec['coordinate_x'] ?? null;
        $yRaw = $mapRec['coordinate_y'] ?? null;
        $x    = is_scalar($xRaw) ? (string) $xRaw : '?';
        $y    = is_scalar($yRaw) ? (string) $yRaw : '?';

        return "{$name} ({$x}, {$y})";
    }

    /**
     * Story chat-requests-batch-01: отображаемое имя робота (`name_rus`) для
     * текста отчёта — тот же резолвер `task_settings.crafted_item_id`, что и
     * `resolveRobotNameEn()` выше. Строка не нашлась / имя пустое — нейтральное
     * «Робот» (Non-goals: не подставлять чужое имя).
     *
     * Ревью-довесок: имя из БД идёт в legacy-`parse_mode: 'Markdown'` внутри
     * `*{$robotName}*` — непарные `*`/`_` в `name_rus` валят парсинг ВСЕГО
     * сообщения (400 → тихий не-сенд, см. `MarkdownSafe`-докблок). Санитайзим
     * здесь, в одной точке — все 7 мест использования `$robotName` в файле
     * получают уже безопасную строку. Санитайзинг может сам обнулить имя
     * (например, «___») — тогда тот же фолбэк «Робот», не пустая строка.
     *
     * @param array<string,mixed> $task
     */
    private function resolveRobotDisplayName(array $task): string
    {
        $raw = $task['task_settings'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return 'Робот';
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['crafted_item_id']) || !is_numeric($decoded['crafted_item_id'])) {
            return 'Робот';
        }
        $row  = (new CraftedItemsModel())->find((int) $decoded['crafted_item_id']);
        $name = is_array($row) && isset($row['name_rus']) ? $row['name_rus'] : null;
        if (!is_string($name) || $name === '') {
            return 'Робот';
        }
        $safe = MarkdownSafe::text($name);
        return $safe !== '' ? $safe : 'Робот';
    }
}
