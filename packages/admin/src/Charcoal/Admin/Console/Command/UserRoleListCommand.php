<?php

namespace Charcoal\Admin\Console\Command;

use Charcoal\App\Console\Style\CharcoalStyle;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * List the admin ACL roles, with their parent and users.
 */
class UserRoleListCommand extends UserListCommand
{
    /**
     * @return void
     */
    protected function configure()
    {
        $this
            ->setName('user:role:list')
            ->setDescription('List the admin user roles')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Show the roles as JSON, with the email of their users')
            ->setHelp(<<<'EOF'
The <info>%command.name%</info> command lists the admin ACL roles, with their parent,
whether they are a super user, and how many users have them.

Roles that users have but that are not defined are listed as <comment>not defined</comment>.

To see the users of one role, use <info>user:list --role=<role></info>.
To add a role, use <info>user:role:create</info>.
EOF
            );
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
            $roles = $this->loadRoles();
            $users = $this->loadUsers();
        } catch (Throwable $e) {
            $this->writeError($output, sprintf('Could not load the roles: %s', $e->getMessage()));
            return self::FAILURE;
        }

        $data = [];
        foreach ($roles as $ident => $role) {
            $data[$ident] = [
                'ident'     => $ident,
                'name'      => ($role['name'] === null) ? null : (string)$role['name'],
                'parent'    => empty($role['parent']) ? null : (string)$role['parent'],
                'superuser' => (bool)$role['superuser'],
                'defined'   => true,
                'users'     => [],
            ];
        }

        foreach ($users as $user) {
            foreach ((array)$user->getRoles() as $ident) {
                if (!isset($data[$ident])) {
                    $data[$ident] = [
                        'ident'     => $ident,
                        'name'      => null,
                        'parent'    => null,
                        'superuser' => false,
                        'defined'   => false,
                        'users'     => [],
                    ];
                }
                $data[$ident]['users'][] = (string)$user->getEmail();
            }
        }

        $data = array_values($data);

        if ($input->getOption('json')) {
            $output->writeln((string)json_encode($data, self::JSON_FLAGS));
            return self::SUCCESS;
        }

        if (empty($data)) {
            $output->writeln('<comment>No roles found.</comment>');
            return self::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders([ 'Role', 'Name', 'Parent', 'Super user', 'Users' ]);
        foreach ($data as $row) {
            $table->addRow([
                $row['ident'],
                $row['defined'] ? ($row['name'] ?? '') : '<comment>not defined</comment>',
                ($row['parent'] ?? ''),
                ($row['superuser'] ? 'yes' : ''),
                count($row['users']),
            ]);
        }
        $table->render();

        $output->writeln(sprintf('%d %s', count($data), (count($data) === 1 ? 'role' : 'roles')));

        return self::SUCCESS;
    }
}
