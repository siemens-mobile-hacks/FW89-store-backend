<?php

declare(strict_types=1);

namespace Store\Command;

use Store\Publishing\Publisher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'store:publish', description: 'Validate uploads, publish feeds and build the website')]
final class PublishCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        [$updates, $apps] = new Publisher()->publish(dirname(__DIR__, 2));
        $output->writeln("Published $updates firmware updates and $apps catalog packages");

        return Command::SUCCESS;
    }
}
