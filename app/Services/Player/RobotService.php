<?php

declare(strict_types=1);

namespace App\Services\Player;

use App\Services\GameSettings\GameSettingsService;

/**
 * V18 (ADR-049) — Robotics T2: tier-aware поведение роботов.
 *
 * Реальных семей роботов две: explorer (открывает клетки карты) и gatherer
 * (добывает с claimed-клеток). В каждой — T1 (вход) и T2 (специализированный):
 *   - explorer:  RobotExplorer (T1)  → RobotScout (T2, больше клеток + recon)
 *   - gatherer:  RobotGatherer (T1)  → RobotIndustrial (T2, больше выхода + клеток)
 *
 * Чистый GameSettings-reader (зеркало FoodBuffService/SpecializationService):
 * множители live-tunable (category=resources, ADR-024). Сюда же мигрированы
 * скаляры баланса роботов из Config\GameBalance (cells_base/per_level/random_percent),
 * чтобы убрать ADR-024 drift и оживить per-level cells-rate (фикс 999-бага).
 *
 * completion-хендлеры резолвят `crafted_items.name_eng` запущенного робота (из
 * `task_settings.crafted_item_id`) и спрашивают множитель здесь. Неизвестный/T1/
 * null робот или выключенный killswitch → нейтральные значения (1.0 / 0) = 0 регрессии.
 */
final class RobotService
{
    /** name_eng → семья + тир. T2-роботы несут бонусы из GameSettings. */
    private const ROBOTS = [
        'RobotExplorer'   => ['family' => 'explorer', 'tier' => 1],
        'RobotScout'      => ['family' => 'explorer', 'tier' => 2],
        'RobotGatherer'   => ['family' => 'gatherer', 'tier' => 1],
        'RobotIndustrial' => ['family' => 'gatherer', 'tier' => 2],
    ];

    private GameSettingsService $settings;

    public function __construct(?GameSettingsService $settings = null)
    {
        $this->settings = $settings ?? new GameSettingsService();
    }

