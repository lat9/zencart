<?php
/**
 * @copyright Copyright 2003-2026 Zen Cart Development Team
 * @license http://www.zen-cart.com/license/2_0.txt GNU Public License V2.0
 */

declare(strict_types=1);

namespace Tests\Unit\testsTemplateResolver;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\UnitTestBootstrap;
use Zencart\FileSystem\FileSystem;
use Zencart\Templates\TemplateChild;

/**
 * The child's key becomes zc_plugins/<key> and its directory becomes a template directory,
 * so both must be new on disk, not only in the database, and compared without regard to
 * case: on case-insensitive filesystems (macOS, Windows) "rcchildtest" is the existing
 * "RcChildTest" directory, and writing there replaces that plugin's manifest.
 *
 * @see \Zencart\Templates\TemplateChild::isTemplateKeyUnique()
 * @see \Zencart\Templates\TemplateChild::isTemplateDirectoryUnique()
 */
class TemplateChildUniquenessTest extends TestCase
{
    private string $workDir;
    private string $pluginsRoot;
    private string $catalogTemplatesRoot;

    public static function setUpBeforeClass(): void
    {
        if (!defined('IS_ADMIN_FLAG')) {
            define('IS_ADMIN_FLAG', true);
        }
        UnitTestBootstrap::initialize();
        require_once DIR_FS_CATALOG . 'includes/classes/FileSystem.php';
        require_once DIR_FS_CATALOG . 'includes/classes/TemplateChild.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/zc-child-unique-' . bin2hex(random_bytes(6));
        $this->pluginsRoot = $this->workDir . '/zc_plugins/';
        $this->catalogTemplatesRoot = $this->workDir . '/includes/templates/';

        mkdir($this->pluginsRoot . 'RegisteredPlugin/v1.0.0', 0755, true);
        // Present on disk but never registered: no version directory, so inspectAndUpdate() skips it.
        mkdir($this->pluginsRoot . 'OrphanKey', 0755, true);
        file_put_contents($this->pluginsRoot . 'OrphanKey/SENTINEL.txt', 'pre-existing');
        // An uninstalled template package, so its template isn't among the selectable ones.
        mkdir($this->pluginsRoot . 'UninstalledTheme/v1.0.0/catalog/includes/templates/uninstalled_theme', 0755, true);
        mkdir($this->catalogTemplatesRoot . 'classic', 0755, true);
    }

    protected function tearDown(): void
    {
        (new FileSystem())->deleteDirectory($this->workDir);
        parent::tearDown();
    }

    public static function keyProvider(): array
    {
        return [
            'registered key' => ['RegisteredPlugin', false],
            'registered key, other case' => ['registeredplugin', false],
            'unregistered directory' => ['OrphanKey', false],
            'unregistered directory, other case' => ['orphankey', false],
            'new key' => ['BrandNewChild', true],
        ];
    }

    #[DataProvider('keyProvider')]
    public function testTemplateKeyMustBeNewOnDiskAndInTheDatabase(string $key, bool $expectedUnique): void
    {
        $child = $this->newTemplateChild();
        $this->assertSame($expectedUnique, $this->invoke($child, 'isTemplateKeyUnique', $key));
    }

    public static function directoryProvider(): array
    {
        return [
            'selectable template' => ['responsive_classic', false],
            'selectable template, other case' => ['Responsive_Classic', false],
            'catalog template directory' => ['classic', false],
            'uninstalled plugin template' => ['uninstalled_theme', false],
            'uninstalled plugin template, other case' => ['UNINSTALLED_THEME', false],
            'new directory' => ['brand_new_child', true],
        ];
    }

    #[DataProvider('directoryProvider')]
    public function testTemplateDirectoryMustBeNewAnywhere(string $directory, bool $expectedUnique): void
    {
        $child = $this->newTemplateChild();
        $this->assertSame($expectedUnique, $this->invoke($child, 'isTemplateDirectoryUnique', $directory));
    }

    /**
     * Even with validation bypassed, creation must refuse an existing directory and the
     * failure cleanup must leave it alone.
     */
    public function testCreationNeverWritesIntoOrDeletesAnExistingPluginDirectory(): void
    {
        $child = $this->newTemplateChild();
        $this->setPrivate($child, 'templateKey', 'OrphanKey');
        $this->setPrivate($child, 'parentTemplateInfo', ['plugin_key' => 'Parent', 'plugin_version' => 'v1.0.0']);
        foreach (['templateKeyValid', 'templateNameValid', 'templateDirectoryValid', 'pluginNameValid'] as $flag) {
            $this->setPrivate($child, $flag, true);
        }

        $this->assertSame(TemplateChild::ERROR_DUPLICATE_SUBDIR, $child->createChildTemplate());

        $child->removeChildTemplatePlugin('OrphanKey');
        $this->assertFileExists($this->pluginsRoot . 'OrphanKey/SENTINEL.txt');
        $this->assertDirectoryDoesNotExist($this->pluginsRoot . 'OrphanKey/v1.0.0');
    }

    private function newTemplateChild(): TemplateChild
    {
        $child = (new ReflectionClass(TemplateChild::class))->newInstanceWithoutConstructor();
        $this->setPrivate($child, 'pluginsRoot', $this->pluginsRoot);
        $this->setPrivate($child, 'catalogTemplatesRoot', $this->catalogTemplatesRoot);
        $this->setPrivate($child, 'allPlugins', ['RegisteredPlugin' => []]);
        $this->setPrivate($child, 'templateInfo', ['responsive_classic' => []]);
        $this->setPrivate($child, 'fs', new FileSystem());
        return $child;
    }

    private function invoke(object $object, string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod($object, $method))->invoke($object, ...$args);
    }

    private function setPrivate(object $object, string $property, mixed $value): void
    {
        (new ReflectionProperty($object, $property))->setValue($object, $value);
    }
}
