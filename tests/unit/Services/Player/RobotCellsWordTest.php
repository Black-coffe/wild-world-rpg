<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Player;

use App\Services\Player\RobotService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * robot-range-cost-1202, Tier-3 находка: «план — 264 клеток вместо 480». Слово «клетка» согласуется с числом
 * во всех трёх падежах текстов дальности (превью, отказ, итог разведки).
 *
 * @internal
 */
final class RobotCellsWordTest extends CIUnitTestCase
{
    /** @return array<string, array{int, string, string}> */
    public static function cases(): array
    {
        return [
            'nom 1'   => [1, 'nom', 'клетка'],
            'nom 2'   => [2, 'nom', 'клетки'],
            'nom 5'   => [5, 'nom', 'клеток'],
            'nom 11'  => [11, 'nom', 'клеток'],
            'nom 12'  => [12, 'nom', 'клеток'],
            'nom 21'  => [21, 'nom', 'клетка'],
            'nom 264' => [264, 'nom', 'клетки'],
            'nom 480' => [480, 'nom', 'клеток'],
            'nom 0'   => [0, 'nom', 'клеток'],
            'nom 3'   => [3, 'nom', 'клетки'],
            'nom 4'   => [4, 'nom', 'клетки'],
            'nom 14'  => [14, 'nom', 'клеток'],
            'nom 101' => [101, 'nom', 'клетка'],
            'nom 111' => [111, 'nom', 'клеток'],
            'nom 112' => [112, 'nom', 'клеток'],
            'gen 0'   => [0, 'gen', 'клеток'],
            'gen 101' => [101, 'gen', 'клетки'],
            'gen 111' => [111, 'gen', 'клеток'],
            'loc 0'   => [0, 'loc', 'клетках'],
            'loc 101' => [101, 'loc', 'клетке'],
            'loc 111' => [111, 'loc', 'клетках'],
            'gen 1'   => [1, 'gen', 'клетки'],
            'gen 21'  => [21, 'gen', 'клетки'],
            'gen 2'   => [2, 'gen', 'клеток'],
            'gen 11'  => [11, 'gen', 'клеток'],
            'gen 150' => [150, 'gen', 'клеток'],
            'loc 1'   => [1, 'loc', 'клетке'],
            'loc 21'  => [21, 'loc', 'клетке'],
            'loc 11'  => [11, 'loc', 'клетках'],
            'loc 5'   => [5, 'loc', 'клетках'],
            'loc 80'  => [80, 'loc', 'клетках'],
        ];
    }

    /** @dataProvider cases */
    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testCellsWordAgreesWithNumber(int $n, string $case, string $expected): void
    {
        $this->assertSame($expected, RobotService::cellsWord($n, $case));
    }

    public function testResultTextSaysTwoHundredSixtyFourCellsNotCells(): void
    {
        $this->assertSame('264 клетки', 264 . ' ' . RobotService::cellsWord(264));
    }
}
