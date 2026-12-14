<?php

namespace Charcoal\Admin\Console\Command;

use Charcoal\Admin\Config as AdminConfig;
use Charcoal\App\Console\Command\AbstractCommand;
use Charcoal\App\Console\Helper\ChoicePrompt;
use Charcoal\Model\Service\ModelFinder;
use Charcoal\Translator\LocalesConfig;
use stdClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Generate a model: its PHP class, metadata and admin metadata.
 *
 * Same files as conductor's `models:create` and `attachments:create`,
 * from the stubs in `stubs/make-model/`.
 */
class MakeModelCommand extends AbstractCommand
{
    private const DEFAULT_NAMESPACE            = 'App\\Object';
    private const DEFAULT_ATTACHMENT_NAMESPACE = 'App\\Model\\Attachment';

    private const ATTACHMENT_CLASS     = 'Charcoal\\Attachment\\Object\\Attachment';
    private const ATTACHMENT_INTERFACE = 'Charcoal\\Attachment\\Interfaces\\AttachmentAwareInterface';
    private const ATTACHMENT_TRAIT     = 'Charcoal\\Attachment\\Traits\\AttachmentAwareTrait';

    /**
     * A class name in StudlyCase, as conductor accepts it.
     */
    private const NAME_PATTERN = '/^[A-Z][a-z][A-Za-z0-9]*$/';

    private const NAMESPACE_PATTERN = '/^[A-Z][A-Za-z0-9]*(\\\\[A-Z][A-Za-z0-9]*)*$/';

    /**
     * The model labels built from the singular and plural names, by language.
     * Languages that are not listed use the English ones.
     */
    private const LABEL_TEMPLATES = [
        'en' => [
            'create_item' => 'Create {singular}',
            'new_item'    => 'New {singular}',
            'edit_item'   => 'Edit {singular}',
            'view_item'   => 'View {singular}',
            'all_items'   => 'All {plural}',
            'menu_items'  => '{plural}',
        ],
        'fr' => [
            'create_item' => 'Créer : {singular}',
            'new_item'    => 'Nouveau : {singular}',
            'edit_item'   => 'Modifier : {singular}',
            'view_item'   => 'Voir : {singular}',
            'all_items'   => 'Tous : {plural}',
            'menu_items'  => '{plural}',
        ],
    ];

    /**
     * The labels given in {@see self::interact()}, by language.
     *
     * @var array<string, array<string, string>>|null
     */
    private $labels;

    /**
     * @var string[]|null
     */
    private $projectNamespaces;

    /**
     * @return void
     */
    protected function configure()
    {
        $this
            ->setName('make:model')
            ->setDescription('Create a model: its PHP class, metadata and admin metadata')
            ->addArgument('name', InputArgument::OPTIONAL, 'The class name, in StudlyCase (for example "NewsArticle")')
            ->addOption(
                'namespace',
                null,
                InputOption::VALUE_REQUIRED,
                'The class namespace (default: the namespace of the project\'s models)'
            )
            ->addOption('routable', null, InputOption::VALUE_NONE, 'Make the model routable (slug and object routes)')
            ->addOption('attachment', null, InputOption::VALUE_NONE, 'Create an attachment type instead of a model')
            ->addOption('sync', null, InputOption::VALUE_NONE, 'Create the table afterwards (db:sync), without asking')
            ->addOption('no-labels', null, InputOption::VALUE_NONE, 'Do not add labels to the admin metadata')
            ->addOption(
                'no-translations',
                null,
                InputOption::VALUE_NONE,
                'Write the labels in the default language only, as plain strings'
            )
            ->setHelp(<<<'EOF'
The <info>%command.name%</info> command creates three files in the project:

  <comment>src/…/NewsArticle.php</comment>                       the class
  <comment>metadata/app/object/news-article.json</comment>       properties and table
  <comment>metadata/admin/app/object/news-article.json</comment> admin lists, forms and dashboards

The class folder comes from the <comment>autoload.psr-4</comment> section of the project's
<comment>composer.json</comment>. Files that already exist are left as they are.

Without <info>--namespace</info>, the namespace of the project's models (or attachments)
is used, and you are asked to pick one when there are several.

The admin metadata gets the model <comment>labels</comment> (name, singular name, create, edit…),
in each language of <comment>locales.languages</comment>. When the command runs interactively,
you can skip them, skip the translations, and type the names for each language.
Otherwise they are built from the class name ("NewsArticle" is "News Article").
Use <info>--no-labels</info> or <info>--no-translations</info> to skip them without questions.

With <info>--attachment</info>, the class extends the attachment model and the type is
added to <comment>attachments.attachables</comment> in <comment>config/attachments.json</comment>.

Afterwards, it offers to create the model's table with <info>db:sync</info>
(<info>--sync</info> does it without asking).
EOF
            );
    }

