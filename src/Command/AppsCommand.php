<?php

declare(strict_types=1);

namespace Store\Command;

use Store\Build\PrepareApps;
use Store\Build\Toolchain;
use Store\Publishing\Publisher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

#[AsCommand(name: 'store:prepare', description: 'Prepare app uploads from a built FW89 checkout')]
final class AppsCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('fw89', null, InputOption::VALUE_REQUIRED, 'FW89 source directory', '/source/FW89')
            ->addOption(
                'out',
                null,
                InputOption::VALUE_REQUIRED,
                'App uploads directory',
                dirname(__DIR__, 2).'/uploads/apps',
            )
            ->addOption(
                'package',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Additional package for every platform',
            )
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report changes without writing uploads')
            ->addOption(
                'rebuild',
                null,
                InputOption::VALUE_NONE,
                'Build committed sources, update uploads and publish',
            )
            ->addOption('ref', null, InputOption::VALUE_REQUIRED, 'FW89 Git revision for --rebuild', 'main')
            ->addOption(
                'telegram',
                null,
                InputOption::VALUE_REQUIRED,
                'Telegram source directory',
                '/source/telegram',
            )
            ->addOption('no-telegram', null, InputOption::VALUE_NONE, 'Skip Telegram when rebuilding');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $root = dirname(__DIR__, 2);
        $fw89 = realpath($input->getOption('fw89')) ?: throw new \RuntimeException('Missing FW89 source');
        $packages = array_map(
            fn ($p) => realpath($p) ?: throw new \RuntimeException("Missing package $p"),
            $input->getOption('package'),
        );
        $rebuild = $input->getOption('rebuild');
        $out = $input->getOption('out');
        $dry = $input->getOption('dry-run');
        $cache = "$root/.build/docker";
        new Filesystem()->mkdir($cache);
        $lock = fopen("$cache/lock", 'a');
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('Another app preparation is running');
        }
        if ($rebuild) {
            if ($out !== "$root/uploads/apps") {
                throw new \RuntimeException('Use the default output for --rebuild');
            }
            $tools = new Toolchain($cache, max(1, (int) (getenv('BUILD_JOBS') ?: 6)));
            $output->writeln('Checking out committed FW89 sources');
            $fw89 = $tools->checkout($fw89, $input->getOption('ref'));
            $output->writeln("Building all platforms, logs in $cache");
            $tools->build($fw89);
            if (!$input->getOption('no-telegram')) {
                $packages[] = $tools->telegram($input->getOption('telegram'), $fw89);
            }
        }
        $changed = new PrepareApps("$root/listings", $output)->update($fw89, $packages, $out, $dry);
        if ($rebuild && !$dry && $changed) {
            [$updates, $apps] = new Publisher()->publish($root);
            $output->writeln("Published $updates firmware updates and $apps catalog packages");
        }

        return Command::SUCCESS;
    }
}
