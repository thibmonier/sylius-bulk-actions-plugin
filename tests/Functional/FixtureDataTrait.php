<?php

declare(strict_types=1);

namespace Tests\Tmonier\SyliusBulkActionsPlugin\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Component\Core\Model\ShippingMethodInterface;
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
        self::assertGreaterThanOrEqual($count, count($orders), 'Not enough placed orders.');

        return $orders;
    }

    private function newPayment(): PaymentInterface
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
        self::assertNotNull($payment, 'No payment awaiting completion.');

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
        while (count($shipments) < $count) {
            $this->createReadyShipment();
            $shipments = $this->findReadyShipments($count);
        }

        return $shipments;
    }

    /** @return list<ShipmentInterface> one ready shipment per order, the orders being distinct */
    private function readyShipmentsOfDistinctOrders(int $count): array
    {
        $shipments = $this->distinctOrderShipments();
        while (count($shipments) < $count) {
            $this->createReadyShipment();
            $shipments = $this->distinctOrderShipments();
        }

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
        self::assertNotSame([], $orders, 'No placed order without shipment.');
        $method = $entityManager->getRepository(ShippingMethodInterface::class)->findOneBy([], ['id' => 'ASC']);
        self::assertNotNull($method, 'No shipping method.');

        /** @var FactoryInterface<ShipmentInterface> $shipmentFactory */
        $shipmentFactory = self::getContainer()->get('sylius.factory.shipment');
        $shipment = $shipmentFactory->createNew();
        $shipment->setMethod($method);
        $shipment->setState(ShipmentInterface::STATE_READY);
        foreach ($orders[0]->getItemUnits() as $unit) {
            $shipment->addUnit($unit);
        }
        $orders[0]->addShipment($shipment);
        $entityManager->flush();
    }

    /** @return list<CustomerInterface> */
    private function customers(int $count, bool $withAccount = false): array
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
        self::assertGreaterThanOrEqual($count, count($customers), 'Not enough customers.');

        return $customers;
    }

    private function fixtureManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');

        return $entityManager;
    }
}
