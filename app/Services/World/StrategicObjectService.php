<?php

declare(strict_types=1);

namespace App\Services\World;

use App\TaskHandlers\Other\WorldObjectGeneratorHandler;
use CodeIgniter\Database\BaseResult;
use Config\Database;
use Throwable;

/**
 * ADR-129 — детект активного стратегического объекта (Bunker / Technopark /
 * GhostCity / IslandFarm / IslandHeart) на клетке игрока.
 *
 * Нужен экрану движения ({@see \App\Controllers\Telegram\Commands\Actions\MoveCharacterToDirectionAction})
 * чтобы показать кнопку «🔍 Обыскать», и {@see \App\Controllers\Telegram\Commands\Actions\World\StrategicSearchAction}
 * чтобы вызвать лут ({@see \App\TaskHandlers\Objects\StrategicLootHandler}).
 *
 * Зеркало запроса {@see ObjectDiscoveryService::discoverObjectsAtPlayerPosition()},
 * но с фильтром по STRATEGIC_SPAWN_TYPES + status='active'. Row возвращается в той же
 * форме (biome_world_object_map.* + world_objects.*), чтобы StrategicLootHandler::handle()
 * принял его без изменений.
 */
final class StrategicObjectService
{
    /**
     * d3-on-islandheart-1128 S1 — объекты, поиск которых закрыт ниже `min_level` их корневого квеста
     * `StrategicCapture<name_en>`. Только «Сердце острова»: их мало (`max_spawns`), обысканное уходит на 48 ч, поэтому
     * низкоуровневый игрок не должен его сжечь. Остальные стратегические объекты — без гейта.
     *
     * @var list<string>
     */
    public const LEVEL_GATED = ['IslandHeart'];

    /**
     * d3-on-islandheart-1128, ревью раунд 2 — объекты, которые персонаж находит один раз: после завершённого
     * корневого шага `StrategicCapture<name_en>` поиск отказывает, строка остаётся `active` для тех, кто ещё не
     * нашёл. Только «Сердце острова» (редкое, 48 ч); Бункер и остальные повторно лутаются, как раньше.
     *
     * @var list<string>
     */
    public const ONCE_PER_CHARACTER = ['IslandHeart'];

    /**
     * Активный strategic-объект на клетке (cell_number) или null.
     *
     * @return array<string,mixed>|null
     */
    public function activeStrategicOnCell(int $cellNumber): ?array
    {
        if ($cellNumber <= 0) {
            return null;
        }
        try {
            $db  = Database::connect();
            $row = $db->table('biome_world_object_map')
                ->select('biome_world_object_map.*, world_objects.*')
                ->join('world_objects', 'world_objects.id = biome_world_object_map.world_object_id')
                ->join('map', 'map.id = biome_world_object_map.map_id')
                ->where('map.cell_number', $cellNumber)
                ->where('biome_world_object_map.biome_id = map.biome_id', null, false)
                ->where('biome_world_object_map.status', 'active')
                ->whereIn('world_objects.name_en', WorldObjectGeneratorHandler::STRATEGIC_SPAWN_TYPES)
                ->get();
            if ($row === false) {
                return null;
            }
            $r = $row->getRowArray();

            return is_array($r) ? $r : null;
        } catch (Throwable $e) {
            log_message('error', '[StrategicObjectService] activeStrategicOnCell: ' . $e->getMessage());

            return null;
        }
    }

    /** Имя активного strategic-объекта на клетке (для текста кнопки) или null. */
    public function nameOnCell(int $cellNumber): ?string
    {
        $row = $this->activeStrategicOnCell($cellNumber);
        if ($row === null) {
            return null;
        }
        $name = $row['name'] ?? null;

        return is_string($name) && $name !== '' ? $name : 'Объект';
    }

