<?php

declare(strict_types=1);

namespace App\Services\World;

use App\Services\GameSettings\GameSettingsService;
use Config\Database;

/**
 * Личная карта исследованного — «что я открыл».
 *
 * Зачем. Вопрос игрока (Анжела, 18.08.2026): «нет ли ресурса, показывающего открытую
 * карту?» Ответ до этого дня — нет: `explored_cells` пишется на каждый шаг, но нигде
 * не показывается. Экран «🗺 Обзор» рисует ЦЕЛЫЙ мир 1000×1000 с точкой игрока, туман
 * войны там не отражён вовсе; публичная `/map` показывает биомы и караваны, но личные
 * слои намеренно скрыты. Единственный код, умевший рисовать исследованное
 * (`MiniMapService`, окно 37×37), не имел ни одного вызывающего — мёртвая ветка.
 *
 * Что делает этот сервис:
 *  - {@see summary()} — числа для текста (медиа-off: весь смысл обязан быть в тексте);
 *  - {@see renderPng()} — картинка: квадратное окно вокруг игрока, открытые клетки в цвете
 *    биома, закрытые внутри рамки — тёмные, позиция игрока — красная.
 *
 * Почему окно вокруг игрока, а не весь мир и не bbox. Открытая область у живого игрока —
 * сотни-тысячи клеток из миллиона: на карте мира это несколько пикселей в углу. Прямоугольник
 * по границам разведанного (так было до scout-map-reveal-1202) ломался на старых «змейках»
 * робота-исследователя: линия в 1 клетку до x=999 растягивала его на весь остров, и район
 * игрока сжимался в полоску по пикселю на клетку. Теперь рисуется квадрат стороны
 * `explored_map.window_size` (GameSettings) с игроком в центре, зажатый в края мира;
 * клетки выбираются диапазоном x/y в SQL. Данные не трогаются, `summary()` по-прежнему
 * считает всё разведанное.
 *
 * `explored_cells.map_cell_id` хранит `map.cell_number` (не `map.id`, вопреки FK) —
 * так пишет `ExploredCellsModel::revealAround`, по нему и джойним.
 */
final class ExploredMapService
{
    /** Сторона мира в клетках. */
    public const WORLD_SIDE = 1000;

    /**
     * Границы координат мира: 0..999 по обеим осям (как `MAP_MIN=0` у движения и
     * проверка «за краем» в `TextMapService`). Раньше окно зажималось в 1..1000 —
     * ряд и столбец 0 не рисовались никогда (баг-репорт 23.09.2026 «ордината 0»).
     */
    public const WORLD_MIN = 0;
    public const WORLD_MAX = self::WORLD_SIDE - 1;

    /** Поля вокруг открытой области, в клетках: без них край выглядит обрезанным. */
    private const PAD = 2;

    /** Максимальная сторона картинки в пикселях. */
    private const CANVAS_MAX = 900;

    /** Предел строк на выборку — страховка от рендера гигантской области. */
    private const ROW_LIMIT = 400000;

    /** Fallback стороны окна, если ключа `explored_map.window_size` нет (seed-миграция S3). */
    private const DEFAULT_WINDOW_SIZE = 200;

    private GameSettingsService $settings;

    public function __construct(?GameSettingsService $settings = null)
    {
        $this->settings = $settings ?? new GameSettingsService();
    }

    /**
     * Числа для caption'а: сколько открыто, где границы, какие биомы попались.
     *
     * @return array{
     *     explored: int,
     *     percent: float,
     *     min_x: int, max_x: int, min_y: int, max_y: int,
     *     width: int, height: int,
     *     biomes: list<array{name: string, cells: int}>
     * }
     */
    public function summary(int $characterId): array
    {
        $empty = [
            'explored' => 0,
            'percent'  => 0.0,
            'min_x'    => 0, 'max_x' => 0, 'min_y' => 0, 'max_y' => 0,
            'width'    => 0, 'height' => 0,
            'biomes'   => [],
        ];

        if ($characterId <= 0) {
            return $empty;
        }

        $db  = Database::connect();
        $agg = $db->query(
            'SELECT COUNT(*) AS c,
                    MIN(m.coordinate_x) AS min_x, MAX(m.coordinate_x) AS max_x,
                    MIN(m.coordinate_y) AS min_y, MAX(m.coordinate_y) AS max_y
             FROM explored_cells e
             INNER JOIN map m ON m.cell_number = e.map_cell_id
             WHERE e.character_id = ?',
            [$characterId]
        );

        $row = $agg instanceof \CodeIgniter\Database\BaseResult ? $agg->getRowArray() : null;
        if (! is_array($row)) {
            return $empty;
        }

        $explored = $this->asInt($row['c'] ?? null);
        if ($explored <= 0) {
            return $empty;
        }

        $minX = $this->asInt($row['min_x'] ?? null);
        $maxX = $this->asInt($row['max_x'] ?? null);
        $minY = $this->asInt($row['min_y'] ?? null);
        $maxY = $this->asInt($row['max_y'] ?? null);

        $biomes    = [];
        $biomeStat = $db->query(
            'SELECT b.name AS name, COUNT(*) AS c
             FROM explored_cells e
             INNER JOIN map m ON m.cell_number = e.map_cell_id
             INNER JOIN biomes b ON b.id = m.biome_id
             WHERE e.character_id = ?
             GROUP BY b.name
             ORDER BY c DESC',
            [$characterId]
        );
        if ($biomeStat instanceof \CodeIgniter\Database\BaseResult) {
            foreach ($biomeStat->getResultArray() as $b) {
                $name = $b['name'] ?? null;
                if (is_string($name) && $name !== '') {
                    $biomes[] = ['name' => $name, 'cells' => $this->asInt($b['c'] ?? null)];
                }
            }
        }

        $total = self::WORLD_SIDE * self::WORLD_SIDE;

        return [
            'explored' => $explored,
            'percent'  => round($explored * 100 / $total, 4),
            'min_x'    => $minX,
            'max_x'    => $maxX,
            'min_y'    => $minY,
            'max_y'    => $maxY,
            'width'    => $maxX - $minX + 1,
            'height'   => $maxY - $minY + 1,
            'biomes'   => $biomes,
        ];
    }

