<?php

namespace App\Core\Handler;

use App\Core\Contract\UserInterface;
use App\Core\Entity\Server;
use App\Core\Enum\ProductPriceTypeEnum;
use App\Core\Event\Cli\SuspendUnpaidServers\ServerAutoRenewedEvent;
use App\Core\Event\Cli\SuspendUnpaidServers\ServerSuspendedForNonPaymentEvent;
use App\Core\Event\Cli\SuspendUnpaidServers\ServerSuspensionFailedEvent;
use App\Core\Event\Cli\SuspendUnpaidServers\SuspendUnpaidServersProcessCompletedEvent;
use App\Core\Event\Cli\SuspendUnpaidServers\SuspendUnpaidServersProcessFailedEvent;
use App\Core\Event\Cli\SuspendUnpaidServers\SuspendUnpaidServersProcessStartedEvent;
use App\Core\Enum\SettingEnum;
use App\Core\Repository\ServerRepository;
use App\Core\Repository\SettingRepository;
use App\Core\Repository\UserRepository;
use App\Core\Service\Event\EventContextService;
use App\Core\Service\Mailer\ServerSuspensionEmailService;
use App\Core\Service\Pterodactyl\PterodactylApplicationService;
use App\Core\Service\Server\RenewServerService;
use App\Core\Service\Server\ServerSlotPricingService;
use App\Core\Service\StoreService;
use DateTime;
use DateTimeImmutable;
use Exception;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

