<?php

declare(strict_types=1);

namespace App\Controllers\Telegram\Commands\Actions\Camp\Buildings\Robots;

use App\Controllers\Telegram\Commands\Actions\BaseAction;
use App\Models\BuildingModel;
use App\Models\CharacterBuildingModel;
use App\Models\CharacterTaskModel;
use App\Models\CraftedItemsLogModel;
use App\Models\CraftedItemsModel;
use App\Models\TaskModel;
use App\Services\Bases\BaseCheckService;
use App\Services\Coverage\CommunicationTowerCoverageService;
use App\Services\Db\NamedLock;
use App\Services\Db\WriteOutcome;
use App\Services\Player\RobotService;
use App\Services\Tasks\ActiveTasksService;
use App\Services\Telegram\Request;
use Longman\TelegramBot\Entities\ServerResponse;

/**
 * robot-range-cost-1202 S2 — запуск робота-исследователя по координатам через превью и подтверждение.
 *
 * `/startrobotexplorer x=..,y=..` (StartrobotexplorerCommand) ничего не тратит: зовёт {@see plan()} и показывает
 * {@see previewText()} с кнопками «✅ Запустить» (`robotRangeGo_<robotId>_<x>_<y>_<d>`) и «✖️ Отмена»
 * (`robotRangeNo`), а дальше range_max — {@see tooFarText()}. Этот класс принимает обе кнопки.
 *
 * Подтверждение под именованным локом персонажа заново считает всё (база/вышка, слот, мастерская, робот, прочность,
 * клетка игрока, дальность). Отпечаток превью — расстояние d и робот в callback: игрок сместился или робот сменился —
 * новое превью вместо запуска по старым цифрам. Повтор после запуска упирается в «уже запущен».
 *
 * task_settings: coordinates, duration_hours, exploration_radius, crafted_item_id и
 * RobotService::TASK_RANGE_DISTANCE / TASK_RANGE_SHARE — completion режет план по сохранённой доле.
 */
final class RobotRangeLaunchAction extends BaseAction
{
    public const CB_GO = 'robotRangeGo';
    public const CB_NO = 'robotRangeNo';

    private const ROBOTS_BY_PREFERENCE = ['RobotScout', 'RobotExplorer'];

    public function handle(): ServerResponse
    {
        $data = (string) $this->callbackQuery->getData();
        if (str_starts_with($data, self::CB_NO)) {
            return $this->cancel();
        }

        // robotRangeGo_<robotId>_<x>_<y>_<d>
        $parts = explode('_', $data);
        if (count($parts) !== 5 || ! ctype_digit($parts[1]) || ! ctype_digit($parts[2]) || ! ctype_digit($parts[3]) || ! ctype_digit($parts[4])) {
            return $this->reply('Кнопка устарела. Отправь команду /startrobotexplorer x=100,y=500 ещё раз.');
        }
        [, $robotId, $x, $y, $seenDistance] = array_map('intval', $parts);

        [$user, $character] = $this->getUserAndCharacter();
        if (! $user || ! $character) {
            return $this->reply('Пользователь не найден в базе данных или персонаж не определён.');
        }
        $characterId = is_numeric($character['id'] ?? null) ? (int) $character['id'] : 0;
        $userRowId   = is_numeric($user['id'] ?? null) ? (int) $user['id'] : 0;
        if ($characterId <= 0) {
            return $this->reply('Пользователь не найден в базе данных или персонаж не определён.');
        }

        // Двойной тап шлёт два callback почти разом: под локом второй увидит задачу первого («уже запущен»).
        $response = (new NamedLock())->withLock(
            'robot_explorer_launch_' . $characterId,
            fn (): ServerResponse => $this->confirm($characterId, $userRowId, $robotId, $x, $y, $seenDistance)
        );

        return $response ?? $this->reply('Запуск робота уже обрабатывается — подожди секунду.');
    }

