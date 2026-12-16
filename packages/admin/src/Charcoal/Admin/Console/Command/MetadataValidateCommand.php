<?php

namespace Charcoal\Admin\Console\Command;

use Charcoal\Admin\AdminModule;
use Charcoal\App\Console\Command\AbstractCommand;
use Charcoal\App\Console\Helper\Loader;
use Charcoal\App\Console\Style\CharcoalStyle;
use Charcoal\Factory\FactoryInterface;
use Charcoal\Model\ModelInterface;
use Charcoal\Model\Service\MetadataConfig;
use Charcoal\Model\Service\ModelFinder;
use Pimple\Exception\FrozenServiceException;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Check the metadata files for errors.
 */
class MetadataValidateCommand extends AbstractCommand
{
    /**
     * Object types already checked, with whether the model factory can create them.
     *
     * @var array<string, boolean>
     */
    private $objTypes = [];

    /**
     * Whether the metadata paths include the admin folders (`metadata/admin/…`).
     *
     * @var boolean
     */
    private $adminPaths = false;

    /**
     * @return void
     */
    protected function configure()
    {
        $this
            ->setName('metadata:validate')
            ->setDescription('Check the metadata files for errors')
            ->addArgument('types', InputArgument::IS_ARRAY, 'Only check these object types')
            ->addOption('all', 'a', InputOption::VALUE_NONE, 'Also check the package types the project does not use')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Show the errors as JSON')
            ->setHelp(<<<'EOF'
The <info>%command.name%</info> command checks the metadata files for:

  - invalid JSON
  - properties with no type, or a type that does not exist
  - <comment>obj_type</comment> options that name a model that does not exist
  - admin lists, form groups and sidebars that name a property the model does not have
  - <comment>default_list</comment> and <comment>default_form</comment> that name a list or form that does not exist

The metadata is read as the admin reads it, with the admin folders
(<comment>metadata/admin/…</comment>) merged in.

Without a type, the command checks the project's own types (those with a file
outside <comment>vendor/</comment>) and the package types the project uses: those named in the
<comment>obj_type</comment> of a checked type, and the models whose table exists in the database.
Use <info>--all</info> to check every type, including those of installed packages that the
project does not use.

The exit code is 1 when there are errors, so the command can run in CI.
EOF
            );
    }

    /**
     * @param  CompletionInput       $input       The completion input.
     * @param  CompletionSuggestions $suggestions The suggestions.
     * @return void
     */
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('types')) {
            try {
                $suggestions->suggestValues($this->getModelFinder()->metadataTypes());
            } catch (Throwable $e) {
                // No suggestions if the project cannot be loaded.
            }
        }
    }

    /**
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return integer
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        CharcoalStyle::registerStyles($output);

        $this->adminPaths = $this->addAdminPaths();

        $finder = $this->getModelFinder();
        $known  = $this->knownTypes($finder);
        $types  = array_values(array_unique((array)$input->getArgument('types')));

        $unknown = array_diff($types, $known);
        if ($unknown) {
            $this->writeError($output, sprintf('Unknown metadata type "%s".', implode('", "', $unknown)));
            return 2;
        }

        $io     = $this->io($input, $output);
        $all    = (bool)$input->getOption('all');
        $result = $io->loader('Checking metadata', function (Loader $loader) use ($finder, $known, $types, $all) {
            if (empty($types)) {
                // The project's own types (models or not), and the package models it uses.
                $types = $all ? $known : array_values(array_intersect($known, array_unique(array_merge(
                    array_filter($known, [ $finder, 'isProjectType' ]),
                    array_keys($finder->projectModels([ $loader, 'tick' ]))
                ))));
            }

            $errors = [];
            foreach ($types as $type) {
                $loader->tick();
                $errors = array_merge($errors, $this->validateType($finder, $type));
            }

            return [ 'checked' => count($types), 'errors' => $errors ];
        });

        $checked = $result['checked'];
        $errors  = $result['errors'];
        $skipped = (empty($types) && !$input->getOption('all')) ? (count($known) - $checked) : 0;

        if ($input->getOption('json')) {
            $output->writeln((string)json_encode(
                [ 'types' => $checked, 'skipped' => $skipped, 'errors' => $errors ],
                (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
            ));
            return $errors ? self::FAILURE : self::SUCCESS;
        }

        $this->writeErrors($output, $errors);

        $summary = empty($errors)
            ? sprintf('<info>No errors</info> in %d metadata %s.', $checked, $this->plural($checked, 'type'))
            : sprintf(
                '<error>%d %s</error> in %d of %d metadata %s.',
                count($errors),
                $this->plural(count($errors), 'error'),
                count(array_unique(array_column($errors, 'type'))),
                $checked,
                $this->plural($checked, 'type')
            );
        if ($skipped > 0) {
            $summary .= sprintf(
                ' <muted>%d package %s not used by the project %s skipped (use --all).</muted>',
                $skipped,
                $this->plural($skipped, 'type'),
                ($skipped === 1 ? 'was' : 'were')
            );
        }
        $output->writeln($summary);

        return $errors ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Read the metadata as the admin does: add an admin folder (`metadata/admin/…`)
     * before each metadata path, as {@see \Charcoal\Admin\ServiceProvider\AdminServiceProvider} does.
     *
     * @return boolean Whether the admin folders are in the metadata paths.
     */
    private function addAdminPaths(): bool
    {
        $container = $this->getContainer();

        // The admin services are registered: the metadata paths already have the admin folders.
        if (isset($container['admin/config'])) {
            return true;
        }

        try {
            $adminDir = '/' . trim((string)AdminModule::getConsoleAdminConfig($container)->basePath(), '/');
        } catch (Throwable $e) {
            return false;
        }

        try {
            $container->extend('metadata/config', function (MetadataConfig $metaConfig) use ($adminDir) {
                $paths = [];
                foreach ($metaConfig->paths() as $path) {
                    array_push($paths, rtrim($path, '/') . $adminDir, $path);
                }
                $metaConfig->setPaths($paths);

                return $metaConfig;
            });
        } catch (FrozenServiceException $e) {
            // The metadata config is already in use (for example by an earlier run):
            // its paths can no longer change, so see whether they have the admin folders.
            foreach ($container['metadata/config']->paths() as $path) {
                if (substr(rtrim($path, '/'), -strlen($adminDir)) === $adminDir) {
                    return true;
                }
            }
            return false;
        }

        return true;
    }

    /**
     * The metadata types. With the admin folders in the metadata paths, the admin
     * metadata files are merged into their type, so `admin/…` is left out.
     *
     * @param  ModelFinder $finder The model finder.
     * @return string[]
     */
    private function knownTypes(ModelFinder $finder): array
    {
        $types = $finder->metadataTypes();
        if (!$this->adminPaths) {
            return $types;
        }

        return array_values(array_filter($types, function ($type) {
            return (strpos($type, 'admin/') !== 0);
        }));
    }

    /**
     * @param  ModelFinder $finder The model finder.
     * @param  string      $type   A metadata type.
     * @return array<int, array{type: string, path: string, message: string}>
     */
    private function validateType(ModelFinder $finder, string $type): array
    {
        $errors = [];
        foreach ($finder->paths() as $dir) {
            $file = $dir . DIRECTORY_SEPARATOR . $type . '.json';
            if (!is_file($file)) {
                continue;
            }

            $message = $this->jsonError($file);
            if ($message !== null) {
                $errors[] = $this->error($type, $this->relativePath($file), $message);
            }
        }

        // The model cannot be loaded with invalid JSON, and admin metadata (`admin/…`) are not models.
        if ($errors || strpos($type, 'admin/') === 0) {
            return $errors;
        }

        $model = $finder->createModel($type);
        if ($model === null) {
            return $errors;
        }

        try {
            return array_merge(
                $this->validateProperties($model, $type),
                $this->validateAdmin($model, $type)
            );
        } catch (Throwable $e) {
            return [ $this->error($type, '', $e->getMessage()) ];
        }
    }

    /**
     * @param  string $file A JSON file.
     * @return string|null The error, or NULL if the file is valid.
     */
    private function jsonError(string $file): ?string
    {
        $data = json_decode((string)file_get_contents($file), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return sprintf('Invalid JSON: %s', json_last_error_msg());
        }

        if (!is_array($data)) {
            return 'Invalid JSON: the file must contain an object';
        }

        return null;
    }

    /**
     * @param  ModelInterface $model The model.
     * @param  string         $type  The object type.
     * @return array<int, array{type: string, path: string, message: string}>
     */
    private function validateProperties(ModelInterface $model, string $type): array
    {
        /** @var FactoryInterface $propertyFactory */
        $propertyFactory = $this->getContainer()['property/factory'];

        $errors = [];
        foreach ($model->metadata()->properties() as $ident => $property) {
            $path = 'properties.' . $this->snake((string)$ident);
            if (!is_array($property)) {
                continue;
            }

            $propertyType = ($property['type'] ?? null);
            if (!is_string($propertyType) || $propertyType === '') {
                $errors[] = $this->error($type, $path, 'The property has no type');
            } elseif (!$propertyFactory->isResolvable($propertyType)) {
                $errors[] = $this->error($type, $path, sprintf('Unknown property type "%s"', $propertyType));
            }

            $objType = $this->objType($model, (string)$ident, $property);
            if ($objType !== '' && !$this->isModel($objType)) {
                $errors[] = $this->error($type, $path . '.obj_type', sprintf('Unknown model "%s"', $objType));
            }
        }

        return $errors;
    }

    /**
     * The object type of a property, as the property object has it: a model can replace
     * the `obj_type` of its metadata (for example with its own type, for its parent).
     *
     * @param  ModelInterface       $model    The model.
     * @param  string               $ident    The property name.
     * @param  array<string, mixed> $metadata The property metadata.
     * @return string Empty if the property has none.
     */
    private function objType(ModelInterface $model, string $ident, array $metadata): string
    {
        $objType = ($metadata['obj_type'] ?? null);
        try {
            $property = $model->property($ident);
            if (method_exists($property, 'getObjType')) {
                $objType = $property->getObjType();
            }
        } catch (Throwable $e) {
            // Use the metadata value.
        }

        return is_string($objType) ? $objType : '';
    }

    /**
     * @param  ModelInterface $model The model.
     * @param  string         $type  The object type.
     * @return array<int, array{type: string, path: string, message: string}>
     */
    private function validateAdmin(ModelInterface $model, string $type): array
    {
        $admin = $model->metadata()->get('admin');
        if (!is_array($admin)) {
            return [];
        }

        $errors = [];
        $check  = function ($properties, string $path) use ($model, $type, &$errors) {
            foreach ($this->propertyIdents($properties) as $ident) {
                if (!$model->hasProperty($ident)) {
                    $errors[] = $this->error($type, $path, sprintf('Unknown property "%s"', $ident));
                }
            }
        };

        $lists = $this->arrayValue($admin, 'lists');
        foreach ($lists as $name => $list) {
            $check(($list['properties'] ?? null), sprintf('admin.lists.%s.properties', $name));
        }

        $formGroups = $this->arrayValue($admin, 'form_groups');
        foreach ($formGroups as $name => $group) {
            $check(($group['properties'] ?? null), sprintf('admin.form_groups.%s.properties', $name));
        }

        $forms = $this->arrayValue($admin, 'forms');
        foreach ($forms as $name => $form) {
            foreach ($this->arrayValue($form, 'groups') as $groupName => $group) {
                $path = sprintf('admin.forms.%s.groups.%s', $name, $groupName);
                if (is_string($group)) {
                    if (!isset($formGroups[$group])) {
                        $errors[] = $this->error($type, $path, sprintf(
                            'Unknown form group "%s" (not in admin.form_groups)',
                            $group
                        ));
                    }
                    continue;
                }
                $check(($group['properties'] ?? null), $path . '.properties');
            }

            foreach ($this->arrayValue($form, 'sidebars') as $sidebarName => $sidebar) {
                $check(
                    ($sidebar['properties'] ?? null),
                    sprintf('admin.forms.%s.sidebars.%s.properties', $name, $sidebarName)
                );
            }
        }

        foreach ([ 'default_list' => $lists, 'default_form' => $forms ] as $key => $defined) {
            $value = ($admin[$key] ?? null);
            if (is_string($value) && $value !== '' && !isset($defined[$value])) {
                $errors[] = $this->error($type, 'admin.' . $key, sprintf(
                    'Unknown %s "%s"',
                    ($key === 'default_list' ? 'list' : 'form'),
                    $value
                ));
            }
        }

        return $errors;
    }

    /**
     * @param  mixed  $data An array, or anything else.
     * @param  string $key  The key.
     * @return array The value at the key, or an empty array if it is not an array.
     */
    private function arrayValue($data, string $key): array
    {
        return (is_array($data) && isset($data[$key]) && is_array($data[$key])) ? $data[$key] : [];
    }

    /**
     * Get the property names of a `properties` option: a list of names, or a map keyed by name.
     *
     * @param  mixed $properties The option.
     * @return string[]
     */
    private function propertyIdents($properties): array
    {
        if (!is_array($properties)) {
            return [];
        }

        $idents = (array_keys($properties) === range(0, (count($properties) - 1)))
            ? $properties
            : array_keys($properties);

        return array_values(array_filter($idents, function ($ident) {
            return (is_string($ident) && $ident !== '');
        }));
    }

    /**
     * @param  string $objType An object type or class name.
     * @return boolean
     */
    private function isModel(string $objType): bool
    {
        if (!isset($this->objTypes[$objType])) {
            $this->objTypes[$objType] = ($this->getModelFinder()->createModel($objType) !== null);
        }

        return $this->objTypes[$objType];
    }

    /**
     * @param  OutputInterface                                              $output The console output.
     * @param  array<int, array{type: string, path: string, message: string}> $errors The errors.
     * @return void
     */
    private function writeErrors(OutputInterface $output, array $errors): void
    {
        $current = null;
        foreach ($errors as $error) {
            if ($error['type'] !== $current) {
                if ($current !== null) {
                    $output->writeln('');
                }
                $current = $error['type'];
                $output->writeln(sprintf('<flame>%s</>', $current));
            }

            $output->writeln(($error['path'] === '')
                ? sprintf('  %s', $error['message'])
                : sprintf('  <comment>%s</comment>  %s', $error['path'], $error['message']));
        }

        if ($errors) {
            $output->writeln('');
        }
    }

    /**
     * @param  string $type    The object type.
     * @param  string $path    The file, or the key in the merged metadata.
     * @param  string $message The error.
     * @return array{type: string, path: string, message: string}
     */
    private function error(string $type, string $path, string $message): array
    {
        return [ 'type' => $type, 'path' => $path, 'message' => $message ];
    }

    /**
     * @param  string $file An absolute path.
     * @return string The path relative to the base path, when it is inside it.
     */
    private function relativePath(string $file): string
    {
        $basePath = rtrim($this->getBasePath(), '/\\') . DIRECTORY_SEPARATOR;
        $realBase = realpath($basePath);
        $path     = (string)(realpath($file) ?: $file);

        foreach (array_filter([ $basePath, ($realBase ? $realBase . DIRECTORY_SEPARATOR : null) ]) as $base) {
            if (strpos($path, $base) === 0) {
                return substr($path, strlen($base));
            }
        }

        return $path;
    }

    /**
     * @param  string $ident A property name, possibly in camelCase.
     * @return string The name in snake_case, as in the metadata files.
     */
    private function snake(string $ident): string
    {
        return strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', $ident));
    }

    /**
     * @param  integer $count The count.
     * @param  string  $word  The singular word.
     * @return string
     */
    private function plural(int $count, string $word): string
    {
        return ($count === 1) ? $word : $word . 's';
    }

    /**
     * @return ModelFinder
     */
    private function getModelFinder(): ModelFinder
    {
        return $this->getContainer()['model/finder'];
    }
}