    /**
     * d3-on-islandheart-1128 S1/S2 — единственный источник порога поиска: его читают и проверка
     * ({@see \App\TaskHandlers\Objects\StrategicLootHandler}), и кнопка экрана шага ({@see searchButtonLabel()}).
     * Порог — `min_level` строки корневого квеста (не константа), уровень — свежий из БД
     * (`$knownLevel` — запасной, если строки персонажа нет).
     *
     * @param array<string, mixed> $object строка объекта (нужен `name_en`)
     * @return array{min_level: int, level: int}|null null — поиск открыт
     */
    public function levelLock(array $object, int $characterId, int $knownLevel = 0): ?array
    {
        $nameEn = is_string($object['name_en'] ?? null) ? $object['name_en'] : '';
        if (! in_array($nameEn, self::LEVEL_GATED, true)) {
            return null;
        }

        $db     = Database::connect();
        $result = $db->table('quests')->select('min_level')->where('title_en', 'StrategicCapture' . $nameEn)->get(1);
        $quest  = $result instanceof BaseResult ? $result->getRowArray() : null;
        $minLevel = is_array($quest) && is_numeric($quest['min_level'] ?? null) ? (int) $quest['min_level'] : 0;
        if ($minLevel <= 0) {
            return null;
        }

        $level  = $knownLevel;
        $result = $db->table('characters')->select('level')->where('id', $characterId)->get(1);
        $row    = $result instanceof BaseResult ? $result->getRowArray() : null;
        if (is_array($row) && is_numeric($row['level'] ?? null)) {
            $level = (int) $row['level'];
        }

        return $level < $minLevel ? ['min_level' => $minLevel, 'level' => $level] : null;
    }

    /**
     * Ревью раунд 2 — единственный источник «уже нашёл»: его читают и поиск
     * ({@see \App\TaskHandlers\Objects\StrategicLootHandler}), и кнопка экрана шага ({@see searchButtonLabel()}).
     * Только для {@see ONCE_PER_CHARACTER}; открытый (не завершённый) корневой шаг — ещё не находка.
     *
     * @param array<string, mixed> $object строка объекта (нужен `name_en`)
     */
    public function alreadyFoundBy(array $object, int $characterId): bool
    {
        $nameEn = is_string($object['name_en'] ?? null) ? $object['name_en'] : '';
        if ($characterId <= 0 || ! in_array($nameEn, self::ONCE_PER_CHARACTER, true)) {
            return false;
        }

        $db     = Database::connect();
        $result = $db->table('quests')->select('id')->where('title_en', 'StrategicCapture' . $nameEn)->get(1);
        $quest  = $result instanceof BaseResult ? $result->getRowArray() : null;
        $questId = is_array($quest) && is_numeric($quest['id'] ?? null) ? (int) $quest['id'] : 0;
        if ($questId === 0) {
            return false;
        }

        return $db->table('quest_steps')
            ->where('quest_id', $questId)
            ->where('character_id', $characterId)
            ->where('is_completed', 1)
            ->countAllResults() > 0;
    }

    /**
     * Подпись кнопки объекта на экране шага: «🔍 Обыскать: <имя>»; повторному находчику —
     * «✅ <имя> (ты уже открыл)»; ниже порога — «🔒 <имя> (нужно: N уровень)». Порог и отказ видны до
     * действия (`.claude/rules/player-text.md`), тот же callback отвечает строкой причины.
     *
     * @param array<string, mixed> $object строка из {@see activeStrategicOnCell()}
     */
    public function searchButtonLabel(array $object, int $characterId): string
    {
        $name = is_string($object['name'] ?? null) && $object['name'] !== '' ? $object['name'] : 'Объект';
        if ($this->alreadyFoundBy($object, $characterId)) {
            return "✅ {$name} (ты уже открыл)";
        }
        $lock = $this->levelLock($object, $characterId);

        return $lock === null
            ? '🔍 Обыскать: ' . $name
            : "🔒 {$name} (нужно: {$lock['min_level']} уровень)";
    }
}
