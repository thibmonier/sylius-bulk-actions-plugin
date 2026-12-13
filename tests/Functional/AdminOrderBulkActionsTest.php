<?php

declare(strict_types=1);

namespace Tests\Tmonier\SyliusBulkActionsPlugin\Functional;

use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\OrderItemUnitInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Component\Core\OrderPaymentStates;
use Sylius\Component\Core\OrderShippingStates;
use Sylius\Component\Order\OrderTransitions;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Bulk actions applying state machine transitions: orders, payments, shipments. */
final class AdminOrderBulkActionsTest extends WebTestCase
{
    use BulkActionsTestTrait;
    use FixtureDataTrait;

    protected function setUp(): void
    {
        $this->setUpClient();
    }

    protected function tearDown(): void
    {
        $this->tearDownClient();
        parent::tearDown();
    }

    public function testTheOrderPaymentAndShipmentGridsOfferTheBulkActions(): void
    {
        $this->loginAdmin();
        $this->readyShipments(1);

        foreach (['/admin/orders/' => 'order_cancel', '/admin/payments/' => 'payment_complete', '/admin/shipments/' => 'shipment_ship'] as $url => $code) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter(sprintf('[data-test-tmonier-bulk-action="%s"]', $code)), $url);
            self::assertGreaterThan(0, $crawler->filter('input[data-check-all-group="index"]')->count(), $url);
        }
    }

    public function testTheShipmentGridOffersTheBulkActionWhenTheFixturesCreatedNoShipment(): void
    {
        $this->loginAdmin();
        // US-319: the random fixtures only create a shipment when a shipping method covers the country of the order.
        $this->removeAllShipments();
        $this->readyShipments(1);

        $crawler = $this->client->request('GET', '/admin/shipments/');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-test-tmonier-bulk-action="shipment_ship"]'));
    }

    public function testItCancelsOrdersAndSkipsTheOnesThatCannotBeCancelled(): void
    {
        $this->loginAdmin();
        [$first, $second] = $this->newOrders(2);
        // Random fixtures: the payments may be paid and the shipments shipped, which cannot be cancelled.
        foreach ($first->getPayments() as $payment) {
            $payment->setState(PaymentInterface::STATE_NEW);
        }
        foreach ($first->getShipments() as $shipment) {
            $shipment->setState(ShipmentInterface::STATE_READY);
        }
        $first->setPaymentState(OrderPaymentStates::STATE_AWAITING_PAYMENT);
        $first->setShippingState(OrderShippingStates::STATE_READY);
        $this->stateMachine()->apply($second, OrderTransitions::GRAPH, OrderTransitions::TRANSITION_CANCEL);
        $this->entityManager()->flush();

        $crawler = $this->runBulkAction('order_cancel', [$this->idOf($first), $this->idOf($second)], [], '/admin/orders/');

        self::assertSame(['Cancel: 1 updated, 1 skipped, 0 failed.'], $this->flashes($crawler));
        self::assertSame([sprintf('#%s: Not possible in the current state.', $second->getNumber())], $this->reportRows($crawler, 'skipped'));
        $this->entityManager()->clear();
        $first = $this->reloadOrder($first);
        self::assertSame(OrderInterface::STATE_CANCELLED, $first->getState());
        // The state machine callbacks ran: payments and shipments are cancelled too.
        foreach ($first->getPayments() as $payment) {
            self::assertSame(PaymentInterface::STATE_CANCELLED, $payment->getState());
        }
        foreach ($first->getShipments() as $shipment) {
            self::assertSame(ShipmentInterface::STATE_CANCELLED, $shipment->getState());
        }
    }

    public function testItMarksPaymentsAsPaid(): void
    {
        $this->loginAdmin();
        $payment = $this->newPayment();
        $order = $payment->getOrder();
        self::assertInstanceOf(OrderInterface::class, $order);

        $crawler = $this->runBulkAction('payment_complete', [$this->idOf($payment)], [], '/admin/payments/');

        self::assertSame(['Mark as paid: 1 updated, 0 skipped, 0 failed.'], $this->flashes($crawler));
        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(PaymentInterface::class, $this->idOf($payment));
        self::assertInstanceOf(PaymentInterface::class, $reloaded);
        self::assertSame(PaymentInterface::STATE_COMPLETED, $reloaded->getState());
        self::assertSame(OrderPaymentStates::STATE_PAID, $this->reloadOrder($order)->getPaymentState());
    }

    public function testItMarksTheOpenPaymentOfOrdersAsPaidFromTheOrderGrid(): void
    {
        $this->loginAdmin();
        $payment = $this->newPayment();
        $order = $payment->getOrder();
        self::assertInstanceOf(OrderInterface::class, $order);
        [$paid] = $this->newOrders(1, OrderPaymentStates::STATE_PAID, [$this->idOf($order)]);

        $crawler = $this->runBulkAction('order_payment_complete', [$this->idOf($order), $this->idOf($paid)], [], '/admin/orders/');

        self::assertSame(['Mark as paid: 1 updated, 1 skipped, 0 failed.'], $this->flashes($crawler));
        self::assertSame([sprintf('#%s: No payment to complete.', $paid->getNumber())], $this->reportRows($crawler, 'skipped'));
        $this->entityManager()->clear();
        self::assertSame(OrderPaymentStates::STATE_PAID, $this->reloadOrder($order)->getPaymentState());
    }

    public function testItShipsShipmentsAndSendsTheShipmentConfirmationEmail(): void
    {
        $this->loginAdmin();
        [$ready, $shipped] = $this->readyShipments(2);
        $this->stateMachine()->apply($shipped, 'sylius_shipment', 'ship');
        $this->entityManager()->flush();
        $customerEmail = (string) $ready->getOrder()?->getCustomer()?->getEmail();

        $this->submitBulkAction('shipment_ship', [$this->idOf($ready), $this->idOf($shipped)], [], '/admin/shipments/');

        // Sent by the "sylius.shipment.post_ship" listener, exactly like the single "Ship" action.
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailAddressContains($email, 'To', $customerEmail);

        $crawler = $this->client->followRedirect();
        self::assertSame(['Ship (without tracking code): 1 updated, 1 skipped, 0 failed.'], $this->flashes($crawler));
        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(ShipmentInterface::class, $this->idOf($ready));
        self::assertInstanceOf(ShipmentInterface::class, $reloaded);
        self::assertSame(ShipmentInterface::STATE_SHIPPED, $reloaded->getState());
        self::assertNotNull($reloaded->getShippedAt());
    }

    private function removeAllShipments(): void
    {
        $entityManager = $this->entityManager();
        $entityManager->createQuery(sprintf('UPDATE %s u SET u.shipment = NULL', OrderItemUnitInterface::class))->execute();
        $entityManager->createQuery(sprintf('DELETE FROM %s s', ShipmentInterface::class))->execute();
        $entityManager->clear();
    }

    private function reloadOrder(OrderInterface $order): OrderInterface
    {
        $reloaded = $this->entityManager()->find(OrderInterface::class, $this->idOf($order));
        self::assertInstanceOf(OrderInterface::class, $reloaded);

        return $reloaded;
    }

    private function stateMachine(): StateMachineInterface
    {
        /** @var StateMachineInterface $stateMachine */
        $stateMachine = self::getContainer()->get('sylius_abstraction.state_machine');

        return $stateMachine;
    }
}
