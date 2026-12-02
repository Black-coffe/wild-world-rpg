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
