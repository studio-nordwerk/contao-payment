<?php

declare(strict_types=1);

namespace Nordwerk\PaymentBundle\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Nordwerk\PaymentBundle\Domain\Money;
use Nordwerk\PaymentBundle\Domain\PayableResolverInterface;
use Nordwerk\PaymentBundle\Domain\Payment;
use Nordwerk\PaymentBundle\Domain\PaymentEvent;
use Nordwerk\PaymentBundle\Domain\PaymentStatus;
use Nordwerk\PaymentBundle\Domain\RefundResult;
use Nordwerk\PaymentBundle\Domain\RefundStatus;
use Nordwerk\PaymentBundle\Persistence\PaymentRepository;
use Nordwerk\PaymentBundle\Persistence\PaymentService;
use Nordwerk\PaymentBundle\Provider\BankTransferProvider;
use Nordwerk\PaymentBundle\Provider\OnSiteProvider;
use Nordwerk\PaymentBundle\Provider\StripeClientInterface;
use Nordwerk\PaymentBundle\Provider\StripeProvider;
use Nordwerk\PaymentBundle\Settings\PaymentSettings;
use Nordwerk\PaymentBundle\Settings\SecretCipher;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Stripe\Exception\SignatureVerificationException;
use Symfony\Component\HttpFoundation\Request;

final class PaymentProcessingTest extends TestCase
{
    private Connection $db;
    private PaymentService $service;
    private PaymentRepository $repository;
    private PaymentSettings $settings;
    private StripeProvider $stripe;
    private RecordingResolver $resolver;

    /**
     * @var array<string, mixed>|false|null
     */
    private array|false|null $originalSettings = null;
    private string $onlinePayable = '';

