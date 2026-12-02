<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Onboarding;

use App\Controllers\Telegram\Commands\Actions\Camp\Buildings\Robots\RobotExplorerActivator;
use App\Controllers\Telegram\Commands\Actions\Camp\Buildings\Robots\StartRobotExplorationAction;
use App\Database\Migrations\SeedRobotExplorerPatchTip;
use App\Database\Migrations\SeedRobotRangeTip;
use App\Database\Migrations\UpdateRobotExplorerPatchTipLaunchPoint;
use App\Services\Onboarding\GuideCatalog;
use App\Services\Onboarding\GuideService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * scout-map-reveal-1202 S2 (asks 7, 8) — робот-исследователь открывает пятно вокруг игрока или вокруг заданных
 * координат, а не «рандомную точку». Кнопка и экран робота это говорят, раздел `/guide` «🤖 Роботы и дроны» несёт
 * одну строку об этом, совет `RobotExplorerPatch` — то же тоном Роби. Без чисел баланса (предел радиуса —
 * `robots.exploration.max_radius`, правится в админке), markdown-safe.
 *
 * scout-launch-centre-1202 (asks 3, 5): запуск без координат запоминает клетку запуска, и пятно открывается вокруг
 * неё, а не там, где игрок стоит в конце разведки. Подтверждение запуска называет точку (X, Y); экран робота, раздел
 * `/guide`, совет говорят «вокруг точки запуска». Caption экрана робота ≤ 1024.
 *
 * @internal
 */
