<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * robot-range-cost-1202 — цена дальности для запуска робота-исследователя по координатам (ADR-024).
 *
 * d = max(|dx|,|dy|) от клетки игрока при запуске до цели. До range_free клеток дорога бесплатна,
 * дальше доля плана линейно падает до range_min_share на range_max; дальше range_max запуск запрещён.
 * range_enabled=false — без штрафа и без потолка. Читается через RobotService (fallback = эти же значения).
 *
 * Idempotent: пропускает существующие setting_key.
 */
class SeedRobotExplorationRangeSettings extends Migration
{
    public function up(): void
    {
        $now  = date('Y-m-d H:i:s');
        $rows = [
            [
                'setting_key'        => 'robots.exploration.range_enabled',
                'category'           => 'resources',
                'value_type'         => 'bool',
                'value_bool'         => 1,
                'default_value_text' => 'true',
                'rationale_text'     => 'Killswitch цены дальности для запуска робота-исследователя по координатам. true — чем дальше точка от игрока, тем меньше клеток робот откроет, а дальше предела запуск запрещён: робот не служит бесплатной разведкой всей карты из одного угла.',
                'effect_text'        => 'RobotService::rangeShare / rangeAllowed. false → доля всегда 1 и потолка нет: запуск по координатам работает как до robot-range-cost-1202. Уже запущенные задачи используют долю, сохранённую при запуске.',
                'above_effect_text'  => 'true: дальние запуски дороже, разведка дальних районов требует идти туда самому или ставить вышку связи.',
                'below_effect_text'  => 'false: мгновенный откат — из угла карты робот снова открывает полный план в противоположном углу.',
                'recommended_min'    => null,
                'recommended_max'    => null,
                'hard_min'           => null,
                'hard_max'           => null,
            ],
            [
                'setting_key'        => 'robots.exploration.range_free',
                'category'           => 'resources',
                'value_type'         => 'int',
                'value_int'          => 10,
                'default_value_text' => '10',
                'rationale_text'     => 'Сколько клеток от игрока дорога робота бесплатна (расстояние Чебышёва). 10 — ближние окрестности: запуск «на соседний холм» не наказывается, штраф начинается там, где игрок мог бы и сам дойти за поход.',
                'effect_text'        => 'RobotService::rangeShare: при d ≤ range_free доля плана = 1; дальше линейный спад до range_min_share на range_max.',
                'above_effect_text'  => 'При 50 треть потолка бесплатна: робот снова открывает полный план далеко от игрока, штраф ощущается только у самого края.',
                'below_effect_text'  => 'При 0 штраф с первой клетки: даже запуск рядом теряет немного клеток, и игрок видит «дорога съест 1%» почти всегда.',
                'recommended_min'    => '5',
                'recommended_max'    => '30',
                'hard_min'           => '0',
                'hard_max'           => '100',
            ],
            [
                'setting_key'        => 'robots.exploration.range_max',
                'category'           => 'resources',
                'value_type'         => 'int',
                'value_int'          => 150,
                'default_value_text' => '150',
                'rationale_text'     => 'Дальше скольких клеток от игрока робот не запускается (расстояние Чебышёва). 150 — заметная часть карты 1000×1000: из угла нельзя разведать противоположный угол, а на пределе робот открывает лишь range_min_share плана.',
                'effect_text'        => 'RobotService::rangeAllowed: d > range_max → запуск отклонён с причиной, без задачи и без износа. Также конец линейного спада доли в rangeShare.',
                'above_effect_text'  => 'При 600 из центра карты достаётся почти любой угол: потолок перестаёт защищать от разведки всей карты с одного места.',
                'below_effect_text'  => 'При 30 робот по координатам работает только рядом с игроком, а спад доли становится крутым: в 20 клетках уже половина плана.',
                'recommended_min'    => '100',
                'recommended_max'    => '300',
                'hard_min'           => '20',
                'hard_max'           => '1000',
            ],
            [
                'setting_key'        => 'robots.exploration.range_min_share',
                'category'           => 'resources',
                'value_type'         => 'float',
                'value_float'        => 0.10,
                'default_value_text' => '0.10',
                'rationale_text'     => 'Какая доля планового числа клеток остаётся на самом пределе дальности (range_max). 0.10 — слова владельца: «вместо 100 ячеек изучит только 10». Пол линейного спада.',
                'effect_text'        => 'RobotService::rangeShare: на range_max доля = это значение; открыто клеток = floor(план × доля). Итог разведки говорит, сколько съела дорога.',
                'above_effect_text'  => 'При 0.6 дальний запуск теряет лишь 40%: робот всё ещё выгодно разведывает дальние районы, не выходя из лагеря.',
                'below_effect_text'  => 'При 0.0 на пределе робот не открывает ничего: часы работы и износ впустую, запуск у края теряет смысл.',
                'recommended_min'    => '0.05',
                'recommended_max'    => '0.30',
                'hard_min'           => '0.00',
                'hard_max'           => '1.00',
            ],
        ];

        foreach ($rows as $row) {
            if ($this->db->table('game_settings')->where('setting_key', $row['setting_key'])->countAllResults() > 0) {
                continue;
            }
            $row['created_at'] = $now;
            $row['updated_at'] = $now;
            $this->db->table('game_settings')->insert($row);
        }
    }

    public function down(): void
    {
        $this->db->table('game_settings')->whereIn('setting_key', [
            'robots.exploration.range_enabled',
            'robots.exploration.range_free',
            'robots.exploration.range_max',
            'robots.exploration.range_min_share',
        ])->delete();
    }
}
