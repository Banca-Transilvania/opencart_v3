<?php
namespace BtIpay\Opencart\Sdk;

use BTransilvania\Api\Logger\SdkLogger;

class NullLogger extends SdkLogger
{
    public function log($level, $message, array $context = [])
    {
    }
}
