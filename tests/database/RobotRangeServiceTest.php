<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Services\Player\RobotService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Forge;
use CodeIgniter\Database\Migration;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

/**
 * robot-range-cost-1202 S1 — цена дальности для запуска робота-исследователя по координатам.
 *
 * d = max(|dx|,|dy|) от клетки игрока до цели; доля плана share = 1 до range_free, дальше линейно
 * падает до range_min_share на range_max; дальше range_max запуск запрещён. range_enabled=false —
 * без штрафа и без потолка. Все четыре числа — GameSettings (ADR-024).
 *
 * Схема game_settings — исполнением настоящей миграции.
 *
 * @internal
 */
final class RobotRangeServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;

    private BaseConnection $conn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conn = Database::connect();
        $this->cleanCache();
        $this->conn->query('DROP TABLE IF EXISTS `game_settings`');
        $forge = Database::forge();
        $this->migration('2026-05-19-100000_CreateGameSettingsTable', $forge instanceof Forge ? $forge : null)->up();
    }

    protected function tearDown(): void
    {
        $this->conn->query('DROP TABLE IF EXISTS `game_settings`');
        $this->cleanCache();
        parent::tearDown();
    }

    private function migration(string $file, ?Forge $forge): Migration
    {
        require_once APPPATH . 'Database/Migrations/' . $file . '.php';
        $class = 'App\\Database\\Migrations\\' . substr($file, 18);
        $m = new $class($forge);
        $this->assertInstanceOf(Migration::class, $m);

        return $m;
    }

    private function cleanCache(): void
    {
        $c = cache();
        if (is_object($c) && method_exists($c, 'clean')) {
            $c->clean();
        }
    }

    /** @param int|float|bool $value */
    private function seed(string $key, string $type, $value): void
    {
        $this->conn->table('game_settings')->insert([
            'setting_key' => $key, 'category' => 'resources', 'value_type' => $type, 'value_' . $type => $value,
            'default_value_text' => 't', 'rationale_text' => 't', 'effect_text' => 't', 'above_effect_text' => 't', 'below_effect_text' => 't',
        ]);
        $this->cleanCache();
    }

    public function testShareOnDefaultsFallsLinearlyToTenPercentAtTheCap(): void
    {
        $s = new RobotService();
        $this->assertEqualsWithDelta(1.0, $s->rangeShare(0), 1e-9);
        $this->assertEqualsWithDelta(1.0, $s->rangeShare(10), 1e-9, 'up to range_free no penalty');
        $this->assertEqualsWithDelta(1 - 0.9 / 140, $s->rangeShare(11), 1e-9);
        $this->assertEqualsWithDelta(0.55, $s->rangeShare(80), 1e-9);
        $this->assertEqualsWithDelta(0.10, $s->rangeShare(150), 1e-9);
        $this->assertTrue($s->rangeAllowed(150));
        $this->assertFalse($s->rangeAllowed(151), 'beyond range_max the launch is refused');
    }

    public function testDistanceIsChebyshev(): void
    {
        $s = new RobotService();
        $this->assertSame(80, $s->launchDistance(10, 10, 13, 90));
        $this->assertSame(80, $s->launchDistance(100, 100, 20, 95));
        $this->assertSame(0, $s->launchDistance(7, 7, 7, 7));
    }

    public function testDisabledMeansNoPenaltyAndNoCap(): void
    {
        $this->seed('robots.exploration.range_enabled', 'bool', 0);
        $s = new RobotService();
        $this->assertFalse($s->rangeEnabled());
        $this->assertEqualsWithDelta(1.0, $s->rangeShare(80), 1e-9);
        $this->assertEqualsWithDelta(1.0, $s->rangeShare(900), 1e-9);
        $this->assertTrue($s->rangeAllowed(900));
    }

    public function testTunedSettingsDriveTheCurve(): void
    {
        $this->seed('robots.exploration.range_free', 'int', 20);
        $this->seed('robots.exploration.range_max', 'int', 100);
        $this->seed('robots.exploration.range_min_share', 'float', 0.5);
        $s = new RobotService();
        $this->assertEqualsWithDelta(1.0, $s->rangeShare(20), 1e-9);
        $this->assertEqualsWithDelta(0.75, $s->rangeShare(60), 1e-9);
        $this->assertEqualsWithDelta(0.5, $s->rangeShare(100), 1e-9);
        $this->assertTrue($s->rangeAllowed(100));
        $this->assertFalse($s->rangeAllowed(101));
    }

    /** Админ поставил range_max не больше range_free — без деления на ноль: дальше free сразу минимум. */
    public function testCrossedBoundsDoNotDivideByZero(): void
    {
        $this->seed('robots.exploration.range_free', 'int', 50);
        $this->seed('robots.exploration.range_max', 'int', 50);
        $s = new RobotService();
        $this->assertEqualsWithDelta(1.0, $s->rangeShare(50), 1e-9);
        $this->assertFalse($s->rangeAllowed(51));
        $this->assertEqualsWithDelta(0.10, $s->rangeShare(51), 1e-9);
    }

    public function testSeedMigrationMatchesCodeDefaultsAndIsIdempotent(): void
    {
        $m = $this->migration('2026-12-02-120000_SeedRobotExplorationRangeSettings', null);
        $m->up();
        $m->up();

        $expected = [
            'robots.exploration.range_enabled'   => ['bool', 'true'],
            'robots.exploration.range_free'      => ['int', '10'],
            'robots.exploration.range_max'       => ['int', '150'],
            'robots.exploration.range_min_share' => ['float', '0.10'],
        ];
        foreach ($expected as $key => [$type, $default]) {
            $rows = $this->conn->table('game_settings')->where('setting_key', $key)->get()->getResultArray();
            $this->assertCount(1, $rows, $key);
            $row = $rows[0];
            $this->assertSame($type, $row['value_type'], $key);
            $this->assertSame($default, $row['default_value_text'], $key);
            foreach (['rationale_text', 'effect_text', 'above_effect_text', 'below_effect_text'] as $f) {
                $this->assertNotSame('', trim((string) $row[$f]), "{$key} {$f}");
            }
            if ($type !== 'bool') {
                foreach (['recommended_min', 'recommended_max', 'hard_min', 'hard_max'] as $f) {
                    $this->assertNotNull($row[$f], "{$key} {$f}");
                }
            }
        }

        $this->cleanCache();
        $s = new RobotService();
        $this->assertTrue($s->rangeEnabled());
        $this->assertEqualsWithDelta(0.55, $s->rangeShare(80), 1e-9, 'seeded values equal the code defaults');
        $this->assertFalse($s->rangeAllowed(151));
    }
}
