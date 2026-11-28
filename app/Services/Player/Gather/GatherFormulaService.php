<?php

declare(strict_types=1);

namespace App\Services\Player\Gather;

use App\Services\GameSettings\GameSettingsService;
use DateTime;

/**
 * F2.7 — чистые формулы добычи ресурсов.
 *
 * Извлечено из GatherTaskHandler v0.5.0:
 *   - getAllowedRarities       (level → list rarity int)
 *   - getBaseQuantityByRarity  (rarity → base/10min int)
 *   - getHealthTirednessFactor (character → 0.1..2.0 multiplier)
 *   - calculateSpentMinutes    (DateTime diff)
 *
 * Все методы pure (без БД, без I/O), легко тестируются — кроме рычага реликвий (relic-option-a-1128), который
 * читает `GameSettings`.
 *
 * Источник истины — `lore/admin/Tips-categories.md` формула:
 *   foundResources = resources × time_factor × difficulty_factor × random_multiplier
 *
 * Полная decomp F2.7 — оставшиеся методы (event modifiers, tool selection,
 * resource save, notify) выносим в отдельные сервисы в F2.7b.
 */
final class GatherFormulaService
{
    /** relic-option-a-1128 (ADR-198, вариант A): множитель добычи реликвий {@see \Config\Relics::RESOURCE_IDS}. */
    public const RELIC_YIELD_KEY = 'gather.relic_yield_multiplier';

    /**
     * Чтение `GameSettings` (кэш 60 с) — только у рычага реликвий; остальные методы чистые. `null` — создаётся при
     * первом чтении ключа (до реликвии в добыче дело может и не дойти).
     */
    public function __construct(private ?GameSettingsService $settings = null)
    {
    }

    /**
     * relic-option-a-1128 S1 — множитель добычи ресурса: для реликвий 69/70/71 — `gather.relic_yield_multiplier`
     * (нет ключа или не число → 1.0, отрицательное → 0.0), для любого другого ресурса — 1.0 без чтения настроек.
     */
    public function relicYieldMultiplier(int $resourceId): float
    {
        if (! in_array($resourceId, \Config\Relics::RESOURCE_IDS, true)) {
            return 1.0;
        }
        $this->settings ??= new GameSettingsService();
        $raw = $this->settings->get(self::RELIC_YIELD_KEY, 1.0);

        return is_numeric($raw) ? max(0.0, (float) $raw) : 1.0;
    }

    /**
     * relic-option-a-1128 S1 — последний дробный шаг добычи (персонаж и робот) → целое количество.
     *
     * Множитель реликвий ≥ 1.0 (и любой не-реликвии) — `round(amount × mult)`: при 1.0 это ровно прежний
     * `round(amount)`, без обращения к генератору случайных чисел. Ниже 1.0 — вероятностное округление
     * (пол + шанс дробной части, `mt_rand`): иначе короткая добыча с 0.4 реликвии всегда давала бы 0, и выход был бы
     * меньше пропорционального. Ожидание результата — ровно `amount × mult`.
     */
    public function roundGatherAmount(int $resourceId, float $amount): int
    {
        $mult = $this->relicYieldMultiplier($resourceId);
        if ($mult >= 1.0) {
            return (int) round($amount * $mult);
        }

        return $this->stochasticRound($amount * $mult);
    }

    /** Пол + 1 с вероятностью дробной части; ≤ 0 → 0. */
    private function stochasticRound(float $value): int
    {
        if ($value <= 0.0) {
            return 0;
        }
        $floor = floor($value);
        $frac  = $value - $floor;
        $up    = $frac > 0.0 && (mt_rand() / (mt_getrandmax() + 1)) < $frac;

        return (int) $floor + ($up ? 1 : 0);
    }

    /**
     * По уровню персонажа определяет какие rarity он может добывать.
     * Чем выше level — тем более редкие ресурсы доступны.
     */
    public function getAllowedRarities(int $level): array
    {
        if ($level <= 1)  return [10];
        if ($level <= 2)  return [9, 10];
        if ($level <= 3)  return [8, 9, 10];
        if ($level <= 4)  return [7, 8, 9, 10];
        if ($level <= 5)  return [6, 7, 8, 9, 10];
        if ($level <= 6)  return [5, 6, 7, 8, 9, 10];
        if ($level <= 7)  return [4, 5, 6, 7, 8, 9, 10];
        if ($level <= 8)  return [3, 4, 5, 6, 7, 8, 9, 10];
        if ($level <= 9)  return [2, 3, 4, 5, 6, 7, 8, 9, 10];
        return [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];
    }

    /**
     * Уровень, на котором rarity полностью разблокирована (соответствует getAllowedRarities):
     * rarity 10 → L1, rarity 9 → L2, … rarity 1 → L10.
     */
    public function unlockLevelForRarity(int $rarity): int
    {
        return 11 - $rarity;
    }

    /**
     * ADR-090 «Мягкий старт» — множитель выхода ресурса по (уровень, редкость).
     *
     * - level >= unlock(rarity) → 1.0 (разблокировано, полный выход — как сегодня).
     * - level <  unlock, early-access ON, в окне превью (tiersEarly <= window) → step^tiersEarly
     *   (редкий тир доступен раньше, но с малым выходом, растущим к уровню разблокировки).
     * - иначе → 0.0 (недоступно).
     *
     * При $earlyAccess=false — жёсткий гейт как раньше (1.0 если разблокировано, иначе 0.0):
     * byte-identical поведению до ADR-090.
     */
    public function rarityYieldFactor(int $level, int $rarity, bool $earlyAccess, int $window, float $step): float
    {
        $tiersEarly = $this->unlockLevelForRarity($rarity) - $level;

        if ($tiersEarly <= 0) {
            return 1.0; // разблокировано → полный выход
        }
        if (! $earlyAccess || $window <= 0 || $tiersEarly > $window) {
            return 0.0; // killswitch OFF / вне окна превью → недоступно
        }

        return max(0.0, $step ** $tiersEarly);
    }

    /**
     * Базовое количество ресурса rarity X за блок 10 минут.
     */
    public function getBaseQuantityByRarity(int $rarity): int
    {
        return match ($rarity) {
            10 => 60,
            9  => 58,
            8  => 50,
            7  => 38,
            6  => 25,
            5  => 18,
            4  => 10,
            3  => 5,
            2  => 3,
            1  => 2,
            default => 0,
        };
    }

    /**
     * Multiplier по здоровью + усталости персонажа.
     * Формула: 1 + 0.125 × ((health-50)/50 + (tired-50)/50)
     * Зажат в [0.1, 2.0].
     *
     * health=100 + tired=100 → 1 + 0.125×2 = 1.25
     * health=50  + tired=50  → 1.0
     * health=0   + tired=0   → 0.1 (clamped)
     */
    public function getHealthTirednessFactor(array|\App\Entities\CharacterEntity $character): float
    {
        $healthVal = ((float) $character['health'] - 50) / 50.0;
        $tiredVal  = ((float) $character['tired']  - 50) / 50.0;

        $factor = 1 + (0.125 * ($healthVal + $tiredVal));

        return max(0.1, min(2.0, $factor));
    }

    /**
     * Минут между start и end. Используется для расчёта блоков
     * (10-минутки + остаток).
     */
    public function calculateSpentMinutes(string $startTime, string $endTime): int
    {
        $start = new DateTime($startTime);
        $end   = new DateTime($endTime);
        $diff  = $start->diff($end);

        $minutes  = $diff->days * 24 * 60;
        $minutes += $diff->h * 60;
        $minutes += $diff->i;

        return $minutes;
    }
}
