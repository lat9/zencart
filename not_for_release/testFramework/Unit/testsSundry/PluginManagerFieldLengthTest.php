<?php
/**
 * @copyright Copyright 2003-2026 Zen Cart Development Team
 * @license http://www.zen-cart.com/license/2_0.txt GNU Public License V2.0
 */

declare(strict_types=1);

namespace Tests\Unit\testsSundry;

use PHPUnit\Framework\TestCase;
use Zencart\DbRepositories\PluginControlRepository;
use Zencart\DbRepositories\PluginControlVersionRepository;
use Zencart\PluginManager\PluginManager;

/**
 * PluginManager is built on every storefront bootstrap. Each field-length read is a
 * SHOW COLUMNS query, so the lengths must be read when first asked for, never in the
 * constructor.
 */
class PluginManagerFieldLengthTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!defined('IS_ADMIN_FLAG')) {
            define('IS_ADMIN_FLAG', false);
        }
    }

    public function testConstructorReadsNoFieldLengths(): void
    {
        $control = $this->createMock(PluginControlRepository::class);
        $version = $this->createMock(PluginControlVersionRepository::class);
        foreach (['getPluginKeyMaxLength', 'getPluginAuthorMaxLength', 'getPluginVersionMaxLength'] as $method) {
            $control->expects($this->never())->method($method);
            $version->expects($this->never())->method($method);
        }

        new PluginManager($control, $version);
    }

    public function testGettersReturnTheSmallerLengthAndReadEachOnlyOnce(): void
    {
        $control = $this->createMock(PluginControlRepository::class);
        $version = $this->createMock(PluginControlVersionRepository::class);
        $control->expects($this->once())->method('getPluginKeyMaxLength')->willReturn(40);
        $version->expects($this->once())->method('getPluginKeyMaxLength')->willReturn(40);
        $control->expects($this->once())->method('getPluginAuthorMaxLength')->willReturn(64);
        $version->expects($this->once())->method('getPluginAuthorMaxLength')->willReturn(32);
        $control->expects($this->once())->method('getPluginVersionMaxLength')->willReturn(10);
        $version->expects($this->once())->method('getPluginVersionMaxLength')->willReturn(20);

        $manager = new PluginManager($control, $version);

        $this->assertSame(40, $manager->getPluginKeyMaxLength());
        $this->assertSame(40, $manager->getPluginKeyMaxLength());
        $this->assertSame(32, $manager->getPluginAuthorMaxLength());
        $this->assertSame(32, $manager->getPluginAuthorMaxLength());
        $this->assertSame(10, $manager->getPluginVersionMaxLength());
        $this->assertSame(10, $manager->getPluginVersionMaxLength());
    }
}