    private function confirm(int $characterId, int $userRowId, int $robotId, int $x, int $y, int $seenDistance): ServerResponse
    {
        $robots = new RobotService();
        $plan   = self::plan($characterId, $x, $y, $robots);

        if ($plan['status'] === 'error') {
            $this->logRejected($characterId, 'START_ROBOT_EXPLORER', 'range_confirm_' . $plan['reason']);

            return $this->edit($plan['text'], null);
        }
        if ($plan['status'] === 'too_far') {
            $this->logRejected($characterId, 'START_ROBOT_EXPLORER', 'range_too_far', ['d' => $plan['distance']]);

            return $this->edit($plan['text'], null);
        }
        if ($plan['distance'] !== $seenDistance || $plan['robotId'] !== $robotId) {
            // Отпечаток превью не совпал: игрок сместился (или робот сменился) — показать новые цифры, ничего не тратить.
            return $this->edit(
                "⚠️ С момента превью всё поменялось — пересчитал дорогу.\n\n" . self::previewText($plan),
                self::previewKeyboard($plan['robotId'], $x, $y, $plan['distance'])
            );
        }

        $hours     = $plan['hours'];
        $startTime = new \DateTime();
        $endTime   = (clone $startTime)->add(new \DateInterval('PT' . $hours . 'H'));
        $settings  = [
            'coordinates'        => ['x' => $x, 'y' => $y],
            'duration_hours'     => $hours,
            'exploration_radius' => $plan['workshopLevel'],
            // V18 (ADR-049): робот для tier-aware множителя (T2 Разведчик = больше клеток).
            'crafted_item_id'    => $plan['robotId'],
            RobotService::TASK_RANGE_DISTANCE => $plan['distance'],
            RobotService::TASK_RANGE_SHARE    => $plan['share'],
        ];

        // s1-atomicity-04 (C2, C6): запись задачи — через ядро слота и ДО списания прочности.
        $activeTasks = new ActiveTasksService();
        $outcome     = $activeTasks->insertExclusiveTaskRow([
            'character_id'     => $characterId,
            'telegram_user_id' => $userRowId,
            'task_id'          => $plan['taskId'],
            'start_time'       => $startTime->format('Y-m-d H:i:s'),
            'end_time'         => $endTime->format('Y-m-d H:i:s'),
            'status'           => 'in_work',
            'task_settings'    => json_encode($settings),
        ]);
        if ($outcome !== WriteOutcome::Applied) {
            return $this->reply($activeTasks->slotTakenText($characterId, 'Робот-исследователь'));
        }

        $this->spendDurability($plan);
        $this->logActivity(
            $characterId,
            'START_ROBOT_EXPLORER',
            "robot={$plan['robotId']} hours={$hours} target={$x},{$y} d={$plan['distance']} share=" . round($plan['share'], 4)
        );

        [$robotsLeft, $durabilityLeft] = $this->robotsLeft($characterId, $plan['robotId']);

        return $this->edit(self::launchedText($plan, $robotsLeft, $durabilityLeft), null);
    }

