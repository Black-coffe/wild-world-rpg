<?php

namespace App\Controllers\Telegram\Commands;

use App\Controllers\Telegram\Commands\Actions\Camp\Buildings\Robots\RobotRangeLaunchAction;
use App\Models\CharacterModel;
use App\Models\TelegramUserModel;
use Longman\TelegramBot\Commands\UserCommand;
use Longman\TelegramBot\Entities\ServerResponse;
use App\Services\Telegram\Request;
use CodeIgniter\Log\Logger;
use Config\Services;

/**
 * `/startrobotexplorer x=..,y=..` — запуск робота-исследователя по координатам.
 *
 * robot-range-cost-1202: команда больше не запускает сразу. Она показывает превью (расстояние от клетки игрока,
 * сколько заряда съест дорога, «в пути X ч, на месте Y ч», «откроет ≈M из N») с кнопками «✅ Запустить» /
 * «✖️ Отмена»; дальше `robots.exploration.range_max` — отказ. Запуск — RobotRangeLaunchAction (callback `robotRangeGo`).
 */
class StartrobotexplorerCommand extends UserCommand
{
    protected $name = 'startrobotexplorer';
    protected $description = 'Start robot exploration with given coordinates.';
    protected $usage = '/startrobotexplorer x=100,y=500';
    protected $version = '1.2.0';

    /**
     * @var string
     */
    protected $arguments = '';

    /**
     * @var Logger
     */
    protected $logger;

    public function __construct($telegram, $update)
    {
        parent::__construct($telegram, $update);
        $this->logger = Services::logger();
    }

    public function execute(): ServerResponse
    {
        $this->logger->debug('----- НАЧАЛО ОБРАБОТКИ КОМАНДЫ /startrobotexplorer -----');

        // 1) Получаем данные о сообщении
        $message  = $this->getMessage();
        $chatId   = $message->getChat()->getId();
        $userId   = $message->getFrom()->getId();
        $fullText = $message->getText() ?? '';

        $this->logger->debug("Получено сообщение от пользователя: {$userId} в чате: {$chatId}");
        $this->logger->debug("Текст сообщения: {$fullText}");

        // 2) Извлекаем аргументы из полного текста сообщения
        $commandParts = explode(' ', $fullText, 2);
        $arguments    = $commandParts[1] ?? '';

        $this->logger->debug("Извлеченные аргументы: {$arguments}");

        // 3) Парсим формат "x=...,y=..."
        $pattern = '/^x=(\d+),y=(\d+)$/';
        if (!preg_match($pattern, $arguments, $matches)) {
            $help = "Пример команды: /startrobotexplorer x=100,y=500\nКоординаты от 1 до 1000. Без пробелов!";
            $this->logger->debug("Аргументы не соответствуют формату x=...,y=...");
            return $this->sendMessage($chatId, "Неверный формат ввода.\n{$help}");
        }
        $x = (int)$matches[1];
        $y = (int)$matches[2];

        $this->logger->debug("Извлеченные координаты: x={$x}, y={$y}");

        // Валидация x и y
        if ($x < 1 || $x > 1000 || $y < 1 || $y > 1000) {
            $this->logger->debug("Координаты x или y вне диапазона [1..1000].");
            return $this->sendMessage(
                $chatId,
                "Координаты должны быть в диапазоне [1..1000]. Получено x={$x}, y={$y}."
            );
        }

        // 4) Ищем пользователя Telegram
        $telegramUserModel = new TelegramUserModel();
        $telegramUser      = $telegramUserModel->where('telegram_id', $userId)->first();
        if (!$telegramUser) {
            $this->logger->error("Пользователь Telegram с ID: {$userId} не найден в базе данных.");
            return $this->sendMessage($chatId, "Не найден пользователь Telegram в базе. Сначала используйте /start!");
        }

        $this->logger->debug("Найден пользователь Telegram: " . print_r($telegramUser, true));

        // 5) Ищем персонажа
        $characterModel = new CharacterModel();
        $character      = $characterModel->where('telegram_user_id', $telegramUser['id'])->first();
        if (!$character) {
            $this->logger->error("Персонаж для пользователя Telegram с ID: {$userId} не найден.");
            return $this->sendMessage($chatId, "У вас нет персонажа. Сначала используйте /start, чтобы его создать.");
        }
        $characterId = is_numeric($character['id'] ?? null) ? (int) $character['id'] : 0;
        $this->logger->debug("Найден персонаж ID={$characterId}");

        // 6) robot-range-cost-1202: проверки (база/вышка, слот, мастерская, робот, прочность) и цена дальности —
        //    в RobotRangeLaunchAction::plan(), общем с подтверждением. Команда ничего не тратит: превью с
        //    кнопками «✅ Запустить» / «✖️ Отмена» или отказ дальше range_max.
        $plan = RobotRangeLaunchAction::plan($characterId, $x, $y);

        if ($plan['status'] === 'error') {
            $this->logger->debug("Запуск по координатам отклонён: {$plan['reason']}");
            return $this->sendMessage($chatId, $plan['text']);
        }
        if ($plan['status'] === 'too_far') {
            $this->logger->debug("Точка слишком далеко: d={$plan['distance']} > {$plan['rangeMax']}");
            return $this->sendMessage($chatId, $plan['text']);
        }

        $this->logger->debug("Превью запуска: d={$plan['distance']} share={$plan['share']} open={$plan['open']}/{$plan['planned']}");
        $this->logger->debug('----- КОНЕЦ ОБРАБОТКИ КОМАНДЫ /startrobotexplorer -----');

        return $this->sendMessage(
            $chatId,
            RobotRangeLaunchAction::previewText($plan),
            RobotRangeLaunchAction::previewKeyboard($plan['robotId'], $x, $y, $plan['distance'])
        );
    }

    /**
     * Устанавливает аргументы для команды (необязательно).
     */
    public function setArguments(string $arguments): self
    {
        $this->arguments = $arguments;
        return $this;
    }

    /**
     * Утилита для отправки текстового сообщения в Telegram
     *
     * @param array<string,mixed>|null $keyboard inline-клавиатура (превью запуска)
     */
    private function sendMessage(int $chatId, string $text, ?array $keyboard = null): ServerResponse
    {
        $data = [
            'chat_id'    => $chatId,
            'text'       => $text,
            'parse_mode' => 'Markdown',
        ];
        if ($keyboard !== null) {
            $data['reply_markup'] = json_encode($keyboard);
        }

        return Request::sendMessage($data);
    }
}
