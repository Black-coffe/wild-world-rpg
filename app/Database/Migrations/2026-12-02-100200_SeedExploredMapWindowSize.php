<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * scout-map-reveal-1202 — сторона окна картинки «🔍 Что я открыл» (ADR-024).
 *
 * Картинка рисует квадрат этой стороны вокруг игрока (зажатый в края мира), а не прямоугольник по
 * всем разведанным клеткам: старые «змейки» робота растягивали его на всю ширину острова и
 * сплющивали район игрока в полоску. Данные не трогаются; caption даёт полное число разведанного.
 * Читается через ExploredMapService::windowSize с fallback 200.
 *
 * Idempotent: пропускает существующий setting_key.
 */
class SeedExploredMapWindowSize extends Migration
{
    private const KEY = 'explored_map.window_size';

    public function up(): void
    {
        $exists = $this->db->table('game_settings')->where('setting_key', self::KEY)->countAllResults();
        if ($exists > 0) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('game_settings')->insert([
            'setting_key'        => self::KEY,
            'category'           => 'world',
            'value_type'         => 'int',
            'value_int'          => 200,
            'default_value_text' => '200',
            'rationale_text'     => 'Сторона квадрата (в клетках) вокруг игрока, который рисует картинка «🔍 Что я открыл». 200 = 4 пикселя на клетку на холсте 900: видно и пятно робота-исследователя (радиус до 60), и дорогу от базы, а дальние следы старых разведок не сплющивают картинку.',
            'effect_text'        => 'ExploredMapService::renderPng: клетки вне квадрата не загружаются и не рисуются. Число «всего разведано» в подписи считает все клетки, окно на него не влияет.',
            'above_effect_text'  => 'При 600 клетка становится 1 пикселем: пятно робота и дорога вокруг игрока снова превращаются в точки, как до окна.',
            'below_effect_text'  => 'При 50 картинка показывает только ближайшие клетки: пятно робота на краю радиуса и соседние базы выпадают из кадра.',
            'recommended_min'    => '100',
            'recommended_max'    => '300',
            'hard_min'           => '30',
            'hard_max'           => '1000',
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);
    }

    public function down(): void
    {
        $this->db->table('game_settings')->where('setting_key', self::KEY)->delete();
    }
}