    /**
     * Проверки запуска по координатам и цифры превью — без единой записи. Общий для команды (превью) и подтверждения
     * (перепроверка): число на экране и проверка — из одного места.
     *
     * @return array{status: 'error', reason: string, text: string}
     *       |array{status: 'too_far', distance: int, rangeMax: int, x: int, y: int, text: string}
     *       |array{status: 'ready', x: int, y: int, from: array{x:int,y:int}, distance: int, share: float, hours: int,
     *               workshopLevel: int, taskId: int, robotId: int, logEntryId: int, baseDurability: int,
     *               currentDurability: int, currentQuantity: int, requiredDurability: int, planned: int, open: int,
     *               road: float, site: float}
     */
    public static function plan(int $characterId, int $x, int $y, ?RobotService $robots = null): array
    {
        $robots ??= new RobotService();

        // База или покрытие вышки связи (как было в команде).
        $baseStatus = (new BaseCheckService())->checkBaseStatus($characterId);
        if (! $baseStatus['hasBase']) {
            return self::error('no_base', 'У тебя нет базы! Нельзя запустить робота-исследователя, пока не построишь базу.');
        }
        if (! $baseStatus['isOnBase'] && ! (new CommunicationTowerCoverageService())->checkCoverage($characterId)['isCovered']) {
            return self::error(
                'no_coverage',
                'Ты не находишься на своей базе, и вышка связи не покрывает твоё текущее положение. '
                . 'Для запуска робота нужно либо находиться на базе, либо попасть в зону покрытия!'
            );
        }

        $taskRow = (new TaskModel())->where('name', 'ExploringLocationRobot')->first();
        if (! is_array($taskRow) || ! is_numeric($taskRow['id'] ?? null)) {
            return self::error('no_task', 'Не найдена задача ExploringLocationRobot.');
        }
        $taskId = (int) $taskRow['id'];

        $running = (new CharacterTaskModel())
            ->where('character_id', $characterId)
            ->where('task_id', $taskId)
            ->where('status', 'in_work')
            ->first();
        if ($running) {
            return self::error('already_running', 'У тебя уже запущен робот-исследователь! Дождись завершения предыдущего.');
        }

        $workshopRow = (new BuildingModel())->where('name_en', 'RoboticsWorkshop')->first();
        if (! is_array($workshopRow) || ! is_numeric($workshopRow['id'] ?? null)) {
            return self::error('no_workshop_ref', 'Не найдено здание RoboticsWorkshop в справочнике.');
        }
        $workshop = (new CharacterBuildingModel())
            ->where('character_id', $characterId)
            ->where('building_id', (int) $workshopRow['id'])
            ->first();
        if (! is_array($workshop)) {
            return self::error('no_workshop', 'У тебя нет построенной Мастерской робототехники, нельзя запустить робота-исследователя.');
        }
        $workshopLevel = is_numeric($workshop['level'] ?? null) ? max(1, (int) $workshop['level']) : 1;

        // V18 (ADR-049): explorer-робот игрока, предпочитая T2 Разведчика. Свежая модель на итерацию (CI4 builder).
        $robot = null;
        foreach (self::ROBOTS_BY_PREFERENCE as $nameEn) {
            $item = (new CraftedItemsModel())->where('name_eng', $nameEn)->first();
            if (! is_array($item) || ! is_numeric($item['id'] ?? null)) {
                continue;
            }
            $log = (new CraftedItemsLogModel())
                ->where('character_id', $characterId)
                ->where('crafted_item_id', (int) $item['id'])
                ->where('quantity >', 0)
                ->orderBy('id', 'ASC')
                ->first();
            if (is_array($log)) {
                $robot = ['item' => $item, 'log' => $log, 'nameEn' => $nameEn];
                break;
            }
        }
        if ($robot === null) {
            return self::error('no_robot', 'У тебя нет роботов-исследователей. Возможно, они закончились или не были скрафчены.');
        }
        $robotId        = (int) $robot['item']['id'];
        $baseDurability = is_numeric($robot['item']['durability_count'] ?? null) ? (int) $robot['item']['durability_count'] : 0;

        // Срок = 6 ч × уровень мастерской; «пополнение» прочности запасными роботами — как было в команде.
        $hours              = 6 * $workshopLevel;
        $currentDurability  = is_numeric($robot['log']['durability_count'] ?? null) ? (int) $robot['log']['durability_count'] : 0;
        $currentQuantity    = is_numeric($robot['log']['quantity'] ?? null) ? (int) $robot['log']['quantity'] : 0;
        $requiredDurability = $hours;
        while ($currentDurability < $requiredDurability) {
            if ($currentQuantity > 1 && $baseDurability > 0) {
                $currentQuantity--;
                $currentDurability += $baseDurability;
            } else {
                $requiredDurability = $currentDurability;
                break;
            }
        }
        if ($currentDurability <= 0) {
            return self::error('no_durability', 'Прочность робота равна 0, запуск невозможен.');
        }

        // Дальность: Чебышёв от клетки игрока сейчас до цели.
        if (! is_numeric($baseStatus['x'] ?? null) || ! is_numeric($baseStatus['y'] ?? null)) {
            return self::error('no_player_cell', 'Не удалось определить твою клетку на карте — дальность до точки не посчитать. Сделай шаг и попробуй снова.');
        }
        $from     = ['x' => (int) $baseStatus['x'], 'y' => (int) $baseStatus['y']];
        $distance = $robots->launchDistance($from['x'], $from['y'], $x, $y);
        if (! $robots->rangeAllowed($distance)) {
            $rangeMax = $robots->rangeMax();

            return [
                'status'   => 'too_far',
                'distance' => $distance,
                'rangeMax' => $rangeMax,
                'x'        => $x,
                'y'        => $y,
                'text'     => self::tooFarText($x, $y, $distance, $rangeMax),
            ];
        }

        $share   = $robots->rangeShare($distance);
        $planned = $robots->explorationPlannedCells((float) $hours, $workshopLevel, $robot['nameEn']);
        $split   = $robots->rangeHours((float) $hours, $share);

        return [
            'status'             => 'ready',
            'x'                  => $x,
            'y'                  => $y,
            'from'               => $from,
            'distance'           => $distance,
            'share'              => $share,
            'hours'              => $hours,
            'workshopLevel'      => $workshopLevel,
            'taskId'             => $taskId,
            'robotId'            => $robotId,
            'logEntryId'         => is_numeric($robot['log']['id'] ?? null) ? (int) $robot['log']['id'] : 0,
            'baseDurability'     => $baseDurability,
            'currentDurability'  => $currentDurability,
            'currentQuantity'    => $currentQuantity,
            'requiredDurability' => $requiredDurability,
            'planned'            => $planned,
            'open'               => $robots->rangeCells($planned, $share),
            'road'               => $split['road'],
            'site'               => $split['site'],
        ];
    }