    /**
     * Ask for the name and the namespace when they are missing.
     *
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return void
     */
    protected function interact(InputInterface $input, OutputInterface $output)
    {
        $io = new SymfonyStyle($input, $output);

        if (!$input->getArgument('name')) {
            $question = new Question('What is the name of your model? (for example Example, LongExample)');
            $question->setValidator(function ($answer) {
                $error = $this->validateName((string)$answer);
                if ($error !== null) {
                    throw new \RuntimeException($error);
                }

                return $answer;
            });

            $input->setArgument('name', $io->askQuestion($question));
        }

        if (!$input->getOption('namespace')) {
            $namespaces = $this->projectNamespaces((bool)$input->getOption('attachment'));
            if (count($namespaces) > 1) {
                $input->setOption(
                    'namespace',
                    (new ChoicePrompt())->ask($input, $output, 'Which namespace would you like to use?', $namespaces)
                );
            }
        }

        $name      = (string)$input->getArgument('name');
        $hasLabels = (!$input->getOption('attachment') && !$input->getOption('no-labels'));
        if ($hasLabels && $this->validateName($name) === null) {
            $this->askLabels($input, $io, $name);
        }
    }

    /**
     * Ask whether to add labels and translations, then the names for each language.
     *
     * @param  InputInterface $input The console input.
     * @param  SymfonyStyle   $io    The console style.
     * @param  string         $name  The class name.
     * @return void
     */
    private function askLabels(InputInterface $input, SymfonyStyle $io, string $name): void
    {
        if (!$io->confirm('Add labels (name, singular name, create, edit…) to the admin metadata?', true)) {
            $input->setOption('no-labels', true);
            return;
        }

        $languages = $this->languages();
        if (count($languages) > 1 && !$input->getOption('no-translations')) {
            $question = sprintf('Translate the labels (%s)?', implode(', ', $languages));
            if (!$io->confirm($question, true)) {
                $input->setOption('no-translations', true);
            }
        }

        if ($input->getOption('no-translations')) {
            $languages = [ $languages[0] ];
        }

        $labels = [];
        foreach ($languages as $lang) {
            $singular = (string)$io->ask(sprintf('Singular name [%s]', $lang), $this->humanName($name));
            $plural   = (string)$io->ask(sprintf('Plural name [%s]', $lang), $singular . 's');

            $labels[$lang] = $this->buildLabels($lang, $singular, $plural);
        }

        $question = new ConfirmationQuestion('Edit the other labels (create, new, edit, view, all, menu)?', false);
        if ($io->askQuestion($question)) {
            foreach ($labels as $lang => $values) {
                foreach ($values as $key => $value) {
                    if ($key === 'name' || $key === 'singular_name') {
                        continue;
                    }
                    $labels[$lang][$key] = (string)$io->ask(sprintf('%s [%s]', $key, $lang), $value);
                }
            }
        }

        $this->labels = $labels;
    }

