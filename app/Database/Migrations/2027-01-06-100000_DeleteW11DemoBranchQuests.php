<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * d3-on-branching-1128 S3 (ask 3) — удаляет демо-развилку W11 до включения `quests.branching_enabled`.
 *
 * `W11SeedDemoBranchQuests` (2026-06-04-120000) посеял `DemoScoutCrossroads` → `DemoPathSettlement` /
 * `DemoPathSalvage` для проверки движка. С включённым флагом живой игрок не должен их увидеть, поэтому строки
 * удаляются по `title_en`. На проде на `quests.id` ссылаются только `quest_steps` и `quest_requirements`
 * (ON DELETE CASCADE); их строки демо-квестов удаляются явно, чтобы не зависеть от каскада. `quests` — KEEP
 * в WipeManifest, манифест не меняется. Идемпотентна: повтор ничего не находит. down() возвращает три строки
 * как в исходном сиде (пропуская уже существующие).
 */
class DeleteW11DemoBranchQuests extends Migration
{
    private const DEMO_TITLES = ['DemoScoutCrossroads', 'DemoPathSettlement', 'DemoPathSalvage'];

    public function up(): void
    {
        $ids = array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->db->table('quests')->select('id')->whereIn('title_en', self::DEMO_TITLES)->get()->getResultArray(),
        );
        if ($ids === []) {
            return;
        }

        foreach (['quest_steps', 'quest_requirements'] as $child) {
            if ($this->db->tableExists($child)) {
                $this->db->table($child)->whereIn('quest_id', $ids)->delete();
            }
        }
        $this->db->table('quests')->whereIn('id', $ids)->delete();
    }

    public function down(): void
    {
        $quests = [
            [
                'title_ru'           => 'Развилка разведчика',
                'title_en'           => 'DemoScoutCrossroads',
                'description'        => 'На перекрёстке у разрушенного указателя ты встречаешь раненого караванщика. Он просит помощи — но рядом брошены и нетронутые припасы. Скоро придётся решать, кому ты на этой пустоши: тому, кто протягивает руку, или тому, кто берёт своё.',
                'status'             => 'active',
                'min_level'          => 1,
                'reward_type'        => 'gold',
                'reward'             => 500,
                'prerequisite_quest' => null,
                'objective_type'     => 'char_level',
                'objective_target'   => null,
                'objective_qty'      => 2,
                'branch_group'       => null,
                'branch_label'       => null,
            ],
            [
                'title_ru'           => 'Путь помощи: поселение',
                'title_en'           => 'DemoPathSettlement',
                'description'        => 'Ты выбрал помочь. Караванщик приводит тебя в небольшое поселение выживших — здесь тебя запомнят как друга. Докажи, что не зря: достигни 3 уровня, защищая этих людей.',
                'status'             => 'active',
                'min_level'          => 1,
                'reward_type'        => 'gold',
                'reward'             => 1500,
                'prerequisite_quest' => 'DemoScoutCrossroads',
                'objective_type'     => 'char_level',
                'objective_target'   => null,
                'objective_qty'      => 3,
                'branch_group'       => 'demo_crossroads',
                'branch_label'       => '🤝 Помочь поселению',
            ],
            [
                'title_ru'           => 'Путь добычи: припасы',
                'title_en'           => 'DemoPathSalvage',
                'description'        => 'Ты выбрал забрать припасы себе. Караванщик уходит ни с чем, но твои сумки полны — на пустоши выживает сильнейший. Распорядись добычей с умом: достигни 3 уровня.',
                'status'             => 'active',
                'min_level'          => 1,
                'reward_type'        => 'gold',
                'reward'             => 1500,
                'prerequisite_quest' => 'DemoScoutCrossroads',
                'objective_type'     => 'char_level',
                'objective_target'   => null,
                'objective_qty'      => 3,
                'branch_group'       => 'demo_crossroads',
                'branch_label'       => '🎒 Забрать припасы',
            ],
        ];

        foreach ($quests as $q) {
            $exists = $this->db->table('quests')->where('title_en', $q['title_en'])->countAllResults();
            if ($exists > 0) {
                continue;
            }
            $this->db->table('quests')->insert($q);
        }
    }
}
