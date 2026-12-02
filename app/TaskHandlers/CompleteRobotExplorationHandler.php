<?php

namespace App\TaskHandlers;

use App\Attributes\HandlerKey;
use App\Entities\CharacterEntity;
use App\Models\CharacterModel;
use App\Models\CharacterBuildingModel;
use App\Models\ExploredCellsModel;
use App\Services\Telegram\TelegramChatResolver;
use App\Services\Player\PlayerDetectionService;
use App\Services\Player\RobotService;
use App\Models\BuildingModel;
use App\Models\CraftedItemsModel;

/**
 * Обработчик завершения задачи исследования робота.
 *
 * scout-map-reveal-1202: оба режима раскрывают одно компактное пятно кольцами от центра —
 * заданной точки (task_settings.coordinates) или клетки персонажа. Уже разведанное пропускается
 * и не считается; стоп на плановом числе новых клеток или на пределе радиуса
 * `robots.exploration.max_radius` (GameSettings). Текст называет центр и число реально вставленных
 * строк. Раньше запуск без координат шёл «змейкой» на восток до края карты (клетки вдали, не видны
 * на карте 12×12), а запуск по координатам считал уже открытые клетки.
 *
 * scout-launch-centre-1202: запуск без координат сохраняет клетку игрока в task_settings.launch_cell
 * (StartRobotExplorationAction), и пятно открывается вокруг неё, даже если игрок за часы разведки ушёл.
 * Старые задачи без launch_cell (или клетка не нашлась на карте) — центр по-прежнему клетка игрока сейчас.
 *
 * robot-range-cost-1202: запуск по дальним координатам хранит в task_settings долю плана
 * (`range_share`) и расстояние (`range_distance`); здесь план режется до floor(план × доля), но не до 0 (минимум 1 клетка),
 * а итог говорит, сколько заряда съела дорога и как поделился срок: «в пути X ч, на месте Y ч».
 * Задачи без доли — 1.0 (полный план).
 *
 * v0.51.21 (F2.9 batch-3): extends BaseTaskHandler (per F2.9 contract).
 * Раніше extends Controller — handler НЕ контроллер.
 * Telegram lazy-init через BaseTaskHandler::telegram(), Request::sendMessage → safeSendMessage.
 * `handle($task)` → `handle(array $task = []): void` (TaskHandlerInterface signature).
 *
 * v0.51.24 (C/F6 expansion): roboticsExplorationCellsBase + cellsPerLevel читаються
 * через config('GameBalance'). Раніше hardcoded `50 + (level-1) * 10` formula.
 */
#[HandlerKey(
    key: 'complete_robot_exploration',
    displayName: 'Завершение разведки роботом',
    description: 'Робот-разведчик: открывает компактное пятно карты кольцами вокруг точки запуска или заданной точки (до предела радиуса).',
)]
class CompleteRobotExplorationHandler extends BaseTaskHandler
{
    /** W28 (ADR-083) — рутинное завершение задачи: при активном killswitch уведомление шлётся тихо (disable_notification). */
    protected function isRoutineNotification(): bool
    {
        return true;
    }

    private PlayerDetectionService $playerDetectionService;
    private RobotService $robotService;

    public function __construct(?RobotService $robotService = null)
    {
        // V18 (ADR-049): cells_base/per_level + tier-множитель читаются через
        // RobotService (GameSettings, ADR-024) вместо Config\GameBalance.
        $this->robotService = $robotService ?? new RobotService();
        // Сервис обнаружения ближайших игроков (PvP-логика)
        $this->playerDetectionService = new PlayerDetectionService();
    }

