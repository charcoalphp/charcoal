<?php

namespace Charcoal\Admin\Console\Command;

use Charcoal\App\Console\Command\AbstractCommand;
use Charcoal\App\Console\Style\CharcoalStyle;
use Charcoal\User\UserInterface;
use DateTimeInterface;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * List the admin users.
 */
class UserListCommand extends AbstractCommand
{
    public const USER_TYPE = 'charcoal/admin/user';
    public const ROLE_TYPE = 'charcoal/admin/user/acl-role';

    protected const JSON_FLAGS = (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    /**
     * @return void
     */
    protected function configure()
    {
        $this
            ->setName('user:list')
            ->setDescription('List the admin users')
            ->addArgument(
                'filter',
                InputArgument::OPTIONAL,
                'Only show the users whose email or name contains this text'
            )
            ->addOption('role', 'r', InputOption::VALUE_REQUIRED, 'Only show the users with this role')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Show the users as JSON')
            ->setHelp(<<<'EOF'
The <info>%command.name%</info> command lists the admin users, with their roles,
whether they are active and when they last logged in.

To list the roles, use <info>user:role:list</info>. To add a user, use <info>user:create</info>.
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
        if ($input->mustSuggestOptionValuesFor('role')) {
            try {
                $suggestions->suggestValues(array_keys($this->loadRoles()));
            } catch (Throwable $e) {
                return;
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

        try {
            $users = $this->loadUsers();
        } catch (Throwable $e) {
            $this->writeError($output, sprintf('Could not load the users: %s', $e->getMessage()));
            return self::FAILURE;
        }

        $filter = (string)$input->getArgument('filter');
        $role   = (string)$input->getOption('role');
        $users  = array_filter($users, function (UserInterface $user) use ($filter, $role) {
            if ($role !== '' && !in_array($role, (array)$user->getRoles(), true)) {
                return false;
            }
            if ($filter === '') {
                return true;
            }

            return (stripos((string)$user->getEmail(), $filter) !== false)
                || (stripos((string)$user->getDisplayName(), $filter) !== false);
        });

        $rows = array_map([ $this, 'userData' ], array_values($users));

        if ($input->getOption('json')) {
            $output->writeln((string)json_encode($rows, self::JSON_FLAGS));
            return self::SUCCESS;
        }

        if (empty($rows)) {
            $output->writeln('<comment>No users found.</comment>');
            return self::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders([ 'Email', 'Name', 'Roles', 'Active', 'Last login' ]);
        foreach ($rows as $row) {
            $table->addRow([
                $row['email'],
                ($row['display_name'] ?? ''),
                implode(', ', $row['roles']),
                ($row['active'] ? 'yes' : '<comment>no</comment>'),
                ($row['last_login_date'] === null)
                    ? '<muted>never</muted>'
                    : substr(str_replace('T', ' ', $row['last_login_date']), 0, 16),
            ]);
        }
        $table->render();

        $output->writeln(sprintf('%d %s', count($rows), (count($rows) === 1 ? 'user' : 'users')));

        return self::SUCCESS;
    }

    /**
     * @param  UserInterface $user A user.
     * @return array<string, mixed>
     */
    private function userData(UserInterface $user): array
    {
        $lastLogin = $user->getLastLoginDate();

        return [
            'email'           => (string)$user->getEmail(),
            'display_name'    => ($user->getDisplayName() === null) ? null : (string)$user->getDisplayName(),
            'roles'           => array_values((array)$user->getRoles()),
            'active'          => (bool)$user['active'],
            'last_login_date' => ($lastLogin instanceof DateTimeInterface) ? $lastLogin->format('c') : null,
            'last_login_ip'   => $user->getLastLoginIp(),
        ];
    }

    /**
     * Load the admin users, by email.
     *
     * @return UserInterface[]
     */
    protected function loadUsers(): array
    {
        $loader = $this->getContainer()['model/collection/loader'];
        $loader->setModel(self::USER_TYPE);
        $loader->addOrder('email', 'asc');

        $users = [];
        foreach ($loader->load() as $user) {
            $users[] = $user;
        }

        return $users;
    }

    /**
     * Load the ACL roles, by ident.
     *
     * @return array<string, \Charcoal\User\Acl\Role>
     */
    protected function loadRoles(): array
    {
        $loader = $this->getContainer()['model/collection/loader'];
        $loader->setModel(self::ROLE_TYPE);
        $loader->addOrder('position', 'asc');
        $loader->addOrder('ident', 'asc');

        $roles = [];
        foreach ($loader->load() as $role) {
            $roles[(string)$role['ident']] = $role;
        }

        return $roles;
    }
}
