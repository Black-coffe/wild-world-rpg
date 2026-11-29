<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Onboarding;

use App\Database\Migrations\SeedIslandHeartTip;
use App\Services\Onboarding\GuideCatalog;
use App\Services\Onboarding\GuideService;
use App\Services\Player\TipService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * d3-on-islandheart-1128 S4 (asks 4, 5) — раздел `/guide` «Сердце острова» и совет о нём.
 *
 * Оба живут за `world.strategic.islandheart.max_spawns` (HONEST-OFF): пока Сердце не спавнится (0), справочник и
 * советы не выдают его за живое; включили (1 и больше) — видны. Тексты без чисел (суммы — в `quests.reward`,
 * уровень — в `quests.min_level`, правятся в админке), markdown-safe, путь сверен с кодом: легенда карты с
 * компасом биомов (`MapLegendAction` → `BiomeCompassService`, только Telegram), сигнал в Походе
 * (`ObjectSignalService`), кнопка на клетке и замок (`StrategicObjectService::searchButtonLabel`).
 *
 * @internal
 */
final class IslandHeartGuideTipTest extends CIUnitTestCase
{
    private const FLAG = 'world.strategic.islandheart.max_spawns';

    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'Database/Migrations/2027-01-09-100000_SeedIslandHeartTip.php';
    }

    public function testHeartSectionVisibleOnlyWhenHeartSpawns(): void
    {
        $off = array_column(GuideCatalog::visibleSections(static fn (string $flag): bool => $flag !== self::FLAG), 'key');
        $on  = array_column(GuideCatalog::visibleSections(static fn (string $flag): bool => true), 'key');

        $this->assertNotContains('heart', $off, 'При max_spawns=0 раздела «Сердце острова» в /guide быть не должно.');
        $this->assertContains('heart', $on, 'При max_spawns>0 раздел «Сердце острова» виден.');
        $this->assertContains('heart', array_column(GuideCatalog::sections(), 'key'), 'sections() остаётся полным.');

        $section = GuideCatalog::find('heart', static fn (string $flag): bool => true);
        $this->assertNotNull($section);
        $this->assertSame(self::FLAG, $section['flag'] ?? null);
        $this->assertSame('end', $section['group']);
    }

    public function testHeartSectionNamesThePathAndHasNoNumbers(): void
    {
        $section = GuideCatalog::find('heart', static fn (string $flag): bool => true);
        $this->assertNotNull($section);
        $body = $section['body'];

        foreach (['🌋', '«🌍 Мир»', '«❓ Легенда»', 'в Telegram', 'Поход', 'Слабый сигнал', '«🔍 Обыскать: Сердце острова»', '🔒', '📋 Дела', 'развилк', 'навсегда'] as $needle) {
            $this->assertStringContainsString($needle, $body, "Раздел «Сердце острова» не говорит «{$needle}».");
        }
        $this->assertSame(0, preg_match('/\d/u', $body . $section['title'] . $section['button']), 'В разделе нет чисел: награды, уровень и срок правятся в админке.');
    }

    public function testHeartSectionRendersMarkdownSafe(): void
    {
        $text = (new GuideService(static fn (string $flag): bool => true))->sectionPayload('heart')['text'];

        $this->assertStringContainsString('Сердце острова', $text);
        $this->assertSame(0, substr_count($text, '*') % 2, "Несбалансированные «*»:\n{$text}");
        $this->assertSame(0, substr_count($text, '_') % 2, "Несбалансированные «_»:\n{$text}");
    }

    public function testHeartTipIsFlaggedAndRobiStyleWithoutNumbers(): void
    {
        $this->assertSame('IslandHeart', SeedIslandHeartTip::TITLE_EN);
        $this->assertSame('эндгейм', SeedIslandHeartTip::TIP_TYPE, 'Категория — «эндгейм» из 14 ENUM.');
        $this->assertSame(self::FLAG, TipService::FLAGGED_TIPS[SeedIslandHeartTip::TITLE_EN] ?? null, 'Совет скрыт, пока Сердце не спавнится.');

        $content = SeedIslandHeartTip::CONTENT;
        foreach (['🌋', '❓ Легенда', 'в Telegram', 'Поход', '🔍 Обыскать: Сердце острова', 'замок', 'навсегда'] as $needle) {
            $this->assertStringContainsString($needle, $content, "Совет не говорит «{$needle}».");
        }
        $this->assertSame(0, preg_match('/\d/u', $content . SeedIslandHeartTip::TITLE_RU), 'Совет без чисел баланса.');
        $this->assertSame(0, substr_count($content, '*') % 2, 'Markdown: чётное число «*».');
        $this->assertSame(0, substr_count($content, '_') % 2, 'Markdown: чётное число «_».');
    }
}
