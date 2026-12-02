<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Совет «Робот-исследователь открывает пятно» (TIPS-COVERAGE, ADR-134; спека scout-map-reveal-1202 S2, ask 8).
 *
 * Раньше запуск без координат вёл змейку от игрока к краю карты, и открытые клетки не было видно на карте 12×12.
 * Теперь оба режима раскрывают компактное пятно кольцами от центра (`CompleteRobotExplorationHandler`): кнопка
 * «🚀 Разведать вокруг» — вокруг игрока, «📍 Указать координаты» — вокруг точки; уже разведанное пропускается и
 * не считается. Путь к экрану робота: «🏠 База» → «🤖 Ангар» → робот (`HangarAction` → `RobotExplorerActivator`).
 * Сосед — строка в разделе `/guide` «🤖 Роботы и дроны» (`robots`). Не дубль `Robots` (тот — что роботы вообще есть).
 *
 * Без чисел (предел радиуса — `robots.exploration.max_radius`, правится в админке), media-off самодостаточен,
 * markdown-safe (парные *), категория «фракции» — та же, что у совета `Robots`. Idempotent по
 * title_en='RobotExplorerPatch'. game_tips — KEEP (WipeManifest), схема не меняется.
 */
class SeedRobotExplorerPatchTip extends Migration
{
    public const TITLE_EN = 'RobotExplorerPatch';
    public const TITLE_RU = '🔍 Робот открывает пятно вокруг';
    public const TIP_TYPE = 'фракции';
    public const CONTENT  = '🔍 *Робот-исследователь разведывает рядом.* Запусти его из *🏠 База* → *🤖 Ангар* — '
        . 'и на карте вокруг тебя появится целое пятно открытых клеток, кольцо за кольцом. Кнопка '
        . '*🚀 Разведать вокруг* открывает район вокруг тебя, а *📍 Указать координаты* — вокруг любой точки, '
        . 'куда собираешься идти. Уже разведанные клетки робот пропускает и не засчитывает, так что в отчёте '
        . 'честное число новых. Если рядом всё открыто — я так и скажу: значит, пора дать роботу другие координаты.';

    public function up(): void
    {
        if (! empty($this->db->table('game_tips')->where('title_en', self::TITLE_EN)->get()->getRowArray())) {
            return;
        }
        $now = date('Y-m-d H:i:s');

        $this->db->table('game_tips')->insert([
            'title_ru'   => self::TITLE_RU,
            'title_en'   => self::TITLE_EN,
            'tip_type'   => self::TIP_TYPE,
            'content'    => self::CONTENT,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        $this->db->table('game_tips')->where('title_en', self::TITLE_EN)->delete();
    }
}
