<?php

namespace App\Controllers\Telegram\Commands\Actions\Camp\Buildings\Robots;

use App\Controllers\Telegram\Commands\Actions\BaseAction;
use App\Models\CharacterTaskModel;
use App\Models\CraftedItemsLogModel;
use App\Models\CraftedItemsModel; // <-- чтобы найти baseDurability
use App\Models\BuildingModel;
use App\Models\CharacterBuildingModel;
use App\Models\TaskModel;
use App\Services\Telegram\Request;
use Longman\TelegramBot\Entities\ServerResponse;

// Новая интеграция:
use App\Services\Bases\BaseCheckService;
use App\Services\Coverage\CommunicationTowerCoverageService;

/**
 * Класс StartRobotExplorationAction.
 * Отвечает за запуск робота-исследователя (пятно вокруг точки запуска — клетки игрока при запуске,
 * task_settings.launch_cell; scout-launch-centre-1202).
 */
class StartRobotExplorationAction extends BaseAction
{
    protected $characterTaskModel;
    protected $craftedItemsLogModel;
    protected $buildingModel;
    protected $characterBuildingModel;
    protected $taskModel;

    public function __construct($callbackQuery)
    {
        parent::__construct($callbackQuery);

        $this->characterTaskModel     = new CharacterTaskModel();
        $this->craftedItemsLogModel   = new CraftedItemsLogModel();
        $this->buildingModel          = new BuildingModel();
        $this->characterBuildingModel = new CharacterBuildingModel();
        $this->taskModel              = new TaskModel();
    }

