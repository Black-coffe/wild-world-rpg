<?php

declare(strict_types=1);

namespace App\Services\Quest;

use App\Models\QuestModel;
use App\Models\QuestStepsModel;
use App\Services\GameSettings\GameSettingsService;
use CodeIgniter\Database\BaseResult;
use Config\Database;

/**
 * V11 (ADR-036) — цепочки квестов: квест доступен только после завершения его
 * предусловия (`quests.prerequisite_quest` = title_en предыдущего квеста).
 * V12 (ADR-037) — advanceChain: авто-назначение следующего этапа при завершении.
 *
 * Чистая логика prerequisite (caller отдаёт список завершённых title_en) →
 * тестируемо без БД. Killswitch `quests.chains_enabled`. Многоэтапность = цепочка
 * связанных квестов; foundation для V12/V13 + T3→T4 (S25 required_quest на финал).
 */
final class QuestChainService
{
    private GameSettingsService $settings;
    private ?QuestModel $questModel;
    private ?QuestStepsModel $questStepsModel;

    public function __construct(
        ?GameSettingsService $settings = null,
        ?QuestModel $questModel = null,
        ?QuestStepsModel $questStepsModel = null
    ) {
        $this->settings        = $settings ?? new GameSettingsService();
        $this->questModel      = $questModel;
        $this->questStepsModel = $questStepsModel;
    }

