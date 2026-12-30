<?php

declare(strict_types=1);

function refill_prediction_dates_by_customer(PDO $pdo, ?int $customerId = null): array
{
    $customerFilter = $customerId === null
        ? ''
        : 'AND o.customer_id = :customer_id';
    $statement = $pdo->prepare(
        "SELECT o.customer_id, DATE(o.order_date) AS order_day
         FROM orders o
         WHERE o.customer_id IS NOT NULL
           {$customerFilter}
           AND (
               (o.order_type = 'Delivery' AND o.delivery_status = 'Completed')
               OR (o.order_type = 'Walk-in' AND o.delivery_status = 'Not Applicable')
           )
           AND EXISTS (
               SELECT 1
               FROM order_items oi
               INNER JOIN products p ON p.product_id = oi.product_id
               WHERE oi.order_id = o.order_id
                 AND oi.quantity > 0
                 AND p.water_type IN ('Purified', 'Mineral', 'Alkaline')
                 AND p.container_type IN ('Round', 'Slim')
                 AND oi.container_type IN ('Round', 'Slim')
           )
         GROUP BY o.customer_id, DATE(o.order_date)
         ORDER BY o.customer_id, order_day"
    );
    if ($customerId !== null) {
        $statement->execute(['customer_id' => $customerId]);
        return array_map(
            static function (array $row): string {
                return (string) $row['order_day'];
            },
            $statement->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    $statement->execute();
    $datesByCustomer = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $datesByCustomer[(int) $row['customer_id']][] = (string) $row['order_day'];
    }

    return $datesByCustomer;
}

function refill_prediction_summary(
    array $completedOrderDates,
    ?float $fallbackAverageDays = null,
    ?string $fallbackLastDate = null,
    ?string $fallbackPredictedDate = null
): array
{
    $lastDate = $completedOrderDates !== []
        ? (string) end($completedOrderDates)
        : $fallbackLastDate;
    $averageDays = $fallbackAverageDays;
    $predictedDate = $fallbackPredictedDate;

    if (count($completedOrderDates) >= 2) {
        $intervalTotal = 0;
        for ($index = 1; $index < count($completedOrderDates); $index++) {
            $previous = new DateTimeImmutable((string) $completedOrderDates[$index - 1]);
            $current = new DateTimeImmutable((string) $completedOrderDates[$index]);
            $intervalTotal += (int) $previous->diff($current)->days;
        }
        $averageDays = round($intervalTotal / (count($completedOrderDates) - 1), 2);
    }
    if ($averageDays !== null && $averageDays > 9999.99) {
        $averageDays = 9999.99;
    }

    if ($lastDate !== null && $averageDays !== null && $averageDays > 0) {
        $daysUntilRefill = max(1, (int) ceil($averageDays));
        $predictedDate = (new DateTimeImmutable($lastDate))
            ->modify('+' . $daysUntilRefill . ' days')
            ->format('Y-m-d');
    }

    return [
        'last_refill_date' => $lastDate,
        'average_refill_days' => $averageDays,
        'next_predicted_refill_date' => $predictedDate,
    ];
}

function refresh_customer_refill_prediction(PDO $pdo, int $customerId): ?array
{
    $customerStatement = $pdo->prepare(
        'SELECT average_refill_days
         FROM customers
         WHERE customer_id = :customer_id
         FOR UPDATE'
    );
    $customerStatement->execute(['customer_id' => $customerId]);
    $customer = $customerStatement->fetch(PDO::FETCH_ASSOC);
    if ($customer === false) {
        return null;
    }

    $fallbackAverageDays = $customer['average_refill_days'] === null
        ? null
        : (float) $customer['average_refill_days'];
    $summary = refill_prediction_summary(
        refill_prediction_dates_by_customer($pdo, $customerId),
        $fallbackAverageDays
    );
    $averageDays = $summary['average_refill_days'];

    $update = $pdo->prepare(
        'UPDATE customers
         SET last_refill_date = :last_refill_date,
             average_refill_days = :average_refill_days,
             next_predicted_refill_date = :next_predicted_refill_date
         WHERE customer_id = :customer_id'
    );
    $update->execute([
        'last_refill_date' => $summary['last_refill_date'],
        'average_refill_days' => $averageDays === null
            ? null
            : number_format($averageDays, 2, '.', ''),
        'next_predicted_refill_date' => $summary['next_predicted_refill_date'],
        'customer_id' => $customerId,
    ]);

    return $summary;
}