    /**
     * Get the labels to write: the ones given in {@see self::interact()}, or built from the class name.
     *
     * @param  InputInterface $input The console input.
     * @param  string         $name  The class name.
     * @return array<string, mixed> Label => value, or label => [ language => value ]. Empty without labels.
     */
    private function labels(InputInterface $input, string $name): array
    {
        if ($input->getOption('no-labels')) {
            return [];
        }

        $byLang = $this->labels;
        if ($byLang === null) {
            $languages = $this->languages();
            if ($input->getOption('no-translations')) {
                $languages = [ $languages[0] ];
            }

            $singular = $this->humanName($name);
            $byLang   = [];
            foreach ($languages as $lang) {
                $byLang[$lang] = $this->buildLabels($lang, $singular, $singular . 's');
            }
        }

        // One language: plain strings, which Charcoal uses for every language.
        if (count($byLang) === 1) {
            return reset($byLang);
        }

        $labels = [];
        foreach ($byLang as $lang => $values) {
            foreach ($values as $key => $value) {
                $labels[$key][$lang] = $value;
            }
        }

        return $labels;
    }

    /**
     * @param  string $lang     A language code.
     * @param  string $singular The singular name.
     * @param  string $plural   The plural name.
     * @return array<string, string>
     */
    private function buildLabels(string $lang, string $singular, string $plural): array
    {
        $labels = [
            'name'          => $plural,
            'singular_name' => $singular,
        ];

        $vars = [ '{singular}' => $singular, '{plural}' => $plural ];
        foreach ((self::LABEL_TEMPLATES[$lang] ?? self::LABEL_TEMPLATES['en']) as $key => $template) {
            $labels[$key] = strtr($template, $vars);
        }

        return $labels;
    }

    /**
     * The project's languages (`locales.languages`), the default language first.
     *
     * @return string[]
     */
    private function languages(): array
    {
        $locales   = new LocalesConfig(($this->getAppConfig()['locales'] ?? null));
        $languages = array_keys($locales->languages());
        $default   = (string)$locales->defaultLanguage();

        if (in_array($default, $languages, true)) {
            $languages = array_merge([ $default ], array_diff($languages, [ $default ]));
        }

        return $languages ?: [ 'en' ];
    }