    /** Killswitch: false → prerequisite-гейт отключён (все квесты доступны). */
    public function chainsEnabled(): bool
    {
        $v = $this->settings->get('quests.chains_enabled', true);
        if (is_bool($v)) {
            return $v;
        }
        if (is_numeric($v)) {
            return (int) $v === 1;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * ADR-088 killswitch: расширенные категории квестов (collect_resource /
     * building_level / npc_kills) видны/стартуемы только при quests.extended_enabled=ON.
     * Default false → dormant.
     */
    public function extendedEnabled(): bool
    {
        $v = $this->settings->get('quests.extended_enabled', false);
        if (is_bool($v)) {
            return $v;
        }
        if (is_numeric($v)) {
            return (int) $v === 1;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * ADR-088: является ли квест STANDALONE расширенным «корнем», который игрок может
     * запустить вручную (objective_type задан, НЕ discover_object, без prerequisite).
     * Существующие objective-квесты — discover_object (авто) либо этапы цепочек (есть
     * prerequisite, авто-advance) → НЕ корни → 0 регрессии.
     *
     * @param array<int|string,mixed> $quest
     */
    public function isExtendedStartableRoot(array $quest): bool
    {
        if (! $this->extendedEnabled()) {
            return false;
        }
        $type = $quest['objective_type'] ?? '';
        // Только НОВЫЕ расширенные типы (ADR-088). char_level/craft_item исключены намеренно:
        // их используют этапы цепочек и demo branch-point (char_level root) — их нельзя
        // делать manual-startable. Майлстоуны роста = отдельный тип level_milestone.
        if (!is_string($type) || !in_array($type, ['collect_resource', 'gather_resource', 'building_level', 'level_milestone', 'npc_kills'], true)) {
            return false;
        }
        return $this->prerequisiteOf($quest) === null;
    }

    /**
     * ADR-088 Фаза 3 killswitch: фракционные квесты (quests.faction_id 1-4) видны/
     * стартуемы/прогрессят только при quests.faction_quests_enabled=ON. Отдельный гейт
     * поверх extended_enabled → можно держать faction-контент dormant, пока общие
     * расширенные квесты (Фазы 1-2) уже активны. Default false → dormant.
     */
    public function factionQuestsEnabled(): bool
    {
        $v = $this->settings->get('quests.faction_quests_enabled', false);
        if (is_bool($v)) {
            return $v;
        }
        if (is_numeric($v)) {
            return (int) $v === 1;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * ADR-088 Фаза 3: faction_id квеста (1-4) или 0 если квест не привязан к фракции.
     *
     * @param array<int|string,mixed> $quest
     */
    public function factionOf(array $quest): int
    {
        $f = $quest['faction_id'] ?? null;
        return is_numeric($f) ? (int) $f : 0;
    }

    /**
     * ADR-088 Фаза 3: проходит ли квест фракционный гейт для данного персонажа.
     * Не-фракционный квест (faction_id 0/null) — всегда ОК. Фракционный — только если
     * killswitch faction_quests_enabled=ON И фракция персонажа совпадает с quest.faction_id.
     *
     * @param array<int|string,mixed> $quest
     * @param int $charFactionId фракция персонажа (CharacterFactionModel::getFactionId; 0/5 = нет)
     */
    public function factionGateOk(array $quest, int $charFactionId): bool
    {
        $questFaction = $this->factionOf($quest);
        if ($questFaction === 0) {
            return true; // не фракционный квест
        }
        return $this->factionQuestsEnabled() && $charFactionId === $questFaction;
    }

    /**
     * Выполнено ли предусловие квеста. true если: гейт выключен / нет предусловия /
     * предусловие в списке завершённых квестов персонажа.
     *
     * @param list<string> $completedQuestTitles title_en завершённых квестов
     */
    public function prerequisiteMet(?string $prerequisite, array $completedQuestTitles): bool
    {
        if (! $this->chainsEnabled()) {
            return true;
        }
        if ($prerequisite === null || $prerequisite === '') {
            return true;
        }
        return in_array($prerequisite, $completedQuestTitles, true);
    }

    /**
     * prerequisite_quest квеста (нормализация значения колонки). '' / null → null.
     *
     * @param array<int|string,mixed> $quest
     */
    public function prerequisiteOf(array $quest): ?string
    {
        $p = $quest['prerequisite_quest'] ?? null;
        return is_string($p) && $p !== '' ? $p : null;
    }

    /**
     * V12 (ADR-037) — авто-назначение следующих этапов цепочки персонажу при
     * завершении квеста `$completedTitleEn`: для каждого active-квеста с
     * prerequisite_quest=$completedTitleEn, у которого у персонажа ещё нет шага,
     * создаётся незавершённый шаг (→ его подхватит QuestObjectiveHandler).
     *
     * Без manual-start: цепочка прогрессирует сама. Killswitch-aware.
     *
     * @return list<string> title_en назначенных этапов
     */
    public function advanceChain(int $characterId, string $completedTitleEn): array
    {
        if ($completedTitleEn === '' || ! $this->chainsEnabled()) {
            return [];
        }
        $questModel      = $this->questModel ?? new QuestModel();
        $questStepsModel = $this->questStepsModel ?? new QuestStepsModel();

        $next = $questModel->where('prerequisite_quest', $completedTitleEn)
            ->where('status', 'active')
            ->findAll();
        if (empty($next)) {
            return [];
        }

        // Один запрос: quest_id всех существующих шагов персонажа (избегаем where-in-loop).
        $existingQuestIds = [];
        foreach ($questStepsModel->where('character_id', $characterId)->findAll() as $s) {
            if (is_array($s) && is_numeric($s['quest_id'] ?? null)) {
                $existingQuestIds[] = (int) $s['quest_id'];
            }
        }

        $advanced = [];
        foreach ($next as $q) {
            if (! is_array($q)) {
                continue;
            }
            $qId = is_numeric($q['id'] ?? null) ? (int) $q['id'] : 0;
            if ($qId === 0 || in_array($qId, $existingQuestIds, true)) {
                continue;
            }
            // W11 (ADR-067): ветки развилки (branch_group непустой) НЕ авто-назначаются —
            // только через явный выбор игрока (pendingBranchOptions → chooseBranch).
            // Линейные звенья (branch_group=null) — как прежде (0 регрессии V11/V12/V13).
            if ($this->branchGroupOf($q) !== '') {
                continue;
            }
            $questStepsModel->insert([
                'quest_id'     => $qId,
                'character_id' => $characterId,
                'step_order'   => 1,
                'description'  => is_string($q['title_ru'] ?? null) ? $q['title_ru'] : 'Этап цепочки',
                'is_completed' => 0,
            ]);
            $advanced[] = is_string($q['title_en'] ?? null) ? $q['title_en'] : '';
        }
        return $advanced;
    }

    // ── W11 (ADR-067): branching engine ──────────────────────────────────

    /** Killswitch branching: false → развилки dormant (ветки не предлагаются). Default OFF. */
    public function branchingEnabled(): bool
    {
        $v = $this->settings->get('quests.branching_enabled', false);
        if (is_bool($v)) {
            return $v;
        }
        if (is_numeric($v)) {
            return (int) $v === 1;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * branch_group квеста, нормализованный ('' если нет).
     *
     * @param array<int|string,mixed> $quest
     */
    public function branchGroupOf(array $quest): string
    {
        $g = $quest['branch_group'] ?? null;
        return is_string($g) ? trim($g) : '';
    }

    /**
     * branch_label квеста (fallback title_ru → title_en).
     *
     * @param array<int|string,mixed> $quest
     */
    public function branchLabelOf(array $quest): string
    {
        return self::labelFrom($quest);
    }

    /**
     * @param array<int|string,mixed> $quest
     */
    private static function labelFrom(array $quest): string
    {
        $l = $quest['branch_label'] ?? null;
        if (is_string($l) && trim($l) !== '') {
            return trim($l);
        }
        if (is_string($quest['title_ru'] ?? null) && $quest['title_ru'] !== '') {
            return $quest['title_ru'];
        }
        return is_string($quest['title_en'] ?? null) ? $quest['title_en'] : '';
    }

    /**
     * Опции развилки, если выбор для персонажа сейчас pending (branching включён,
     * branch-квесты с prerequisite=$prereqTitleEn существуют, и персонаж ещё ни одну
     * ветку не выбрал). Killswitch OFF → [] (dormant).
     *
     * @return list<array{quest_id:int,title_en:string,title_ru:string,label:string,description:string,min_level:int,locked:bool,fingerprint:string}>
     */
    public function pendingBranchOptions(int $characterId, string $prereqTitleEn): array
    {
        if ($prereqTitleEn === '' || ! $this->branchingEnabled()) {
            return [];
        }
        $questModel      = $this->questModel ?? new QuestModel();
        $questStepsModel = $this->questStepsModel ?? new QuestStepsModel();

        $branches = $questModel->getActiveBranchQuests($prereqTitleEn);
        if ($branches === []) {
            return [];
        }
        $branchIds = $this->questIds($branches);
        if ($branchIds === []) {
            return [];
        }
        // Выбор уже сделан (есть шаг у любой ветки группы) → не pending.
        if ($questStepsModel->countStepsForQuests($characterId, $branchIds) > 0) {
            return [];
        }
        return $this->mapBranchOptions($branches, $this->characterLevel($characterId));
    }

    /**
     * Все pending-развилки персонажа (для hub-экрана AvailableQuests). Killswitch OFF → [].
     * Развилку видит только тот, кто завершил её точку (prerequisite); для W12-эпилогов это финал
     * фракционной цепочки — у строк эпилогов нет faction_id. Ветка выше уровня персонажа остаётся в
     * списке с `locked` (UX-DISCOVERABILITY: вход виден, причина названа).
     *
     * @return list<array{branch_point_ru:string,options:list<array{quest_id:int,title_en:string,title_ru:string,label:string,description:string,min_level:int,locked:bool,fingerprint:string}>}>
     */
    public function pendingBranchesForCharacter(int $characterId): array
    {
        if (! $this->branchingEnabled()) {
            return [];
        }
        $questModel      = $this->questModel ?? new QuestModel();
        $questStepsModel = $this->questStepsModel ?? new QuestStepsModel();

        $completed = $questModel->getCompletedQuestTitles($characterId);
        if ($completed === []) {
            return [];
        }
        $candidates = $questModel->getActiveBranchQuestsForPrereqs($completed);
        if ($candidates === []) {
            return [];
        }

        // Группируем по [prerequisite_quest, branch_group].
        /** @var array<string,array{prereq:string,quests:list<array<int|string,mixed>>}> $groups */
        $groups = [];
        foreach ($candidates as $q) {
            $group  = $this->branchGroupOf($q);
            $prereq = $this->prerequisiteOf($q);
            if ($group === '' || $prereq === null) {
                continue;
            }
            $key = $prereq . "\x00" . $group;
            if (! isset($groups[$key])) {
                $groups[$key] = ['prereq' => $prereq, 'quests' => []];
            }
            $groups[$key]['quests'][] = $q;
        }

        $out   = [];
        $level = null;
        foreach ($groups as $g) {
            $ids = $this->questIds($g['quests']);
            if ($ids === [] || $questStepsModel->countStepsForQuests($characterId, $ids) > 0) {
                continue; // выбор уже сделан или нет валидных веток
            }
            $level ??= $this->characterLevel($characterId);
            $out[]   = [
                'branch_point_ru' => $questModel->titleRuByEn($g['prereq']),
                'options'         => $this->mapBranchOptions($g['quests'], $level),
            ];
        }
        return $out;
    }

    /**
     * Зафиксировать выбор ветки развилки: валидирует (branching on / квест — ветка /
     * prerequisite завершён / квест active / сиблинг ещё не выбран / отпечаток совпал /
     * уровень персонажа ≥ min_level ветки) и создаёт quest_steps для выбранной ветки.
     * Идемпотентно (повтор → already_chosen).
     *
     * w2-n5-deeds-01: проверка «сиблинг ещё не выбран» и вставка — в одной транзакции под
     * `SELECT … FOR UPDATE` строки персонажа. Двойной тап или бот+веб одновременно по двум веткам
     * одной развилки: второй ждёт первого и получает already_chosen, второй строки нет.
     *
     * d3-on-branching-1128 (`.claude/rules/game-integrity.md`, повтор подтверждения необратимого):
     * `$fingerprint` — отпечаток {@see branchFingerprint()}, который игрок видел в превью. Под той же
     * блокировкой сиблинги перечитываются и отпечаток пересчитывается; не совпал → fork_changed, строки
     * нет. Уровень персонажа читается той же блокирующей выборкой; ниже min_level → level_locked.
     * Отпечаток обязателен: оба экрана выбирают только из превью (`questBranchOk_<id>_<fp>` в боте,
     * `op=quest_branch` с `fp` на `/play`).
     *
     * @return array{ok:bool,reason:string,title_ru:string,reward:int,min_level:int}
     */
    public function chooseBranch(int $characterId, int $questId, string $fingerprint): array
    {
        $fail = static fn (string $reason, int $minLevel = 0): array => ['ok' => false, 'reason' => $reason, 'title_ru' => '', 'reward' => 0, 'min_level' => $minLevel];

        if (! $this->branchingEnabled()) {
            return $fail('disabled');
        }
        if ($questId <= 0) {
            return $fail('not_found');
        }
        $questModel      = $this->questModel ?? new QuestModel();
        $questStepsModel = $this->questStepsModel ?? new QuestStepsModel();

        $quest = $questModel->find($questId);
        if (! is_array($quest)) {
            return $fail('not_found');
        }
        if ($this->branchGroupOf($quest) === '') {
            return $fail('not_a_branch');
        }
        if (($quest['status'] ?? '') !== 'active') {
            return $fail('inactive');
        }
        $prereq = $this->prerequisiteOf($quest);
        if ($prereq === null) {
            return $fail('not_a_branch');
        }
        if (! in_array($prereq, $questModel->getCompletedQuestTitles($characterId), true)) {
            return $fail('prereq_not_met');
        }

        $group    = $this->branchGroupOf($quest);
        $titleRu  = is_string($quest['title_ru'] ?? null) ? $quest['title_ru'] : 'Этап развилки';
        $db       = Database::connect();
        $db->transBegin();
        try {
            $lock  = $db->query('SELECT id, level FROM characters WHERE id = ? FOR UPDATE', [$characterId]);
            $row   = $lock instanceof BaseResult ? $lock->getRowArray() : null;
            $level = is_array($row) && is_numeric($row['level'] ?? null) ? (int) $row['level'] : 0;

            // Сиблинги той же развилки (тот же prerequisite + тот же branch_group) — под блокировкой:
            // отпечаток сверяется с развилкой, какой она есть в момент записи.
            // Выбранная ветка — тоже из этой выборки: подпись, описание и уровень, какими их видит игрок сейчас.
            $siblings   = $questModel->getActiveBranchQuests($prereq);
            $siblingIds = $this->siblingIdsOf($siblings, $group);
            if (! in_array($questId, $siblingIds, true)) {
                $siblingIds[] = $questId;
            }
            $chosen = $quest;
            foreach ($siblings as $b) {
                if (is_numeric($b['id'] ?? null) && (int) $b['id'] === $questId) {
                    $chosen = $b;
                    break;
                }
            }
            $minLevel = $this->minLevelOf($chosen);

            $refusal = null;
            if ($questStepsModel->countStepsForQuests($characterId, $siblingIds) > 0) {
                $refusal = $fail('already_chosen');
            } elseif (! hash_equals(self::branchFingerprint($group, $siblingIds, $chosen), $fingerprint)) {
                $refusal = $fail('fork_changed');
            } elseif ($level < $minLevel) {
                $refusal = $fail('level_locked', $minLevel);
            }
            if ($refusal !== null) {
                $db->transRollback();

                return $refusal;
            }

            $questStepsModel->insert([
                'quest_id'     => $questId,
                'character_id' => $characterId,
                'step_order'   => 1,
                'description'  => $titleRu,
                'is_completed' => 0,
            ]);
            if ($db->transStatus() === false) {
                // Упавший внутри транзакции запрос CI4 не бросает (`.claude/rules/tests.md`).
                $db->transRollback();
                $db->resetTransStatus();

                return $fail('not_found');
            }
            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();

            throw $e;
        }

        return [
            'ok'        => true,
            'reason'    => '',
            'title_ru'  => $titleRu,
            'reward'    => is_numeric($quest['reward'] ?? null) ? (int) $quest['reward'] : 0,
            'min_level' => $minLevel,
        ];
    }

    /**
     * Короткий отпечаток развилки, которую игрок видел в превью: группа, отсортированные id сиблингов и
     * выбранная ветка с тем, что о ней написано на экране, — подпись, описание и `min_level`. Правка любого из
     * них админом между превью и подтверждением даёт fork_changed (d3-on-branching-1128, ревью 1). Влезает в
     * callback_data Telegram (64 байта) вместе с маршрутом и id квеста.
     *
     * @param list<int>               $siblingIds
     * @param array<int|string,mixed> $chosen     строка `quests` выбранной ветки
     */
    public static function branchFingerprint(string $group, array $siblingIds, array $chosen): string
    {
        $ids = array_values(array_unique(array_map('intval', $siblingIds)));
        sort($ids);
        $chosenId    = is_numeric($chosen['id'] ?? null) ? (int) $chosen['id'] : 0;
        $description = is_string($chosen['description'] ?? null) ? trim($chosen['description']) : '';
        $payload     = json_encode([$group, $ids, $chosenId, self::labelFrom($chosen), $description, self::minLevelFrom($chosen)], JSON_UNESCAPED_UNICODE);

        return substr(hash('sha256', is_string($payload) ? $payload : ''), 0, self::FINGERPRINT_LENGTH);
    }

    /**
     * min_level ветки (0 — без гейта уровня).
     *
     * @param array<int|string,mixed> $quest
     */
    public function minLevelOf(array $quest): int
    {
        return self::minLevelFrom($quest);
    }

    /**
     * @param array<int|string,mixed> $quest
     */
    private static function minLevelFrom(array $quest): int
    {
        $l = $quest['min_level'] ?? null;

        return is_numeric($l) && (int) $l > 0 ? (int) $l : 0;
    }

    /** Уровень персонажа (0 — персонажа нет). */
    private function characterLevel(int $characterId): int
    {
        $res = Database::connect()->query('SELECT level FROM characters WHERE id = ?', [$characterId]);
        $row = $res instanceof BaseResult ? $res->getRowArray() : null;

        return is_array($row) && is_numeric($row['level'] ?? null) ? (int) $row['level'] : 0;
    }

    /**
     * @param list<array<int|string,mixed>> $branches
     * @return list<int>
     */
    private function siblingIdsOf(array $branches, string $group): array
    {
        $ids = [];
        foreach ($branches as $b) {
            if ($this->branchGroupOf($b) === $group && is_numeric($b['id'] ?? null)) {
                $ids[] = (int) $b['id'];
            }
        }

        return $ids;
    }

    /**
     * Длина отпечатка развилки в callback_data: идентификатор формата, не баланс. 8 hex — 32 бита, этого
     * хватает, чтобы случайно не совпасть с изменённой развилкой, и маршрут с id квеста остаётся в 64 байтах.
     */
    public const FINGERPRINT_LENGTH = 8;

    /**
     * Текст отказа {@see chooseBranch()} для игрока — один для бота и веба (w2-n5-deeds-01).
     * `$minLevel` — уровень ветки для отказа level_locked (из `min_level` ответа chooseBranch).
     */
    public static function branchRefusalText(string $reason, int $minLevel = 0): string
    {
        return match ($reason) {
            'disabled'       => '🔀 Развилки квестов сейчас недоступны.',
            'already_chosen' => '🔀 Ты уже выбрал путь на этой развилке — назад дороги нет.',
            'prereq_not_met' => '🔀 Эта развилка ещё не открыта.',
            'inactive'       => '🔀 Эта ветка больше недоступна.',
            'fork_changed'   => '🔀 Развилка изменилась, пока ты читал. Открой её заново из «Доступных квестов».',
            'level_locked'   => $minLevel > 0 ? "🔒 Этот путь откроется с {$minLevel} уровня." : '🔒 Этот путь пока закрыт по уровню.',
            default          => '🔀 Не удалось выбрать путь. Попробуй из «Доступных квестов».',
        };
    }

    /**
     * Опции развилки для экрана. `fingerprint` — отпечаток {@see branchFingerprint()} по сиблингам той же
     * группы из `$branches`: экран кладёт его в подтверждение, chooseBranch сверяет под блокировкой.
     * `locked` — уровень персонажа ниже `min_level` ветки (экран показывает «🔒 … (нужно: N уровень)»).
     *
     * @param list<array<int|string,mixed>> $branches
     * @return list<array{quest_id:int,title_en:string,title_ru:string,label:string,description:string,min_level:int,locked:bool,fingerprint:string}>
     */
    private function mapBranchOptions(array $branches, int $characterLevel): array
    {
        $out = [];
        foreach ($branches as $b) {
            $group = $this->branchGroupOf($b);
            if ($group === '') {
                continue;
            }
            $qId = is_numeric($b['id'] ?? null) ? (int) $b['id'] : 0;
            if ($qId === 0) {
                continue;
            }
            $minLevel = $this->minLevelOf($b);
            $out[]    = [
                'quest_id'    => $qId,
                'title_en'    => is_string($b['title_en'] ?? null) ? $b['title_en'] : '',
                'title_ru'    => is_string($b['title_ru'] ?? null) ? $b['title_ru'] : '',
                'label'       => $this->branchLabelOf($b),
                'description' => is_string($b['description'] ?? null) ? trim($b['description']) : '',
                'min_level'   => $minLevel,
                'locked'      => $characterLevel < $minLevel,
                'fingerprint' => self::branchFingerprint($group, $this->siblingIdsOf($branches, $group), $b),
            ];
        }
        return $out;
    }

    /**
     * @param list<array<int|string,mixed>> $quests
     * @return list<int>
     */
    private function questIds(array $quests): array
    {
        $ids = [];
        foreach ($quests as $q) {
            if (is_numeric($q['id'] ?? null)) {
                $ids[] = (int) $q['id'];
            }
        }
        return $ids;
    }
}