    /** Killswitch слоя T2-роботов. Off → T2 ведёт себя как T1 (множители 1.0/0). */
    public function t2Enabled(): bool
    {
        $v = $this->settings->get('robots.t2.enabled', true);
        if (is_bool($v)) {
            return $v;
        }
        if (is_numeric($v)) {
            return (int) $v === 1;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    /** Известен ли робот по name_eng. */
    public function isKnownRobot(?string $nameEn): bool
    {
        return $nameEn !== null && isset(self::ROBOTS[$nameEn]);
    }

    /** T2-ли робот по name_eng. */
    public function isT2(?string $nameEn): bool
    {
        return $nameEn !== null && isset(self::ROBOTS[$nameEn]) && self::ROBOTS[$nameEn]['tier'] === 2;
    }

    // ── Мигрированные скаляры баланса (бывш. Config\GameBalance) ──────────────

    /** Базовое число клеток разведки в час (на L1 мастерской). */
    public function explorationCellsBase(): int
    {
        return max(0, $this->intSetting('robots.exploration.cells_base', 50));
    }

    /** +N клеток/час за каждый уровень мастерской свыше 1. */
    public function explorationCellsPerLevel(): int
    {
        return max(0, $this->intSetting('robots.exploration.cells_per_level', 10));
    }

    /**
     * scout-map-reveal-1202: предел дальности разведки — радиус (в клетках) пятна, которое
     * робот-исследователь раскрывает кольцами вокруг центра. Дальше робот не идёт, даже если
     * открыл меньше запланированного (текст тогда честно говорит, что рядом всё разведано).
     */
    public function explorationMaxRadius(): int
    {
        return max(1, $this->intSetting('robots.exploration.max_radius', 70));
    }

    // ── robot-range-cost-1202: цена дальности запуска по координатам ─────────

    /** Ключи task_settings: расстояние запуска (клетки) и доля плана, сохранённые при запуске. */
    public const TASK_RANGE_DISTANCE = 'range_distance';
    public const TASK_RANGE_SHARE    = 'range_share';

    /**
     * Killswitch цены дальности. false → запуск по координатам без штрафа и без потолка
     * (поведение до robot-range-cost-1202).
     */
    public function rangeEnabled(): bool
    {
        $v = $this->settings->get('robots.exploration.range_enabled', true);
        if (is_bool($v)) {
            return $v;
        }
        if (is_numeric($v)) {
            return (int) $v === 1;
        }
        return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }

    /** До скольких клеток от игрока дорога бесплатна. */
    public function rangeFree(): int
    {
        return max(0, $this->intSetting('robots.exploration.range_free', 10));
    }

    /** Дальше скольких клеток от игрока запуск запрещён. */
    public function rangeMax(): int
    {
        return max(0, $this->intSetting('robots.exploration.range_max', 150));
    }

    /** Доля плана, которая остаётся на range_max (пол линейного спада). */
    public function rangeMinShare(): float
    {
        return max(0.0, min(1.0, $this->floatSetting('robots.exploration.range_min_share', 0.10)));
    }

    /** Расстояние запуска — Чебышёв, как у покрытия вышки связи: max(|dx|, |dy|). */
    public function launchDistance(int $fromX, int $fromY, int $toX, int $toY): int
    {
        return max(abs($toX - $fromX), abs($toY - $fromY));
    }

    /**
     * Доля планового числа клеток, которая остаётся после дороги на $distance клеток:
     * 1 до range_free; дальше линейно до range_min_share на range_max (и не ниже пола).
     * Выключенный killswitch → 1.
     */
    public function rangeShare(int $distance): float
    {
        if (! $this->rangeEnabled()) {
            return 1.0;
        }
        $free = $this->rangeFree();
        if ($distance <= $free) {
            return 1.0;
        }
        $min  = $this->rangeMinShare();
        $span = $this->rangeMax() - $free;
        if ($span <= 0) {
            // Админ свёл range_max к range_free или ниже — без деления на ноль: сразу пол.
            return $min;
        }

        return max($min, 1.0 - (1.0 - $min) * ($distance - $free) / $span);
    }

    /** Можно ли запускать на $distance клеток. Выключенный killswitch → без потолка. */
    public function rangeAllowed(int $distance): bool
    {
        return ! $this->rangeEnabled() || $distance <= $this->rangeMax();
    }

    /**
     * robot-range-cost-1202 S2: плановое число клеток разведки за $hours часов —
     * floor(H × (cells_base + (уровень − 1) × cells_per_level)), затем × множитель тира робота.
     * Один источник для превью запуска и для завершения (CompleteRobotExplorationHandler).
     */
    public function explorationPlannedCells(float $hours, int $workshopLevel, ?string $robotNameEn): int
    {
        $perHour = $this->explorationCellsBase() + max(0, $workshopLevel - 1) * $this->explorationCellsPerLevel();
        $cells   = (int) floor(max(0.0, $hours) * $perHour);

        return (int) floor($cells * $this->explorationCellsMultiplierFor($robotNameEn));
    }

    /**
     * Клетки после дороги: пропорционально часам на месте — floor(план × доля), но не 0 из-за
     * округления, когда план ≥ 1 (ask 10). Доля ≥ 1 → полный план.
     */
    public function rangeCells(int $planned, float $share): int
    {
        if ($planned < 1) {
            return 0;
        }
        if ($share >= 1.0) {
            return $planned;
        }

        return max(1, (int) floor($planned * max(0.0, $share)));
    }

    /**
     * Срок задачи делится на дорогу и работу на месте: на месте H × доля, в пути остальное.
     * Срок и прочность не меняются — меняется только, сколько из них робот на месте.
     *
     * @return array{road: float, site: float}
     */
    public function rangeHours(float $hours, float $share): array
    {
        $hours = max(0.0, $hours);
        $site  = $hours * max(0.0, min(1.0, $share));

        return ['road' => max(0.0, $hours - $site), 'site' => $site];
    }

    /** Часы для текста игроку: одна десятая, запятая, без «,0» (2,7 · 6). */
    public static function formatHours(float $hours): string
    {
        $rounded = round(max(0.0, $hours), 1);
        if (abs($rounded - round($rounded)) < 1e-9) {
            return (string) (int) round($rounded);
        }

        return str_replace('.', ',', number_format($rounded, 1, '.', ''));
    }

    /**
     * Слово «клетка», согласованное с числом: `nom` — «264 клетки», `gen` — «из 21 клетки», `loc` — «в 80 клетках».
     * Тексты дальности (превью, отказ, итог разведки) — robot-range-cost-1202.
     */
    public static function cellsWord(int $n, string $case = 'nom'): string
    {
        $n    = abs($n);
        $form = ($n % 10 === 1 && $n % 100 !== 11) ? 'one'
            : (($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14)) ? 'few' : 'many');

        return match ($case) {
            'gen'   => $form === 'one' ? 'клетки' : 'клеток',
            'loc'   => $form === 'one' ? 'клетке' : 'клетках',
            default => ['one' => 'клетка', 'few' => 'клетки', 'many' => 'клеток'][$form],
        };
    }

    /** ±N% разброс к итоговому количеству ресурсов добычи. */
    public function gatheringRandomPercent(): int
    {
        return max(0, $this->intSetting('robots.gathering.random_percent', 20));
    }

    // ── T2-дифференциация (по name_eng) ──────────────────────────────────────

    /**
     * Множитель числа открываемых клеток для explorer-робота.
     * RobotScout (T2) → robots.scout.cells_multiplier; иначе → 1.0.
     */
    public function explorationCellsMultiplierFor(?string $nameEn): float
    {
        if (! $this->t2Enabled() || $nameEn !== 'RobotScout') {
            return 1.0;
        }
        $v = $this->floatSetting('robots.scout.cells_multiplier', 1.6);
        return $v > 0 ? $v : 1.0;
    }

    /**
     * Множитель выхода ресурсов для gatherer-робота.
     * RobotIndustrial (T2) → robots.industrial.yield_multiplier; иначе → 1.0.
     */
    public function gatheringYieldMultiplierFor(?string $nameEn): float
    {
        if (! $this->t2Enabled() || $nameEn !== 'RobotIndustrial') {
            return 1.0;
        }
        $v = $this->floatSetting('robots.industrial.yield_multiplier', 1.5);
        return $v > 0 ? $v : 1.0;
    }

    /**
     * Доп. клетки обхода для gatherer-робота сверх уровня мастерской.
     * RobotIndustrial (T2) → robots.industrial.extra_cells; иначе → 0.
     */
    public function gatheringExtraCellsFor(?string $nameEn): int
    {
        if (! $this->t2Enabled() || $nameEn !== 'RobotIndustrial') {
            return 0;
        }
        return max(0, $this->intSetting('robots.industrial.extra_cells', 1));
    }

    /**
     * Chat-requests-batch-09: единственный источник охвата клеток
     * gatherer-робота — `max(1, workshopLevel + extraCells)`, линейно, НЕ
     * квадрат уровня Мастерской (жалоба Max Syskov, 19.08.2026: «мой после
     * запуска обработал 8»). До этой story формула была продублирована
     * трижды в разных экранах — теперь они зовут её отсюда.
     *
     * `CompleteRobotGatheringHandler::handle()` НЕ зовёт этот метод — он вне
     * `## Files` этой story (сознательный non-goal, чтобы не трогать код
     * story 01) и продолжает считать сам, дословно той же формулой. Сверено
     * вручную (story 09 Findings) — расхождений нет, но если формулы
     * когда-нибудь разъедутся, это первое место, куда стоит посмотреть.
     */
    public function gatheringReachCells(int $workshopLevel, ?string $nameEn): int
    {
        return max(1, $workshopLevel + $this->gatheringExtraCellsFor($nameEn));
    }

    /**
     * Chat-requests-batch-09 review fix (BLOCK #1): семья робота по name_eng
     * — 'gatherer'/'explorer'/null (неизвестный). `AllRobotsHandler` печатал
     * строку охвата gatherer-формулой под КАЖДЫМ роботом списка, включая
     * разведчиков (`type='robots'` содержит обе семьи) — у них другая
     * механика (открытие карты, не обход клеток вокруг базы).
     */
    public function familyOf(?string $nameEn): ?string
    {
        return $nameEn !== null && isset(self::ROBOTS[$nameEn]) ? self::ROBOTS[$nameEn]['family'] : null;
    }

    private function intSetting(string $key, int $default): int
    {
        $v = $this->settings->get($key, $default);
        return is_numeric($v) ? (int) $v : $default;
    }

    private function floatSetting(string $key, float $default): float
    {
        $v = $this->settings->get($key, $default);
        return is_numeric($v) ? (float) $v : $default;
    }
}