    public function handle(): ServerResponse
    {
        // 1. Получаем пользователя, персонажа, чат
        [$user, $character] = $this->getUserAndCharacter();
        $chatId = $this->callbackQuery->getMessage()->getChat()->getId();

        if (!$user || !$character) {
            return $this->sendError('Пользователь не найден в базе данных или персонаж не определён.');
        }

        // ADR-086 Фаза 1b: запуск робота требует Солнечную станцию (dormant killswitch).
        // Только НОВЫЕ запуски; идущие задачи не трогаются (grandfather).
        $solarGate = new \App\Services\Player\AutomationGateService();
        if ($solarGate->blocksLaunch((int) $character['id'])) {
            $this->logRejected((int) $character['id'], 'START_ROBOT_EXPLORER', 'no_solarstation');
            return $this->sendError($solarGate->lockMessage());
        }

        // Проверка активного переезда (BaseRelocation)
        if ((new \App\Services\Tasks\ActiveTasksService())->checkRelocationAndBlock(
            $character['id'],
            $this->callbackQuery->getId(),
            $chatId
        )) {
            return Request::emptyResponse(); // переезд идёт, сервис уже выдал ответ
        }

        $characterId = $character['id'];

        // --- NEW BLOCK: проверяем базу и положение игрока через BaseCheckService ---
        $baseCheckService = new BaseCheckService();
        $baseStatus       = $baseCheckService->checkBaseStatus($characterId);

        if (!$baseStatus['hasBase']) {
            // Нет базы => завершаем
            return $this->sendError("У тебя нет базы! Нельзя запускать робота-исследователя без базы.");
        }

        // Если у игрока ЕСТЬ база, но он НЕ на базе:
        if (!$baseStatus['isOnBase']) {
            // Проверяем покрытие вышки связи
            $coverageService = new CommunicationTowerCoverageService();
            $coverageResult  = $coverageService->checkCoverage($characterId);

            if (!$coverageResult['isCovered']) {
                // Ни физически, ни по вышке связи
                return $this->sendError(
                    "Ты находишься не на своей базе, и вышка связи не покрывает твою позицию. "
                    . "Перейди на клетку своей базы или в зону покрытия, чтобы запустить робота!"
                );
            }
            // Если покрытие есть, пропускаем дальше (виртуально «на базе»)
        }
        // --- END of new block ---

        // 2. Из callback_data извлекаем ID робота: startRobotExplorer_81 => 81
        $robotId = str_replace('startRobotExplorer_', '', $this->callbackQuery->getData());

        // 3. Ищем в справочнике здание RoboticsWorkshop
        $roboticsWorkshopRow = $this->buildingModel
            ->where('name_en', 'RoboticsWorkshop')
            ->first();
        if (!$roboticsWorkshopRow) {
            return $this->sendError('Ошибка: не найдено здание RoboticsWorkshop в справочнике.');
        }
        $roboticsWorkshopId = $roboticsWorkshopRow['id'];

        // 4. Ищем в справочнике задачу "ExploringLocationRobot"
        $taskRow = $this->taskModel
            ->where('name', 'ExploringLocationRobot')
            ->first();
        if (!$taskRow) {
            return $this->sendError('Ошибка: не найдена задача ExploringLocationRobot.');
        }
        $taskId = $taskRow['id'];

        // 5. Проверяем, нет ли уже активной задачи "ExploringLocationRobot"
        $existingRobotTask = $this->characterTaskModel
            ->where('character_id', $characterId)
            ->where('task_id', $taskId)
            ->where('status', 'in_work')
            ->first();

        if ($existingRobotTask) {
            return $this->sendError(
                "У тебя уже запущен робот‐исследователь! "
                . "Дождись завершения предыдущего, прежде чем запускать нового."
            );
        }

        // 6. Узнаём уровень мастерской
        $roboticsWorkshop = $this->characterBuildingModel
            ->where('character_id', $characterId)
            ->where('building_id', $roboticsWorkshopId)
            ->first();
        // Симметрично добытчику (v0.51.647): без мастерской — отказ ДО списания прочности.
        if (!$roboticsWorkshop) {
            return $this->sendError(StartRobotGatheringAction::noWorkshopMessage());
        }
        $workshopLevel = (int) ($roboticsWorkshop['level'] ?? 1);

        // 7. Ищем запись о роботе в crafted_items_log
        $robotLogEntry = $this->craftedItemsLogModel
            ->where('character_id', $characterId)
            ->where('crafted_item_id', $robotId)
            ->where('quantity >', 0)
            ->orderBy('id', 'ASC')
            ->first();

        if (!$robotLogEntry) {
            return $this->sendError(
                "У тебя нет роботов данного типа. Возможно, они закончились или не были скрафчены."
            );
        }

        // 7.1 Узнаём baseDurability из таблицы crafted_items
        $robotItemModel = new CraftedItemsModel();
        $robotItem      = $robotItemModel->find($robotId);
        if (!$robotItem) {
            return $this->sendError("Ошибка: не найдено описание робота #{$robotId} в crafted_items.");
        }
        $baseDurability = (int)$robotItem['durability_count'];

        // Текущее состояние робота(ов)
        $currentDurability = (int)$robotLogEntry['durability_count'];
        $currentQuantity   = (int)$robotLogEntry['quantity'];

        if ($currentDurability <= 0) {
            return $this->sendError("Данный робот не имеет прочности (durability = 0). Нельзя запустить.");
        }

        // 8. Рассчитываем время работы: 6 ч * уровень мастерской
        $hoursUntilBreakdown = 6 * $workshopLevel;
        $requiredDurability  = $hoursUntilBreakdown;

        // --- Логика «пополнения» прочности ---
        while ($currentDurability < $requiredDurability) {
            if ($currentQuantity > 1) {
                $currentQuantity--;
                $currentDurability += $baseDurability;
            } else {
                // Остался 1 робот
                $requiredDurability = $currentDurability;
                break;
            }
        }

        // 9.5 scout-launch-centre-1202: точка запуска — клетка игрока сейчас. Пятно откроется вокруг неё,
        //     даже если за часы разведки игрок уйдёт (CompleteRobotExplorationHandler читает launch_cell).
        $launchCell  = is_numeric($character['cell_number'] ?? null) ? (int) $character['cell_number'] : 0;
        $launchPoint = $launchCell > 0 ? $this->cellCoords($launchCell) : null;
        $settings    = self::launchSettings((int) $robotId, $launchCell, $launchPoint);

        // 10. Создаём новую задачу "ExploringLocationRobot" (пятно вокруг точки запуска).
        //     s1-atomicity-04 (C2, C6): через ядро слота и ДО списания прочности; робот
        //     параллелен, но `Refused` не списывает ничего.
        $startTime = new \DateTime();
        $endTime   = (clone $startTime)->add(new \DateInterval('PT' . $hoursUntilBreakdown . 'H'));
        $activeTasks = new \App\Services\Tasks\ActiveTasksService();
        $outcome     = $activeTasks->insertExclusiveTaskRow([
            'character_id'     => $characterId,
            'telegram_user_id' => $user['id'],
            'task_id'          => $taskId,
            'start_time'       => $startTime->format('Y-m-d H:i:s'),
            'end_time'         => $endTime->format('Y-m-d H:i:s'),
            'status'           => 'in_work',
            'task_settings'    => json_encode($settings),
        ]);
        if ($outcome !== \App\Services\Db\WriteOutcome::Applied) {
            // Текст ADR-167 — Markdown, а `sendError()` шлёт без parse_mode.
            Request::answerCallbackQuery(['callback_query_id' => $this->callbackQuery->getId()]);
            return Request::sendMessage([
                'chat_id'    => $chatId,
                'text'       => $activeTasks->slotTakenText((int) $characterId, 'Робот-исследователь'),
                'parse_mode' => 'Markdown',
            ]);
        }

        // 9. Списываем requiredDurability
        $newDurability = $currentDurability - $requiredDurability;
        if ($newDurability <= 0) {
            // Робот «умер»
            $newQuantity = $currentQuantity - 1;
            if ($newQuantity <= 0) {
                $this->craftedItemsLogModel->delete($robotLogEntry['id']);
            } else {
                $this->craftedItemsLogModel->update($robotLogEntry['id'], [
                    'quantity'         => $newQuantity,
                    'durability_count' => $baseDurability,
                ]);
            }
        } else {
            // Осталось > 0, значит обновляем
            $this->craftedItemsLogModel->update($robotLogEntry['id'], [
                'quantity'         => $currentQuantity,
                'durability_count' => $newDurability,
            ]);
        }

        // E20 (ADR-120) — инструментация адопшена (успешные запуски раньше не логировались).
        $this->logActivity((int) $characterId, 'START_ROBOT_EXPLORER', "robot={$robotId} hours={$hoursUntilBreakdown}");

        // 11. Считаем, сколько роботов и суммарной прочности осталось
        $allRobotRows = $this->craftedItemsLogModel
            ->where('character_id', $characterId)
            ->where('crafted_item_id', $robotId)
            ->findAll();

        $sumQuantity   = 0;
        $sumDurability = 0;
        foreach ($allRobotRows as $row) {
            $sumQuantity   += $row['quantity'];
            $sumDurability += $row['durability_count'] * $row['quantity'];
        }

        // 12. Формируем ответ
        $text = self::launchConfirmationText($launchPoint, $hoursUntilBreakdown, $workshopLevel, $sumQuantity, $sumDurability);

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '◀️ Я', 'callback_data' => 'character'],
                    ['text' => '🤖 Роботы',     'callback_data' => 'AllRobots'],
                    ['text' => '🏠 База',       'callback_data' => 'Base'],
                ],
            ]
        ];

        $imagePath = base_url('uploads/telegram/craft/standard/robot_explorer.jpg');
        Request::answerCallbackQuery(['callback_query_id' => $this->callbackQuery->getId()]);

        return \App\Services\Notifications\MediaSender::editOrSend($this->navTarget() + [
            'photo'        => Request::encodeFile($imagePath),
            'caption'      => $text,
            'parse_mode'   => 'Markdown',
            'reply_markup' => json_encode($keyboard),
        ]);
    }

    /**
     * scout-launch-centre-1202: подтверждение запуска называет точку запуска — пятно откроется вокруг неё,
     * даже если игрок за время разведки уйдёт. Legacy Markdown, парные `*`.
     *
     * robot-range-cost-1202 ask 7: без точки (клетка не нашлась на карте, launch_cell не сохранён) текст нейтральный —
     * не обещает «точку запуска», ведь пятно откроется у клетки игрока в конце разведки.
     *
     * @param array{x:int,y:int}|null $launchPoint null — клетка игрока не нашлась на карте (тогда без координат)
     */
    public static function launchConfirmationText(?array $launchPoint, int $hours, int $workshopLevel, int $robotsLeft, int $durabilityLeft): string
    {
        $point = $launchPoint !== null
            ? "📍 Точка запуска: *X={$launchPoint['x']}, Y={$launchPoint['y']}*. Робот откроет пятно карты вокруг точки запуска, "
                . "даже если ты за это время уйдёшь.\n\n"
            : "📍 Робот откроет пятно карты рядом с тобой.\n\n";

        return "🚀 *Ты запустил робота-исследователя!* 🔍\n\n"
            . $point
            . "🔧 Он будет работать *{$hours} ч.* (Уровень мастерской: {$workshopLevel}).\n\n"
            . "📉 Осталось:\n"
            . "   — Роботов: *{$robotsLeft}* шт.\n"
            . "   — Общей прочности: *{$durabilityLeft}*\n\n"
            . "🎉 Удачи в исследовании новых территорий! 🎉";
    }

    /**
     * task_settings запуска «вокруг» (scout-launch-centre-1202; вынесено в robot-range-cost-1202 ask 7 — под тест):
     * робот и, если клетка игрока нашлась на карте, клетка запуска с её X/Y — пятно откроется вокруг неё.
     * Нет точки → без launch_cell: completion возьмёт клетку игрока в конце разведки.
     *
     * @param array{x:int,y:int}|null $launchPoint
     *
     * @return array<string,int>
     */
    public static function launchSettings(int $robotId, int $launchCell, ?array $launchPoint): array
    {
        $settings = [
            // V18 (ADR-049): какой именно робот запущен — для tier-aware множителя
            // в CompleteRobotExplorationHandler (T2 Scout открывает больше клеток).
            'crafted_item_id' => $robotId,
        ];
        if ($launchPoint !== null && $launchCell > 0) {
            $settings['launch_cell'] = $launchCell;
            $settings['launch_x']    = $launchPoint['x'];
            $settings['launch_y']    = $launchPoint['y'];
        }

        return $settings;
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
     * Утилитарный метод, чтобы вернуть ошибку в Telegram (и сбросить анимацию нажатия кнопки).
     */
    private function sendError($message): ServerResponse
    {
        Request::answerCallbackQuery(['callback_query_id' => $this->callbackQuery->getId()]);
        return Request::sendMessage([
            'chat_id' => $this->callbackQuery->getMessage()->getChat()->getId(),
            'text'    => $message,
        ]);
    }
}
