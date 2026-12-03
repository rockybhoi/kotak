<?php

interface OrderBroker
{
    public function placeOrder($tradingSymbol, $qty, $transactionType, $orderType = 'MKT', $price = '0', $triggerPrice = '0', $segment = 'nse_cm');
    public function getOrderDetail($orderId): ?array;
    public function cancelOrder($orderId);
    public function modifyOrder($orderId, $tradingSymbol, $qty, $newTriggerPrice, $orderType = 'SL-M', $segment = 'nse_cm', $transactionType = 'S', $price = '0');
}
