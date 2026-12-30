<?php

declare(strict_types=1);
/**
 * @copyright Copyright 2003-2025 Zen Cart Development Team
 * @license http://www.zen-cart.com/license/2_0.txt GNU Public License V2.0
 * @version $Id: DrByte 2025 Sep 18 Modified in v2.2.0 $
 */

namespace Zencart\Templates;

use Zencart\FileSystem\FileSystem;
use Zencart\PluginManager\PluginManager;
use Zencart\PluginSupport\PluginStatus;

if (!defined('IS_ADMIN_FLAG') || IS_ADMIN_FLAG !== true) {
    die('Illegal Access');
}

/**
 * A class that provides helper methods to the admin's "Template Select" tool, aiding
 * in the creation of child-templates.
 *
 * @since ZC v3.0.0
 */
class TemplateChild
{
    public const int ERROR_NONE = 0;
    public const int ERROR_EMPTY = 1;
    public const int ERROR_INVALID_SUBDIR = 2;
    public const int ERROR_DUPLICATE_SUBDIR = 3;
    public const int ERROR_NO_PARENT = 4;
    public const int ERROR_CHILD_VALUES_INVALID = 5;
    public const int ERROR_VALUE_TOO_LONG = 6;
    public const int ERROR_CREATING_DIRS = 7;
    public const int ERROR_NO_TEMPLATE_INFO = 8;
    public const int ERROR_CREATING_SCREENSHOT = 9;
    public const int ERROR_CREATING_TEMPLATE_SETTINGS = 10;
    public const int ERROR_CREATING_MANIFEST = 11;
    public const int ERROR_UNEXPECTED = 12;

    private string $parentTemplateDirectory;

    /**
     * Roots that the child's key and directory must not collide with; properties
     * (rather than inline constants) so that unit tests can point them at fixtures.
     */
    private string $pluginsRoot;
    private string $catalogTemplatesRoot;

    /**
     * Set once createChildTemplate() creates zc_plugins/<key>, so a failed creation
     * removes only what this run created.
     */
    private bool $createdPluginDirectory = false;

    private string $templateName = '';
    private bool $templateNameValid = false;

    private string $templateKey = '';
    private bool $templateKeyValid = false;
    private int $templateKeyMaxLength;

    private string $templateDirectory = '';
    private bool $templateDirectoryValid = false;
    private int $templateDirectoryMaxLength;

    private string $pluginName = '';
    private bool $pluginNameValid = false;
    private int $pluginNameMaxLength;

    private TemplateSelect $templateSelect;
    private ?array $parentTemplateInfo;
    private array $allPlugins;
    private array $templateInfo;
    private FileSystem $fs;

    public function __construct(PluginManager $pluginManager, string $parent_template_directory)
    {
        $this->parentTemplateDirectory = $parent_template_directory;

        $this->templateSelect = new TemplateSelect();
        $this->templateInfo = $this->templateSelect->getSelectableTemplates();
        $this->parentTemplateInfo = $this->templateInfo[$parent_template_directory] ?? null;

        $this->allPlugins = $pluginManager->getAllPlugins();

        $this->fs = new FileSystem();

        $this->pluginsRoot = DIR_FS_CATALOG . 'zc_plugins/';
        $this->catalogTemplatesRoot = DIR_FS_CATALOG_TEMPLATES;

        $this->templateKeyMaxLength = $pluginManager->getPluginKeyMaxLength();
        $this->pluginNameMaxLength = $pluginManager->getPluginNameMaxLength();
        $this->templateDirectoryMaxLength = zen_field_length(TABLE_TEMPLATE_SELECT, 'template_dir');
    }

    /**
     * Determine whether the current parent-template is capable of supporting
     * children. The template must be a first-generation encapsulated "template package",
     * i.e. its 'base' template is 'template_default'.
     *
     * @since ZC v3.0.0
     */
    public function canCreate(): bool
    {
        if ($this->parentTemplateInfo === null) {
            return false;
        }
        return $this->parentTemplateInfo['is_plugin_template'] === true && $this->parentTemplateInfo['base_template'] === 'template_default';
    }

