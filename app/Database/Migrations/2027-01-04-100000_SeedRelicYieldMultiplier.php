<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * relic-option-a-1128 S1 (ADR-198, вариант A) — рычаг добычи реликвий в `GameSettings` (ADR-024).
 *
 * `gather.relic_yield_multiplier` масштабирует количество реликвий 69/70/71 (`Config\Relics`) в добыче персонажа
 * (`GatherTaskHandler`, и обычное завершение, и прерванная добыча) и в сборе робота (`CompleteRobotGatheringHandler`)
 * на последнем дробном шаге перед округлением (`GatherFormulaService::roundGatherAmount`). Дефолт 1.0 — выход ровно
 * как до этой миграции. Запасы игроков не трогаются.
 *
 * game_settings = KEEP (WipeManifest не трогаем). Идемпотентно по setting_key. Категория resources — рядом с
 * ключами роботов и инструментов добычи.
 */
class SeedRelicYieldMultiplier extends Migration
{
    /**
     * @var list<array{setting_key:string,category:string,value_type:string,value_float:float,default_value_text:string,recommended_min:string,recommended_max:string,hard_min:string,hard_max:string,rationale_text:string,effect_text:string,above_effect_text:string,below_effect_text:string}>
     */
    public const ROWS = [
        [
            'setting_key'        => 'gather.relic_yield_multiplier',
            'category'           => 'resources',
            'value_type'         => 'float',
            'value_float'        => 1.0,
            'default_value_text' => '1.0',
            'recommended_min'    => '0.1',
            'recommended_max'    => '1.0',
            'hard_min'           => '0.0',
            'hard_max'           => '2.0',
            'rationale_text'     => 'Выбор владельца 27.11 («A: честный канон + рычаг»): реликвии — тяжёлая добыча глубоких пещер для ветеранов (с 55, 75 и 100 уровня), а не находка раз в жизни. Ключ даёт поменять их приток из добычи без релиза кода. 1.0 — ровно столько, сколько игроки добывают сейчас.',
            'effect_text'        => 'Умножает количество реликвий (Изотопное ядро «Дракон-4», Архивный носитель Предтеч, Релейный венец Глубины) в добыче персонажа и в сборе робота-добытчика — на последнем шаге перед округлением. Ниже 1.0 дробная часть округляется с шансом, так что в среднем выход ровно пропорционален ключу. Другие ресурсы, событие «Открытие скрытых подземелий», лут боссов и уже накопленные запасы не меняются.',
            'above_effect_text'  => 'При 1.5–2.0 реликвий приходит больше: растёт золото от их продажи банку, коллекция «Сокровища глубин» закрывается быстрее, и трофей ветеранов дешевеет.',
            'below_effect_text'  => 'При 0.1–0.3 реликвии из добычи становятся редкостью, их основной источник — событие и боссы. 0.0 — добыча и роботы реликвий не дают совсем.',
        ],
    ];

    public function up(): void
    {
        $now = date('Y-m-d H:i:s');

        foreach (self::ROWS as $row) {
            $existing = $this->db->table('game_settings')
                ->where('setting_key', $row['setting_key'])
                ->get()
                ->getRowArray();
            if (! empty($existing)) {
                continue;
            }
            $this->db->table('game_settings')->insert(array_merge($row, [
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        }
    }

    public function down(): void
    {
        $this->db->table('game_settings')
            ->whereIn('setting_key', array_column(self::ROWS, 'setting_key'))
            ->delete();
    }
}
