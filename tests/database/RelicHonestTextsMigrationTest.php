<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Migrations\RelicHonestTexts;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

/**
 * relic-option-a-1128 S2 (asks 4, 5) — тексты о реликвиях 69/70/71 говорят правду: это трофей глубоких пещер для
 * ветеранов (с 55/75/100 уровня), а не находка «раз в жизни» и не «высокоредкий ресурс для крафта» только в событие.
 *
 * Строки как на проде (SELECT 2026-11-28): коллекция `deep_treasures`, титул `treasure_hunter`, два поста сайта.
 * Ожидаемые тексты — литералы теста, не константы миграции. up() дважды: старых фраз нет, новые есть, посты в БД
 * совпадают с канон-файлами `app/Data/site_canon/`, чужие строки не тронуты, повтор ничего не меняет. down()
 * возвращает прежние тексты. Нет таблицы — миграция её пропускает.
 *
 * @internal
 */
final class RelicHonestTextsMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;

    private const TABLES = ['collections', 'titles', 'site_posts'];

    private const CAVE_SLUG = 'syre-biom-peshhery-i-podzemelja-vot-spisok-syrja-kotoroe-mozhet-byt-najdeno-i-ispolzovano';

    private const EVENT_SLUG = 'opisanie-sobytija-otkrytie-skrytyh-podzemelij';

    private const COLLECTION_DESC_OLD = 'То, что находят раз в жизни — и обычно теряют. Здесь они останутся навсегда.';

    private const COLLECTION_DESC_NEW = 'Трофеи самых глубоких пещер: за ними спускаются только закалённые выжившие. Здесь они останутся навсегда.';

    private const THEME_OLD = 'Легендарные находки';

    private const THEME_NEW = 'Трофеи ветеранов';

    private const TITLE_OLD = 'Собрал коллекцию «Сокровища глубин» — редчайшие находки пустоши.';

    private const TITLE_NEW = 'Собрал коллекцию «Сокровища глубин» — трофеи самых глубоких пещер.';

    /** Пост о сырье пещер: старая фраза → новая. */
    private const CAVE_PHRASES = [
        '— самая престижная и труднодоступная находка на острове.'
            => '— самый дорогой трофей пещер: его добывают выжившие с сотого уровня.',
        '— редчайшая находка для эндгейма.'
            => '— добыча глубоких залов для выживших с 75 уровня.',
        'редчайшие реликвии'
            => 'трофеи ветеранов',
    ];

    /** Пост о событии «Открытие скрытых подземелий»: старая фраза → новая. */
    private const EVENT_PHRASES = [
        'Это нечастая, но ценная удача — высокоредкий ресурс для крафта, какого в обычные дни в подземельях не сыскать.'
            => 'Это нечастая, но ценная удача: трофеи глубоких залов — те же, что ветераны добывают в пещерах.',
        'Найденные материалы высокой редкости — ценный ресурс; берегите их для серьёзного крафта.'
            => 'Найденные трофеи высокой редкости ценятся: их скупает банк, а три разных закрывают коллекцию «Сокровища глубин».',
        'и вынести оттуда то, что недоступно другим.'
            => 'и вынести оттуда то, что обычно достаётся только ветеранам.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'Database/Migrations/2027-01-05-100000_RelicHonestTexts.php';
        $db = Database::connect('tests');
        $this->dropTables();
        $db->query("CREATE TABLE {$db->prefixTable('collections')} (id INT AUTO_INCREMENT PRIMARY KEY, collection_key VARCHAR(64), name VARCHAR(128), description VARCHAR(512) DEFAULT '', theme VARCHAR(64) DEFAULT '', min_level INT DEFAULT 50, reward_title_key VARCHAR(64) NULL, icon VARCHAR(16) NULL, sort_order INT DEFAULT 0, enabled TINYINT DEFAULT 1, UNIQUE KEY uq_key (collection_key)) DEFAULT CHARSET=utf8mb4");
        $db->query("CREATE TABLE {$db->prefixTable('titles')} (id INT AUTO_INCREMENT PRIMARY KEY, title_key VARCHAR(64), name VARCHAR(64), description VARCHAR(255) DEFAULT '', source_type VARCHAR(16), source_ref VARCHAR(64), created_at DATETIME NULL, updated_at DATETIME NULL, UNIQUE KEY uq_key (title_key)) DEFAULT CHARSET=utf8mb4");
        $db->query("CREATE TABLE {$db->prefixTable('site_posts')} (id INT AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(255), title VARCHAR(255) NULL, content_html MEDIUMTEXT NULL, excerpt TEXT NULL, updated_at DATETIME NULL) DEFAULT CHARSET=utf8mb4");

        $db->table('collections')->insertBatch([
            ['collection_key' => 'deep_treasures', 'name' => 'Сокровища глубин', 'description' => self::COLLECTION_DESC_OLD, 'theme' => self::THEME_OLD, 'reward_title_key' => 'treasure_hunter'],
            ['collection_key' => 'other', 'name' => 'Другая', 'description' => self::COLLECTION_DESC_OLD, 'theme' => self::THEME_OLD, 'reward_title_key' => null],
        ]);
        $db->table('titles')->insertBatch([
            ['title_key' => 'treasure_hunter', 'name' => 'Кладоискатель', 'description' => self::TITLE_OLD, 'source_type' => 'collection', 'source_ref' => 'deep_treasures'],
            ['title_key' => 'other_title', 'name' => 'Другой', 'description' => self::TITLE_OLD, 'source_type' => 'collection', 'source_ref' => 'other'],
        ]);
        $db->table('site_posts')->insertBatch([
            ['slug' => self::CAVE_SLUG, 'title' => 'Сырье | биом «Пещеры и подземелья»', 'content_html' => $this->livePost(self::CAVE_SLUG, self::CAVE_PHRASES)],
            ['slug' => self::EVENT_SLUG, 'title' => 'Открытие скрытых подземелий', 'content_html' => $this->livePost(self::EVENT_SLUG, self::EVENT_PHRASES)],
            ['slug' => 'other-post', 'title' => 'Другой', 'content_html' => '<p>Журнал — редчайшая находка для эндгейма.</p>'],
        ]);
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        parent::tearDown();
    }

    public function testUpTwiceWritesHonestTextsAndDownRestoresThem(): void
    {
        $db     = Database::connect('tests');
        $forge  = Database::forge('tests');
        $before = $this->snapshot();

        (new RelicHonestTexts($forge))->up();
        $afterFirst = $this->snapshot();

        $deep = $db->table('collections')->where('collection_key', 'deep_treasures')->get()->getRowArray();
        $this->assertIsArray($deep);
        $this->assertSame(self::COLLECTION_DESC_NEW, $deep['description'], 'коллекция больше не «раз в жизни»');
        $this->assertSame(self::THEME_NEW, $deep['theme']);

        $title = $db->table('titles')->where('title_key', 'treasure_hunter')->get()->getRowArray();
        $this->assertIsArray($title);
        $this->assertSame(self::TITLE_NEW, $title['description'], 'титул больше не «редчайшие находки пустоши»');

        foreach ([self::CAVE_SLUG => self::CAVE_PHRASES, self::EVENT_SLUG => self::EVENT_PHRASES] as $slug => $phrases) {
            $post = $this->post($slug);
            foreach ($phrases as $old => $new) {
                $this->assertStringNotContainsString($old, $post, "пост {$slug} не говорит «{$old}»");
                $this->assertSame(1, substr_count($post, $new), "пост {$slug} говорит «{$new}»");
            }
            $this->assertSame($this->canon($slug), $post, "пост {$slug} в БД совпадает с канон-файлом сайта");
        }
        $this->assertStringNotContainsString('редчайшие реликвии', $this->post(self::CAVE_SLUG), 'вступление поста пещер: реликвии — трофеи ветеранов, не «редчайшие»');
        $this->assertStringNotContainsString('для крафта', $this->post(self::EVENT_SLUG), 'реликвии не идут в крафт — пост об этом не говорит');
        $this->assertStringNotContainsString('недоступно другим', $this->post(self::EVENT_SLUG));

        $this->assertSame($before['collections'][1], $afterFirst['collections'][1], 'чужая коллекция не тронута');
        $this->assertSame($before['titles'][1], $afterFirst['titles'][1], 'чужой титул не тронут');
        $this->assertSame($before['site_posts'][2], $afterFirst['site_posts'][2], 'чужой пост не тронут');

        (new RelicHonestTexts($forge))->up();
        $this->assertSame($afterFirst, $this->snapshot(), 'повтор up() ничего не меняет');

        (new RelicHonestTexts($forge))->down();
        $this->assertSame($before, $this->snapshot(), 'down() возвращает прежние тексты');
    }

    public function testUpSkipsMissingTables(): void
    {
        $db = Database::connect('tests');
        $db->query('DROP TABLE IF EXISTS ' . $db->prefixTable('titles'));
        $db->query('DROP TABLE IF EXISTS ' . $db->prefixTable('site_posts'));

        (new RelicHonestTexts(Database::forge('tests')))->up();

        $deep = $db->table('collections')->where('collection_key', 'deep_treasures')->get()->getRowArray();
        $this->assertIsArray($deep);
        $this->assertSame(self::COLLECTION_DESC_NEW, $deep['description']);
    }

    /**
     * Пост на проде до этой правки: канон-файл, в котором новые фразы возвращены к старым (до правки файла
     * это сам файл).
     *
     * @param array<string, string> $phrases
     */
    private function livePost(string $slug, array $phrases): string
    {
        return str_replace(array_values($phrases), array_keys($phrases), $this->canon($slug));
    }

    private function canon(string $slug): string
    {
        $html = file_get_contents(APPPATH . 'Data/site_canon/' . $slug . '.html');
        $this->assertIsString($html);

        return $html;
    }

    private function post(string $slug): string
    {
        $row = Database::connect('tests')->table('site_posts')->where('slug', $slug)->get()->getRowArray();
        $this->assertIsArray($row);

        return (string) $row['content_html'];
    }

    /**
     * Тексты всех строк без меток времени.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        $db = Database::connect('tests');

        return [
            'collections' => $db->table('collections')->select('id, collection_key, name, description, theme')->orderBy('id')->get()->getResultArray(),
            'titles'      => $db->table('titles')->select('id, title_key, name, description')->orderBy('id')->get()->getResultArray(),
            'site_posts'  => $db->table('site_posts')->select('id, slug, title, content_html')->orderBy('id')->get()->getResultArray(),
        ];
    }

    private function dropTables(): void
    {
        $db = Database::connect('tests');
        foreach (self::TABLES as $t) {
            $db->query('DROP TABLE IF EXISTS ' . $db->prefixTable($t));
        }
    }
}
