<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service\Provider\Infobip;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Hourly cron: recovers the delivery status of Infobip SMS whose report never arrived (see InfobipStatusRecovery).
 * It names the Infobip plugin's classes through the service, so Config/services.php registers it only where they exist.
 * A key without the logs scope (403) is a warning in the log, never a failed run.
 */
#[AsCommand(name: self::NAME, description: 'Recovers the delivery status of Infobip SMS whose report did not arrive (reads the last 48h of Infobip logs).')]
final class InfobipRecoverCommand extends Command
{
    public const NAME = 'n8ndispatch:infobip:recover';

    public function __construct(private readonly InfobipStatusRecovery $recovery)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('max-age-hours', null, InputOption::VALUE_REQUIRED, 'Only SMS sent in the last N hours are asked about (1 to 48: Infobip keeps 48h of logs).', (string) InfobipStatusRecovery::MAX_AGE_HOURS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $hours = filter_var($input->getOption('max-age-hours'), FILTER_VALIDATE_INT);

        if (false === $hours || $hours < 1 || $hours > InfobipStatusRecovery::MAX_AGE_HOURS) {
            $output->writeln('<error>--max-age-hours must be a whole number from 1 to 48.</error>');

            return Command::INVALID;
        }

        $s = $this->recovery->run($hours);
        $output->writeln(sprintf('infobip: asked %d, applied %d, unknown %d, %d calls, %d numbers without logs scope, %d errors', $s['asked'], $s['applied'], $s['unknown'], $s['calls'], $s['skipped_numbers'], $s['errors']));

        return 0 === $s['errors'] ? Command::SUCCESS : Command::FAILURE;
    }
}