    /**
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return integer
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // The questions of `interact()` are answered: the closing line's time starts here.
        $this->restartClosingTimer();

        $name         = (string)$input->getArgument('name');
        $isAttachment = (bool)$input->getOption('attachment');
        $isRoutable   = (bool)$input->getOption('routable');

        $error = $this->validateName($name);
        if ($error !== null) {
            $this->writeError($output, $error);
            return self::INVALID;
        }

        if ($isAttachment && $isRoutable) {
            $this->writeError($output, 'An attachment cannot be routable: use --routable or --attachment, not both.');
            return self::INVALID;
        }

        if ($isAttachment && !class_exists(self::ATTACHMENT_CLASS)) {
            $this->writeError($output, 'Attachments need the charcoal/attachment package.');
            return self::FAILURE;
        }

        $namespace = trim((string)$input->getOption('namespace'), '\\');
        if ($namespace === '') {
            $namespace = ($this->projectNamespaces($isAttachment)[0] ?? null)
                ?: ($isAttachment ? self::DEFAULT_ATTACHMENT_NAMESPACE : self::DEFAULT_NAMESPACE);
        }

        if (!preg_match(self::NAMESPACE_PATTERN, $namespace)) {
            $this->writeError($output, sprintf(
                'Invalid namespace "%s": use StudlyCase segments, like App\\Object.',
                $namespace
            ));
            return self::INVALID;
        }

        $type = $this->kebabNamespace($namespace) . '/' . $this->kebabName($name);
        $vars = [
            '{NAMESPACE}'      => $namespace,
            '{CLASS}'          => $name,
            '{LABEL}'          => $name,
            '{TYPE}'           => $type,
            '{OBJECT_TYPE}'    => $this->kebabName($name),
            '{TABLE}'          => $this->tableName($namespace, $name),
        ];

        $classPath     = $this->classPath($namespace, $name);
        $metadataPath  = $this->getBasePath('metadata/' . $type . '.json');
        $adminMetaPath = $this->getBasePath('metadata/' . AdminConfig::DEFAULT_BASE_PATH . '/' . $type . '.json');

        if (!$isAttachment) {
            $labels = $this->labels($input, $name);
            $json   = json_encode(
                [ 'labels' => $labels ],
                (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            );

            // The "labels" key without the outer braces, at the top of the stub.
            $vars['{LABELS}'] = $labels ? trim(substr((string)$json, 1, -1), "\n") . ",\n" : '';
        }

        if ($isAttachment) {
            $files = [
                $classPath     => $this->render('attachment.php', $vars),
                $metadataPath  => $this->render('attachment.json', $vars),
                $adminMetaPath => $this->render('attachment-admin.json', $vars),
            ];
        } else {
            $files = [
                $classPath     => $this->renderModelClass($vars, $isRoutable),
                $metadataPath  => $this->render($isRoutable ? 'model-routable.json' : 'model.json', $vars),
                $adminMetaPath => $this->render('model-admin.json', $vars),
            ];
        }

        $output->writeln(sprintf('Creating <info>%s\\%s</info> (<comment>%s</comment>)', $namespace, $name, $type));

        $changed = 0;
        foreach ($files as $path => $content) {
            $relative = $this->relativePath($path);
            if (file_exists($path)) {
                $output->writeln(sprintf('  <comment>Skipped</comment> %s (already exists)', $relative));
                continue;
            }

            $dir = dirname($path);
            if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
                $this->writeError($output, sprintf('Could not create the folder %s', $dir));
                return self::FAILURE;
            }

            if (file_put_contents($path, $content) === false) {
                $this->writeError($output, sprintf('Could not write %s', $path));
                return self::FAILURE;
            }

            $output->writeln(sprintf('  <info>Created</info> %s', $relative));
            $changed++;
        }

        if ($isAttachment) {
            $changed += $this->addAttachable($output, $type, $name);
        }

        if ($changed === 0) {
            $this->writeError($output, sprintf('Nothing to do: the files of %s already exist.', $type));
            return self::FAILURE;
        }

        if ($isAttachment) {
            return self::SUCCESS;
        }

        return $this->syncTable($input, $output, $type);
    }

    /**
     * Create the model's table with `db:sync`, when asked to (`--sync` or the question).
     * Otherwise show the command to run.
     *
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @param  string          $type   The model type.
     * @return integer
     */
    private function syncTable(InputInterface $input, OutputInterface $output, string $type): int
    {
        $application = $this->getApplication();
        $canSync     = ($application !== null && $application->has('db:sync'));

        $sync = (bool)$input->getOption('sync');
        if (!$sync && $canSync && $input->isInteractive()) {
            $io   = new SymfonyStyle($input, $output);
            $sync = $io->confirm(sprintf('Create its table now (db:sync %s)?', $type), true);
            $this->restartClosingTimer();
        }

        if (!$sync || !$canSync) {
            $output->writeln('');
            $output->writeln(sprintf('Next, create its table: <info>db:sync %s</info>', $type));
            return self::SUCCESS;
        }

        $output->writeln('');

        $syncInput = new ArrayInput([ 'types' => [ $type ] ]);
        $syncInput->setInteractive(false);

        return $application->find('db:sync')->run($syncInput, $output);
    }

    /**
     * @param  string $name A class name.
     * @return string|null The error, or NULL if the name is valid.
     */
    private function validateName(string $name): ?string
    {
        if ($name === '') {
            return 'The name must not be empty.';
        }

        if (!preg_match(self::NAME_PATTERN, $name)) {
            return sprintf('Invalid name "%s": use StudlyCase, like Example or LongExample.', $name);
        }

        return null;
    }

