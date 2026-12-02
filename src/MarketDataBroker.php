<?php

interface MarketDataBroker
{
    public function downloadMasterCsv($segName);
    public function getQuotes($segment, array $tokens, $kind = 'ltp'): array;
}
