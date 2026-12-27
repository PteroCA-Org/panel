<?php

namespace App\Core\Service\Payment;

use App\Core\Contract\UserInterface;
use App\Core\DTO\PaymentSessionDTO;
use App\Core\Entity\Payment;
use App\Core\Enum\EmailTypeEnum;
use App\Core\Enum\LogActionEnum;
use App\Core\Enum\PaymentStatusEnum;
use App\Core\Enum\SettingEnum;
use App\Core\Enum\VoucherTypeEnum;
use App\Core\Event\Balance\BalanceAboutToBeAddedEvent;
use App\Core\Event\Balance\BalanceAddedEvent;
use App\Core\Event\Balance\BalancePaymentValidatedEvent;
use App\Core\Event\Balance\PaymentFinalizedEvent;
use App\Core\Exception\PaymentExpiredException;
use App\Core\Message\SendEmailMessage;
use App\Core\Repository\PaymentRepository;
use App\Core\Repository\UserRepository;
use App\Core\Service\Authorization\UserVerificationService;
use App\Core\Service\Email\EmailNotificationService;
use App\Core\Service\Logs\LogService;
use App\Core\Service\SettingService;
use App\Core\Service\Voucher\VoucherPaymentService;
use Exception;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

readonly class PaymentService
{
    public function __construct(
        private PaymentGatewayManager    $gatewayManager,
        private PaymentRepository        $paymentRepository,
        private UserRepository           $userRepository,
        private TranslatorInterface      $translator,
        private MessageBusInterface      $messageBus,
        private SettingService           $settingService,
        private LogService               $logService,
        private UserVerificationService  $userVerificationService,
        private VoucherPaymentService    $voucherPaymentService,
        private EmailNotificationService $emailNotificationService,
        private EventDispatcherInterface $eventDispatcher,
        private LoggerInterface          $logger,
    ) {}

    /**
     * @throws Exception
     */
    public function createPayment(
        UserInterface $user,
        float $amount,
        string $currency,
        string $voucherCode,
        string $successUrl,
        string $cancelUrl,
        string $gateway = 'stripe',
    ): string
    {
        $this->userVerificationService->validateUserVerification($user);

        $this->validateMinimumTopupAmount($amount);

        $paymentProvider = $this->gatewayManager->getProvider($gateway);
        if ($paymentProvider === null) {
            throw new Exception($this->translator->trans('pteroca.payment.gateway_not_found'));
        }

        if (!$paymentProvider->isConfigured()) {
            throw new Exception($this->translator->trans('pteroca.payment.gateway_not_configured'));
        }

        if (!in_array($currency, $paymentProvider->getSupportedCurrencies(), true)) {
            throw new Exception($this->translator->trans('pteroca.payment.currency_not_supported'));
        }

        $balanceAmount = $amount;
        if (!empty($voucherCode)) {
            $this->voucherPaymentService->validateVoucherCode(
                $voucherCode,
                $user,
                VoucherTypeEnum::PAYMENT_DISCOUNT,
            );
            $amount = $this->voucherPaymentService->redeemPaymentVoucher($amount, $voucherCode, $user);
        }

        $session = $paymentProvider->createSession($amount, $currency, $successUrl, $cancelUrl);
        if (empty($session)) {
            throw new Exception($this->translator->trans('pteroca.recharge.failed_to_create_payment'));
        }

        $this->logService->logAction(
            $user,
            LogActionEnum::CREATE_PAYMENT,
            [
                'amount' => $amount,
                'currency' => $currency,
                'sessionId' => $session->getId(),
                'balanceAmount' => $balanceAmount,
                'voucherCode' => $voucherCode,
                'gateway' => $gateway,
            ]
        );
        $this->savePaymentSession($user, $session, $balanceAmount, $voucherCode, $gateway);

        return $session->getUrl();
    }

    /**
     * @throws PaymentExpiredException
     * @throws Exception
     */
    public function continuePayment(
        string $sessionId,
    ): string
    {
        /** @var Payment|null $payment */
        $payment = $this->paymentRepository->findOneBy(['sessionId' => $sessionId]);
        if (empty($payment)) {
            throw new Exception($this->translator->trans('pteroca.recharge.payment_not_found'));
        }

        $paymentProvider = $this->gatewayManager->getProvider($payment->getGateway());
        if ($paymentProvider === null) {
            throw new Exception($this->translator->trans('pteroca.payment.gateway_not_found'));
        }

        $retrievedSession = $paymentProvider->retrieveSession($sessionId);
        if ($retrievedSession === null) {
            throw new Exception($this->translator->trans('pteroca.recharge.payment_not_found'));
        }
        if ($retrievedSession->getPaymentStatus() === PaymentStatusEnum::PAID->value) {
            throw new Exception($this->translator->trans('pteroca.recharge.payment_already_processed'));
        }

        $url = $retrievedSession->getUrl();
        if ($url === null) {
            throw new PaymentExpiredException($this->translator->trans('pteroca.recharge.payment_expired'));
        }

        return $url;
    }

    /**
     * @throws ExceptionInterface
     */
    public function finalizePayment(UserInterface $user, string $sessionId): ?string
    {
        /** @var Payment|null $payment */
        $payment = $this->paymentRepository->findOneBy(['sessionId' => $sessionId]);
        if (empty($payment)) {
            return $this->translator->trans('pteroca.recharge.payment_not_found');
        }

        $paymentProvider = $this->gatewayManager->getProvider($payment->getGateway());
        if ($paymentProvider === null) {
            return $this->translator->trans('pteroca.payment.gateway_not_found');
        }

        $session = $paymentProvider->retrieveSession($sessionId);
        if (empty($session)) {
            return $this->translator->trans('pteroca.recharge.payment_not_found');
        }
        
        $validatedEvent = new BalancePaymentValidatedEvent(
            $user->getId(),
            $sessionId,
            $payment->getBalanceAmount(),
            $session->getCurrency(),
            $session->getPaymentStatus()
        );
        $this->eventDispatcher->dispatch($validatedEvent);

        // The balance always goes to the account that made the payment, whoever opens the callback URL
        $owner = $payment->getUser();
        $error = null;
        $balanceAddedEvent = null;

        $this->userRepository->withLockedUser(
            $owner->getId(),
            function (UserInterface $lockedOwner) use ($payment, $session, $paymentProvider, &$error, &$balanceAddedEvent): void {
                $this->paymentRepository->lock($payment);

                if ($payment->getStatus() === $session->getPaymentStatus()) {
                    $error = $this->translator->trans('pteroca.recharge.payment_already_processed');
                    return;
                }

                if ($session->getPaymentStatus() === $paymentProvider::PAID_STATUS) {
                    $amount = $payment->getBalanceAmount();
                    $oldBalance = $lockedOwner->getBalance();

                    $aboutToBeAddedEvent = new BalanceAboutToBeAddedEvent(
                        $lockedOwner->getId(),
                        $amount,
                        $oldBalance,
                        $oldBalance + $amount
                    );
                    $this->eventDispatcher->dispatch($aboutToBeAddedEvent);

                    if ($aboutToBeAddedEvent->isPropagationStopped()) {
                        $error = $aboutToBeAddedEvent->getRejectionReason()
                            ?? $this->translator->trans('pteroca.recharge.payment_rejected_by_plugin');
                        return;
                    }

                    $finalAmount = $aboutToBeAddedEvent->getAmount();
                    $finalNewBalance = $oldBalance + $finalAmount;
                    $lockedOwner->setBalance($finalNewBalance);

                    $this->logService->logAction(
                        $lockedOwner,
                        LogActionEnum::BOUGHT_BALANCE,
                        ['amount' => $finalAmount, 'currency' => $session->getCurrency(), 'newBalance' => $finalNewBalance]
                    );

                    $balanceAddedEvent = new BalanceAddedEvent(
                        $lockedOwner->getId(),
                        $finalAmount,
                        $oldBalance,
                        $finalNewBalance,
                        $payment->getId(),
                        $session->getCurrency()
                    );
                }

                $payment->setStatus($session->getPaymentStatus());
                $this->paymentRepository->save($payment);
            },
        );

        if ($error !== null) {
            return $error;
        }

        if ($balanceAddedEvent !== null) {
            $this->eventDispatcher->dispatch($balanceAddedEvent);
            $this->sendPaymentConfirmationEmail($owner, $balanceAddedEvent->getAmount(), $session->getCurrency());
        }

        $paymentFinalizedEvent = new PaymentFinalizedEvent(
            $payment->getId(),
            $owner->getId(),
            $payment->getAmount(),
            $session->getCurrency(),
            $payment->getBalanceAmount(),
            $sessionId
        );
        $this->eventDispatcher->dispatch($paymentFinalizedEvent);

        return null;
    }

    private function sendPaymentConfirmationEmail(UserInterface $user, float $amount, string $currency): void
    {
        $subject = $this->translator->trans('pteroca.email.payment.subject');

        // The balance is already credited, so a mail failure must not turn the payment into an error
        try {
            $this->messageBus->dispatch(new SendEmailMessage(
                $user->getEmail(),
                $subject,
                'email/payment_success.html.twig',
                [
                    'amount' => $amount,
                    'currency' => $currency,
                    'internalCurrency' => $this->settingService
                        ->getSetting(SettingEnum::INTERNAL_CURRENCY_NAME->value),
                    'user' => $user,
                ],
            ));

            $this->emailNotificationService->logEmailSent($user, EmailTypeEnum::PAYMENT_SUCCESS, null, $subject);
        } catch (Throwable $exception) {
            $this->logger->error('Failed to send payment confirmation email', [
                'user_id' => $user->getId(),
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function getUserPayments(UserInterface $user, ?int $limit = null): array
    {
        return $this->paymentRepository->createQueryBuilder('p')
            ->where('p.user = :user')
            ->setParameter('user', $user)
            ->orderBy('p.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    private function savePaymentSession(
        UserInterface $user,
        PaymentSessionDTO $session,
        float $balanceAmount,
        string $voucherCode,
        string $gateway,
    ): void {
        if (!empty($voucherCode)) {
            $voucher = $this->voucherPaymentService->getVoucher($voucherCode);
        }

        $payment = (new Payment())
            ->setAmount($session->getAmountTotal())
            ->setCurrency($session->getCurrency())
            ->setBalanceAmount($balanceAmount)
            ->setSessionId($session->getId())
            ->setUser($user)
            ->setGateway($gateway)
            ->setStatus($session->getPaymentStatus());

        if (!empty($voucher)) {
            $payment->setUsedVoucher($voucher);
        }

        $this->paymentRepository->save($payment);
    }

    private function validateMinimumTopupAmount(float $amount): void
    {
        $minAmount = (float) ($this->settingService->getSetting(SettingEnum::MINIMUM_TOPUP_AMOUNT->value) ?? '1.00');

        if ($amount < $minAmount) {
            throw new \InvalidArgumentException(
                sprintf('Amount %.2f is below minimum topup amount of %.2f', $amount, $minAmount)
            );
        }
    }
}
