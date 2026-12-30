<?php

declare(strict_types=1);

namespace Store\Command;

use Store\Build\PrepareApps;
use Store\Build\Toolchain;
use Store\Package\Archive;
use Store\Publishing\Publisher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

#[AsCommand(name: 'store:prepare', description: 'Prepare selected apps or the full FW89 app set')]
final class AppsCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('fw89', null, InputOption::VALUE_REQUIRED, 'FW89 source directory',
            is_dir('/source/FW89') ? '/source/FW89' : dirname(__DIR__, 3).'/FW89')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'App uploads directory',
                dirname(__DIR__, 2).'/uploads/apps')
            ->addOption('app', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Only this firmware package ID or trusted Git project path (./repo). Repeatable')
            ->addOption('with-env', null, InputOption::VALUE_NONE,
                'Copy the selected project’s local .env into its build. Values may become public')
            ->addOption('package', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Additional prebuilt package for supported platforms')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report changes without writing uploads')
            ->addOption('publish', null, InputOption::VALUE_NONE, 'Publish the catalog after preparation')
            ->addOption('rebuild', null, InputOption::VALUE_NONE, 'Rebuild FW89 from Git before preparation and publish')
            ->addOption('ref', null, InputOption::VALUE_REQUIRED, 'FW89 Git revision for --rebuild', 'main');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $root = dirname(__DIR__, 2);
        $fw89 = realpath($input->getOption('fw89')) ?: throw new \RuntimeException('Missing FW89 source');
        $packages = array_map(
            fn ($p) => realpath($p) ?: throw new \RuntimeException("Missing package $p"),
            $input->getOption('package'),
        );
        $selected = $input->getOption('app');
        $projects = $names = [];
        foreach ($selected as $app) {
            if (str_contains($app, '/') || $app === '.') {
                $projects[] = realpath($app) ?: throw new \RuntimeException("Missing project $app");
            } elseif (preg_match('/^[a-z0-9][a-z0-9._-]{0,30}$/D', $app)) {
                $names[] = $app;
            } else {
                throw new \RuntimeException("Expected an app ID or project path, got $app");
            }
        }
        if ($selected) {
            foreach ($packages as $path) {
                $name = new Archive($path)->package()['name'];
                if (!in_array($name, $names, true)) {
                    throw new \RuntimeException("Unselected package $name. Add --app $name");
                }
            }
        }
        $withEnv = $input->getOption('with-env');
        if ($withEnv && count($projects) !== 1) {
            throw new \RuntimeException('--with-env requires exactly one project path');
        }
        $rebuild = $input->getOption('rebuild');
        $publish = $input->getOption('publish') || $rebuild;
        $out = $input->getOption('out');
        $dry = $input->getOption('dry-run');
        if ($publish && $out !== "$root/uploads/apps") {
            throw new \RuntimeException('Use the default output when publishing');
        }
        $cache = "$root/.build/docker";
        $fs = new Filesystem();
        $fs->mkdir($cache);
        $lock = fopen("$cache/lock", 'a');
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('Another app preparation is running');
        }
        $tools = new Toolchain($cache, max(1, (int) (getenv('BUILD_JOBS') ?: 6)));
        $work = "$cache/apps-".bin2hex(random_bytes(8));
        try {
            if ($rebuild) {
                $output->writeln('Checking out committed FW89 sources');
                $fw89 = $tools->checkout($fw89, $input->getOption('ref'));
                $output->writeln("Building all platforms, logs in $cache");
                $tools->build($fw89);
            }
            foreach ($projects as $i => $source) {
                $output->writeln("Building committed project $source");
                $packages[] = $tools->app($source, $fw89, "$work/$i", $withEnv);
            }
            $prepare = new PrepareApps("$root/listings", $output);
            $changed = $prepare->update(
                $fw89, $packages, $out, $dry, $selected ? $names : null,
            );
            if (!$dry && ($input->getOption('publish') || ($rebuild && $changed))) {
                [$updates, $apps] = new Publisher()->publish($root, $selected ? $prepare->prepared : null);
                $output->writeln("Published $updates firmware updates and $apps catalog packages");
            }
        } finally {
            $fs->remove($work);
            fclose($lock);
        }

        return Command::SUCCESS;
    }
}