    protected function setUp(): void
    {
        $parts = parse_url((string) getenv('DATABASE_URL'));
        if (false === $parts) {
            throw new \RuntimeException('Invalid test database URL.');
        }
        $this->db = DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => $parts['host'] ?? 'db', 'user' => $parts['user'] ?? 'contao', 'password' => $parts['pass'] ?? 'contao', 'dbname' => ltrim($parts['path'] ?? '/contao', '/')]);
        $this->db->beginTransaction();
        $this->repository = new PaymentRepository($this->db);
        $this->settings = new PaymentSettings($this->db, new SecretCipher('unit-test-app-secret'));
        $this->settings->save(true, true, true, 'sk_test_local_fixture', 'whsec_local_fixture');
        $client = $this->createMock(StripeClientInterface::class);
        $this->stripe = new StripeProvider($client, $this->settings);
        $this->resolver = new RecordingResolver();
        $this->service = new PaymentService($this->db, $this->repository, $this->settings, [new BankTransferProvider(), $this->stripe, new OnSiteProvider()], [$this->resolver], new NullLogger());
    }

    private function independentCheckout(): string
    {
        $this->db->rollBack();
        $this->originalSettings = $this->db->fetchAssociative('SELECT * FROM tl_nw_payment_settings WHERE id = 1');
        $this->db->executeStatement('DELETE FROM tl_nw_payment_settings');
        $this->settings->save(true, true, true, 'sk_test_local_fixture', 'whsec_local_fixture');
        $this->onlinePayable = bin2hex(random_bytes(8));

        return $this->onlinePayable;
    }

    public function testOnlineReservationCannotBeRolledBackByCaller(): void
    {
        $this->expectException(\LogicException::class);
        $this->service->start('fixture', 'nested', new Money(1250), 'stripe', 'https://shop.example', 'Order');
    }

    public function testPilotStripeLostCreationResponseKeepsOneCheckout(): void
    {
        $client = $this->createMock(StripeClientInterface::class);
        $sessions = [];
        $client
            ->method('request')
            ->willReturnCallback(
                static function (string $method, string $path, array $parameters, string|null $key) use (&$sessions): array {
                    $first = [] === $sessions;
                    $sessions[$key] ??= ['id' => 'cs_fixture_'.\count($sessions), 'url' => 'https://checkout.example.test/', 'livemode' => false, 'metadata' => $parameters['metadata']];
                    if ($first) {
                        throw new \RuntimeException('simulated lost response');
                    }

                    return $sessions[$key];
                },
            )
        ;
        $service = new PaymentService($this->db, $this->repository, $this->settings, [new StripeProvider($client, $this->settings)], [], new NullLogger());
        $payable = $this->independentCheckout();
        $start = static fn () => $service->start('fixture', $payable, new Money(1250), 'stripe', 'https://shop.example', 'Order');

        try {
            $start();
            $this->fail('First response was supposed to be lost');
        } catch (\RuntimeException $exception) {
            $this->assertSame('simulated lost response', $exception->getMessage());
        }
        $retry = $start();
        $this->assertSame('cs_fixture_0', $retry->reference, json_encode(array_keys($sessions), JSON_THROW_ON_ERROR));
    }

    public function testPilotStripeFailedRefundNeedsReconciliation(): void
    {
        $client = $this->createMock(StripeClientInterface::class);
        $client
            ->method('request')
            ->willReturn(['id' => 'cs_probe', 'url' => 'https://checkout.example.test/', 'livemode' => false])
        ;
        $service = new PaymentService($this->db, $this->repository, $this->settings, [new StripeProvider($client, $this->settings)], [$this->resolver], new NullLogger());
        $payable = $this->independentCheckout();
        $service->start('fixture', $payable, new Money(1000), 'stripe', 'https://shop.example', 'Order');
        $payment = $this->repository->forPayable('fixture', $payable);
        $this->assertNotNull($payment);
        $service->apply('stripe', new PaymentEvent('probe-paid:'.$payable, $payment->id, $payment->reference, PaymentStatus::Paid, $payment->money));
        $service->apply('stripe', new PaymentEvent('probe-refunded:'.$payable, $payment->id, $payment->reference, PaymentStatus::PartiallyRefunded, $payment->money, 200));
        $failure = new RefundResult('re_probe', false, RefundStatus::Failed);
        $service->apply('stripe', new PaymentEvent('probe-reversal:'.$payable, $payment->id, $payment->reference, PaymentStatus::Paid, $payment->money, 0, true, $failure, '', 200));
        $corrected = $this->repository->find($payment->id);
        $this->assertSame(0, $corrected->refundedCents);
        $this->assertTrue($corrected->refundReview);
        $this->assertSame(PaymentStatus::Paid, $corrected->status);
        $this->assertFalse($service->apply('stripe', new PaymentEvent('late-total:'.$payable, $payment->id, $payment->reference, PaymentStatus::PartiallyRefunded, $payment->money, 200)));
        $this->assertSame(1, $this->resolver->paidCalls);
        $this->assertSame(1, $this->resolver->refundCalls);
        $this->expectException(\InvalidArgumentException::class);
        $service->refund($payment->id, new Money(200), bin2hex(random_bytes(32)));
    }

    public function testUnresolvedStripeRefundIsNotPostedAgainAfterWindow(): void
    {
        $payable = $this->independentCheckout();
        $client = $this->createMock(StripeClientInterface::class);
        $client
            ->expects($this->once())
            ->method('request')
            ->willReturn(['id' => 'cs_timeout', 'url' => 'https://checkout.example.test/', 'livemode' => false])
        ;
        $service = new PaymentService($this->db, $this->repository, $this->settings, [new StripeProvider($client, $this->settings)], [], new NullLogger());
        $service->start('fixture', $payable, new Money(1000), 'stripe', 'https://shop.example', 'Order');
        $payment = $this->repository->forPayable('fixture', $payable);
        $this->assertNotNull($payment);
        $service->apply('stripe', new PaymentEvent('timeout-paid:'.$payable, $payment->id, $payment->reference, PaymentStatus::Paid, $payment->money));
        $operation = bin2hex(random_bytes(32));
        $this->db->insert('tl_nw_payment_refund', ['created_at' => time() - 86400, 'payment_id' => $payment->id, 'amount' => 100, 'operation_token' => $operation, 'provider_reference' => '']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Ungeklärte Erstattung');
        $service->refund($payment->id, new Money(100), $operation);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        } elseif (null !== $this->originalSettings) {
            $this->db->executeStatement('DELETE FROM tl_nw_payment_refund WHERE payment_id IN (SELECT id FROM tl_nw_payment WHERE payable_type = ? AND payable_id = ?)', ['fixture', $this->onlinePayable]);
            $this->db->delete('tl_nw_payment', ['payable_type' => 'fixture', 'payable_id' => $this->onlinePayable]);
            $this->db->executeStatement('DELETE FROM tl_nw_payment_settings');
            if (false !== $this->originalSettings) {
                $this->db->insert('tl_nw_payment_settings', $this->originalSettings);
            }
        }
        $this->db->close();
    }

    public function testCronRecognizesFailedAsyncIntentsAndChargesWithoutWebhook(): void
    {
        foreach ([
            [['status' => 'requires_payment_method', 'last_payment_error' => ['code' => 'payment_failed']], PaymentStatus::Failed],
            [['status' => 'canceled'], PaymentStatus::Failed],
            [['status' => 'processing', 'latest_charge' => ['status' => 'failed']], PaymentStatus::Failed],
            [['status' => 'processing', 'latest_charge' => ['status' => 'pending']], PaymentStatus::Pending],
            [['status' => 'requires_payment_method', 'last_payment_error' => null], PaymentStatus::Pending],
        ] as [$intent, $expected]) {
            $payment = $this->create();
            $this->db->update('tl_nw_payment', ['provider' => 'stripe', 'provider_reference' => 'cs_'.$payment->id, 'status' => 'pending', 'created_at' => time() - 700], ['id' => $payment->id]);
            $payment = $this->repository->find($payment->id);
            $client = $this->createMock(StripeClientInterface::class);
            $client
                ->method('request')
                ->willReturn(['id' => $payment->reference, 'metadata' => ['payment_id' => (string) $payment->id], 'amount_total' => $payment->money->cents, 'currency' => 'eur', 'livemode' => false, 'status' => 'complete', 'payment_status' => 'unpaid', 'payment_intent' => $intent])
            ;
            $stripe = new StripeProvider($client, $this->settings);
            $this->assertSame($expected, $stripe->fetchSnapshot($payment)->status);
            $service = new PaymentService($this->db, $this->repository, $this->settings, [new BankTransferProvider(), $stripe, new OnSiteProvider()], [], new NullLogger());
            $service->reconcile();
            $this->assertSame($expected, $this->repository->find($payment->id)->status);
        }
    }

    public function testDuplicateAndLateEventsDoNotRepeatPaidCallback(): void
    {
        $payment = $this->create();
        $paid = $this->paidEvent($payment, 'paid-event');
        $this->assertTrue($this->service->apply('bank_transfer', $paid));
        $this->assertFalse($this->service->apply('bank_transfer', $paid));
        $this->assertFalse($this->service->apply('bank_transfer', new PaymentEvent('late-expiry', $payment->id, $payment->reference, PaymentStatus::Expired, $payment->money)));
        $this->assertSame(1, $this->resolver->paidCalls);
        $this->assertSame(PaymentStatus::Paid, $this->repository->find($payment->id)->status);
        $this->assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM tl_nw_payment_event WHERE payment_id = ?', [$payment->id]));
    }

    public function testMismatchedAmountIsRejectedWithoutAnAuditEntry(): void
    {
        $payment = $this->create();

        try {
            $this->service->apply('bank_transfer', new PaymentEvent('forged-amount', $payment->id, $payment->reference, PaymentStatus::Paid, new Money(1)));
            $this->fail('Amount mismatch was accepted.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM tl_nw_payment_event WHERE payment_id = ?', [$payment->id]));
        }
    }

    public function testRefundRetryAndCumulativeRefundsAreIdempotent(): void
    {
        $payment = $this->create();
        $this->service->apply('bank_transfer', $this->paidEvent($payment, 'paid-event'));
        $operation = str_repeat('b', 64);
        $this->service->refund($payment->id, new Money(100), $operation);
        $this->service->refund($payment->id, new Money(100), $operation);
        $this->assertSame(100, $this->repository->find($payment->id)->refundedCents);
        $this->service->refund($payment->id, new Money(100), str_repeat('c', 64));
        $this->assertSame(200, $this->repository->find($payment->id)->refundedCents);
        $this->assertSame(2, $this->resolver->refundCalls);
        $this->service->refund($payment->id, new Money(800), str_repeat('d', 64));
        $this->assertSame(PaymentStatus::Refunded, $this->repository->find($payment->id)->status);
        $this->assertFalse($this->service->apply('bank_transfer', $this->paidEvent($payment, 'late-paid')));
    }

    public function testSignaturesRequireUntamperedPayloadAndRecentTimestamp(): void
    {
        $raw = json_encode(['id' => 'evt_fixture', 'object' => 'event', 'type' => 'checkout.session.completed', 'livemode' => false, 'data' => ['object' => ['id' => 'cs_fixture', 'object' => 'checkout.session', 'metadata' => ['payment_id' => '1'], 'amount_total' => 1000, 'currency' => 'eur', 'livemode' => false, 'payment_status' => 'unpaid']]], JSON_THROW_ON_ERROR);
        $request = $this->signed($raw, time());
        $this->assertSame(PaymentStatus::Pending, $this->stripe->parseWebhook($request)->status);

        foreach ([$this->signed($raw, time() - 601), $this->signed($raw, time() + 601), $this->signed($raw.' ', time(), $raw)] as $invalid) {
            try {
                $this->stripe->parseWebhook($invalid);
                $this->fail('Invalid signature was accepted.');
            } catch (SignatureVerificationException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testRefundBeforePaidEventStillDeliversBothResolverNotificationsOnce(): void
    {
        $payment = $this->create();
        $refund = new PaymentEvent('early-refund', $payment->id, $payment->reference, PaymentStatus::PartiallyRefunded, $payment->money, 100);
        $this->assertTrue($this->service->apply('bank_transfer', $refund));
        $this->assertSame(1, $this->resolver->paidCalls);
        $this->assertSame(1, $this->resolver->refundCalls);
        $this->assertFalse($this->service->apply('bank_transfer', $this->paidEvent($payment, 'delayed-paid')));
        $this->assertFalse($this->service->apply('bank_transfer', $refund));
        $this->assertSame(PaymentStatus::PartiallyRefunded, $this->repository->find($payment->id)->status);
    }

    public function testEventAuditCannotBeModifiedEvenThroughSql(): void
    {
        $payment = $this->create();
        $this->service->apply('bank_transfer', $this->paidEvent($payment, 'audit-protection'));
        $this->expectException(DriverException::class);
        $this->db->executeStatement('UPDATE tl_nw_payment_event SET status = status WHERE payment_id = ?', [$payment->id]);
    }

    public function testOnSitePaymentIsOptInAndConfirmedBySeller(): void
    {
        $payable = bin2hex(random_bytes(8));
        $this->assertArrayNotHasKey('on_site', $this->service->methods());

        try {
            $this->service->start('fixture', $payable, new Money(1250), 'on_site', 'https://example.test', 'Fixture');
            $this->fail('Disabled on-site payment was started.');
        } catch (\InvalidArgumentException) {
        }

        $this->settings->saveOnSite(true, 'https://paypal.me/hofladen');
        $this->assertSame('hofladen', $this->settings->payPalMe());
        $this->assertSame('on_site', array_key_last($this->service->methods()));
        $result = $this->service->start('fixture', $payable, new Money(1250), 'on_site', 'https://example.test', 'Fixture');
        $this->assertNull($result->redirectUrl);
        $payment = $this->repository->forPayable('fixture', $payable);
        $this->assertNotNull($payment);
        $this->assertSame('on_site:'.$payment->id, $payment->reference);

        // Nobody pays on site within ten minutes; the cron must not touch it.
        $this->db->update('tl_nw_payment', ['created_at' => time() - 86400], ['id' => $payment->id]);
        $this->service->reconcile();
        $this->assertSame(PaymentStatus::Open, $this->repository->find($payment->id)->status);

        $this->service->confirmManual($payment->id);
        $this->assertSame(PaymentStatus::Paid, $this->repository->find($payment->id)->status);
        $this->assertSame(1, $this->resolver->paidCalls);
        $refund = $this->service->refund($payment->id, new Money(250), str_repeat('c', 64));
        $this->assertTrue($refund->succeeded);
        $this->assertSame(PaymentStatus::PartiallyRefunded, $this->repository->find($payment->id)->status);

        $this->settings->saveOnSite(false, '');
        $this->assertArrayNotHasKey('on_site', $this->service->methods());
        $this->assertSame('', $this->settings->payPalMe());
    }

    public function testCronConfirmsOldPaymentsAndLeavesFreshPaymentsAlone(): void
    {
        $client = $this->createMock(StripeClientInterface::class);
        $session = [];
        $client
            ->method('request')
            ->willReturnCallback(
                static function (string $method, string $path, array $parameters, string|null $idempotencyKey) use (&$session): array {
                    if ('post' === $method) {
                        $session = ['id' => 'cs_fixture', 'url' => 'https://checkout.example.test', 'livemode' => false, 'metadata' => $parameters['metadata'], 'amount_total' => 1000, 'currency' => 'eur', 'status' => 'complete', 'payment_status' => 'paid'];
                        self::assertSame('payment', $parameters['mode']);
                        self::assertMatchesRegularExpression('/^checkout:[a-f0-9]{64}$/D', (string) $idempotencyKey);
                        self::assertArrayNotHasKey('automatic_payment_methods', $parameters);
                        self::assertArrayNotHasKey('payment_method_types', $parameters);
                    }

                    return $session;
                },
            )
        ;
        $service = new PaymentService($this->db, $this->repository, $this->settings, [new BankTransferProvider(), new StripeProvider($client, $this->settings), new OnSiteProvider()], [$this->resolver], new NullLogger());
        $payable = $this->independentCheckout();
        $service->start('fixture', $payable, new Money(1000), 'stripe', 'https://example.test', 'Fixture');
        $payment = $this->repository->forPayable('fixture', $payable);
        $this->assertNotNull($payment);
        $service->reconcile();
        $this->assertSame(PaymentStatus::Open, $this->repository->find($payment->id)->status);
        $this->db->update('tl_nw_payment', ['created_at' => time() - 601], ['id' => $payment->id]);
        $service->reconcile();
        $this->assertSame(PaymentStatus::Paid, $this->repository->find($payment->id)->status);
        $this->assertSame(1, $this->resolver->paidCalls);
    }

    public function testProviderStatusIncludesExternalPartialRefunds(): void
    {
        $client = $this->createMock(StripeClientInterface::class);
        $client
            ->method('request')
            ->willReturn(['id' => 'cs_fixture', 'livemode' => false, 'metadata' => ['payment_id' => '1'], 'amount_total' => 1000, 'currency' => 'eur', 'payment_status' => 'paid', 'payment_intent' => ['latest_charge' => ['amount_refunded' => 100]]])
        ;
        $stripe = new StripeProvider($client, $this->settings);
        $payment = new Payment(1, 'fixture', 'external-refund', new Money(1000), 'stripe', 'cs_fixture', PaymentStatus::Paid);
        $this->assertSame(PaymentStatus::PartiallyRefunded, $stripe->fetchStatus($payment));
        $this->assertSame(100, $stripe->fetchSnapshot($payment)->refundedCents);
    }

    public function testSignedAsyncCheckoutEventsUseTheirActualPaymentOutcome(): void
    {
        foreach (['checkout.session.async_payment_succeeded' => PaymentStatus::Paid, 'checkout.session.async_payment_failed' => PaymentStatus::Failed, 'checkout.session.expired' => PaymentStatus::Expired] as $type => $status) {
            $raw = json_encode(['id' => 'evt_'.$status->value, 'object' => 'event', 'type' => $type, 'livemode' => false, 'data' => ['object' => ['id' => 'cs_fixture', 'object' => 'checkout.session', 'metadata' => ['payment_id' => '1'], 'amount_total' => 1000, 'currency' => 'eur', 'livemode' => false, 'payment_status' => 'unpaid']]], JSON_THROW_ON_ERROR);
            $this->assertSame($status, $this->stripe->parseWebhook($this->signed($raw, time()))->status);
        }
    }

    public function testCheckoutRetriesReuseReferenceEvenAfterProviderKeysExpire(): void
    {
        $client = $this->createMock(StripeClientInterface::class);
        $posts = 0;
        $session = [];
        $client
            ->method('request')
            ->willReturnCallback(
                static function (string $method, string $path, array $parameters) use (&$posts, &$session): array {
                    if ('post' === $method) {
                        ++$posts;
                        $session = ['id' => 'cs_retry_'.$posts, 'url' => 'https://checkout.example.test/'.$posts, 'livemode' => false, 'metadata' => $parameters['metadata'], 'amount_total' => 1000, 'currency' => 'eur', 'status' => 'open', 'payment_status' => 'unpaid'];
                    }

                    return $session;
                },
            )
        ;
        $service = new PaymentService($this->db, $this->repository, $this->settings, [new BankTransferProvider(), new StripeProvider($client, $this->settings), new OnSiteProvider()], [], new NullLogger());
        $payable = $this->independentCheckout();
        $first = $service->start('fixture', $payable, new Money(1000), 'stripe', 'https://example.test', 'Fixture');
        $retry = $service->start('fixture', $payable, new Money(1000), 'stripe', 'https://example.test', 'Fixture');
        $this->assertSame($first->reference, $retry->reference);
        $this->assertSame($first->redirectUrl, $retry->redirectUrl);
        $payment = $this->repository->forPayable('fixture', $payable);
        $this->assertNotNull($payment);
        $this->db->update('tl_nw_payment', ['status' => 'pending', 'created_at' => time() - 259200], ['id' => $payment->id]);
        $pending = $service->start('fixture', $payable, new Money(1000), 'stripe', 'https://example.test', 'Fixture');
        $this->assertSame('https://example.test/_nw/payment/return/'.$payment->token, $pending->redirectUrl);
        $this->assertSame(1, $posts);
        $this->assertSame($first->reference, $this->repository->find($payment->id)->reference);
    }

    private function signed(string $raw, int $timestamp, string|null $signedRaw = null): Request
    {
        $signature = hash_hmac('sha256', $timestamp.'.'.($signedRaw ?? $raw), 'whsec_local_fixture');

        return Request::create('/_nw/payment/webhook/stripe', 'POST', server: ['HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature], content: $raw);
    }

    private function create(): Payment
    {
        $this->service->start('fixture', bin2hex(random_bytes(8)), new Money(1000), 'bank_transfer', 'https://example.test', 'Fixture');

        return $this->repository->find((int) $this->db->fetchOne("SELECT MAX(id) FROM tl_nw_payment WHERE payable_type = 'fixture'"));
    }

    private function paidEvent(Payment $payment, string $id): PaymentEvent
    {
        return new PaymentEvent($id, $payment->id, $payment->reference, PaymentStatus::Paid, $payment->money);
    }
}

final class RecordingResolver implements PayableResolverInterface
{
    public int $paidCalls = 0;
    public int $refundCalls = 0;

    public function supports(string $payableType): bool
    {
        return 'fixture' === $payableType;
    }

    public function paid(Payment $payment): void
    {
        ++$this->paidCalls;
    }

    public function refunded(Payment $payment, int $previousRefundedCents): void
    {
        ++$this->refundCalls;
    }
}
