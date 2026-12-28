<?php

namespace Tests\Unit;

use App\Models\Client;
use PHPUnit\Framework\TestCase;

class ClientPhoneTest extends TestCase
{
    public function test_rejects_missing_or_placeholder_phones(): void
    {
        foreach ([null, '', ' ', '-', '.', '0', '1234567', '00000000', '1111-111111', 'no tengo', '1234567890123456'] as $phone) {
            $this->assertFalse(Client::isValidPhone($phone), var_export($phone, true));
        }
    }

    public function test_accepts_the_formats_customers_use(): void
    {
        foreach (['1123456789', '01123456789', '11 2345-6789', '+54 9 11 2345 6789', '+54(11) 2345 - 6789', '23456789'] as $phone) {
            $this->assertTrue(Client::isValidPhone($phone), $phone);
        }
    }
}
