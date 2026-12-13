<?php

declare(strict_types=1);

namespace Tests\Tmonier\SyliusBulkActionsPlugin\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\CoreBundle\Fixture\Factory\OrderExampleFactory;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Component\Core\Model\ShippingMethodInterface;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\Core\OrderPaymentStates;
use Sylius\Component\Core\OrderShippingStates;
use Sylius\Component\Payment\PaymentTransitions;
use Sylius\Resource\Factory\FactoryInterface;

/**
 * The data the tests need: found in the random Sylius fixtures, or created when the draw did not
 * provide it (US-322). A test never skips for a missing fixture.
 */
trait FixtureDataTrait
{
    /**
     * Placed orders (state "new") in a payment state.
     *
     * @param list<int> $excludedIds
     *
     * @return list<OrderInterface>
     */
    private function newOrders(int $count, ?string $paymentState = null, array $excludedIds = []): array
    {
        $orders = $this->findNewOrders($count, $paymentState, $excludedIds);
        for ($missing = $count - count($orders); $missing > 0; --$missing) {
            $this->createPlacedOrder(OrderPaymentStates::STATE_PAID === $paymentState);
        }
        $orders = $this->findNewOrders($count, $paymentState, $excludedIds);
        self::assertGreaterThanOrEqual($count, count($orders), 'Not enough placed orders.');

        return $orders;
    }

    /**
     * @param list<int> $excludedIds
     *
     * @return list<OrderInterface>
     */
    private function findNewOrders(int $count, ?string $paymentState, array $excludedIds): array
    {
        $queryBuilder = $this->fixtureManager()->createQueryBuilder()
            ->select('o')
            ->from(OrderInterface::class, 'o')
            ->andWhere('o.state = :state')
            ->setParameter('state', OrderInterface::STATE_NEW)
            ->orderBy('o.id', 'ASC')
            ->setMaxResults($count)
        ;
        if (null !== $paymentState) {
            $queryBuilder->andWhere('o.paymentState = :paymentState')->setParameter('paymentState', $paymentState);
        }
        if ([] !== $excludedIds) {
            $queryBuilder->andWhere('o.id NOT IN (:excluded)')->setParameter('excluded', $excludedIds);
        }

        /** @var list<OrderInterface> $orders */
        $orders = $queryBuilder->getQuery()->getResult();

        return $orders;
    }

    private function newPayment(): PaymentInterface
    {
        $payment = $this->findNewPayment();
        if (null === $payment) {
            $this->createPlacedOrder();
            $payment = $this->findNewPayment();
        }
        self::assertNotNull($payment, 'No payment awaiting completion.');

        return $payment;
    }

