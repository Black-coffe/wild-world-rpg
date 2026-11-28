<?php

declare(strict_types=1);

namespace App\Controllers\Telegram\Commands\Actions\Quest;

use App\Controllers\Telegram\Commands\Actions\BaseAction;
use App\Services\Display\MarkdownSafe;
use App\Services\Notifications\MediaSender;
use App\Services\Quest\QuestChainService;
use App\Services\Quest\QuestListService;
use Longman\TelegramBot\Entities\ServerResponse;
use App\Services\Telegram\Request;

/**
 * W11 (ADR-067) — ветка квест-развилки: превью и подтверждение (через CallbackPrefixDispatcher).
 *
 * d3-on-branching-1128 S2 (`.claude/rules/game-integrity.md`, повтор подтверждения необратимого):
 * - `questBranch_<quest_id>` — **превью**, ничего не пишет: описание ветки, замок по уровню, какие пути
 *   закроются; кнопки «✅ Выбрать навсегда» и «◀️ Назад». Ветка выше уровня — без подтверждения.
 *   Кнопки списка «Доступные квесты» и уведомления о развилке ведут сюда.
 * - `questBranchOk_<quest_id>_<fp>` — **подтверждение**: `fp` — отпечаток развилки, которую игрок видел в
 *   превью ({@see QuestChainService::branchFingerprint()}). {@see QuestChainService::chooseBranch()} сверяет
 *   его под блокировкой строки персонажа (w2-n5-deeds-01) и создаёт quest_steps выбранной ветки; повтор —
 *   «уже выбрано», изменившаяся развилка — «развилка изменилась». Тексты отказов — общие с вебом.
 *
 * Строки и кнопки веток для списка и уведомления — {@see optionLines()} / {@see optionButtons()}, одни на оба
 * экрана бота; модель превью и тексты — {@see QuestListService} (общие с `/play`).
 */
final class QuestBranchChooseAction extends BaseAction
{
    public const PREVIEW_PREFIX = 'questBranch';
    public const CONFIRM_PREFIX = 'questBranchOk';

    private QuestChainService $chain;

    public function __construct(\Longman\TelegramBot\Entities\CallbackQuery $callbackQuery)
    {
        parent::__construct($callbackQuery);
        $this->chain = new QuestChainService();
    }

    /**
     * Строки веток для Markdown-текста: подпись жирным и описание под ней; ветка выше уровня — замок с уровнем.
     * Данные из БД без `*`/`_`/`` ` ``/`[` (legacy Markdown не экранирует — {@see MarkdownSafe}).
     *
     * @param list<array{quest_id:int,label:string,description:string,min_level:int,locked:bool}> $options
     */
    public static function optionLines(array $options): string
    {
        $out = '';
        foreach ($options as $opt) {
            $label = MarkdownSafe::text($opt['label']);
            $out  .= '• ' . ($opt['locked'] ? QuestListService::branchLockText($label, $opt['min_level']) : "*{$label}*") . "\n";
            $desc  = trim(MarkdownSafe::text($opt['description']));
            if ($desc !== '') {
                $out .= "   {$desc}\n";
            }
        }

        return $out;
    }

    /**
     * Кнопки веток (по две в ряд): каждая открывает превью, ветка выше уровня — с «🔒».
     *
     * @param list<array{quest_id:int,label:string,locked:bool}> $options
     * @return list<list<array{text:string,callback_data:string}>>
     */
    public static function optionButtons(array $options): array
    {
        $buttons = [];
        foreach ($options as $opt) {
            $buttons[] = [
                'text'          => ($opt['locked'] ? '🔒 ' : '') . $opt['label'],
                'callback_data' => self::PREVIEW_PREFIX . '_' . $opt['quest_id'],
            ];
        }

        return array_chunk($buttons, 2);
    }

    public function handle(): ServerResponse
    {
        [$user, $character] = $this->getUserAndCharacter();
        if (! $user || ! $character) {
            return $this->alert('Персонаж не найден.');
        }
        $charId = is_numeric($character['id'] ?? null) ? (int) $character['id'] : 0;
        if ($charId <= 0) {
            return $this->alert('Невозможно определить персонажа.');
        }

        // questBranch_<quest_id> — превью; questBranchOk_<quest_id>_<fp> — подтверждение.
        $parts   = explode('_', (string) $this->callbackQuery->getData());
        $questId = isset($parts[1]) && preg_match('/^[1-9]\d{0,11}$/', $parts[1]) === 1 ? (int) $parts[1] : 0;
        if ($questId <= 0) {
            return $this->alert('Некорректная ветка развилки.');
        }
        if ($parts[0] !== self::CONFIRM_PREFIX) {
            return $this->preview($charId, $questId);
        }

        $fp = $parts[2] ?? '';
        if (preg_match('/^[0-9a-f]{' . QuestChainService::FINGERPRINT_LENGTH . '}$/', $fp) !== 1) {
            return $this->alert('Некорректная ветка развилки.');
        }

        return $this->confirm($charId, $questId, $fp);
    }