    /**
     * Превью запуска (ask 3, 10): цель и расстояние, сколько заряда съест дорога, «в пути X ч, на месте Y ч»,
     * «откроет ≈M из N». Legacy Markdown, парные `*`, без `_`.
     *
     * @param array{x: int, y: int, distance: int, share: float, hours: int, planned: int, open: int, road: float, site: float} $plan
     */
    public static function previewText(array $plan): string
    {
        $text = "🤖 *Запуск робота-исследователя по координатам*\n\n"
            . "📍 Цель: *X={$plan['x']}, Y={$plan['y']}* — в *{$plan['distance']}* " . \App\Services\Player\RobotService::cellsWord($plan['distance'], 'loc') . " от тебя.\n";

        if ($plan['share'] < 1.0) {
            $ate  = (int) round((1.0 - $plan['share']) * 100);
            $text .= '🔋 Дорога съест *' . ($ate >= 1 ? "{$ate}%" : 'меньше 1%') . '* заряда: '
                . 'в пути *' . RobotService::formatHours($plan['road']) . ' ч*, '
                . 'на месте *' . RobotService::formatHours($plan['site']) . " ч*.\n";
        } else {
            $text .= '🔋 Дорога не съедает заряд: на месте *' . RobotService::formatHours($plan['site']) . " ч*.\n";
        }

        return $text
            . "🗺️ Откроет ≈*{$plan['open']}* из *{$plan['planned']}* " . \App\Services\Player\RobotService::cellsWord($plan['planned'], 'gen') . " (уже разведанные не считаются).\n"
            . "⏱ Робот работает *{$plan['hours']} ч*, прочность спишется за весь срок.\n\n"
            . 'Чем дальше точка, тем меньше времени робот проводит на месте. Запустить?';
    }

    /** @return array{inline_keyboard: list<list<array{text: string, callback_data: string}>>} */
    public static function previewKeyboard(int $robotId, int $x, int $y, int $distance): array
    {
        return ['inline_keyboard' => [[
            ['text' => '✅ Запустить', 'callback_data' => self::CB_GO . "_{$robotId}_{$x}_{$y}_{$distance}"],
            ['text' => '✖️ Отмена', 'callback_data' => self::CB_NO],
        ]]];
    }

    /** Отказ дальше range_max (ask 2): причина, расстояние, допустимая дальность; ничего не потрачено. */
    public static function tooFarText(int $x, int $y, int $distance, int $rangeMax): string
    {
        return "🚫 *Слишком далеко для робота.*\n\n"
            . "Точка *X={$x}, Y={$y}* — в *{$distance}* " . \App\Services\Player\RobotService::cellsWord($distance, 'loc') . " от тебя, а робот дотягивается не дальше *{$rangeMax}* " . \App\Services\Player\RobotService::cellsWord($rangeMax, 'gen') . ": "
            . "на дорогу дальше не хватит заряда.\n\n"
            . 'Подойди ближе к цели или выбери точку поближе. Робот не запущен, прочность не списана.';
    }