    private function findNewPayment(): ?PaymentInterface
    {
        /** @var PaymentInterface|null $payment */
        $payment = $this->fixtureManager()->createQueryBuilder()
            ->select('p')
            ->from(PaymentInterface::class, 'p')
            ->innerJoin('p.order', 'o')
            ->andWhere('p.state = :state')
            ->andWhere('o.state = :orderState')
            ->setParameter('state', PaymentInterface::STATE_NEW)
            ->setParameter('orderState', OrderInterface::STATE_NEW)
            ->orderBy('p.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        return $payment;
    }

    /**
     * Ready shipments of placed orders. The random fixtures only create a shipment when a shipping
     * method covers the country of the order (US-319): the missing ones are created here.
     *
     * @return list<ShipmentInterface>
     */
    private function readyShipments(int $count): array
    {
        $shipments = $this->findReadyShipments($count);
        for ($missing = $count - count($shipments); $missing > 0; --$missing) {
            $this->createReadyShipment();
        }
        $shipments = $this->findReadyShipments($count);
        self::assertCount($count, $shipments, 'Not enough ready shipments.');

        return $shipments;
    }

    /** @return list<ShipmentInterface> one ready shipment per order, the orders being distinct */
    private function readyShipmentsOfDistinctOrders(int $count): array
    {
        $shipments = $this->distinctOrderShipments();
        for ($missing = $count - count($shipments); $missing > 0; --$missing) {
            $this->createReadyShipment();
        }
        $shipments = $this->distinctOrderShipments();
        self::assertGreaterThanOrEqual($count, count($shipments), 'Not enough orders ready to ship.');

        return array_slice(array_values($shipments), 0, $count);
    }

    /** @return array<string, ShipmentInterface> the first ready shipment of each order, by order number */
    private function distinctOrderShipments(): array
    {
        $shipments = [];
        foreach ($this->findReadyShipments(null) as $shipment) {
            $shipments[(string) $shipment->getOrder()?->getNumber()] ??= $shipment;
        }

        return $shipments;
    }

    /** @return list<ShipmentInterface> */
    private function findReadyShipments(?int $count): array
    {
        /** @var list<ShipmentInterface> $shipments */
        $shipments = $this->fixtureManager()->createQueryBuilder()
            ->select('s')
            ->from(ShipmentInterface::class, 's')
            ->innerJoin('s.order', 'o')
            ->andWhere('s.state = :state')
            ->andWhere('o.state = :orderState')
            ->setParameter('state', ShipmentInterface::STATE_READY)
            ->setParameter('orderState', OrderInterface::STATE_NEW)
            ->orderBy('s.id', 'ASC')
            ->setMaxResults($count)
            ->getQuery()
            ->getResult()
        ;

        return $shipments;
    }

    private function createReadyShipment(): void
    {
        $entityManager = $this->fixtureManager();
        /** @var list<OrderInterface> $orders */
        $orders = $entityManager->createQueryBuilder()
            ->select('o')
            ->from(OrderInterface::class, 'o')
            ->leftJoin('o.shipments', 's')
            ->andWhere('o.state = :state')
            ->andWhere('s.id IS NULL')
            ->setParameter('state', OrderInterface::STATE_NEW)
            ->orderBy('o.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getResult()
        ;
        if ([] === $orders) {
            // The new placed order comes with a ready shipment.
            $this->createPlacedOrder();

            return;
        }
        $this->addReadyShipment($orders[0]);
        $entityManager->flush();
    }

    private function addReadyShipment(OrderInterface $order): void
    {
        $method = $this->fixtureManager()->getRepository(ShippingMethodInterface::class)->findOneBy([], ['id' => 'ASC']);
        self::assertNotNull($method, 'No shipping method.');

        /** @var FactoryInterface<ShipmentInterface> $shipmentFactory */
        $shipmentFactory = self::getContainer()->get('sylius.factory.shipment');
        $shipment = $shipmentFactory->createNew();
        $shipment->setMethod($method);
        $shipment->setState(ShipmentInterface::STATE_READY);
        foreach ($order->getItemUnits() as $unit) {
            $shipment->addUnit($unit);
        }
        $order->addShipment($shipment);
    }

    /** @return list<CustomerInterface> */
    private function customers(int $count, bool $withAccount = false): array
    {
        $customers = $this->findCustomers($count, $withAccount);
        for ($missing = $count - count($customers); $missing > 0; --$missing) {
            $this->createCustomer($withAccount);
        }
        $customers = $this->findCustomers($count, $withAccount);
        self::assertGreaterThanOrEqual($count, count($customers), 'Not enough customers.');

        return $customers;
    }

    /** @return list<CustomerInterface> */
    private function findCustomers(int $count, bool $withAccount): array
    {
        $queryBuilder = $this->fixtureManager()->createQueryBuilder()
            ->select('c')
            ->from(CustomerInterface::class, 'c')
            ->orderBy('c.id', 'ASC')
            ->setMaxResults($count)
        ;
        if ($withAccount) {
            $queryBuilder->innerJoin('c.user', 'u');
        }

        /** @var list<CustomerInterface> $customers */
        $customers = $queryBuilder->getQuery()->getResult();

        return $customers;
    }

    private function createCustomer(bool $withAccount): void
    {
        $email = sprintf('fixture.%s@example.com', bin2hex(random_bytes(6)));
        /** @var FactoryInterface<CustomerInterface> $customerFactory */
        $customerFactory = self::getContainer()->get('sylius.factory.customer');
        $customer = $customerFactory->createNew();
        $customer->setEmail($email);
        if ($withAccount) {
            /** @var FactoryInterface<ShopUserInterface> $userFactory */
            $userFactory = self::getContainer()->get('sylius.factory.shop_user');
            $user = $userFactory->createNew();
            $user->setUsername($email);
            $user->setPlainPassword('fixture-password');
            $user->setEnabled(true);
            $customer->setUser($user);
        }
        $this->fixtureManager()->persist($customer);
        $this->fixtureManager()->flush();
    }

    /** The way the Sylius fixtures create an order, with a random customer and country: placed, payment awaiting completion. */
    private function createPlacedOrder(bool $paid = false): OrderInterface
    {
        /** @var OrderExampleFactory $orderFactory */
        $orderFactory = self::getContainer()->get('sylius.fixture.example_factory.order');
        $order = $orderFactory->create();
        $this->fixtureManager()->persist($order);
        // Without a shipping method for its country the order has no shipment and a paid one would be fulfilled.
        if ($order->getShipments()->isEmpty()) {
            $this->addReadyShipment($order);
            $order->setShippingState(OrderShippingStates::STATE_READY);
        }
        if ($paid) {
            /** @var StateMachineInterface $stateMachine */
            $stateMachine = self::getContainer()->get('sylius_abstraction.state_machine');
            foreach ($order->getPayments() as $payment) {
                $stateMachine->apply($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_COMPLETE);
            }
        }
        $this->fixtureManager()->flush();
        $this->assertCreatedOrder($order, $paid);

        return $order;
    }

    private function assertCreatedOrder(OrderInterface $order, bool $paid): void
    {
        $payments = [];
        foreach ($order->getPayments() as $payment) {
            $payments[] = sprintf('%s:%d', $payment->getState(), $payment->getAmount());
        }
        $description = sprintf(
            'created order: state %s, payment state %s, shipping state %s, checkout state %s, total %d, payments [%s], shipments %d',
            $order->getState(),
            $order->getPaymentState(),
            $order->getShippingState(),
            $order->getCheckoutState(),
            $order->getTotal(),
            implode(', ', $payments),
            $order->getShipments()->count(),
        );
        self::assertSame(OrderInterface::STATE_NEW, $order->getState(), $description);
        self::assertSame($paid ? OrderPaymentStates::STATE_PAID : OrderPaymentStates::STATE_AWAITING_PAYMENT, $order->getPaymentState(), $description);
    }

    private function fixtureManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');

        return $entityManager;
    }
}