    /**
     * Основной метод, вызываемый при завершении задачи (character_tasks).
     *
     * @param array<string,mixed> $task — запись из character_tasks (з полями id, character_id, start_time, end_time, task_settings).
     */
    public function handle(array $task = []): void
    {
        // 1) Подключаем модели
        $characterModel          = new CharacterModel();
        $characterBuildingModel  = new CharacterBuildingModel();
        $exploredCellsModel      = new ExploredCellsModel();

        // 2) Статус задачи не пишем: Worker уже атомарно перевёл её `in_work → completed`
        // до вызова handle() (s2-conditional-writes F24; единственный вызывающий — Worker).

        // 3) Получаем персонажа и Telegram-данные
        $character = $characterModel->find($task['character_id']);
        if (! $character instanceof CharacterEntity) {
            log_message('error', 'Не найден персонаж при закрытии задачи исследования.');
            return;
        }

        // 4) Вычисляем, сколько часов прошло
        $startTime  = strtotime($task['start_time']);
        $endTime    = strtotime($task['end_time']);
        $hoursSpent = max(0, ($endTime - $startTime) / 3600);

        // 5) Уровень Мастерской робототехники.
        // V18 (ADR-049) FIX: раньше искали building_id=999 (placeholder) → уровень
        // всегда = 1, а per-level cells-rate был МЁРТВ (на L10 робот открывал ~3000
        // клеток вместо задуманных ~8400). Резолвим по name_en (как gathering-хендлер).
        $workshopLevel      = 1;
        $workshopRow        = (new BuildingModel())->where('name_en', 'RoboticsWorkshop')->first();
        $workshopBuildingId = is_array($workshopRow) && isset($workshopRow['id']) && is_numeric($workshopRow['id'])
            ? (int) $workshopRow['id']
            : 9;
        $roboticsWorkshop = $characterBuildingModel
            ->where('character_id', $character->id)
            ->where('building_id', $workshopBuildingId)
            ->first();
        if ($roboticsWorkshop) {
            $lvlRaw        = $roboticsWorkshop['level'] ?? 1;
            $workshopLevel = is_numeric($lvlRaw) ? (int) $lvlRaw : 1;
        }

        // 6) План: часы × (base + (level-1)×perLevel) × tier-множитель робота (V18, ADR-049: T2 Разведчик →
        // больше клеток). Тот же хелпер RobotService считает «≈M из N» в превью запуска (robot-range-cost-1202).
        $robotNameEn  = $this->resolveRobotNameEn($task);
        $plannedCells = $this->robotService->explorationPlannedCells($hoursSpent, $workshopLevel, $robotNameEn);

        // robot-range-cost-1202: дорога до дальней точки съедает часть срока; клеток — пропорционально часам
        // на месте, но не 0 из-за округления. Доля сохранена при запуске (task_settings.range_share); задачи
        // без неё (в полёте до выкатки, запуск «вокруг») — 1.0.
        $range       = $this->resolveRange($task);
        $cellsToOpen = $this->robotService->rangeCells($plannedCells, $range['share']);

        // 7) Центр пятна: заданная точка (task_settings.coordinates), клетка запуска
        // (task_settings.launch_cell, scout-launch-centre-1202) или — у старых задач без неё — клетка персонажа.
        $startCoords = null;
        $launchCell  = null;
        if (!empty($task['task_settings']) && is_string($task['task_settings'])) {
            $settingsArr = json_decode($task['task_settings'], true);
            if (is_array($settingsArr) && isset($settingsArr['coordinates']) && is_array($settingsArr['coordinates'])) {
                $cx = $settingsArr['coordinates']['x'] ?? null;
                $cy = $settingsArr['coordinates']['y'] ?? null;
                if (is_numeric($cx) && is_numeric($cy)) {
                    $startCoords = ['x' => (int) $cx, 'y' => (int) $cy];
                }
            }
            if (is_array($settingsArr) && is_numeric($settingsArr['launch_cell'] ?? null) && (int) $settingsArr['launch_cell'] > 0) {
                $launchCell = (int) $settingsArr['launch_cell'];
            }
        }

        // 8) scout-map-reveal-1202: оба режима — одно компактное пятно кольцами от центра.
        $patch = $this->revealPatch(
            $character,
            $cellsToOpen,
            $exploredCellsModel,
            $task,
            $startCoords,
            $startCoords === null ? $launchCell : null
        );

        // 9) Формируем итоговое сообщение
        $text = $this->formatExplorationResultMessage($patch, $hoursSpent, $cellsToOpen, $startCoords !== null, $range, $plannedCells);

        // 10) Inline-кнопки для дальнейших действий
        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '🧭 Двигаться',  'callback_data' => 'move'],
                    ['text' => '🗺️ Поход', 'callback_data' => 'march'],
                ],
            ]
        ];

        // 11) Отправляем сообщение в Telegram (lazy через BaseTaskHandler). Клетки уже
        // раскрыты выше; web-only персонаж без Telegram (ADR-188) — уведомление пропускаем.
        $chatId = (new TelegramChatResolver())->chatIdForCharacter(is_numeric($task['character_id'] ?? null) ? (int) $task['character_id'] : 0);
        if ($chatId !== null) {
            $this->safeSendMessage($chatId, $text, [
                'parse_mode'   => 'Markdown',
                'reply_markup' => json_encode($keyboard),
            ]);
        }

        // 12) Запускаем PvP-обнаружение
        $this->playerDetectionService->detectNearbyPlayers($character->id);
    }

    /**
     * scout-map-reveal-1202: раскрывает одно компактное пятно вокруг центра.
     *
     * Центр — заданная точка (зажата в границы мира), клетка запуска `$launchCell` (map.cell_number,
     * сохранена при запуске без координат; не нашлась на карте — откат) или текущая клетка персонажа
     * (старые задачи без `launch_cell`). Клетки берутся
     * кольцами от центра, ближние первыми (по квадрату расстояния; внутри кольца — по y, x,
     * детерминированно), в пределах круга радиуса `robots.exploration.max_radius`. Уже
     * разведанные пропускаются и не считаются. Стоп — на `$cellsToOpen` новых клетках или на
     * пределе радиуса. Число в ответе — строки, реально вставленные в `explored_cells`.
     *
     * Один SQL на квадрат (2R+1)² с признаком «уже разведано» через EXISTS по индексу
     * `explored_cells(character_id, map_cell_id)`; дальше — в памяти.
     *
     * @param array<string,mixed>     $task
     * @param array{x:int,y:int}|null $startCoords
     *
     * @return array{center: array{x:int,y:int}|null, opened: int, biomes: list<string>, radius: int, atLaunch: bool}
     */
    private function revealPatch(
        CharacterEntity $character,
        int $cellsToOpen,
        ExploredCellsModel $exploredCellsModel,
        array $task,
        ?array $startCoords,
        ?int $launchCell = null
    ): array {
        $radius = $this->robotService->explorationMaxRadius();
        $result = ['center' => null, 'opened' => 0, 'biomes' => [], 'radius' => $radius, 'atLaunch' => false];

        if ($startCoords !== null) {
            $centerX = max(ExploredCellsModel::WORLD_MIN, min(ExploredCellsModel::WORLD_MAX, $startCoords['x']));
            $centerY = max(ExploredCellsModel::WORLD_MIN, min(ExploredCellsModel::WORLD_MAX, $startCoords['y']));
        } else {
            $launch = $launchCell !== null ? $this->cellCoords($launchCell) : null;
            $centre = $launch ?? $this->cellCoords((int) $character->cell_number);
            if ($centre === null) {
                return $result;
            }
            $result['atLaunch'] = $launch !== null;
            $centerX = $centre['x'];
            $centerY = $centre['y'];
        }
        $result['center'] = ['x' => $centerX, 'y' => $centerY];

        if ($cellsToOpen <= 0) {
            return $result;
        }

        $characterId = $character->id;
        $db          = \Config\Database::connect();
        $query       = $db->query(
            'SELECT m.cell_number, m.coordinate_x, m.coordinate_y, m.biome_id,
                    EXISTS(SELECT 1 FROM explored_cells e WHERE e.character_id = ? AND e.map_cell_id = m.cell_number) AS explored
             FROM map m
             WHERE m.coordinate_x BETWEEN ? AND ? AND m.coordinate_y BETWEEN ? AND ?',
            [
                $characterId,
                max(ExploredCellsModel::WORLD_MIN, $centerX - $radius),
                min(ExploredCellsModel::WORLD_MAX, $centerX + $radius),
                max(ExploredCellsModel::WORLD_MIN, $centerY - $radius),
                min(ExploredCellsModel::WORLD_MAX, $centerY + $radius),
            ]
        );
        if (! $query instanceof \CodeIgniter\Database\BaseResult) {
            return $result;
        }

        $r2         = $radius * $radius;
        $candidates = [];
        $seen       = [];
        $int        = static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0;
        foreach ($query->getResultArray() as $row) {
            if (! is_array($row) || $int($row['explored'] ?? 0) === 1) {
                continue;
            }
            $cn = $int($row['cell_number'] ?? 0);
            if ($cn <= 0 || isset($seen[$cn])) {
                continue;
            }
            $x  = $int($row['coordinate_x'] ?? 0);
            $y  = $int($row['coordinate_y'] ?? 0);
            $d2 = ($x - $centerX) ** 2 + ($y - $centerY) ** 2;
            if ($d2 > $r2) {
                continue;
            }
            $seen[$cn]    = true;
            $candidates[] = ['d2' => $d2, 'x' => $x, 'y' => $y, 'cell' => $cn, 'biome' => $int($row['biome_id'] ?? 0)];
        }
        usort($candidates, static fn (array $a, array $b): int => [$a['d2'], $a['y'], $a['x']] <=> [$b['d2'], $b['y'], $b['x']]);
        $picked = array_slice($candidates, 0, $cellsToOpen);
        if ($picked === []) {
            return $result;
        }

        /** @var array<int,string> $biomesById */
        $biomesById  = [];
        $biomeResult = $db->query('SELECT id, name FROM biomes');
        if ($biomeResult instanceof \CodeIgniter\Database\BaseResult) {
            foreach ($biomeResult->getResultArray() as $b) {
                if (is_array($b) && is_string($b['name'] ?? null)) {
                    $biomesById[$int($b['id'] ?? 0)] = $b['name'];
                }
            }
        }

        $now            = date('Y-m-d H:i:s');
        $telegramUserId = is_numeric($task['telegram_user_id'] ?? null) ? (int) $task['telegram_user_id'] : null;
        $level          = $character->level;
        $rows           = [];
        $biomes         = [];
        foreach ($picked as $c) {
            $rows[] = [
                'character_id'     => $characterId,
                'telegram_user_id' => $telegramUserId,
                'map_cell_id'      => $c['cell'],
                'biome_id'         => $c['biome'],
                'character_level'  => $level,
                'created_at'       => $now,
                'updated_at'       => $now,
            ];
            $biomes[$biomesById[$c['biome']] ?? 'Неизвестный биом'] = true;
        }

        $inserted         = $exploredCellsModel->insertBatch($rows);
        $result['opened'] = is_int($inserted) ? $inserted : 0;
        $result['biomes'] = $result['opened'] > 0 ? array_keys($biomes) : [];

        return $result;
    }

    /**
     * Координаты клетки карты по `map.cell_number`; null — клетки нет.
     *
     * @return array{x:int,y:int}|null
     */
    private function cellCoords(int $cellNumber): ?array
    {
        $q   = \Config\Database::connect()->query(
            'SELECT coordinate_x, coordinate_y FROM map WHERE cell_number = ? LIMIT 1',
            [$cellNumber]
        );
        $row = $q instanceof \CodeIgniter\Database\BaseResult ? $q->getRowArray() : null;
        if (! is_array($row) || ! is_numeric($row['coordinate_x'] ?? null) || ! is_numeric($row['coordinate_y'] ?? null)) {
            return null;
        }

        return ['x' => (int) $row['coordinate_x'], 'y' => (int) $row['coordinate_y']];
    }

    /**
     * Итог разведки: центр пятна и честное число новых клеток; если открыто меньше плана —
     * прямо говорит, что рядом всё разведано, и предлагает другие координаты. Legacy Markdown.
     *
     * robot-range-cost-1202: при доле < 1 говорит, сколько заряда съела дорога, «в пути X ч, на месте Y ч»
     * (на месте = H × доля) и каков был полный план.
     *
     * @param array{center: array{x:int,y:int}|null, opened: int, biomes: list<string>, radius: int, atLaunch: bool} $patch
     * @param array{share: float, distance: int|null}                                                           $range
     */
    private function formatExplorationResultMessage(
        array $patch,
        float $hoursSpent,
        int $cellsToOpen,
        bool $byCoordinates,
        array $range = ['share' => 1.0, 'distance' => null],
        ?int $plannedCells = null
    ): string {
        $opened = $patch['opened'];

        $wholeHours = floor($hoursSpent);
        $minutes    = floor(($hoursSpent - $wholeHours) * 60);

        $msg = "🚀 *Исследование роботом завершено!* 🤖\n\n"
            . "Задача длилась примерно: `{$wholeHours} ч {$minutes} мин`.\n";

        if ($patch['center'] !== null) {
            $c    = $patch['center'];
            $msg .= match (true) {
                $byCoordinates      => "Робот разведал район вокруг точки *X={$c['x']}, Y={$c['y']}*.\n",
                $patch['atLaunch']  => "Робот разведал район вокруг точки запуска: *X={$c['x']}, Y={$c['y']}*.\n",
                // Старая задача без сохранённой клетки запуска — центр там, где игрок сейчас.
                default             => "Робот разведал район вокруг тебя: *X={$c['x']}, Y={$c['y']}*.\n",
            };
        }
        $msg .= "Новых клеток на карте: *{$opened}*\n";

        if ($range['share'] < 1.0) {
            $ate     = (int) round((1.0 - $range['share']) * 100);
            $ateText = $ate >= 1 ? "*{$ate}%*" : '*меньше 1%*';
            $road    = $range['distance'] !== null ? "Дорога до точки (*{$range['distance']}* " . RobotService::cellsWord($range['distance']) . ")" : 'Дорога до точки';
            $full    = $plannedCells ?? $cellsToOpen;
            $split   = $this->robotService->rangeHours($hoursSpent, $range['share']);
            $msg    .= "🔋 {$road} съела {$ateText} заряда: в пути *" . RobotService::formatHours($split['road'])
                . ' ч*, на месте *' . RobotService::formatHours($split['site']) . " ч*; "
                . "план — *{$cellsToOpen}* " . RobotService::cellsWord($cellsToOpen) . " вместо *{$full}*.\n";
        }

        if ($opened < $cellsToOpen) {
            $msg .= $opened === 0
                ? "\nРядом всё уже разведано: в пределах дальности робота новых клеток не нашлось. "
                : "\nРядом почти всё уже разведано: в пределах дальности робота нашлось только *{$opened}* из *{$cellsToOpen}* запланированных. ";
            $msg .= "Чтобы открыть больше, запусти робота по другим координатам.\n";
        }

        if ($patch['biomes'] !== []) {
            $msg .= "\nСреди них встречаются биомы:\n";
            foreach ($patch['biomes'] as $b) {
                $msg .= " - *{$b}*\n";
            }
            $msg .= "\n🗺 Открытые клетки уже видны на карте вокруг этой точки.";
        }

        return rtrim($msg, "\n");
    }

    /**
     * robot-range-cost-1202: доля плана и расстояние, сохранённые при запуске по координатам.
     * Нет доли / не число → 1.0; доля зажата в [0, 1] — сохранённое значение не раздувает план.
     *
     * @param array<string,mixed> $task
     *
     * @return array{share: float, distance: int|null}
     */
    private function resolveRange(array $task): array
    {
        $none = ['share' => 1.0, 'distance' => null];
        $raw  = $task['task_settings'] ?? null;
        if (! is_string($raw) || $raw === '') {
            return $none;
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ! is_numeric($decoded[RobotService::TASK_RANGE_SHARE] ?? null)) {
            return $none;
        }
        $share    = max(0.0, min(1.0, (float) $decoded[RobotService::TASK_RANGE_SHARE]));
        $distance = $decoded[RobotService::TASK_RANGE_DISTANCE] ?? null;

        return ['share' => $share, 'distance' => is_numeric($distance) ? (int) $distance : null];
    }

    /**
     * V18 (ADR-049): name_eng запущенного робота из task_settings.crafted_item_id
     * (старт-экшены/команда его пишут). null → старый task без поля / робот не найден
     * → RobotService вернёт нейтральный множитель 1.0 (0 регрессии).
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
}