    /**
     * @param array{x: int, y: int, distance: int, share: float, hours: int, workshopLevel: int, planned: int, open: int, road: float, site: float} $plan
     */
    public static function launchedText(array $plan, int $robotsLeft, int $durabilityLeft): string
    {
        $road = $plan['share'] < 1.0
            ? 'в пути *' . RobotService::formatHours($plan['road']) . ' ч*, на месте *' . RobotService::formatHours($plan['site']) . ' ч*'
            : 'на месте *' . RobotService::formatHours($plan['site']) . ' ч*';

        return "🚀 *Робот-исследователь запущен!* 🔍\n\n"
            . "📍 Цель: *X={$plan['x']}, Y={$plan['y']}* — в *{$plan['distance']}* " . \App\Services\Player\RobotService::cellsWord($plan['distance'], 'loc') . " от тебя.\n"
            . "⏱ Срок *{$plan['hours']} ч* (Уровень мастерской: {$plan['workshopLevel']}): {$road}.\n"
            . "🗺️ Откроет ≈*{$plan['open']}* из *{$plan['planned']}* " . \App\Services\Player\RobotService::cellsWord($plan['planned'], 'gen') . " вокруг точки.\n\n"
            . "📉 Осталось:\n"
            . "   — Роботов: *{$robotsLeft}* шт.\n"
            . "   — Общей прочности: *{$durabilityLeft}*\n\n"
            . '🎉 Удачи в освоении новых территорий!';
    }

    /** @return array{status: 'error', reason: string, text: string} */
    private static function error(string $reason, string $text): array
    {
        return ['status' => 'error', 'reason' => $reason, 'text' => $text];
    }

    /**
     * Списание прочности (логика команды до robot-range-cost-1202, без изменений).
     *
     * @param array{logEntryId: int, baseDurability: int, currentDurability: int, currentQuantity: int, requiredDurability: int} $plan
     */
    private function spendDurability(array $plan): void
    {
        $logModel      = new CraftedItemsLogModel();
        $quantity      = $plan['currentQuantity'];
        $newDurability = $plan['currentDurability'] - $plan['requiredDurability'];

        if ($newDurability <= 0) {
            $quantity--;
            if ($quantity <= 0) {
                $logModel->delete($plan['logEntryId']);
            } else {
                $logModel->update($plan['logEntryId'], [
                    'quantity'         => $quantity,
                    'durability_count' => $plan['baseDurability'],
                ]);
            }

            return;
        }

        $logModel->update($plan['logEntryId'], [
            'quantity'         => $quantity,
            'durability_count' => $newDurability,
        ]);
    }

    /** @return array{0: int, 1: int} роботов и общей прочности этого типа после списания */
    private function robotsLeft(int $characterId, int $robotId): array
    {
        $rows = (new CraftedItemsLogModel())
            ->where('character_id', $characterId)
            ->where('crafted_item_id', $robotId)
            ->findAll();

        $quantity   = 0;
        $durability = 0;
        foreach ($rows as $row) {
            $q           = is_array($row) && is_numeric($row['quantity'] ?? null) ? (int) $row['quantity'] : 0;
            $d           = is_array($row) && is_numeric($row['durability_count'] ?? null) ? (int) $row['durability_count'] : 0;
            $quantity   += $q;
            $durability += $d * $q;
        }

        return [$quantity, $durability];
    }

    private function cancel(): ServerResponse
    {
        return $this->edit('✖️ Запуск робота отменён. Робот на базе, прочность не тронута.', null);
    }

    /**
     * Правит сообщение превью на месте (edit-in-place): кнопки запуска уходят вместе со старым текстом.
     *
     * @param array<string,mixed>|null $keyboard
     */
    private function edit(string $text, ?array $keyboard): ServerResponse
    {
        Request::answerCallbackQuery(['callback_query_id' => $this->callbackQuery->getId()]);

        return Request::editMessageText($this->navTarget() + [
            'text'         => $text,
            'parse_mode'   => 'Markdown',
            'reply_markup' => json_encode($keyboard ?? ['inline_keyboard' => []]),
        ]);
    }

    /** Новое сообщение (отказы проверок): Markdown — тексты ADR-167 его требуют, остальные без `*`/`_`. */
    private function reply(string $text): ServerResponse
    {
        Request::answerCallbackQuery(['callback_query_id' => $this->callbackQuery->getId()]);

        return Request::sendMessage([
            'chat_id'    => (int) $this->callbackQuery->getMessage()->getChat()->getId(),
            'text'       => $text,
            'parse_mode' => 'Markdown',
        ]);
    }
}