final class RobotExplorerPatchGuideTipTest extends CIUnitTestCase
{
    private const ROBOTS_DIR = APPPATH . 'Controllers/Telegram/Commands/Actions/Camp/Buildings/Robots/';

    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'Database/Migrations/2026-12-02-100100_SeedRobotExplorerPatchTip.php';
        require_once APPPATH . 'Database/Migrations/2026-12-02-110000_UpdateRobotExplorerPatchTipLaunchPoint.php';
        require_once APPPATH . 'Database/Migrations/2026-12-02-120100_SeedRobotRangeTip.php';
    }

    public function testButtonAndScreenSayAroundThePlayerNotRandom(): void
    {
        $this->assertSame('🚀 Разведать вокруг', RobotExplorerActivator::BUTTON_AROUND);

        $options = RobotExplorerActivator::launchOptionsText();
        foreach (['*🚀 Разведать вокруг*', 'вокруг точки запуска', '*📍 Указать координаты*', 'вокруг этой точки', 'Уже разведанные'] as $needle) {
            $this->assertStringContainsString($needle, $options, "Экран робота не говорит «{$needle}».");
        }
        $this->assertSame(0, substr_count($options, '*') % 2, "Markdown: чётное число «*».\n{$options}");
        $this->assertStringNotContainsString('кольцами вокруг тебя', $options, 'Пятно — у точки запуска, а не вокруг игрока в конце.');

        foreach (['RobotExplorerActivator.php', 'StartRobotExplorationAction.php'] as $file) {
            $src = (string) file_get_contents(self::ROBOTS_DIR . $file);
            $this->assertDoesNotMatchRegularExpression('/рандом|случайн/iu', $src, "{$file} всё ещё обещает случайную точку.");
        }
    }

    public function testGuideRobotsSectionSaysPatchAroundYouOrCoordinates(): void
    {
        $section = GuideCatalog::find('robots', static fn (string $flag): bool => true);
        $this->assertNotNull($section);
        $body = $section['body'];

        foreach (['точки запуска', 'координат', '«🚀 Разведать вокруг»', 'пятно'] as $needle) {
            $this->assertStringContainsString($needle, $body, "Раздел «Роботы и дроны» не говорит «{$needle}».");
        }
        $this->assertSame(0, preg_match('/\d/u', $body), 'В разделе нет чисел баланса.');

        $text = (new GuideService(static fn (string $flag): bool => true))->sectionPayload('robots')['text'];
        $this->assertSame(0, substr_count($text, '*') % 2, "Несбалансированные «*»:\n{$text}");
        $this->assertSame(0, substr_count($text, '_') % 2, "Несбалансированные «_»:\n{$text}");
    }

    public function testTipIsRobiStyleWithoutNumbers(): void
    {
        $this->assertSame('RobotExplorerPatch', SeedRobotExplorerPatchTip::TITLE_EN);
        $this->assertContains(SeedRobotExplorerPatchTip::TIP_TYPE, ['фракции', 'крафт', 'общие'], 'Категория роботов из 14 ENUM.');

        // scout-launch-centre-1202 ask 4: живой текст совета — из миграции-обновления, тот же ключ и категория.
        $this->assertSame(SeedRobotExplorerPatchTip::TITLE_EN, UpdateRobotExplorerPatchTipLaunchPoint::TITLE_EN, 'тот же ключ — не дубль');
        $this->assertSame(SeedRobotExplorerPatchTip::TIP_TYPE, UpdateRobotExplorerPatchTipLaunchPoint::TIP_TYPE);
        $this->assertNotSame('', UpdateRobotExplorerPatchTipLaunchPoint::TITLE_RU);

        $content = UpdateRobotExplorerPatchTipLaunchPoint::CONTENT;
        foreach (['🚀 Разведать вокруг', '📍 Указать координаты', 'точки запуска', 'Уже разведанн', 'карт'] as $needle) {
            $this->assertStringContainsString($needle, $content, "Совет не говорит «{$needle}».");
        }
        $this->assertStringNotContainsString('вокруг тебя', $content, 'Пятно — у точки запуска.');
        $this->assertSame(0, preg_match('/\d/u', $content . UpdateRobotExplorerPatchTipLaunchPoint::TITLE_RU), 'Совет без чисел баланса.');
        $this->assertSame(0, substr_count($content, '*') % 2, 'Markdown: чётное число «*».');
        $this->assertSame(0, substr_count($content, '_') % 2, 'Markdown: чётное число «_».');
    }

    /** ask 3: подтверждение запуска называет точку запуска (X, Y); legacy Markdown. */
    public function testLaunchConfirmationNamesTheLaunchPoint(): void
    {
        $text = StartRobotExplorationAction::launchConfirmationText(['x' => 123, 'y' => 45], 12, 2, 3, 40);
        $this->assertStringContainsString('X=123, Y=45', $text);
        $this->assertStringContainsString('точки запуска', $text);
        $this->assertStringNotContainsString('вокруг тебя', $text);
        foreach (['*12 ч.*', 'Уровень мастерской: 2', '*3*', '*40*'] as $needle) {
            $this->assertStringContainsString($needle, $text);
        }
        $this->assertSame(0, substr_count($text, '*') % 2, "Markdown: чётное число «*».\n{$text}");
        $this->assertSame(0, substr_count($text, '_') % 2, "Markdown: чётное число «_».\n{$text}");

        // robot-range-cost-1202 ask 7: клетка не нашлась на карте → launch_cell не сохранён, и пятно откроется
        // у клетки игрока в конце разведки. Текст нейтральный: не обещает «точку запуска», без координат.
        $noPoint = StartRobotExplorationAction::launchConfirmationText(null, 6, 1, 1, 5);
        $this->assertStringNotContainsString('точки запуска', $noPoint);
        $this->assertStringNotContainsString('X=', $noPoint);
        $this->assertStringContainsString('пятно', $noPoint);
        $this->assertSame(0, substr_count($noPoint, '*') % 2);
    }

    /** robot-range-cost-1202 ask 7: запуск «вокруг» пишет launch_cell (и X/Y точки) в task_settings. */
    public function testAroundLaunchSettingsWriteTheLaunchCell(): void
    {
        $settings = StartRobotExplorationAction::launchSettings(81, 5123, ['x' => 123, 'y' => 45]);
        $this->assertSame(81, $settings['crafted_item_id'] ?? null);
        $this->assertSame(5123, $settings['launch_cell'] ?? null);
        $this->assertSame(123, $settings['launch_x'] ?? null);
        $this->assertSame(45, $settings['launch_y'] ?? null);

        // Клетка не нашлась на карте — launch_cell не пишем (completion возьмёт клетку игрока).
        $none = StartRobotExplorationAction::launchSettings(81, 5123, null);
        $this->assertSame(81, $none['crafted_item_id'] ?? null);
        $this->assertArrayNotHasKey('launch_cell', $none);
    }

    /**
     * robot-range-cost-1202 ask 8: раздел `/guide` «🤖 Роботы и дроны» говорит правило дальности — чем дальше
     * координаты от игрока, тем больше срока уходит на дорогу и тем меньше клеток; за пределом робот не поедет;
     * до запуска показ и «✅ Запустить». Без чисел баланса (range_free / range_max / min_share — в админке).
     */
    public function testGuideRobotsSectionStatesTheDistanceRule(): void
    {
        $section = GuideCatalog::find('robots', static fn (string $flag): bool => true);
        $this->assertNotNull($section);
        $body = $section['body'];

        foreach (['Чем дальше', 'в пути', 'меньше клеток', 'слишком далёкую', '«✅ Запустить»'] as $needle) {
            $this->assertStringContainsString($needle, $body, "Раздел «Роботы и дроны» не говорит «{$needle}».");
        }
        $this->assertSame(0, preg_match('/\d/u', $body), 'В разделе нет чисел баланса.');

        $text = (new GuideService(static fn (string $flag): bool => true))->sectionPayload('robots')['text'];
        $this->assertSame(0, substr_count($text, '*') % 2, "Несбалансированные «*»:\n{$text}");
        $this->assertSame(0, substr_count($text, '_') % 2, "Несбалансированные «_»:\n{$text}");
        $this->assertLessThanOrEqual(4096, mb_strlen($text), 'Сообщение раздела влезает в лимит Telegram.');
    }

    /** robot-range-cost-1202 ask 8: новый совет о дальности — тоном Роби, без чисел, свой ключ, категория из ENUM. */
    public function testRangeTipIsRobiStyleWithoutNumbers(): void
    {
        $this->assertSame('RobotRangeCost', SeedRobotRangeTip::TITLE_EN);
        $this->assertNotSame(SeedRobotExplorerPatchTip::TITLE_EN, SeedRobotRangeTip::TITLE_EN, 'свой ключ, не перезапись совета о пятне');
        $this->assertSame(SeedRobotExplorerPatchTip::TIP_TYPE, SeedRobotRangeTip::TIP_TYPE, 'та же категория, что у советов о роботах');
        $this->assertNotSame('', SeedRobotRangeTip::TITLE_RU);

        $content = SeedRobotRangeTip::CONTENT;
        foreach (['📍 Указать координаты', 'Чем дальше', 'в пути', 'на месте', 'меньше клеток', '✅ Запустить'] as $needle) {
            $this->assertStringContainsString($needle, $content, "Совет не говорит «{$needle}».");
        }
        $this->assertSame(0, preg_match('/\d/u', $content . SeedRobotRangeTip::TITLE_RU), 'Совет без чисел баланса.');
        $this->assertSame(0, substr_count($content, '*') % 2, 'Markdown: чётное число «*».');
        $this->assertSame(0, substr_count($content, '_') % 2, 'Markdown: чётное число «_».');
    }

    /** ask 3: экран робота говорит про точку запуска, caption ≤ 1024 даже на больших числах. */
    public function testRobotScreenCaptionFitsAndSaysLaunchPoint(): void
    {
        $text = RobotExplorerActivator::screenText(99, 99999, 9999999);
        $this->assertStringContainsString('точки запуска', $text);
        $this->assertStringContainsString('*99*', $text);
        $this->assertLessThanOrEqual(1024, mb_strlen($text), 'caption > 1024: Telegram отвергнет молча');
        $this->assertSame(0, substr_count($text, '*') % 2, "Markdown: чётное число «*».\n{$text}");
        $this->assertSame(0, substr_count($text, '_') % 2, "Markdown: чётное число «_».\n{$text}");
    }
}
