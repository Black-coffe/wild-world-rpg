<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * d3-on-islandheart-1128, после включения: владелец поднял `world.strategic.islandheart.max_spawns` до 3
 * (2026-11-29, «max_spawns=3, 48 h stays»): при одном Сердце и 48 ч новый участник цепочки появлялся раз в двое
 * суток. Тексты, говорившие «одно Сердце на мир», после этого врут:
 *   - совет `IslandHeart` («бьётся единственное на острове Сердце») — его видят игроки в `/tips` и «Совете дня»;
 *   - тексты настройки в админке (rationale / above, recommended_max = 1).
 * Миграция меняет только эти фразы и только если в строке стоит прежний текст; значение настройки не трогает.
 * down() возвращает прежние тексты по тому же правилу. Схема не меняется — WipeManifest не затронут. Идемпотентно.
 */
class IslandHeartThreeSpawnsTexts extends Migration
{
    public const SETTING_KEY = 'world.strategic.islandheart.max_spawns';
    public const TIP_TITLE   = 'IslandHeart';

    /** Фраза совета: прежняя → новая. */
    public const TIP_OLD = 'Где-то в вулканах бьётся единственное на острове Сердце — с него ';
    public const TIP_NEW = 'Где-то в вулканах бьётся Сердце — редкая находка, с неё ';

    public const OLD_TEXTS = [
        'rationale_text'  => 'Сколько «Сердец острова» (капстон главы 1, ADR-067 W13, вне фракций) одновременно на карте. Решение владельца 2026-11-28: одно Сердце на мир. Обысканное Сердце не возвращается сразу: генератор ждёт respawn_time объекта (48 ч) и только потом ставит новое — это редкая находка, а не точка фарма. 0 = выключено: Сердце не появляется, цепочка не запускается.',
        'above_effect_text' => 'При 2+ Сердце перестаёт быть редким: за 48 ч его находят сразу несколько игроков, цепочка открывается почти без поиска, и золото цепочки (22 500 на персонажа) уходит быстрее.',
        'recommended_max' => '1',
    ];

    public const NEW_TEXTS = [
        'rationale_text'  => 'Сколько «Сердец острова» (капстон главы 1, ADR-067 W13, вне фракций) одновременно на карте. Решение владельца 2026-11-29: три Сердца (при одном и 48 ч новый участник цепочки появлялся раз в двое суток, на 16 активных игроков 20+ — около месяца). Обысканное Сердце не возвращается сразу: генератор ждёт respawn_time объекта (48 ч) и только потом ставит новое — это редкая находка, а не точка фарма. Сколько всего золота уйдёт, число не меняет (цепочка платит один раз на персонажа), меняет скорость. 0 = выключено.',
        'above_effect_text' => 'При 5+ Сердце перестаёт быть редким: его находят почти без поиска, цепочка (22 500 на персонажа) раздаётся всем игрокам 20+ за считаные дни.',
        'recommended_max' => '3',
    ];

    public function up(): void
    {
        $this->swapTip(self::TIP_OLD, self::TIP_NEW);
        $this->swapTexts(self::OLD_TEXTS, self::NEW_TEXTS);
    }

    public function down(): void
    {
        $this->swapTip(self::TIP_NEW, self::TIP_OLD);
        $this->swapTexts(self::NEW_TEXTS, self::OLD_TEXTS);
    }

    private function swapTip(string $from, string $to): void
    {
        if (! $this->db->tableExists('game_tips', false)) {
            return;
        }
        $row = $this->db->table('game_tips')->where('title_en', self::TIP_TITLE)->get()->getRowArray();
        if (! is_array($row) || ! is_string($row['content'] ?? null) || ! str_contains($row['content'], $from)) {
            return;
        }
        $this->db->table('game_tips')->where('title_en', self::TIP_TITLE)
            ->update(['content' => str_replace($from, $to, $row['content'])]);
    }

    /**
     * @param array<string, string> $from
     * @param array<string, string> $to
     */
    private function swapTexts(array $from, array $to): void
    {
        if (! $this->db->tableExists('game_settings', false)) {
            return;
        }
        $row = $this->db->table('game_settings')->where('setting_key', self::SETTING_KEY)->get()->getRowArray();
        if (! is_array($row)) {
            return;
        }
        $set = [];
        foreach ($to as $column => $text) {
            if (array_key_exists($column, $row) && (string) $row[$column] === $from[$column]) {
                $set[$column] = $text;
            }
        }
        if ($set === []) {
            return;
        }
        if (array_key_exists('updated_at', $row)) {
            $set['updated_at'] = date('Y-m-d H:i:s');
        }
        $this->db->table('game_settings')->where('setting_key', self::SETTING_KEY)->update($set);
    }
}