    /** Превью ветки: что она значит, что закроется; ничего не пишет. */
    private function preview(int $charId, int $questId): ServerResponse
    {
        $preview = (new QuestListService())->branchPreview($charId, $questId);
        if ($preview === null) {
            return $this->alert($this->chain->branchingEnabled() ? QuestListService::BRANCH_GONE_TEXT : QuestChainService::branchRefusalText('disabled'));
        }
        $opt   = $preview['option'];
        $point = MarkdownSafe::text($preview['branch_point_ru']);
        $label = MarkdownSafe::text($opt['label']);
        $desc  = trim(MarkdownSafe::text($opt['description']));

        $text = '🔀 *Развилка после «' . ($point !== '' ? $point : 'развилки') . "»*\n\n*{$label}*\n";
        if ($desc !== '') {
            $text .= "{$desc}\n";
        }
        $text .= "\n";
        if ($opt['locked']) {
            $text .= QuestChainService::branchRefusalText('level_locked', $opt['min_level']) . "\n\n";
        }
        $text .= QuestListService::branchClosesText(array_map(MarkdownSafe::text(...), $preview['closes']));

        $back = ['text' => '◀️ Назад', 'callback_data' => 'availableQuests'];
        $row  = $opt['locked']
            ? [$back]
            : [['text' => '✅ Выбрать навсегда', 'callback_data' => self::CONFIRM_PREFIX . '_' . $questId . '_' . $opt['fingerprint']], $back];

        Request::answerCallbackQuery(['callback_query_id' => $this->callbackQuery->getId()]);

        return MediaSender::editTextOrSend($this->navTarget() + [
            'text'         => $text,
            'parse_mode'   => 'Markdown',
            'reply_markup' => json_encode(['inline_keyboard' => [$row]]),
        ]);
    }

    /** Подтверждение из превью: выбор под блокировкой с отпечатком. */
    private function confirm(int $charId, int $questId, string $fingerprint): ServerResponse
    {
        $res = $this->chain->chooseBranch($charId, $questId, $fingerprint);
        if ($res['ok'] !== true) {
            return $this->alert(QuestChainService::branchRefusalText($res['reason'], $res['min_level']));
        }

        Request::answerCallbackQuery([
            'callback_query_id' => $this->callbackQuery->getId(),
            'text'              => 'Путь выбран!',
        ]);

        $titleRu = $res['title_ru'] !== '' ? MarkdownSafe::text($res['title_ru']) : 'выбранный путь';
        $reward  = $res['reward'];

        $text  = "🔀 *Путь выбран!*\n\n";
        $text .= "✅ Ты пошёл по пути: *{$titleRu}*\n";
        if ($reward > 0) {
            $text .= "🏆 Награда за завершение: *{$reward}* золота\n";
        }
        $text .= "\n_Остальные ветки этой развилки закрыты — на пустоши решения необратимы._\n";
        $text .= "\n🛡️ Отслеживай прогресс в *«🚀 Активные квесты»*.";

        $keyboard = ['inline_keyboard' => [[
            ['text' => '🚀 Активные квесты', 'callback_data' => 'activeQuests'],
            ['text' => '📜 Квесты и задания', 'callback_data' => 'questAndTask'],
        ]]];

        // edit-in-place (ADR-018): подтверждение жило на превью → редактируем то сообщение (fallback на новое).
        return MediaSender::editTextOrSend($this->navTarget() + [
            'text'         => $text,
            'parse_mode'   => 'Markdown',
            'reply_markup' => json_encode($keyboard),
        ]);
    }

    private function alert(string $msg): ServerResponse
    {
        Request::answerCallbackQuery([
            'callback_query_id' => $this->callbackQuery->getId(),
            'text'              => $msg,
            'show_alert'        => true,
        ]);
        return Request::emptyResponse();
    }
}
