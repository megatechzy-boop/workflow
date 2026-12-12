<?php

namespace App\Support;

use Illuminate\Log\Logger;
use Monolog\Formatter\LineFormatter;
use Monolog\LogRecord;

/** Log files never keep access tokens: a failed call to Meta puts its full address, token included, in the error text */
class LogWithoutTokens
{
    public function __invoke(Logger $logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            $handler->setFormatter(new class(null, 'Y-m-d H:i:s', true, true, true) extends LineFormatter // same as Laravel's own
            {
                public function format(LogRecord $record): string
                {
                    return LogWithoutTokens::clean(parent::format($record));
                }
            });
        }
    }

    public static function clean(string $text): string
    {
        return preg_replace('/\b(access_token|input_token|fb_exchange_token|refresh_token|client_secret|appsecret_proof)((?:=|%3D))[^&\s"\'\\\\)]+/i', '$1$2[hidden]', $text) ?? '';
    }
}