    /**
     * @since ZC v3.0.0
     */
    public function setChildInfo(string $template_name, string $template_key, string $plugin_name, string $template_directory): void
    {
        // The names are written into PHP files and shown as plain text; tags are removed, as the form's help text says.
        $this->templateName = trim(strip_tags($template_name));
        $this->templateNameValid = false;
        $this->templateKey = trim($template_key);
        $this->templateKeyValid = false;
        $this->pluginName = trim(strip_tags($plugin_name));
        $this->pluginNameValid = false;
        $this->templateDirectory = trim($template_directory);
        $this->templateDirectoryValid = false;
    }

    /**
     * @since ZC v3.0.0
     */
    public function getChildInfo(): array
    {
        return [
            'template_name' => $this->templateName,
            'template_key' => $this->templateKey,
            'plugin_name' => $this->pluginName,
            'template_directory' => $this->templateDirectory,
        ];
    }

    /**
     * The key becomes the zc_plugins/<key> directory, so it must not match a registered
     * plugin or any existing directory there, compared without regard to case:
     * case-insensitive filesystems (macOS, Windows) would otherwise write into that
     * directory, and unregistered directories never appear in plugin_control.
     *
     * @since ZC v3.0.0
     */
    protected function isTemplateKeyUnique(string $template_key): bool
    {
        $existing = array_merge(
            array_map('strval', array_keys($this->allPlugins)),
            $this->getDirectoryNames($this->pluginsRoot)
        );
        return !$this->containsCaseInsensitive($existing, $template_key);
    }

    /**
     * Template directories in use: the selectable templates, the catalog's own
     * includes/templates directories, and every template directory in any
     * zc_plugins version, installed or not.
     *
     * @since ZC v3.0.0
     */
    protected function getExistingTemplateDirectories(): array
    {
        $existing = array_map('strval', array_keys($this->templateInfo));
        $existing = array_merge($existing, $this->getDirectoryNames($this->catalogTemplatesRoot));
        $plugin_template_dirs = glob($this->pluginsRoot . '*/*/catalog/includes/templates/*', GLOB_ONLYDIR);
        foreach ($plugin_template_dirs ?: [] as $plugin_template_dir) {
            $existing[] = basename($plugin_template_dir);
        }
        return $existing;
    }

