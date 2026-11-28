<?php

declare(strict_types=1);

namespace Config;

/**
 * Реликвии — ресурсы 69/70/71 (коллекция «Сокровища глубин», лут боссов, добыча глубоких пещер с 55/75/100 уровня).
 *
 * Идентификатор, не баланс: id этих строк стабильны (H6 переименовал их на месте,
 * `2027-01-03-100000_H6RenameRelicsAndBracketWeapons.php`). Ключевое слово ресурса не годится — его правят в админке,
 * и оно же ключ поиска события. Число добычи реликвий — в `GameSettings` (`gather.relic_yield_multiplier`).
 */
final class Relics
{
    /** @var list<int> resources.id реликвий */
    public const RESOURCE_IDS = [69, 70, 71];
}
