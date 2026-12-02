<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Совет «Дальняя точка — меньше клеток» (TIPS-COVERAGE, ADR-134; спека robot-range-cost-1202 S3, ask 8).
 *
 * Запуск робота-исследователя по координатам теперь платит за дорогу: от клетки игрока до точки (Чебышёв) часть
 * срока уходит «в пути», клеток — пропорционально часам «на месте»; за пределом `robots.exploration.range_max`
 * запуск отклоняется. До запуска — превью с ценой дороги и кнопкой «✅ Запустить» (`RobotRangeLaunchAction`).
 * Сосед — строка «📏 Дальность» в разделе `/guide` «🤖 Роботы и дроны» (`robots`). Не дубль `RobotExplorerPatch`
 * (тот — про пятно вокруг точки запуска).
 *
 * Без чисел (range_free / range_max / range_min_share правятся в админке), media-off самодостаточен,
 * markdown-safe (парные *), категория «фракции» — как у советов о роботах. Idempotent по
 * title_en='RobotRangeCost'. game_tips — KEEP (WipeManifest), схема не меняется.
 */
class SeedRobotRangeTip extends Migration
{
    public const TITLE_EN = 'RobotRangeCost';
    public const TITLE_RU = '📏 Дальняя точка — меньше клеток';
    public const TIP_TYPE = 'фракции';
    public const CONTENT  = '📏 *Чем дальше точка, тем меньше клеток.* Когда запускаешь робота кнопкой '
        . '*📍 Указать координаты*, он сперва едет туда от клетки, где ты стоишь, — и дорога съедает часть срока: '
        . 'в пути он ничего не открывает, а на месте остаётся меньше часов. Совсем далёкую точку он не возьмёт, '
        . 'я скажу, где предел. Перед запуском покажу, сколько уйдёт на дорогу и сколько клеток он откроет '
        . 'примерно, — решай и жми *✅ Запустить*. Хочешь полный улов — подойди к цели поближе.';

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
