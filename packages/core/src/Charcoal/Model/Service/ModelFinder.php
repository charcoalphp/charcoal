<?php

namespace Charcoal\Model\Service;

use Charcoal\Factory\FactoryInterface;
use Charcoal\Model\ModelInterface;
use Charcoal\Source\DatabaseSource;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Throwable;

/**
 * Finds the models of a project from its metadata files.
 *
 * Each JSON file in the metadata paths is named after an object type
 * (`charcoal/admin/user.json` is `charcoal/admin/user`). A type is a model
 * if the model factory can create it. Other files (interfaces, templates,
 * admin metadata) are skipped.
 *
 * A model with no metadata file of its own (it only inherits its parent's)
 * is not found.
 */
class ModelFinder
{
    /**
     * @var FactoryInterface
     */
    private $factory;

    /**
     * Absolute metadata folders.
     *
     * @var string[]
     */
    private $paths;

    /**
     * The project's vendor folder, if a base path was given.
     *
     * @var string|null
     */
    private $vendorPath;

    /**
     * The folders each type's metadata files are in, by type.
     *
     * @var array<string, string[]>|null
     */
    private $typePaths;

    /**
     * @var array<string, ModelInterface>|null
     */
    private $models;

    /**
     * @param array{factory: FactoryInterface, paths: string[], base_path?: string} $data Dependencies.
     *     Relative paths are resolved from `base_path`, as the metadata loader does.
     */
    public function __construct(array $data)
    {
        $this->factory = $data['factory'];

        $basePath = isset($data['base_path']) ? rtrim((string)$data['base_path'], '/\\') : '';

        $this->vendorPath = ($basePath !== '')
            ? $basePath . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR
            : null;

        $this->paths = [];
        foreach ($data['paths'] as $path) {
            $path = rtrim((string)$path, '/\\');
            if ($basePath !== '' && strpos($path, $basePath) !== 0) {
                $path = $basePath . DIRECTORY_SEPARATOR . ltrim($path, '/\\');
            }
            if (is_dir($path)) {
                $this->paths[] = $path;
            }
        }
    }

    /**
     * @return string[] The metadata folders that exist.
     */
    public function paths(): array
    {
        return $this->paths;
    }

    /**
     * List the object types that have a metadata file.
     *
     * @return string[] Sorted, without duplicates.
     */
    public function metadataTypes(): array
    {
        return array_keys($this->typePaths());
    }

    /**
     * Whether a type has a metadata file in the project itself (not under `vendor/`).
     *
     * Always TRUE when the finder has no base path.
     *
     * @param  string $type An object type.
     * @return boolean
     */
    public function isProjectType(string $type): bool
    {
        if ($this->vendorPath === null) {
            return true;
        }

        foreach (($this->typePaths()[$type] ?? []) as $path) {
            if (strpos($path . DIRECTORY_SEPARATOR, $this->vendorPath) !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string[]> The folders each type's metadata files are in, sorted by type.
     */
    private function typePaths(): array
    {
        if ($this->typePaths !== null) {
            return $this->typePaths;
        }

        $types = [];
        foreach ($this->paths as $path) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if (!$file->isFile() || strtolower($file->getExtension()) !== 'json') {
                    continue;
                }

                $relative = substr($file->getPathname(), (strlen($path) + 1));
                $type     = str_replace('\\', '/', substr($relative, 0, -5));

                $types[$type][] = $path;
            }
        }

        ksort($types);
        $this->typePaths = $types;

        return $types;
    }

    /**
     * Get every model found in the metadata, keyed by object type.
     *
     * @param  callable|null $progress Optional, called with each type the first time the models are read
     *     (for example to move a console loader).
     * @return array<string, ModelInterface> Sorted by type.
     */
    public function models(?callable $progress = null): array
    {
        if ($this->models === null) {
            $this->models = [];
            foreach ($this->metadataTypes() as $type) {
                if ($progress !== null) {
                    $progress($type);
                }

                $model = $this->createModel($type);
                if ($model !== null) {
                    $this->models[$type] = $model;
                }
            }
        }

        return $this->models;
    }

    /**
     * Get the models stored in a database table, keyed by object type.
     *
     * @param  callable|null $progress Optional, see {@see self::models()}.
     * @return array<string, ModelInterface> Sorted by type.
     */
    public function databaseModels(?callable $progress = null): array
    {
        return array_filter($this->models($progress), [ $this, 'hasDatabaseSource' ]);
    }

    /**
     * Create a model, found or not.
     *
     * @param  string $type An object type or class name.
     * @return ModelInterface|null NULL if the factory cannot create it.
     */
    public function createModel(string $type): ?ModelInterface
    {
        try {
            // Check the class first: the factory creates the object before it checks
            // the base class, and other classes (properties…) fail in their constructor.
            if (method_exists($this->factory, 'isResolvable')) {
                if (!$this->factory->isResolvable($type)) {
                    return null;
                }

                $class = $this->factory->resolve($type);
                if (!is_subclass_of($class, ModelInterface::class) || (new ReflectionClass($class))->isAbstract()) {
                    return null;
                }
            }

            $model = $this->factory->create($type);
        } catch (Throwable $e) {
            return null;
        }

        return ($model instanceof ModelInterface) ? $model : null;
    }

    /**
     * Whether a model is stored in a database table (its default source is a {@see DatabaseSource}).
     *
     * @param  ModelInterface $model The model to check.
     * @return boolean
     */
    public function hasDatabaseSource(ModelInterface $model): bool
    {
        return ($this->databaseSource($model) !== null);
    }

    /**
     * Get a model's database source.
     *
     * @param  ModelInterface $model The model.
     * @return DatabaseSource|null NULL if the model has no source, or one that is not a database table.
     */
    public function databaseSource(ModelInterface $model): ?DatabaseSource
    {
        if (!method_exists($model, 'source') || empty($model->metadata()->get('sources'))) {
            return null;
        }

        try {
            $source = $model->source();
            if (!$source instanceof DatabaseSource || !$source->hasTable()) {
                return null;
            }
        } catch (Throwable $e) {
            return null;
        }

        return $source;
    }
}
