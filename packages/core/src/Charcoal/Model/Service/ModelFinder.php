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
     * The model factory, or a callable that returns it.
     *
     * The factory is only needed to create models. Listing types reads the metadata
     * files only, so it works when the factory's services (database…) are not available,
     * for example for shell completion outside the project's container.
     *
     * @var FactoryInterface|callable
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
     * @param array{factory: FactoryInterface|callable(): FactoryInterface, paths: string[], base_path?: string} $data
     *     Dependencies. The factory can be given as a callable, called when a model is first needed.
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
     * Get the models the project uses, keyed by object type: its own models (with a metadata
     * file outside `vendor/`), the package models whose table exists in the database (unless
     * another model uses the same table), and the models named in the `obj_type` of those
     * (followed down the chain).
     *
     * Without a base path, every model is a project model.
     *
     * @param  callable|null $progress Optional, see {@see self::models()}. Also called once per
     *     package model whose table is checked.
     * @return array<string, ModelInterface> Sorted by type.
     */
    public function projectModels(?callable $progress = null): array
    {
        $models = $this->models($progress);

        // A table shared by several models (for example all attachments) does not say which one is used.
        $tables = [];
        foreach ($models as $type => $model) {
            $source = $this->databaseSource($model);
            if ($source !== null) {
                $tables[$type] = $source->table();
            }
        }
        $tableCounts = array_count_values($tables);

        $queue    = [];
        $database = true;
        foreach ($models as $type => $model) {
            if ($this->isProjectType($type)) {
                $queue[] = $type;
                continue;
            }

            if (!$database || !isset($tables[$type]) || $tableCounts[$tables[$type]] > 1) {
                continue;
            }

            $source = $this->databaseSource($model);
            if ($source === null) {
                continue;
            }

            if ($progress !== null) {
                $progress($type);
            }

            try {
                if ($source->tableExists()) {
                    $queue[] = $type;
                }
            } catch (Throwable $e) {
                // The database cannot be reached: skip the other tables.
                $database = false;
            }
        }

        $used = [];
        while ($queue) {
            $type = array_shift($queue);
            if (isset($used[$type])) {
                continue;
            }

            $used[$type] = $models[$type];
            foreach ($this->referencedTypes($models[$type]) as $ref) {
                if (isset($models[$ref])) {
                    $queue[] = $ref;
                }
            }
        }

        ksort($used);

        return $used;
    }

    /**
     * Get the object types a model's properties name in their `obj_type`.
     *
     * The type is read from the property object, since a model can replace the
     * value of its metadata (for example with its own type, for its parent).
     *
     * @param  ModelInterface $model The model.
     * @return string[] Without duplicates.
     */
    public function referencedTypes(ModelInterface $model): array
    {
        $types = [];
        try {
            $properties = $model->metadata()->properties();
        } catch (Throwable $e) {
            return [];
        }

        foreach ($properties as $ident => $metadata) {
            $objType = (is_array($metadata) ? ($metadata['obj_type'] ?? null) : null);
            try {
                $property = $model->property((string)$ident);
                if (method_exists($property, 'getObjType')) {
                    $objType = $property->getObjType();
                }
            } catch (Throwable $e) {
                // Use the metadata value.
            }

            if (is_string($objType) && $objType !== '') {
                $types[$objType] = true;
            }
        }

        return array_keys($types);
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
            $factory = $this->getFactory();

            if (method_exists($factory, 'isResolvable')) {
                if (!$factory->isResolvable($type)) {
                    return null;
                }

                $class = $factory->resolve($type);
                if (!is_subclass_of($class, ModelInterface::class) || (new ReflectionClass($class))->isAbstract()) {
                    return null;
                }
            }

            $model = $factory->create($type);
        } catch (Throwable $e) {
            return null;
        }

        return ($model instanceof ModelInterface) ? $model : null;
    }

    /**
     * @return FactoryInterface
     */
    private function getFactory(): FactoryInterface
    {
        if (!$this->factory instanceof FactoryInterface) {
            $this->factory = ($this->factory)();
        }

        return $this->factory;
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
