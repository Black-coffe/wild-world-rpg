<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Onboarding;

use App\Database\Migrations\SeedQuestForksTip;
use App\Services\Onboarding\GuideCatalog;
use App\Services\Onboarding\GuideService;
use App\Services\Player\TipService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * d3-on-branching-1128 S4 (ask 4) — раздел `/guide` «🔀 Развилки» и совет о развилках.
 *
 * Оба живут за флагом `quests.branching_enabled` (HONEST-OFF): пока флаг выключен, справочник и советы не
 * выдают развилки за живые. Тексты без чисел (суммы наград — в `quests.reward`, правятся в админке),
 * markdown-safe (парные `*` и `_`), путь назван так, как он есть в обоих клиентах.
 *
 * @internal
 */
final class QuestForksGuideTipTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'Database/Migrations/2027-01-07-100000_SeedQuestForksTip.php';
    }

    public function testForksSectionVisibleOnlyWhenBranchingOn(): void
    {
        $off = array_column(GuideCatalog::visibleSections(static fn (string $flag): bool => $flag !== 'quests.branching_enabled'), 'key');
        $on  = array_column(GuideCatalog::visibleSections(static fn (string $flag): bool => $flag === 'quests.branching_enabled'), 'key');

        $this->assertNotContains('forks', $off, 'При quests.branching_enabled=0 раздела «Развилки» в /guide быть не должно.');
        $this->assertContains('forks', $on, 'При quests.branching_enabled=1 раздел «Развилки» виден.');
        $this->assertContains('forks', array_column(GuideCatalog::sections(), 'key'), 'sections() остаётся полным.');
    }

    public function testForksSectionSitsRightAfterQuestsInMid(): void
    {
        $isOn    = static fn (string $flag): bool => true;
        $section = GuideCatalog::find('forks', $isOn);
        $this->assertNotNull($section);

        $this->assertSame('mid', $section['group']);
        $this->assertSame('quests.branching_enabled', $section['flag'] ?? null);
        $this->assertSame('forks', GuideCatalog::nextKey('quests', $isOn), '«Дальше» из «Квестов» ведёт в «Развилки».');
        $this->assertSame('spec', GuideCatalog::nextKey('quests', static fn (string $flag): bool => false), 'При выключенном флаге «Дальше» из «Квестов» пропускает «Развилки».');
    }

    public function testForksSectionExplainsPathPermanenceAndEpilogues(): void
    {
        $section = GuideCatalog::find('forks', static fn (string $flag): bool => true);
        $this->assertNotNull($section);
        $body = $section['body'];

        foreach (['📋 Дела', '📜 Квесты', '📅 Доступные', '📜 Доступные', '✅ Выбрать навсегда', '◀️ Назад', 'навсегда', 'эпилог', '🔒'] as $needle) {
            $this->assertStringContainsString($needle, $body, "Раздел «Развилки» не говорит «{$needle}».");
        }
        $this->assertSame(0, preg_match('/\d/u', $body), 'В разделе нет чисел: награды и уровни правятся в админке.');
        $this->assertSame(0, preg_match('/\d/u', $section['title']));
    }

    public function testForksSectionRendersMarkdownSafe(): void
    {
        $text = (new GuideService(static fn (string $flag): bool => true))->sectionPayload('forks')['text'];

        $this->assertStringContainsString('Развилки', $text);
        $this->assertSame(0, substr_count($text, '*') % 2, "Несбалансированные «*»:\n{$text}");
        $this->assertSame(0, substr_count($text, '_') % 2, "Несбалансированные «_»:\n{$text}");
    }

    public function testForksTipIsFlaggedAndRobiStyleWithoutNumbers(): void
    {
        $this->assertSame('QuestForks', SeedQuestForksTip::TITLE_EN);
        $this->assertSame('квесты', SeedQuestForksTip::TIP_TYPE, 'Категория — «квесты» из 14 ENUM.');
        $this->assertSame('quests.branching_enabled', TipService::FLAGGED_TIPS[SeedQuestForksTip::TITLE_EN] ?? null, 'Совет скрыт, пока флаг выключен.');

        $content = SeedQuestForksTip::CONTENT;
        foreach (['📋 Дела', '📜 Доступные', '✅ Выбрать навсегда', 'навсегда'] as $needle) {
            $this->assertStringContainsString($needle, $content, "Совет не говорит «{$needle}».");
        }
        $this->assertSame(0, preg_match('/\d/u', $content . SeedQuestForksTip::TITLE_RU), 'Совет без чисел баланса.');
        $this->assertSame(0, substr_count($content, '*') % 2, 'Markdown: чётное число «*».');
        $this->assertSame(0, substr_count($content, '_') % 2, 'Markdown: чётное число «_».');
    }

    /** Тексты флага в админке не называют живые развилки «спящими» / «в конце ROADMAP». */
    public function testBranchingSettingTextsDescribeLiveFeature(): void
    {
        $texts = SeedQuestForksTip::SETTING_TEXTS;
        $this->assertSame(['rationale_text', 'effect_text', 'above_effect_text', 'below_effect_text'], array_keys($texts));
        foreach ($texts as $column => $text) {
            $this->assertNotSame('', $text, "{$column} пуст");
            foreach (['dormant', 'ROADMAP', 'Ship ', 'готовится'] as $stale) {
                $this->assertStringNotContainsString($stale, $text, "{$column} всё ещё говорит «{$stale}».");
            }
        }
        $this->assertStringContainsString('Выбрать навсегда', $texts['rationale_text']);
        $this->assertStringContainsString('W12', $texts['rationale_text'], 'Один флаг гейтит и эпилоги W12.');
    }
}
