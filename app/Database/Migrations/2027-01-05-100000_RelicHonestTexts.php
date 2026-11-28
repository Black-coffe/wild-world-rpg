<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * relic-option-a-1128 S2 (ADR-198, вариант A) — тексты о реликвиях 69/70/71 говорят правду.
 *
 * Реликвии добываются в глубоких пещерах с 55/75/100 уровня (и роботами), а событие «Открытие скрытых подземелий»
 * и боссы дают их сверх того. Тексты, где реликвии — находка «раз в жизни», «редчайшие находки пустоши» или
 * «высокоредкий ресурс для крафта, какого в обычные дни не сыскать», переписываются на месте: коллекция
 * `deep_treasures` (описание и тема), титул `treasure_hunter` и два поста сайта. В крафт реликвии не идут:
 * их берёт банк, и они закрывают коллекцию «Сокровища глубин». Чисел баланса в текстах нет, кроме порогов уровня,
 * которые страница пещер и так показывает.
 *
 * Строки на проде совпадают с сидом (SELECT 2026-11-28), поэтому правка — `str_replace` фраз в строке с нужным
 * ключом. Канон-файлы постов `app/Data/site_canon/<slug>.html` применяются только ручной `php spark
 * site:apply-canon`, поэтому те же замены внесены в файлы, а миграция меняет `site_posts` с деплоем.
 *
 * Идемпотентно: строка пишется, только если текст изменился, а старой фразы после первого прогона нет. down()
 * идёт по перевёрнутым картам. Нет таблицы — она пропускается. Схема не меняется — WipeManifest не затронут.
 */
class RelicHonestTexts extends Migration
{
    public const CAVE_SLUG = 'syre-biom-peshhery-i-podzemelja-vot-spisok-syrja-kotoroe-mozhet-byt-najdeno-i-ispolzovano';

    public const EVENT_SLUG = 'opisanie-sobytija-otkrytie-skrytyh-podzemelij';

    /**
     * Правки: таблица, колонка ключа, ключ строки, колонка текста, замены «старая фраза → новая».
     *
     * @var list<array{table:string,key_column:string,key:string,column:string,replace:array<string,string>}>
     */
    public const EDITS = [
        [
            'table'      => 'collections',
            'key_column' => 'collection_key',
            'key'        => 'deep_treasures',
            'column'     => 'description',
            'replace'    => [
                'То, что находят раз в жизни — и обычно теряют.'
                    => 'Трофеи самых глубоких пещер: за ними спускаются только закалённые выжившие.',
            ],
        ],
        [
            'table'      => 'collections',
            'key_column' => 'collection_key',
            'key'        => 'deep_treasures',
            'column'     => 'theme',
            'replace'    => ['Легендарные находки' => 'Трофеи ветеранов'],
        ],
        [
            'table'      => 'titles',
            'key_column' => 'title_key',
            'key'        => 'treasure_hunter',
            'column'     => 'description',
            'replace'    => ['— редчайшие находки пустоши.' => '— трофеи самых глубоких пещер.'],
        ],
        [
            'table'      => 'site_posts',
            'key_column' => 'slug',
            'key'        => self::CAVE_SLUG,
            'column'     => 'content_html',
            'replace'    => [
                '— самая престижная и труднодоступная находка на острове.'
                    => '— самый дорогой трофей пещер: его добывают выжившие с сотого уровня.',
                '— редчайшая находка для эндгейма.'
                    => '— добыча глубоких залов для выживших с 75 уровня.',
                'редчайшие реликвии'
                    => 'трофеи ветеранов',
            ],
        ],
        [
            'table'      => 'site_posts',
            'key_column' => 'slug',
            'key'        => self::EVENT_SLUG,
            'column'     => 'content_html',
            'replace'    => [
                'Это нечастая, но ценная удача — высокоредкий ресурс для крафта, какого в обычные дни в подземельях не сыскать.'
                    => 'Это нечастая, но ценная удача: трофеи глубоких залов — те же, что ветераны добывают в пещерах.',
                'Найденные материалы высокой редкости — ценный ресурс; берегите их для серьёзного крафта.'
                    => 'Найденные трофеи высокой редкости ценятся: их скупает банк, а три разных закрывают коллекцию «Сокровища глубин».',
                'и вынести оттуда то, что недоступно другим.'
                    => 'и вынести оттуда то, что обычно достаётся только ветеранам.',
            ],
        ],
    ];

    public function up(): void
    {
        foreach (self::EDITS as $edit) {
            $this->apply($edit, $edit['replace']);
        }
    }

    public function down(): void
    {
        foreach (self::EDITS as $edit) {
            $this->apply($edit, array_flip($edit['replace']));
        }
    }

    /**
     * @param array{table:string,key_column:string,key:string,column:string,replace:array<string,string>} $edit
     * @param array<string, string>                                                                       $replace
     */
    private function apply(array $edit, array $replace): void
    {
        $table = $edit['table'];
        if (! $this->db->tableExists($table, false) || ! $this->db->fieldExists($edit['column'], $table)) {
            return;
        }

        $rows = $this->db->table($table)
            ->select('id, ' . $edit['column'])
            ->where($edit['key_column'], $edit['key'])
            ->get()
            ->getResultArray();

        $hasUpdatedAt = $this->db->fieldExists('updated_at', $table);
        foreach ($rows as $row) {
            $text = $row[$edit['column']] ?? null;
            if (! is_string($text)) {
                continue;
            }
            $new = str_replace(array_keys($replace), array_values($replace), $text);
            if ($new === $text) {
                continue;
            }
            $set = [$edit['column'] => $new] + ($hasUpdatedAt ? ['updated_at' => date('Y-m-d H:i:s')] : []);
            $this->db->table($table)->where('id', $row['id'])->update($set);
        }
    }
}
