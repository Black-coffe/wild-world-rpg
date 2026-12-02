<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * scout-map-reveal-1202 — предел дальности робота-исследователя (ADR-024).
 *
 * Робот раскрывает одно компактное пятно кольцами от центра (клетка игрока или заданная точка)
 * и не уходит дальше этого радиуса. Читается через RobotService::explorationMaxRadius с fallback 60.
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
            'value_int'          => 60,
            'default_value_text' => '60',
            'rationale_text'     => 'Радиус (в клетках) пятна, которое робот-исследователь раскрывает кольцами вокруг центра — клетки игрока или заданной точки. 60 = круг примерно на 11 тысяч клеток: с запасом вмещает самый длинный запуск на высокой мастерской, и при этом пятно остаётся одним районом, а не россыпью по карте.',
            'effect_text'        => 'CompleteRobotExplorationHandler: клетки дальше этого радиуса от центра робот не открывает. Если вокруг меньше новых клеток, чем по плану, итог честно говорит «рядом всё уже разведано» и предлагает другие координаты.',
            'above_effect_text'  => 'При 200 робот у давно разведанного места уходит очень далеко: пятно распадается на дальнее кольцо, которое не видно на карте вокруг игрока, а запрос к карте тяжелеет квадратично.',
            'below_effect_text'  => 'При 15 круг вмещает около 700 клеток: прокачанный робот упирается в предел и открывает меньше, чем за что игрок ждал часы работы.',
            'recommended_min'    => '30',
            'recommended_max'    => '100',
            'hard_min'           => '10',
            'hard_max'           => '300',
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);
    }

    public function down(): void
    {
        $this->db->table('game_settings')->where('setting_key', self::KEY)->delete();
    }
}