readonly class SuspendUnpaidServersHandler implements HandlerInterface
{

    public function __construct(
        private ServerRepository $serverRepository,
        private UserRepository $userRepository,
        private PterodactylApplicationService $pterodactylApplicationService,
        private StoreService $storeService,
        private RenewServerService $renewServerService,
        private ServerSlotPricingService $serverSlotPricingService,
        private ServerSuspensionEmailService $serverSuspensionEmailService,
        private EventDispatcherInterface $eventDispatcher,
        private EventContextService $eventContextService,
        private SettingRepository $settingRepository,
        private LoggerInterface $logger,
    ) {}

    /**
     * @throws Exception
     */
    public function handle(): void
    {
        $startTime = new DateTimeImmutable();
        $context = $this->eventContextService->buildCliContext('app:suspend-unpaid-servers');

        $this->eventDispatcher->dispatch(
            new SuspendUnpaidServersProcessStartedEvent($startTime, $context)
        );

        $stats = ['checked' => 0, 'suspended' => 0, 'renewed' => 0, 'failed' => 0];

        try {
            $this->handleServersToSuspend($stats, $context);

            $duration = (new DateTimeImmutable())->getTimestamp() - $startTime->getTimestamp();
            $this->eventDispatcher->dispatch(
                new SuspendUnpaidServersProcessCompletedEvent(
                    $stats['checked'],
                    $stats['suspended'],
                    $stats['renewed'],
                    $stats['failed'],
                    $duration,
                    new DateTimeImmutable(),
                    $context
                )
            );
        } catch (Exception $e) {
            $this->eventDispatcher->dispatch(
                new SuspendUnpaidServersProcessFailedEvent(
                    $e->getMessage(),
                    $stats,
                    new DateTimeImmutable(),
                    $context
                )
            );
            throw $e;
        }
    }

    private function handleServersToSuspend(array &$stats, array $context): void
    {
        $serversToSuspend = $this->serverRepository->getServersToSuspend(new DateTime());

        foreach ($serversToSuspend as $server) {
            $stats['checked']++;

            try {
                // An overlapping run or the customer may have handled the server in the meantime
                $this->serverRepository->reload($server);
                if (!$this->isUnpaid($server)) {
                    continue;
                }

                $renewalDetails = $this->tryToRenewServer($server);

                if ($renewalDetails === null && !$this->isUnpaid($server)) {
                    continue;
                }

                if ($renewalDetails !== null) {
                    $stats['renewed']++;

                    $this->eventDispatcher->dispatch(
                        new ServerAutoRenewedEvent(
                            $server->getUser()->getId() ?? 0,
                            $server->getId(),
                            $server->getPterodactylServerIdentifier(),
                            $server->getName(),
                            new DateTimeImmutable(),
                            $renewalDetails['cost'],
                            $context
                        )
                    );
                    continue;
                }

                $deleteAfterDays = $this->getDeleteInactiveServersDaysAfter();

                if ($deleteAfterDays === 0) {
                    // Delete immediately without suspension
                    $this->pterodactylApplicationService
                        ->getApplicationApi()
                        ->servers()
                        ->deleteServer($server->getPterodactylServerId());

                    $server->setDeletedAtValue();
                    $this->serverRepository->save($server);

                    $stats['suspended']++;

                    $this->eventDispatcher->dispatch(
                        new ServerSuspendedForNonPaymentEvent(
                            $server->getUser()->getId() ?? 0,
                            $server->getId(),
                            $server->getPterodactylServerIdentifier(),
                            $server->getName() ?? 'Unknown Server',
                            new DateTimeImmutable(),
                            $context
                        )
                    );

                    // Note: No suspension email sent because server is deleted immediately
                } else {
                    // Normal suspension flow with grace period
                    $server->setIsSuspended(true);
                    $this->serverRepository->save($server);

                    $this->pterodactylApplicationService
                        ->getApplicationApi()
                        ->servers()
                        ->suspendServer($server->getPterodactylServerId());

                    $this->serverSuspensionEmailService->sendServerSuspensionEmail($server);

                    $stats['suspended']++;

                    $this->eventDispatcher->dispatch(
                        new ServerSuspendedForNonPaymentEvent(
                            $server->getUser()->getId() ?? 0,
                            $server->getId(),
                            $server->getPterodactylServerIdentifier(),
                            $server->getName() ?? 'Unknown Server',
                            new DateTimeImmutable(),
                            $context
                        )
                    );
                }

            } catch (Exception $e) {
                $stats['failed']++;

                $this->eventDispatcher->dispatch(
                    new ServerSuspensionFailedEvent(
                        $server->getUser()->getId() ?? 0,
                        $server->getId(),
                        $server->getPterodactylServerIdentifier(),
                        $server->getName() ?? 'Unknown Server',
                        $e->getMessage(),
                        $context
                    )
                );

                // Continue processing other servers
            }
        }
    }

    private function isUnpaid(Server $server): bool
    {
        return !$server->getIsSuspended()
            && $server->getDeletedAt() === null
            && $server->getExpiresAt() < new DateTime();
    }

    private function tryToRenewServer(Server $server): ?array
    {
        if (!$server->getServerProduct()) {
            return null;
        }

        if (!$server->getServerProduct()->getAllowAutoRenewal()) {
            return null;
        }

        if (!$server->isAutoRenewal()) {
            return null;
        }

        try {
            $selectedPrice = $server->getServerProduct()->getSelectedPrice();
            $slots = null;

            if ($selectedPrice->getType()->value === ProductPriceTypeEnum::SLOT->value) {
                $slots = $this->serverSlotPricingService->getServerSlots($server);
            }

            $this->userRepository->withLockedUser(
                $server->getUser()->getId(),
                function (UserInterface $user) use ($server, $selectedPrice, $slots): void {
                    $this->serverRepository->lock($server);
                    if (!$this->isUnpaid($server)) {
                        throw new Exception('Server has already been renewed or suspended');
                    }

                    $this->storeService->validateUserBalanceByPrice($user, $selectedPrice, $slots);
                    $this->renewServerService->renewServer($server, $user, null, $slots);
                },
            );

            $cost = $selectedPrice->getPrice();
            if ($slots !== null) {
                $cost = $selectedPrice->getPrice() * $slots;
            }

            return [
                'cost' => $cost,
            ];
        } catch (Exception $exception) {
            // The rolled back expiration date must not stay in memory
            $this->serverRepository->reload($server);

            // Insufficient balance is an expected outcome, so this is not logged as an error
            $this->logger->info('Automatic server renewal failed', [
                'server_id' => $server->getId(),
                'user_id' => $server->getUser()->getId(),
                'reason' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function getDeleteInactiveServersDaysAfter(): int
    {
        $settingValue = $this->settingRepository
            ->getSetting(SettingEnum::DELETE_SUSPENDED_SERVERS_DAYS_AFTER);

        if ($settingValue === '' || !is_numeric($settingValue)) {
            return DeleteInactiveServersHandler::DEFAULT_DELETE_INACTIVE_SERVERS_DAYS_AFTER;
        }

        return (int) $settingValue;
    }
}