    /**
     * Рисует карту исследованного и возвращает путь к PNG (или null, если рисовать
     * нечего либо GD недоступен).
     *
     * Имя файла стабильное (по персонажу) — файл перезаписывается, временная папка
     * не растёт бесконечно.
     */
    public function renderPng(int $characterId, ?int $playerX = null, ?int $playerY = null): ?string
    {
        if ($characterId <= 0 || ! function_exists('imagecreatetruecolor')) {
            return null;
        }

        $summary = $this->summary($characterId);
        if ($summary['explored'] <= 0) {
            return null;
        }

        $window = $this->viewWindow($summary, $playerX, $playerY);
        $cells  = $this->windowCells($characterId, $window);

        $im = $this->drawImage($window, $cells, $playerX, $playerY);
        if ($im === null) {
            return null;
        }

        $dir = WRITEPATH . 'tmp_map/';
        if (! is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        $file = $dir . 'explored_' . $characterId . '.png';
        if (! imagepng($im, $file)) {
            imagedestroy($im);
            return null;
        }
        imagedestroy($im);

        return is_file($file) ? $file : null;
    }

    /**
     * Окно картинки: границы исследованного плюс поля, зажатые в мир 0..999.
     *
     * @return array{min_x: int, max_x: int, min_y: int, max_y: int}
     */
    public function window(int $minX, int $maxX, int $minY, int $maxY): array
    {
        return [
            'min_x' => max(self::WORLD_MIN, $minX - self::PAD),
            'max_x' => min(self::WORLD_MAX, $maxX + self::PAD),
            'min_y' => max(self::WORLD_MIN, $minY - self::PAD),
            'max_y' => min(self::WORLD_MAX, $maxY + self::PAD),
        ];
    }

    /**
     * Рисует окно без БД: клетки вне окна пропускаются, игрок — поверх всего.
     *
     * @param array{min_x: int, max_x: int, min_y: int, max_y: int} $window
     * @param list<array{x: int, y: int, biome_id: int}>             $cells
     */
    public function drawImage(array $window, array $cells, ?int $playerX = null, ?int $playerY = null): ?\GdImage
    {
        if (! function_exists('imagecreatetruecolor')) {
            return null;
        }

        $minX = $window['min_x'];
        $maxX = $window['max_x'];
        $minY = $window['min_y'];
        $maxY = $window['max_y'];

        $cols = $maxX - $minX + 1;
        $rows = $maxY - $minY + 1;

        $cellPx = (int) floor(self::CANVAS_MAX / max($cols, $rows));
        $cellPx = max(1, min(12, $cellPx));

        $canvasW = max(1, $cols * $cellPx);
        $canvasH = max(1, $rows * $cellPx);

        $im = @imagecreatetruecolor($canvasW, $canvasH);
        if ($im === false) {
            return null;
        }

        $unknown  = (int) imagecolorallocate($im, 0x1C, 0x1C, 0x1C);
        $unopened = (int) imagecolorallocate($im, 0x3A, 0x3A, 0x3A);
        $player   = (int) imagecolorallocate($im, 0xFF, 0x00, 0x00);

        // Фон — «мира не видно»; поверх него рамка исследованной области чуть светлее:
        // видно, что там ещё мир, просто не пройденный.
        imagefilledrectangle($im, 0, 0, $canvasW - 1, $canvasH - 1, $unknown);
        imagefilledrectangle($im, 0, 0, $canvasW - 1, $canvasH - 1, $unopened);

        $allocated = [];
        foreach ($cells as $cell) {
            $x = $cell['x'];
            $y = $cell['y'];
            if ($x < $minX || $x > $maxX || $y < $minY || $y > $maxY) {
                continue;
            }

            $biomeId = $cell['biome_id'];
            if (! isset($allocated[$biomeId])) {
                [$r, $g, $b] = BiomePalette::for($biomeId);
                $allocated[$biomeId] = (int) imagecolorallocate($im, $r, $g, $b);
            }

            $px = ($x - $minX) * $cellPx;
            $py = ($y - $minY) * $cellPx;
            imagefilledrectangle($im, $px, $py, $px + $cellPx - 1, $py + $cellPx - 1, $allocated[$biomeId]);
        }

        // Позиция игрока — поверх всего, с рамкой в клетку, чтобы точка не терялась.
        if ($playerX !== null && $playerY !== null
            && $playerX >= $minX && $playerX <= $maxX
            && $playerY >= $minY && $playerY <= $maxY
        ) {
            $px = ($playerX - $minX) * $cellPx;
            $py = ($playerY - $minY) * $cellPx;
            $mark = max(1, $cellPx);
            imagefilledrectangle($im, $px, $py, $px + $mark - 1, $py + $mark - 1, $player);
            imagerectangle(
                $im,
                max(0, $px - $cellPx),
                max(0, $py - $cellPx),
                min($canvasW - 1, $px + 2 * $cellPx - 1),
                min($canvasH - 1, $py + 2 * $cellPx - 1),
                $player
            );
        }

        return $im;
    }

    /**
     * Сторона окна картинки в клетках — `explored_map.window_size` (GameSettings, ADR-024),
     * fallback 200. Зажата в 1..WORLD_SIDE: больше мира окно быть не может.
     */
    public function windowSize(): int
    {
        $v    = $this->settings->get('explored_map.window_size', self::DEFAULT_WINDOW_SIZE);
        $size = is_numeric($v) ? (int) $v : self::DEFAULT_WINDOW_SIZE;

        return max(1, min(self::WORLD_SIDE, $size));
    }

    /**
     * Квадрат стороны `$size` с игроком в центре, зажатый в мир 0..999 сдвигом, а не обрезкой:
     * у края карты окно остаётся того же размера, игрок просто смещается от центра.
     *
     * @return array{min_x: int, max_x: int, min_y: int, max_y: int}
     */
    public function playerWindow(int $x, int $y, int $size): array
    {
        $size = max(1, min(self::WORLD_SIDE, $size));
        [$minX, $maxX] = $this->axisWindow($x, $size);
        [$minY, $maxY] = $this->axisWindow($y, $size);

        return ['min_x' => $minX, 'max_x' => $maxX, 'min_y' => $minY, 'max_y' => $maxY];
    }

    /**
     * Окно, которое рисует {@see renderPng()}: квадрат вокруг игрока; без позиции игрока —
     * вокруг середины разведанного (тот же размер), чтобы картинка оставалась читаемой.
     *
     * @param array{explored: int, min_x: int, max_x: int, min_y: int, max_y: int} $summary
     * @return array{min_x: int, max_x: int, min_y: int, max_y: int}
     */
    public function viewWindow(array $summary, ?int $playerX, ?int $playerY): array
    {
        $size = $this->windowSize();
        if ($playerX !== null && $playerY !== null) {
            return $this->playerWindow($playerX, $playerY, $size);
        }

        return $this->playerWindow(
            intdiv($summary['min_x'] + $summary['max_x'], 2),
            intdiv($summary['min_y'] + $summary['max_y'], 2),
            $size
        );
    }

    /**
     * Разведанные клетки персонажа внутри окна — фильтр диапазоном x/y в SQL, а не загрузка
     * всего разведанного с отсевом в PHP.
     *
     * @param array{min_x: int, max_x: int, min_y: int, max_y: int} $window
     * @return list<array{x: int, y: int, biome_id: int}>
     */
    public function windowCells(int $characterId, array $window): array
    {
        if ($characterId <= 0) {
            return [];
        }

        $query = Database::connect()->query(
            'SELECT m.coordinate_x AS x, m.coordinate_y AS y, m.biome_id AS biome_id
             FROM explored_cells e
             INNER JOIN map m ON m.cell_number = e.map_cell_id
             WHERE e.character_id = ?
               AND m.coordinate_x BETWEEN ? AND ?
               AND m.coordinate_y BETWEEN ? AND ?
             LIMIT ' . self::ROW_LIMIT,
            [$characterId, $window['min_x'], $window['max_x'], $window['min_y'], $window['max_y']]
        );

        if (! $query instanceof \CodeIgniter\Database\BaseResult) {
            return [];
        }

        $cells = [];
        foreach ($query->getResultArray() as $cell) {
            $cells[] = [
                'x'        => $this->asInt($cell['x'] ?? null),
                'y'        => $this->asInt($cell['y'] ?? null),
                'biome_id' => $this->asInt($cell['biome_id'] ?? null),
            ];
        }

        return $cells;
    }

    /**
     * Отрезок оси длиной `$size` с точкой посередине, сдвинутый внутрь 0..999.
     *
     * @return array{0: int, 1: int}
     */
    private function axisWindow(int $center, int $size): array
    {
        $min = $center - intdiv($size, 2);
        $min = max(self::WORLD_MIN, min(self::WORLD_MAX - $size + 1, $min));

        return [$min, $min + $size - 1];
    }

    private function asInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
