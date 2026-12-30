<?php

declare(strict_types=1);

namespace Store\Command;

use Store\Build\PrepareApps;
use Store\Build\Sources;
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
        $this->addOption('sources', null, InputOption::VALUE_REQUIRED, 'Registry of trusted Git sources',
            dirname(__DIR__, 2).'/sources.json')
            ->addOption('fw89', null, InputOption::VALUE_REQUIRED, 'Local FW89 checkout or existing build')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'App uploads directory',
                dirname(__DIR__, 2).'/uploads/apps')
            ->addOption('app', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Only this app ID or trusted Git project path (./repo). Repeatable')
            ->addOption('with-env', null, InputOption::VALUE_NONE,
                'Copy the selected project’s local .env into its build. Values may become public')
            ->addOption('package', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Additional prebuilt package for supported platforms')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report changes without writing uploads')
            ->addOption('publish', null, InputOption::VALUE_NONE, 'Publish the catalog after preparation')
            ->addOption('rebuild', null, InputOption::VALUE_NONE, 'Rebuild FW89 from Git before preparation and publish')
            ->addOption('ref', null, InputOption::VALUE_REQUIRED, 'Override the FW89 Git revision for --rebuild');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $root = dirname(__DIR__, 2);
        $sources = Sources::read($input->getOption('sources'));
        $selected = $input->getOption('app');
        $rebuild = $input->getOption('rebuild');
        $out = $input->getOption('out');
        $publish = $input->getOption('publish') || ($rebuild && $out === "$root/uploads/apps");
        if ($publish && $out !== "$root/uploads/apps") {
            throw new \RuntimeException('Use the default output when publishing');
        }
        $dry = $input->getOption('dry-run');
        $projects = $names = $packages = [];
        foreach ($selected as $app) {
            if (str_contains($app, '/') || $app === '.') {
                $projects[] = ['repository' => self::local($app), 'ref' => 'HEAD'];
            } elseif (preg_match('/^[a-z0-9][a-z0-9._-]{0,30}$/D', $app)) {
                $names[] = $app;
            } else {
                throw new \RuntimeException("Expected an app ID or project path, got $app");
            }
        }
        foreach ($input->getOption('package') as $file) {
            $path = self::local($file);
            $name = new Archive($path)->package()['name'];
            if ($selected && !in_array($name, $names, true)) {
                throw new \RuntimeException("Unselected package $name. Add --app $name");
            }
            if (isset($packages[$name])) {
                throw new \RuntimeException("Duplicate package $name");
            }
            $packages[$name] = $path;
        }
        foreach ($sources->apps as $id => $source) {
            if (!isset($packages[$id]) && ((!$selected && $rebuild) || in_array((string) $id, $names, true))) {
                $projects[] = $source + ['id' => (string) $id];
            }
        }
        $withEnv = $input->getOption('with-env');
        if ($withEnv && (count($projects) !== 1 || !is_dir($projects[0]['repository']) || !$selected)) {
            throw new \RuntimeException('--with-env requires one selected local repository');
        }

        $cache = "$root/.build/docker";
        $fs = new Filesystem();
        $fs->mkdir($cache);
        $lock = fopen("$cache/lock", 'a');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('Another app preparation is running');
        }
        $tools = new Toolchain($cache, max(1, (int) (getenv('BUILD_JOBS') ?: 6)));
        $work = "$cache/apps-".bin2hex(random_bytes(8));
        $override = $input->getOption('fw89');
        $local = $override === null ? null : self::local($override);
        $fw89 = $local ?? (is_file("$cache/FW89/build/sgold2-240x320/sdk/sdk.json")
            ? "$cache/FW89" : (is_dir('/source/FW89') ? '/source/FW89' : dirname($root).'/FW89'));
        try {
            if ($rebuild) {
                $repository = $local ?? $sources->firmware['repository'];
                $ref = $input->getOption('ref') ?? $sources->firmware['ref'];
                $output->writeln("Checking out FW89 at $ref");
                $fw89 = $tools->checkout($repository, $ref);
                $output->writeln("Building all platforms, logs in $cache");
                $tools->build($fw89);
            }
            $commits = [];
            if (file_exists("$fw89/.git")) {
                $commits['firmware'] = ['fw89' => Toolchain::commit($fw89)];
            }
            foreach ($projects as $i => $source) {
                $output->writeln('Building '.($source['id'] ?? $source['repository']).' at '.$source['ref']);
                $tree = "$work/$i";
                $path = $tools->app(
                    $source['repository'], $fw89, $tree, $withEnv, $source['ref'], $source['id'] ?? null,
                );
                $packages[] = $path;
                $commits[$path] = ['app' => Toolchain::commit($tree)] + ($commits['firmware'] ?? []);
            }
            $prepare = new PrepareApps($output);
            $prepare->update($fw89, $packages, $out, $dry, $selected ? $names : null, $commits);
            if (!$dry && $publish) {
                [$updates, $apps] = new Publisher()->publish($root, $selected ? $prepare->prepared : null);
                $output->writeln("Published $updates firmware updates and $apps catalog packages");
            }
        } finally {
            $fs->remove($work);
            fclose($lock);
        }

        return Command::SUCCESS;
    }

    private static function local(string $path): string
    {
        return realpath($path) ?: throw new \RuntimeException("Missing path $path");
    }
}