    /**
     * @since ZC v3.0.0
     */
    private function getDirectoryNames(string $root): array
    {
        $names = [];
        $entries = is_dir($root) ? scandir($root) : false;
        foreach ($entries ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_dir($root . '/' . $entry)) {
                $names[] = $entry;
            }
        }
        return $names;
    }

    /**
     * @since ZC v3.0.0
     */
    private function containsCaseInsensitive(array $haystack, string $needle): bool
    {
        foreach ($haystack as $value) {
            if (strcasecmp($value, $needle) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * @since ZC v3.0.0
     */
    public function getTemplateKeyMaxLength(): int
    {
        return $this->templateKeyMaxLength;
    }

    /**
     * @since ZC v3.0.0
     */
    protected function isTemplateDirectoryUnique(string $template_directory): bool
    {
        return !$this->containsCaseInsensitive($this->getExistingTemplateDirectories(), $template_directory);
    }

    /**
     * @since ZC v3.0.0
     */
    public function getTemplateDirectoryMaxLength(): int
    {
        return $this->templateDirectoryMaxLength;
    }

    /**
     * @since ZC v3.0.0
     */
    public function getPluginNameMaxLength(): int
    {
        return $this->pluginNameMaxLength;
    }

    /**
     * @since ZC v3.0.0
     */
    public function validateTemplateKey(): int
    {
        $rc = $this->checkForEmpty($this->templateKey);
        if ($rc !== self::ERROR_NONE) {
            return $rc;
        }
        
        $rc = $this->validateSubDirectoryName($this->templateKey);
        if ($rc !== self::ERROR_NONE) {
            return $rc;
        }

        if ($this->isTemplateKeyUnique($this->templateKey) === false) {
            return self::ERROR_DUPLICATE_SUBDIR;
        }

        if (mb_strlen($this->templateKey) > $this->templateKeyMaxLength) {
            return self::ERROR_VALUE_TOO_LONG;
        }

        $this->templateKeyValid = true;
        return self::ERROR_NONE;
    }

    /**
     * @since ZC v3.0.0
     */
    public function validateTemplateName(): int
    {
        $rc = $this->checkForEmpty($this->templateName);
        if ($rc !== self::ERROR_NONE) {
            return $rc;
        }
        $this->templateNameValid = true;
        return self::ERROR_NONE;
    }

    /**
     * @since ZC v3.0.0
     */
    public function validateTemplateDirectory(): int
    {
        $rc = $this->checkForEmpty($this->templateDirectory);
        if ($rc !== self::ERROR_NONE) {
            return $rc;
        }

        $rc = $this->validateSubDirectoryName($this->templateDirectory);
        if ($rc !== self::ERROR_NONE) {
            return $rc;
        }

        if ($this->isTemplateDirectoryUnique($this->templateDirectory) === false) {
            return self::ERROR_DUPLICATE_SUBDIR;
        }

        if (mb_strlen($this->templateDirectory) > $this->templateDirectoryMaxLength) {
            return self::ERROR_VALUE_TOO_LONG;
        }

        $this->templateDirectoryValid = true;
        return self::ERROR_NONE;
    }

    /**
     * @since ZC v3.0.0
     */
    public function validatePluginName(): int
    {
        $rc = $this->checkForEmpty($this->pluginName);
        if ($rc !== self::ERROR_NONE) {
            return $rc;
        }

        if (mb_strlen($this->pluginName) > $this->pluginNameMaxLength) {
            return self::ERROR_VALUE_TOO_LONG;
        }

        $this->pluginNameValid = true;
        return self::ERROR_NONE;
    }

    /**
     * @since ZC v3.0.0
     */
    protected function checkForEmpty(string $value): int
    {
        return $value === '' ? self::ERROR_EMPTY : self::ERROR_NONE;
    }

    /**
     * @since ZC v3.0.0
     */
    protected function validateSubDirectoryName(string $value): int
    {
        return !$this->fs->validateSubDirectoryName($value) ? self::ERROR_INVALID_SUBDIR : self::ERROR_NONE;
    }

    /**
     * @since ZC v3.0.0
     */
    public function createChildTemplate(): int
    {
        /**
         * Note: The return of either of these errorcodes implies a sequencing error by the
         * instantiating script.
         */
        if ($this->parentTemplateInfo === null) {
            return self::ERROR_NO_PARENT;
        }
        if ($this->templateKeyValid === false || $this->templateNameValid === false || $this->templateDirectoryValid === false || $this->pluginNameValid === false) {
            return self::ERROR_CHILD_VALUES_INVALID;
        }

        /**
         * Never write into a zc_plugins directory this run didn't create; validateTemplateKey()
         * already checks this, so reaching here means the directory appeared since.
         */
        if (file_exists($this->pluginsRoot . $this->templateKey)) {
            return self::ERROR_DUPLICATE_SUBDIR;
        }
        $this->createdPluginDirectory = true;

        /**
         * A thrown error part-way through would otherwise leave a partial plugin
         * directory behind; report it like any other failure so the caller cleans up.
         */
        try {
            return $this->createChildTemplateFiles();
        } catch (\Throwable $e) {
            trigger_error('Child template creation failed: ' . $e->getMessage(), E_USER_WARNING);
            return self::ERROR_UNEXPECTED;
        }
    }

    /**
     * @since ZC v3.0.0
     */
    private function createChildTemplateFiles(): int
    {
        /**
         * Create the child template's directory structure, copying empty subdirectories
         * that mimic the structure of its parent.
         */
        $parent_template_root = $this->pluginsRoot . $this->parentTemplateInfo['plugin_key'] . '/' . $this->parentTemplateInfo['plugin_version'] . '/catalog/includes';
        $child_template_root = $this->pluginsRoot . $this->templateKey . '/v1.0.0/catalog/includes';
        if ($this->createChildTemplateDirectories($parent_template_root, $child_template_root) === false) {
            return self::ERROR_CREATING_DIRS;
        }

        /**
         * Create the (modified) template_info.php file for the child template; the method sets
         * the parent template's screenshot file's name.
         */
        $template_screenshot = '';  //- Note updated by the following method, if successful.
        if ($this->createChildTemplateInfo($child_template_root, $template_screenshot) === false) {
            return self::ERROR_NO_TEMPLATE_INFO;
        }

        /**
         * If the parent template has a screenshot image, the child template uses a copy of that image.
         */
        if ($template_screenshot !== '') {
            $parent_template_screenshot = $parent_template_root . '/templates/' . $this->parentTemplateDirectory . '/images/' . $template_screenshot;
            if (is_file($parent_template_screenshot)) {
                $child_template_screenshot = $child_template_root . '/templates/' . $this->templateDirectory . '/images/' . $template_screenshot;
                if (copy($parent_template_screenshot, $child_template_screenshot) === false) {
                    return self::ERROR_CREATING_SCREENSHOT;
                }
            }
        }

        /**
         * If the parent template has a template_settings.php file, the child template uses a copy.
         */
        if ($this->parentTemplateInfo['has_template_settings'] === true) {
            $parent_template_settings_path = $this->parentTemplateInfo['template_settings_path'];
            $child_template_settings_path = $child_template_root . '/templates/' . $this->templateDirectory . '/template_settings.php';
            if (copy($parent_template_settings_path, $child_template_settings_path) === false) {
                return self::ERROR_CREATING_TEMPLATE_SETTINGS;
            }
        }

        /**
         * Create the child-template's manifest.php file, using a combination of the child-specific
         * and parent's information.
         */
        if ($this->createChildManifest() === false) {
            return self::ERROR_CREATING_MANIFEST;
        }

        return self::ERROR_NONE;
    }

    /**
     * @since ZC v3.0.0
     */
    protected function createChildTemplateDirectories(string $parent_template_root, string $child_template_root): bool
    {
        if (!is_dir($child_template_root) && !mkdir($child_template_root, 0755, recursive: true)) {
            return false;
        }

        $parent_template_subdir = '/' . $this->parentTemplateDirectory . '/';
        $child_template_subdir = '/' . $this->templateDirectory . '/';
        $parent_subdirs = $this->fs->getSubdirectoriesRecursive($parent_template_root, returnRelativeDir: true);
        foreach ($parent_subdirs as $next_subdir) {
            $next_subdir .= '/';    //- Note that returned subdirectories don't end with the directory separator!
            if (!str_contains($next_subdir, $parent_template_subdir)) {
                continue;
            }
            if (!$this->fs->createDirectoryRecursive($child_template_root, str_replace($parent_template_subdir, $child_template_subdir, $next_subdir))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Creates a child-template's template_info.php using the parent's as the basis.
     *
     * Note that the parent's file's definition of the $template_name and
     * $template_description variables must have the variable name
     * followed by at least one space (e.g. $template_name = 'My template name');
     * the field is not included in the child template's version otherwise.
     *
     * @since ZC v3.0.0
     */
    protected function createChildTemplateInfo(string $child_template_root, string &$template_screenshot): bool
    {
        $parent_template_info_vars = $this->getParentTemplateInfo();
        if ($parent_template_info_vars === false) {
            return false;
        }

        $parent_template_info = file($parent_template_info_vars['parent_template_info_path']);
        if ($parent_template_info === false) {
            return false;
        }

        $template_screenshot = $parent_template_info_vars['template_screenshot'] ?? '';

        $parent_template_name = $parent_template_info_vars['template_name'] ?? '';
        $child_template_info = '';
        foreach ($parent_template_info as $next_record) {
            if (str_contains($next_record, '$template_name ')) {
                $next_record = "\$template_name = '" . $this->sanitizeSingleQuotes($this->templateName) . "';\n";
            } elseif (str_contains($next_record, '$template_description ')) {
                $parent_description = $parent_template_info_vars['template_description'] ?? '';
                $child_description = ' ' . sprintf(TEXT_INFO_CHILD_CREATED, $parent_template_name, $this->parentTemplateDirectory, date(PHP_DATE_TIME_FORMAT));
                $next_record = "\$template_description = '" . $this->sanitizeSingleQuotes($parent_description . $child_description) . "';\n";
            }
            $child_template_info .= $next_record;
        }

        return (bool)file_put_contents($child_template_root . '/templates/' . $this->templateDirectory . '/template_info.php' , $child_template_info);
    }

    /**
     * @since ZC v3.0.0
     */
    protected function createChildManifest(): bool
    {
        $child_manifest = $this->buildChildManifest(date(PHP_DATE_TIME_FORMAT));

        $child_manifest_contents = "<?php\nreturn [\n";
        $error = false;
        $child_manifest_contents .= $this->arrayToPhp('', $child_manifest, 4, $error);
        if ($error === true) {
            return false;
        }
        $child_manifest_contents .= "];\n\n";

        $child_manifest_file = $this->pluginsRoot . $this->templateKey . '/v1.0.0/manifest.php';
        return (bool)file_put_contents($child_manifest_file , $child_manifest_contents);
    }

    /**
     * The parent's manifest with the child's values substituted. The parent's
     * plugin-directory identity (pluginId, changelog, github_repo) is cleared: the child
     * is not that plugin, and keeping its pluginId would have the Plugin Manager offer
     * the parent's releases as updates for the child.
     *
     * @since ZC v3.0.0
     */
    protected function buildChildManifest(string $created_date): array
    {
        $child_manifest = $this->parentTemplateInfo['manifest'];
        $child_manifest['pluginVersion'] = 'v1.0.0';
        $parent_plugin_name = $child_manifest['pluginName'];
        $child_manifest['pluginName'] = $this->pluginName;
        $child_manifest['pluginDescription'] ??= '';
        $child_manifest['pluginDescription'] .= ' ' . sprintf(TEXT_INFO_CHILD_CREATED, $parent_plugin_name, $this->parentTemplateDirectory, $created_date);
        $child_manifest['pluginId'] = null;
        $child_manifest['changelog'] = '';
        $child_manifest['github_repo'] = '';
        $child_manifest['template']['key'] = $this->templateDirectory;
        $child_manifest['template']['baseTemplate'] = $this->parentTemplateDirectory;

        return $child_manifest;
    }

    /**
     * @since ZC v3.0.0
     */
    protected function arrayToPhp(string $contents, array $array_element, int $indent_level, bool &$error): string
    {
        foreach ($array_element as $key => $value) {
            // List entries (e.g. 'zcVersions' => ['v3.0.0']) have integer keys, emitted bare.
            $php_key = is_int($key) ? (string)$key : "'" . $this->sanitizeSingleQuotes($key) . "'";
            $contents .= str_repeat(' ', $indent_level) . $php_key . ' => ';
            switch (gettype($value)) {
                case 'string':
                    $contents .= "'" . $this->sanitizeSingleQuotes($value) . "',\n";
                    break;
                case 'integer':
                    $contents .= "$value,\n";
                    break;
                case 'NULL':
                    $contents .= "null,\n";
                    break;
                case 'boolean':
                    $contents .= ($value === false ? 'false' : 'true') . ",\n";
                    break;
                case 'array':
                    $contents .= "[\n";
                    $indent_level += 4;
                    $contents = $this->arrayToPhp($contents, $value, $indent_level, $error);
                    $indent_level -= 4;
                    $contents .= str_repeat(' ', $indent_level) . "],\n";
                    break;
                default:
                    $error = true;
                    trigger_error("Unknown value type (" . gettype($value) . ") for manifest key ($key); the child template cannot be created.", E_USER_WARNING);
                    return '';
            }
        }
        return $contents;
    }

    /**
     * @since ZC v3.0.0
     */
    private function sanitizeSingleQuotes(string $string): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $string);
    }

    /**
     * Retrieves the variables defined in the parent template's template_info.php file.
     *
     * @since ZC v3.0.0
     */
    private function getParentTemplateInfo(): false|array
    {
        $parent_template_info_path = $this->parentTemplateInfo['template_info_path'];
        if (!is_file($parent_template_info_path)) {
            return false;
        }

        require $parent_template_info_path;
        return get_defined_vars();
    }

    /**
     * Removes a partially-created child plugin, but only a directory this run created.
     *
     * @since ZC v3.0.0
     */
    public function removeChildTemplatePlugin(string $template_key): void
    {
        if ($this->createdPluginDirectory === false || $this->templateKey === '' || $template_key !== $this->templateKey) {
            return;
        }
        $this->fs->deleteDirectory($this->pluginsRoot . $this->templateKey);
    }
}
