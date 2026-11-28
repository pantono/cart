<?php

namespace Pantono\Cart\Command;

use Pantono\Cart\Repository\ShoppingCartRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ReleaseExpiredHolds extends Command
{
    public function __construct(private readonly ShoppingCartRepository $repository)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('cart:release-expired-holds');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln((string)$this->repository->releaseExpiredReservations());
        return Command::SUCCESS;
    }
}