<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * scout-map-reveal-1202 — предел дальности робота-исследователя (ADR-024).
 *
 * Робот раскрывает одно компактное пятно кольцами от центра (клетка игрока или заданная точка)
 * и не уходит дальше этого радиуса. Читается через RobotService::explorationMaxRadius с fallback 70.
 *
 * Префикс 100300, не 100000: 2026-12-02-100000 уже занят FixDraftCartHonestMinusText (review round 1).
 *
 * Idempotent: пропускает существующий setting_key.
 */
class SeedRobotExplorationMaxRadius extends Migration
{
    private const KEY = 'robots.exploration.max_radius';

    public function up(): void
    {
        $exists = $this->db->table('game_settings')->where('setting_key', self::KEY)->countAllResults();
        if ($exists > 0) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('game_settings')->insert([
            'setting_key'        => self::KEY,
            'category'           => 'resources',
            'value_type'         => 'int',
            'value_int'          => 70,
            'default_value_text' => '70',
            'rationale_text'     => 'Радиус (в клетках) пятна, которое робот-исследователь раскрывает кольцами вокруг центра — клетки игрока или заданной точки. 70 = круг примерно на 15 400 клеток: вмещает самый длинный запуск (мастерская 10 уровня, Разведчик T2 — около 13 400 клеток на настройках по умолчанию) с запасом около 15%, и при этом пятно остаётся одним районом, а не россыпью по карте. Подняли выработку робота — проверь, что круг π·R² её всё ещё вмещает.',
            'effect_text'        => 'CompleteRobotExplorationHandler: клетки дальше этого радиуса от центра робот не открывает. Если вокруг меньше новых клеток, чем по плану, итог честно говорит «рядом всё уже разведано» и предлагает другие координаты.',
            'above_effect_text'  => 'При 150 (потолок) робот у давно разведанного места уходит очень далеко: пятно распадается на дальнее кольцо, которое не видно на карте вокруг игрока, а выборка карты растёт квадратично — до 301×301 ≈ 90 тысяч клеток за один запуск.',
            'below_effect_text'  => 'При 60 круг вмещает около 11 300 клеток: самый длинный запуск (около 13 400) упирается в предел на чистой земле. При 15 — около 700 клеток: прокачанный робот открывает меньше, чем за что игрок ждал часы работы.',
            'recommended_min'    => '40',
            'recommended_max'    => '100',
            'hard_min'           => '10',
            'hard_max'           => '150',
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);
    }

    public function down(): void
    {
        $this->db->table('game_settings')->where('setting_key', self::KEY)->delete();
    }
}