    /**
     * Get the namespaces of the project's own models, most used first.
     *
     * Only the types with a metadata file outside `vendor/` count,
     * and classes in the `Charcoal` namespace are left out.
     *
     * @param  boolean $attachments Attachments if TRUE, other models if FALSE.
     * @return string[]
     */
    private function projectNamespaces(bool $attachments): array
    {
        if ($this->projectNamespaces === null) {
            $this->projectNamespaces = [ 'models' => [], 'attachments' => [] ];

            $container = $this->getContainer();
            if (isset($container['model/finder'])) {
                /** @var ModelFinder $finder */
                $finder = $container['model/finder'];

                foreach ($finder->models() as $type => $model) {
                    $class = get_class($model);
                    $pos   = strrpos($class, '\\');
                    if ($pos === false || stripos($class, 'Charcoal\\') === 0 || !$finder->isProjectType($type)) {
                        continue;
                    }

                    $key = is_a($model, self::ATTACHMENT_CLASS) ? 'attachments' : 'models';
                    $ns  = substr($class, 0, $pos);

                    $this->projectNamespaces[$key][$ns] = (($this->projectNamespaces[$key][$ns] ?? 0) + 1);
                }
            }

            foreach ($this->projectNamespaces as $key => $counts) {
                uksort($counts, function ($a, $b) use ($counts) {
                    return ($counts[$b] <=> $counts[$a]) ?: strcmp($a, $b);
                });
                $this->projectNamespaces[$key] = array_keys($counts);
            }
        }

        return $this->projectNamespaces[$attachments ? 'attachments' : 'models'];
    }

    /**
     * Get the path of a class file, from the project's `autoload.psr-4` map.
     *
     * Falls back to `src/` followed by the namespace folders.
     *
     * @param  string $namespace The class namespace.
     * @param  string $name      The class name.
     * @return string
     */
    private function classPath(string $namespace, string $name): string
    {
        $class = $namespace . '\\' . $name;

        $composer = [];
        $file     = $this->getBasePath('composer.json');
        if (is_file($file)) {
            $composer = (json_decode((string)file_get_contents($file), true) ?: []);
        }

        $bestPrefix = null;
        $bestDir    = null;
        foreach ((array)($composer['autoload']['psr-4'] ?? []) as $prefix => $dirs) {
            $prefix = (string)$prefix;
            if (strpos($class, $prefix) !== 0) {
                continue;
            }
            if ($bestPrefix === null || strlen($prefix) > strlen($bestPrefix)) {
                $bestPrefix = $prefix;
                $bestDir    = (string)((array)$dirs)[0];
            }
        }

        if ($bestPrefix !== null) {
            $relative = substr($class, strlen($bestPrefix));
            return $this->getBasePath(rtrim($bestDir, '/') . '/' . str_replace('\\', '/', $relative) . '.php');
        }

        return $this->getBasePath('src/' . str_replace('\\', '/', $class) . '.php');
    }

