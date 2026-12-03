<?php

namespace Noop\Commerce\Enums;

/**
 * The value is the key used in PaymentData::$method, which the host maps to Moloni payment methods.
 */
enum PaymentMethod: string
{
    case Multibanco = 'multibanco';
    case Mbway = 'mbway';
    case Transfer = 'transfer';
    case Cash = 'cash';
    case Check = 'check';

    public function getLabel(): string
    {
        return match ($this) {
            self::Multibanco => 'Multibanco',
            self::Mbway => 'MB WAY',
            self::Transfer => __('Bank transfer'),
            self::Cash => __('Cash'),
            // Not 'Check': a host translation of that key may mean "Verify".
            self::Check => __('Cheque'),
        };
    }
}
