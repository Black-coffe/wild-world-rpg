<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Совет «RobotExplorerPatch» — пятно у точки запуска (TIPS-COVERAGE, ADR-134; спека scout-launch-centre-1202, ask 4).
 *
 * Запуск без координат теперь запоминает клетку игрока (`StartRobotExplorationAction` → task_settings.launch_cell),
 * и `CompleteRobotExplorationHandler` открывает пятно вокруг неё, даже если игрок за часы разведки ушёл в поход.
 * Совет, уже посеянный на проде `SeedRobotExplorerPatchTip`, говорил «вокруг тебя» — переписываем его текст.
 *
 * Idempotent по title_en='RobotExplorerPatch': UPDATE, если строка есть; INSERT, если её нет — дубля не бывает.
 * Без чисел баланса, media-off самодостаточен, markdown-safe (парные *), категория «фракции» — как у сида.
 * game_tips — KEEP (WipeManifest), схема не меняется.
 */
class UpdateRobotExplorerPatchTipLaunchPoint extends Migration
{
    public const TITLE_EN = 'RobotExplorerPatch';
    public const TITLE_RU = '🔍 Робот открывает пятно у точки запуска';
    public const TIP_TYPE = 'фракции';
    public const CONTENT  = '🔍 *Робот-исследователь разведывает вокруг точки запуска.* Запусти его из *🏠 База* → '
        . '*🤖 Ангар* — он запомнит клетку, где ты стоишь, и на карте вокруг неё появится целое пятно открытых клеток, '
        . 'кольцо за кольцом. Можешь спокойно уходить хоть в поход: робот разведает окрестности точки запуска, а не '
        . 'то место, где ты окажешься к концу. Кнопка *🚀 Разведать вокруг* открывает район вокруг точки запуска, а '
        . '*📍 Указать координаты* — вокруг любой точки, куда собираешься идти. Уже разведанные клетки робот '
        . 'пропускает и не засчитывает, так что в отчёте честное число новых. Если рядом всё открыто — я так и скажу: '
        . 'значит, пора дать роботу другие координаты.';

    /** Текст и заголовок до этой миграции (`SeedRobotExplorerPatchTip`) — для отката. */
    private const OLD_TITLE_RU = '🔍 Робот открывает пятно вокруг';
    private const OLD_CONTENT  = '🔍 *Робот-исследователь разведывает рядом.* Запусти его из *🏠 База* → *🤖 Ангар* — '
        . 'и на карте вокруг тебя появится целое пятно открытых клеток, кольцо за кольцом. Кнопка '
        . '*🚀 Разведать вокруг* открывает район вокруг тебя, а *📍 Указать координаты* — вокруг любой точки, '
        . 'куда собираешься идти. Уже разведанные клетки робот пропускает и не засчитывает, так что в отчёте '
        . 'честное число новых. Если рядом всё открыто — я так и скажу: значит, пора дать роботу другие координаты.';

    public function up(): void
    {
        $now    = date('Y-m-d H:i:s');
        $exists = $this->db->table('game_tips')->where('title_en', self::TITLE_EN)->get()->getRowArray();

        if (! empty($exists)) {
            $this->db->table('game_tips')->where('title_en', self::TITLE_EN)->update([
                'title_ru'   => self::TITLE_RU,
                'content'    => self::CONTENT,
                'updated_at' => $now,
            ]);

            return;
        }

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
        $this->db->table('game_tips')->where('title_en', self::TITLE_EN)->update([
            'title_ru' => self::OLD_TITLE_RU,
            'content'  => self::OLD_CONTENT,
        ]);
    }
}