    /**
     * Add the attachment type to `attachments.attachables` in `config/attachments.json`.
     *
     * When the file does not exist, show the entry to add instead.
     *
     * @param  OutputInterface $output The console output.
     * @param  string          $type   The attachment type.
     * @param  string          $label  Its label.
     * @return integer 1 if the file was changed, otherwise 0.
     */
    private function addAttachable(OutputInterface $output, string $type, string $label): int
    {
        $path     = $this->getBasePath('config/attachments.json');
        $relative = $this->relativePath($path);
        $flags    = (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (!is_file($path)) {
            $output->writeln(sprintf(
                '  <comment>Not found</comment> %s: add the type to <comment>attachments.attachables</comment>'
                . ' in your config:',
                $relative
            ));
            $output->writeln(json_encode([ $type => [ 'label' => $label ] ], $flags));
            return 0;
        }

        // Decode objects as objects, so empty objects ({}) stay objects when the file is written back.
        $config = json_decode((string)file_get_contents($path));
        if (!$config instanceof stdClass) {
            $this->writeError($output, sprintf('Could not read %s: it is not a JSON object.', $relative));
            return 0;
        }

        $config->attachments = (object)($config->attachments ?? new stdClass());
        $config->attachments->attachables = (object)($config->attachments->attachables ?? new stdClass());

        if (isset($config->attachments->attachables->{$type})) {
            $output->writeln(sprintf('  <comment>Skipped</comment> %s (already lists %s)', $relative, $type));
            return 0;
        }

        $config->attachments->attachables->{$type} = (object)[ 'label' => $label ];

        if (file_put_contents($path, json_encode($config, $flags) . "\n") === false) {
            $this->writeError($output, sprintf('Could not write %s', $path));
            return 0;
        }

        $output->writeln(sprintf('  <info>Updated</info> %s (attachments.attachables)', $relative));

        return 1;
    }

    /**
     * Build the model class. The attachment interface and trait are only
     * added when the charcoal/attachment package is installed.
     *
     * @param  array<string, string> $vars       The stub placeholders.
     * @param  boolean               $isRoutable Whether the model is routable.
     * @return string
     */
    private function renderModelClass(array $vars, bool $isRoutable): string
    {
        $uses       = [
            'Charcoal\\Loader\\CollectionLoaderAwareTrait',
            'Charcoal\\Object\\Content',
            'Pimple\\Container',
        ];
        $interfaces = [];
        $traits     = [];

        if ($isRoutable) {
            $uses[]       = 'Charcoal\\Object\\RoutableInterface';
            $uses[]       = 'Charcoal\\Object\\RoutableTrait';
            $interfaces[] = 'RoutableInterface';
            $traits[]     = 'RoutableTrait';
        }

        if (interface_exists(self::ATTACHMENT_INTERFACE)) {
            $uses[]       = self::ATTACHMENT_INTERFACE;
            $uses[]       = self::ATTACHMENT_TRAIT;
            $interfaces[] = 'AttachmentAwareInterface';
            $traits[]     = 'AttachmentAwareTrait';
        }

        $traits[] = 'CollectionLoaderAwareTrait';
        sort($uses);

        $vars['{USES}']       = implode("\n", array_map(function ($use) {
            return 'use ' . $use . ';';
        }, $uses));
        $vars['{IMPLEMENTS}'] = $interfaces ? " implements\n    " . implode(",\n    ", $interfaces) : '';
        $vars['{TRAITS}']     = implode("\n", array_map(function ($trait) {
            return '    use ' . $trait . ';';
        }, $traits));
        $vars['{METHODS}']    = $isRoutable ? $this->render('routable-methods.php', []) : '';

        return $this->render('model.php', $vars);
    }

    /**
     * @param  string                $stub The stub name, without `.stub`.
     * @param  array<string, string> $vars The placeholders to replace.
     * @return string
     */
    private function render(string $stub, array $vars): string
    {
        $content = (string)file_get_contents(__DIR__ . '/stubs/make-model/' . $stub . '.stub');

        return strtr($content, $vars);
    }

    /**
     * "NewsArticle" becomes "News Article", for the admin labels.
     *
     * @param  string $name A class name.
     * @return string
     */
    private function humanName(string $name): string
    {
        return (string)preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $name);
    }

    /**
     * "NewsArticle" becomes "news-article". Each capital starts a word,
     * so "NewsPDF" becomes "news-p-d-f", which the model factory turns back into "NewsPDF".
     *
     * @param  string $name A class name.
     * @return string
     */
    private function kebabName(string $name): string
    {
        return strtolower((string)preg_replace('/(?<!^)[A-Z]/', '-$0', $name));
    }

    /**
     * "MyApp\Object" becomes "my-app/object".
     *
     * @param  string $namespace A namespace.
     * @return string
     */
    private function kebabNamespace(string $namespace): string
    {
        return implode('/', array_map(function ($segment) {
            return strtolower((string)preg_replace('/(?<!^)([a-z0-9])([A-Z])/', '$1-$2', $segment));
        }, explode('\\', $namespace)));
    }

    /**
     * The table name, as conductor builds it: the namespace without its second
     * segment, then the class name, in snake_case and plural.
     * "App\Object\NewsArticle" becomes "app_news_articles".
     *
     * @param  string $namespace The class namespace.
     * @param  string $name      The class name.
     * @return string
     */
    private function tableName(string $namespace, string $name): string
    {
        $segments = explode('/', $this->kebabNamespace($namespace));
        array_splice($segments, 1, 1);
        $segments[] = $this->kebabName($name) . 's';

        return str_replace('-', '_', implode('_', $segments));
    }

    /**
     * @param  string $path An absolute path.
     * @return string The path relative to the base path, when it is inside it.
     */
    private function relativePath(string $path): string
    {
        $base = $this->getBasePath() . '/';

        return (strpos($path, $base) === 0) ? substr($path, strlen($base)) : $path;
    }

    /**
     * @return boolean
     */
    protected function showsClosingLine(): bool
    {
        return true;
    }
}
